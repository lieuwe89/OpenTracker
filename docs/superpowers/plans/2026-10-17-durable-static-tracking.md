# Durable Static Tracking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make OpenTracker tracking survive every future static-site build and prevent trackerless artifacts from becoming live.

**Architecture:** Each site emits the tracker from its source template. A tested OpenTracker-owned VPS release tool verifies candidates and atomically switches versioned `dist` symlinks.

**Tech Stack:** Python 3 standard library, Bash, Vite, Astro, GitHub Actions, rsync, Caddy

**Spec:** `docs/superpowers/specs/2026-10-17-durable-static-tracking-design.md`

## Global Constraints

- The required script source is `https://www.lieuwejongsma.nl/wp-content/plugins/open-tracker/assets/js/ot-tracker.js`.
- The required REST URL is `https://www.lieuwejongsma.nl/wp-json/open-tracker/v1`.
- Every HTML file must contain exactly one matching script tag.
- Candidate releases must be verified before the live symlink changes.
- Preserve unrelated and uncommitted user changes; do not commit or push.

## Review Focus

- A build directory with no HTML must fail validation.
- Missing, duplicate, or almost-correct tracker tags must fail validation.
- Release names and paths must not escape the configured application directory.
- Activation failure must leave the previous live symlink unchanged.
- Rollback must select a different validated release and refuse an untracked one.

---

### Task 1: Shared release guard

**Files:**
- Create: `tools/opentracker_static_release.py`
- Create: `tests/test_opentracker_static_release.py`

**Interfaces:**
- Produces: CLI commands `verify DIRECTORY`, `prepare APP_BASE RELEASE`, `activate APP_BASE RELEASE`, `discard APP_BASE RELEASE`, `rollback APP_BASE`, and `migrate APP_BASE RELEASE`.

- [ ] Write failing unit tests for valid, missing, duplicate, wrong-URL, blocked execution, empty, path-escape, atomic activation, activated-release history, discard, retention, migration, and validated rollback behavior.
- [ ] Run `python3 -m unittest tests/test_opentracker_static_release.py -v` and confirm the module is missing.
- [ ] Implement the standard-library-only CLI with exact tracker-tag parsing, hard-link preparation, explicit activation markers, atomic relative symlink activation, five-release retention, failed-candidate discard, and guarded migration.
- [ ] Run the unit tests and existing OpenTracker PHP/JavaScript tests.

### Task 2: Source templates

**Files:**
- Modify: `../AtlasWesterwolde/site/index.html`
- Modify: `../AtlasWesterwolde/site/beheer/bijdragen/index.html`
- Modify: `../AtlasWesterwolde/site/public/beheer/index.html`
- Modify: `../GroningenMaps/explorer/index.html`
- Modify: `../Transcription pipeline/demo/client/index.html`
- Modify: `../groningen-slavernij/src/layouts/Basis.astro`
- Modify: `../groningen-slavernij/src/pages/[...taal]/persoon/[...oud].astro`

**Interfaces:**
- Consumes: the exact asset and REST URLs from the global constraints.
- Produces: static builds whose every HTML file passes `verify`.

- [ ] Run the release guard against fresh builds and confirm each currently fails.
- [ ] Add one async tracker tag immediately before each shared closing body.
- [ ] Build all four sites and verify every output HTML file.

### Task 3: Deployment integration

**Files:**
- Modify: `../AtlasWesterwolde/.github/workflows/deploy.yml`
- Create: `../GroningenMaps/explorer/deploy/publiceer.sh`
- Modify: `../GroningenMaps/explorer/deploy/DEPLOY.md`
- Modify: `../Transcription pipeline/demo/deploy.sh`
- Modify: `../groningen-slavernij/scripts/publiceer.sh`

**Interfaces:**
- Consumes: the installed `~/bin/opentracker-static-release` CLI.
- Produces: deployment flows that call `prepare`, upload to `versies/RELEASE`, then call `activate`; exit traps call `discard` on failure and rollback calls `rollback`.

- [ ] Add the versioned prepare/upload/activate sequence to each deployment path.
- [ ] Preserve all non-static Ewsum and Slavernij deployment behavior.
- [ ] Run `bash -n` on every shell script and validate the GitHub workflow structure.

### Task 4: VPS migration and live verification

**Files:**
- Install: `~/bin/opentracker-static-release` on Contabo.
- Migrate: Atlas, Mapexplorer, and Ewsum direct `dist` directories to versioned symlinks.

**Interfaces:**
- Consumes: the tested CLI from Task 1.
- Produces: four static applications with guarded, versioned releases.

- [ ] Back up the current directory/symlink topology and install the verifier.
- [ ] Run `migrate` for each direct static directory and `verify` for the existing Slavernij release.
- [ ] Confirm each `dist` is a symlink, every release verifies, all sites return HTTP 200, the exact tracker tag occurs once, and CORS preflight accepts every origin.
