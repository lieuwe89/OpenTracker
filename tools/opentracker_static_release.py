#!/usr/bin/env python3
"""Validate and atomically activate tracked static-site releases."""

from argparse import ArgumentParser
from html.parser import HTMLParser
import os
from pathlib import Path
import re
import shutil
import sys
import time


TRACKER_SRC = (
    "https://www.lieuwejongsma.nl/wp-content/plugins/open-tracker/"
    "assets/js/ot-tracker.js"
)
TRACKER_REST_URL = "https://www.lieuwejongsma.nl/wp-json/open-tracker/v1"
RELEASE_NAME = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]*\Z")
RELEASES_TO_KEEP = 5
ACTIVATED_MARKER = ".opentracker-activated"


class ReleaseError(RuntimeError):
    """Raised when a release cannot safely be prepared or activated."""


class TrackerParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.tracker_count = 0
        self.tracker_source_count = 0
        self.tracker_like_count = 0

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag.lower() != "script":
            return
        values = dict(attrs)
        if values.get("src") == TRACKER_SRC:
            self.tracker_source_count += 1
        tracker_like = (
            values.get("src") == TRACKER_SRC
            or "data-ot-rest-url" in values
        )
        if not tracker_like:
            return
        self.tracker_like_count += 1
        names = [name for name, _value in attrs]
        blocks_execution = any(name in values for name in ("type", "integrity", "nomodule"))
        if (
            values.get("src") == TRACKER_SRC
            and values.get("data-ot-rest-url") == TRACKER_REST_URL
            and len(names) == len(set(names))
            and not blocks_execution
        ):
            self.tracker_count += 1


def verify_directory(directory: Path) -> int:
    release = directory.expanduser().resolve()
    if not release.is_dir():
        raise ReleaseError(f"release directory does not exist: {release}")

    pages = sorted(release.rglob("*.html"))
    if not pages:
        raise ReleaseError(f"no HTML files found in {release}")

    errors: list[str] = []
    for page in pages:
        parser = TrackerParser()
        try:
            parser.feed(page.read_text(encoding="utf-8"))
        except (OSError, UnicodeError) as error:
            errors.append(f"{page.relative_to(release)}: cannot read HTML: {error}")
            continue
        if parser.tracker_count != 1:
            errors.append(
                f"{page.relative_to(release)}: expected 1 executable tracker, "
                f"found {parser.tracker_count}"
            )
        elif parser.tracker_source_count != 1:
            errors.append(
                f"{page.relative_to(release)}: expected 1 tracker script source, "
                f"found {parser.tracker_source_count}"
            )
        elif parser.tracker_like_count != 1:
            errors.append(
                f"{page.relative_to(release)}: expected 1 OpenTracker-like script, "
                f"found {parser.tracker_like_count}"
            )

    if errors:
        raise ReleaseError("tracker validation failed:\n" + "\n".join(errors))
    return len(pages)


def _versions_directory(base: Path) -> Path:
    versions = base / "versies"
    if versions.is_symlink():
        raise ReleaseError(f"versions directory must not be a symlink: {versions}")
    if versions.exists() and not versions.is_dir():
        raise ReleaseError(f"versions path is not a directory: {versions}")
    try:
        versions.resolve().relative_to(base)
    except ValueError as error:
        raise ReleaseError(f"versions directory escapes application base: {versions}") from error
    return versions


def _paths(app_base: Path, release_name: str) -> tuple[Path, Path, Path]:
    if not RELEASE_NAME.fullmatch(release_name):
        raise ReleaseError(f"invalid release name: {release_name!r}")
    base = app_base.expanduser().resolve()
    versions = _versions_directory(base)
    candidate = versions / release_name
    return base, versions, candidate


