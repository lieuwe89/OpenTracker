import os
from pathlib import Path
import tempfile
import time
import unittest
from unittest.mock import patch

from tools.opentracker_static_release import (
    ACTIVATED_MARKER,
    ReleaseError,
    activate_release,
    discard_release,
    migrate_release,
    prepare_release,
    rollback_release,
    verify_directory,
)


TRACKER = (
    '<script async src="https://www.lieuwejongsma.nl/wp-content/plugins/'
    'open-tracker/assets/js/ot-tracker.js" '
    'data-ot-rest-url="https://www.lieuwejongsma.nl/wp-json/open-tracker/v1">'
    '</script>'
)


def tracked_html() -> str:
    return f"<!doctype html><html><body><main>Test</main>{TRACKER}</body></html>"


def write_html(directory: Path, content: str, name: str = "index.html") -> Path:
    page = directory / name
    page.parent.mkdir(parents=True, exist_ok=True)
    page.write_text(content, encoding="utf-8")
    return page


class VerifyDirectoryTests(unittest.TestCase):
    def test_accepts_exactly_one_tracker_on_every_html_page(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            write_html(release, tracked_html())
            write_html(release, tracked_html(), "nested/page.html")

            self.assertEqual(2, verify_directory(release))

    def test_rejects_a_release_without_html(self):
        with tempfile.TemporaryDirectory() as temporary:
            with self.assertRaisesRegex(ReleaseError, "no HTML files"):
                verify_directory(Path(temporary))

    def test_rejects_a_page_without_the_tracker(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            write_html(release, "<html><body>missing</body></html>")

            with self.assertRaisesRegex(ReleaseError, "index.html: expected 1 executable tracker, found 0"):
                verify_directory(release)

    def test_rejects_a_duplicate_tracker(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            write_html(release, f"<html><body>{TRACKER}{TRACKER}</body></html>")

            with self.assertRaisesRegex(ReleaseError, "index.html: expected 1 executable tracker, found 2"):
                verify_directory(release)

    def test_rejects_a_misconfigured_duplicate_tracker_script(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            wrong = TRACKER.replace("data-ot-rest-url", "data-ot-url")
            write_html(release, f"<html><body>{TRACKER}{wrong}</body></html>")

            with self.assertRaisesRegex(
                ReleaseError,
                "index.html: expected 1 tracker script source, found 2",
            ):
                verify_directory(release)

    def test_rejects_a_tracker_with_the_wrong_rest_url(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            wrong = TRACKER.replace("/wp-json/open-tracker/v1", "/wp-json/wrong/v1")
            write_html(release, f"<html><body>{wrong}</body></html>")

            with self.assertRaisesRegex(ReleaseError, "index.html: expected 1 executable tracker, found 0"):
                verify_directory(release)

    def test_rejects_a_wrong_source_with_the_canonical_rest_attribute(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            wrong = TRACKER.replace("open-tracker/assets", "wrong/assets")
            write_html(release, f"<html><body>{TRACKER}{wrong}</body></html>")

            with self.assertRaisesRegex(ReleaseError, "expected 1 OpenTracker-like script, found 2"):
                verify_directory(release)

    def test_rejects_a_fully_misconfigured_duplicate_tracker(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            wrong = (
                '<script src="https://example.com/wrong.js" '
                'data-ot-rest-url="https://example.com/wrong"></script>'
            )
            write_html(release, f"<html><body>{TRACKER}{wrong}</body></html>")

            with self.assertRaisesRegex(ReleaseError, "expected 1 OpenTracker-like script, found 2"):
                verify_directory(release)

    def test_rejects_execution_blocking_tracker_attributes(self):
        for attribute in ('type="application/json"', 'integrity="bad"', "nomodule"):
            with self.subTest(attribute=attribute), tempfile.TemporaryDirectory() as temporary:
                release = Path(temporary)
                blocked = TRACKER.replace("<script async", f"<script async {attribute}")
                write_html(release, f"<html><body>{blocked}</body></html>")

                with self.assertRaisesRegex(ReleaseError, "expected 1 executable tracker, found 0"):
                    verify_directory(release)

    def test_rejects_duplicate_tracker_attributes(self):
        with tempfile.TemporaryDirectory() as temporary:
            release = Path(temporary)
            duplicate = TRACKER.replace("<script async", "<script async async")
            write_html(release, f"<html><body>{duplicate}</body></html>")

            with self.assertRaisesRegex(ReleaseError, "expected 1 executable tracker, found 0"):
                verify_directory(release)


class ReleaseLifecycleTests(unittest.TestCase):
    def make_app(self, temporary: str) -> Path:
        app = Path(temporary) / "app"
        versions = app / "versies"
        versions.mkdir(parents=True)
        return app

    def make_version(self, app: Path, name: str, html: str = "") -> Path:
        version = app / "versies" / name
        version.mkdir()
        write_html(version, html or tracked_html())
        return version

    def mark_activated(self, version: Path, timestamp: float) -> None:
        marker = version / ACTIVATED_MARKER
        marker.write_text(version.name, encoding="utf-8")
        os.utime(marker, (timestamp, timestamp))

    def point_live_at(self, app: Path, version: str) -> None:
        (app / "dist").symlink_to(Path("versies") / version)

    def test_prepare_hard_links_the_current_release(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            current = self.make_version(app, "current")
            asset = current / "asset.js"
            asset.write_text("asset", encoding="utf-8")
            self.mark_activated(current, time.time())
            self.point_live_at(app, "current")

            candidate = prepare_release(app, "next")

            self.assertEqual("asset", (candidate / "asset.js").read_text(encoding="utf-8"))
            self.assertEqual(os.stat(asset).st_ino, os.stat(candidate / "asset.js").st_ino)
            self.assertFalse((candidate / ACTIVATED_MARKER).exists())

    def test_release_name_cannot_escape_the_versions_directory(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)

            with self.assertRaisesRegex(ReleaseError, "invalid release name"):
                prepare_release(app, "../outside")

            self.assertFalse((Path(temporary) / "outside").exists())

    def test_failed_activation_keeps_the_current_release_live(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            current = self.make_version(app, "current")
            candidate = self.make_version(app, "broken", "<html><body>missing</body></html>")
            self.point_live_at(app, "current")

            with self.assertRaises(ReleaseError):
                activate_release(app, "broken")

            self.assertEqual(current.resolve(), (app / "dist").resolve())
            self.assertTrue(candidate.exists())

    def test_activation_is_atomic_and_keeps_five_newest_releases(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            names = [f"v{number}" for number in range(1, 8)]
            for number, name in enumerate(names, start=1):
                version = self.make_version(app, name)
                self.mark_activated(version, number)
            self.point_live_at(app, "v1")

            activated = activate_release(app, "v7")

            self.assertEqual(activated.resolve(), (app / "dist").resolve())
            self.assertEqual("versies/v7", os.readlink(app / "dist"))
            self.assertEqual({"v1", "v4", "v5", "v6", "v7"}, {p.name for p in (app / "versies").iterdir()})

    def test_migrate_turns_a_valid_dist_directory_into_a_versioned_symlink(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = Path(temporary) / "app"
            dist = app / "dist"
            write_html(dist, tracked_html())

            migrated = migrate_release(app, "initial")

            self.assertTrue((app / "dist").is_symlink())
            self.assertEqual("versies/initial", os.readlink(app / "dist"))
            self.assertEqual(migrated.resolve(), (app / "dist").resolve())
            self.assertTrue((migrated / ACTIVATED_MARKER).is_file())

    def test_migrate_refuses_an_untracked_dist_without_moving_it(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = Path(temporary) / "app"
            dist = app / "dist"
            write_html(dist, "<html><body>missing</body></html>")

            with self.assertRaises(ReleaseError):
                migrate_release(app, "initial")

            self.assertTrue(dist.is_dir())
            self.assertFalse(dist.is_symlink())

    def test_rollback_activates_the_previous_valid_release(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            first = self.make_version(app, "first")
            second = self.make_version(app, "second")
            third = self.make_version(app, "third")
            now = time.time()
            self.mark_activated(first, now - 30)
            self.mark_activated(second, now - 20)
            self.mark_activated(third, now - 10)
            self.point_live_at(app, "third")

            rolled_back = rollback_release(app)

            self.assertEqual(second.resolve(), rolled_back.resolve())
            self.assertEqual(second.resolve(), (app / "dist").resolve())

    def test_rollback_refuses_an_untracked_previous_release(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            previous = self.make_version(app, "previous", "<html><body>missing</body></html>")
            current = self.make_version(app, "current")
            now = time.time()
            self.mark_activated(previous, now - 20)
            self.mark_activated(current, now - 10)
            self.point_live_at(app, "current")

            with self.assertRaises(ReleaseError):
                rollback_release(app)

            self.assertEqual(current.resolve(), (app / "dist").resolve())

    def test_rollback_ignores_a_prepared_but_never_activated_candidate(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            previous = self.make_version(app, "previous")
            current = self.make_version(app, "current")
            abandoned = self.make_version(app, "abandoned")
            now = time.time()
            self.mark_activated(previous, now - 20)
            self.mark_activated(current, now - 10)
            os.utime(abandoned, (now, now))
            self.point_live_at(app, "current")

            rolled_back = rollback_release(app)

            self.assertEqual(previous.resolve(), rolled_back.resolve())
            self.assertEqual(previous.resolve(), (app / "dist").resolve())

    def test_activation_adopts_an_unmarked_current_release_for_rollback(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            current = self.make_version(app, "current")
            candidate = self.make_version(app, "candidate")
            self.point_live_at(app, "current")

            activate_release(app, candidate.name)
            rolled_back = rollback_release(app)

            self.assertTrue((current / ACTIVATED_MARKER).is_file())
            self.assertEqual(current.resolve(), rolled_back.resolve())
            self.assertEqual(current.resolve(), (app / "dist").resolve())

    def test_discard_removes_only_an_unactivated_candidate(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            current = self.make_version(app, "current")
            candidate = self.make_version(app, "candidate")
            self.mark_activated(current, time.time())
            self.point_live_at(app, "current")

            discarded = discard_release(app, candidate.name)

            self.assertEqual(candidate.resolve(), discarded)
            self.assertFalse(candidate.exists())
            with self.assertRaisesRegex(ReleaseError, "cannot discard the live release"):
                discard_release(app, current.name)

    def test_prune_failure_leaves_the_current_release_live(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = self.make_app(temporary)
            versions = []
            for number in range(1, 7):
                version = self.make_version(app, f"v{number}")
                self.mark_activated(version, number)
                versions.append(version)
            candidate = self.make_version(app, "candidate")
            self.point_live_at(app, "v6")

            with patch(
                "tools.opentracker_static_release.shutil.rmtree",
                side_effect=OSError("prune failed"),
            ), self.assertRaisesRegex(ReleaseError, "cannot prune release"):
                activate_release(app, candidate.name)

            self.assertEqual(versions[-1].resolve(), (app / "dist").resolve())

    def test_refuses_a_symlinked_versions_directory(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            app.mkdir()
            outside = root / "outside"
            outside.mkdir()
            (app / "versies").symlink_to(outside)

            with self.assertRaisesRegex(ReleaseError, "versions directory must not be a symlink"):
                prepare_release(app, "candidate")

            self.assertEqual([], list(outside.iterdir()))


if __name__ == "__main__":
    unittest.main()
