# Durable OpenTracker tracking for static sites

## Intent

Every static site linked from `playground.lieuwejongsma.nl` must keep OpenTracker after a rebuild or redeploy. A deployment without exactly one valid tracker tag must never become live.

## Architecture

Tracking is embedded in each site's source template so the normal build produces a complete artifact. Static releases are uploaded to a versioned directory on the Contabo VPS and activated only through one OpenTracker-owned release tool. That tool validates every generated HTML file and atomically switches the live `dist` symlink only after validation succeeds.

## Requirements

- Use the existing central tracker asset and REST endpoint.
- Require exactly one matching tracker script in every generated HTML file.
- Reject empty builds, missing tags, duplicate tags, and tags with a wrong asset or REST URL.
- Keep the current live release available until the candidate has passed validation.
- Use hard-linked copies of the current release as the rsync base to avoid duplicating unchanged large assets.
- Keep five releases and provide a validated rollback to the previous release.
- Record successful activations explicitly, ignore never-live candidates during rollback, and discard failed candidates from deployment exit traps.
- Cover Atlas Westerwolde, Mapexplorer, Ewsum, and Groningen Slavernij.
- Preserve existing uncommitted work and do not commit or push as part of this change.

## Site integrations

- Atlas Westerwolde: add the tag to `site/index.html`; make the GitHub Actions deployment prepare, upload, and activate a versioned release.
- Mapexplorer: add the tag to `explorer/index.html`; add a repeatable publish script and update its deployment documentation.
- Ewsum: add the tag to `demo/client/index.html`; change `demo/deploy.sh` to deploy the client as a versioned release while leaving data, config, and Meilisearch deployment unchanged.
- Groningen Slavernij: add the tag to `src/layouts/Basis.astro`; route activation and rollback in `scripts/publiceer.sh` through the shared release tool.

## Operations

The version-controlled tool lives in OpenTracker and is installed as `~/bin/opentracker-static-release` on Contabo. Existing direct `dist` directories are migrated once into a versioned release without rebuilding or changing their content. The current Slavernij symlink already follows the target model.

## Non-goals

- No response rewriting in Caddy.
- No periodic filesystem watcher that repairs a release after it is already live.
- No change to the dynamic Archie or Grunnlink deployments, which already persist tracking through their source/start configuration.