def _require_managed_live_link(base: Path, versions: Path) -> Path | None:
    live = base / "dist"
    if not live.exists() and not live.is_symlink():
        return None
    if not live.is_symlink():
        raise ReleaseError(f"live dist is not a symlink; migrate it first: {live}")
    try:
        target = live.resolve(strict=True)
    except FileNotFoundError as error:
        raise ReleaseError(f"live dist symlink is broken: {live}") from error
    if target.parent != versions.resolve():
        raise ReleaseError(f"live dist points outside the managed versions directory: {target}")
    return target


def prepare_release(app_base: Path, release_name: str) -> Path:
    base, versions, candidate = _paths(app_base, release_name)
    versions.mkdir(parents=True, exist_ok=True)
    if candidate.exists() or candidate.is_symlink():
        raise ReleaseError(f"release already exists: {candidate}")

    current = _require_managed_live_link(base, versions)
    if current is None:
        candidate.mkdir()
    else:
        shutil.copytree(current, candidate, copy_function=os.link, symlinks=True)
        marker = candidate / ACTIVATED_MARKER
        if marker.exists() or marker.is_symlink():
            marker.unlink()
    return candidate


def _atomic_live_link(base: Path, candidate: Path) -> None:
    live = base / "dist"
    temporary = base / f".dist-next-{os.getpid()}"
    if temporary.exists() or temporary.is_symlink():
        temporary.unlink()
    target = os.path.relpath(candidate, base)
    temporary.symlink_to(target)
    try:
        os.replace(temporary, live)
    finally:
        if temporary.is_symlink():
            temporary.unlink()


def _activation_marker(release: Path) -> Path:
    return release / ACTIVATED_MARKER


def _is_activated(release: Path) -> bool:
    marker = _activation_marker(release)
    return marker.is_file() and not marker.is_symlink()


def _mark_activated(release: Path) -> tuple[bytes, int, int] | None:
    marker = _activation_marker(release)
    previous = None
    if marker.is_file() and not marker.is_symlink():
        marker_stat = marker.stat()
        previous = (marker.read_bytes(), marker_stat.st_atime_ns, marker_stat.st_mtime_ns)
    temporary = release / f".{ACTIVATED_MARKER}-{os.getpid()}"
    try:
        temporary.write_text(f"{time.time_ns()}\n", encoding="utf-8")
        os.replace(temporary, marker)
    finally:
        temporary.unlink(missing_ok=True)
    return previous


def _restore_activation_marker(release: Path, previous: tuple[bytes, int, int] | None) -> None:
    marker = _activation_marker(release)
    if previous is None:
        marker.unlink(missing_ok=True)
        return
    data, atime_ns, mtime_ns = previous
    marker.write_bytes(data)
    os.utime(marker, ns=(atime_ns, mtime_ns))


def _prune_versions(versions: Path, current: Path | None, candidate: Path) -> None:
    releases = sorted(
        (
            path
            for path in versions.iterdir()
            if path.is_dir()
            and not path.is_symlink()
            and _is_activated(path)
        ),
        key=lambda path: _activation_marker(path).stat().st_mtime_ns,
        reverse=True,
    )
    keep = {candidate}
    if current is not None:
        keep.add(current)
    for release in releases:
        if len(keep) >= RELEASES_TO_KEEP:
            break
        keep.add(release)
    for release in releases:
        if release not in keep:
            try:
                shutil.rmtree(release)
            except OSError as error:
                raise ReleaseError(f"cannot prune release {release}: {error}") from error


def activate_release(app_base: Path, release_name: str) -> Path:
    base, versions, candidate = _paths(app_base, release_name)
    current = _require_managed_live_link(base, versions)
    if not candidate.is_dir() or candidate.is_symlink():
        raise ReleaseError(f"candidate release does not exist: {candidate}")
    verify_directory(candidate)
    if current is not None and not _is_activated(current):
        verify_directory(current)
        _mark_activated(current)
    _prune_versions(versions, current, candidate)
    previous_marker = _mark_activated(candidate)
    try:
        _atomic_live_link(base, candidate)
    except Exception:
        _restore_activation_marker(candidate, previous_marker)
        raise
    return candidate


def rollback_release(app_base: Path) -> Path:
    base = app_base.expanduser().resolve()
    versions = _versions_directory(base)
    current = _require_managed_live_link(base, versions)
    if current is None:
        raise ReleaseError(f"no live release to roll back: {base / 'dist'}")

    previous = sorted(
        (
            path
            for path in versions.iterdir()
            if path.is_dir()
            and not path.is_symlink()
            and path.resolve() != current
            and _is_activated(path)
        ),
        key=lambda path: _activation_marker(path).stat().st_mtime_ns,
        reverse=True,
    )
    if not previous:
        raise ReleaseError(f"no previous release found in {versions}")
    verify_directory(previous[0])
    return activate_release(base, previous[0].name)


def discard_release(app_base: Path, release_name: str) -> Path:
    base, versions, candidate = _paths(app_base, release_name)
    current = _require_managed_live_link(base, versions)
    if current is not None and candidate.resolve() == current:
        raise ReleaseError(f"cannot discard the live release: {candidate}")
    if not candidate.is_dir() or candidate.is_symlink():
        raise ReleaseError(f"candidate release does not exist: {candidate}")
    if _activation_marker(candidate).exists() or _activation_marker(candidate).is_symlink():
        raise ReleaseError(f"cannot discard an activated release: {candidate}")
    try:
        shutil.rmtree(candidate)
    except OSError as error:
        raise ReleaseError(f"cannot discard release {candidate}: {error}") from error
    return candidate


def migrate_release(app_base: Path, release_name: str) -> Path:
    base, versions, candidate = _paths(app_base, release_name)
    live = base / "dist"
    if live.is_symlink():
        raise ReleaseError(f"live dist is already a symlink: {live}")
    if not live.is_dir():
        raise ReleaseError(f"live dist directory does not exist: {live}")
    if candidate.exists() or candidate.is_symlink():
        raise ReleaseError(f"release already exists: {candidate}")

    verify_directory(live)
    versions.mkdir(parents=True, exist_ok=True)
    temporary = base / f".dist-next-{os.getpid()}"
    if temporary.exists() or temporary.is_symlink():
        temporary.unlink()
    temporary.symlink_to(os.path.relpath(candidate, base))
    previous_marker = None
    marker_written = False
    try:
        live.rename(candidate)
        previous_marker = _mark_activated(candidate)
        marker_written = True
        os.replace(temporary, live)
    except Exception:
        if candidate.exists() and not live.exists() and not live.is_symlink():
            if marker_written:
                _restore_activation_marker(candidate, previous_marker)
            candidate.rename(live)
        raise
    finally:
        if temporary.is_symlink():
            temporary.unlink()
    return candidate


def build_parser() -> ArgumentParser:
    parser = ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    verify = commands.add_parser("verify", help="validate every HTML file")
    verify.add_argument("directory", type=Path)
    for command in ("prepare", "activate", "discard", "migrate"):
        subparser = commands.add_parser(command)
        subparser.add_argument("app_base", type=Path)
        subparser.add_argument("release")
    rollback = commands.add_parser("rollback")
    rollback.add_argument("app_base", type=Path)
    return parser


def main(argv: list[str] | None = None) -> int:
    arguments = build_parser().parse_args(argv)
    try:
        if arguments.command == "verify":
            count = verify_directory(arguments.directory)
            print(f"OK: {count} HTML file(s) contain exactly one OpenTracker tag")
        elif arguments.command == "prepare":
            print(prepare_release(arguments.app_base, arguments.release))
        elif arguments.command == "activate":
            print(activate_release(arguments.app_base, arguments.release))
        elif arguments.command == "discard":
            print(discard_release(arguments.app_base, arguments.release))
        elif arguments.command == "migrate":
            print(migrate_release(arguments.app_base, arguments.release))
        elif arguments.command == "rollback":
            print(rollback_release(arguments.app_base))
    except ReleaseError as error:
        print(f"ERROR: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
