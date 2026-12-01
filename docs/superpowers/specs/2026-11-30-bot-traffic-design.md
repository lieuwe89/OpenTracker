# Bot and datacenter traffic in OpenTracker

## Intent

The owner wants to see how much tracked traffic comes from crawlers and scrapers in datacenters, and how much from real people. Spikes from datacenter regions (for example North Bergen, NJ) currently look like ordinary visitors and inflate the statistics.

## Goals

- Classify every new visit at hit time as `human`, `datacenter` or `bot`, with a short reason.
- Show the split on the dashboard as its own section, with the networks (ASN names) that send the most non-human traffic.
- Offer an optional dashboard toggle "only humans" that applies to every statistic on the page. It is off by default, so all traffic stays visible unless the owner opts in.
- Replace the ipapi.co lookup with IPinfo Lite, which also delivers the country.

## Non-goals

- No blocking of bots. OpenTracker only measures.
- No city-level location. IPinfo Lite has no city. The network name answers the same question ("this spike is DigitalOcean").
- No reclassification of visits recorded before this change.
- No change to the monthly e-mail report. It keeps counting all traffic.
- Behaviour signals (speed, page count, missing heartbeats) are not stored and not part of the toggle in this version. They appear only as a separate "suspicious behaviour" count.

## Anti-goals

- Real visitors must not disappear from the statistics by default. A VPN user on a datacenter IP gets the label `datacenter`, not `bot`.
- No raw IP address may be stored. Only the existing anonymised hash and the derived labels.
- A missing or invalid IPinfo token must not break tracking. Visits are still recorded.

## Constraints

- ipapi.co is no longer usable: the keyless free tier is a test trial (100 lookups/day), not for production, and forbids caching beyond 24 hours. The current code caches for 30 days.
- IPinfo Lite: free, commercial use allowed under CC BY-SA 4.0, requires a free token, returns `country_code`, `asn`, `as_name`, `as_domain`. Attribution is required: the dashboard must show "IP address data is powered by IPinfo" with a link to ipinfo.io. Endpoint: `https://api.ipinfo.io/lite/{ip}?token={token}`.
- The tracker only counts visits that run `ot-tracker.js`, so non-JS crawlers are already invisible. What remains are headless browsers and rendering scrapers.
- External static sites post to the same `hit` endpoint, so the classification covers them automatically.
- Schema changes go through `OT_Database::install()` with `dbDelta` and a `SCHEMA_VERSION` bump; `OT_Plugin` reruns install when the stored version differs.

## Approaches

| Approach | Trade-off | Outcome |
|---|---|---|
| A. ipapi.co `/json/` (org, ASN, city in the existing call) | Least code, gives city, but trial-only terms, 100/day, 24 h cache limit | Chosen first, dropped after reading the terms |
| B. Published cloud IP ranges (AWS, GCP, Azure, Oracle), refreshed by cron | No limits, nothing leaves the server, but misses Hetzner, OVH, Contabo, DigitalOcean-style hosts and gives no country | Rejected: too many gaps |
| C. Local ASN/city database (DB-IP Lite, GeoLite2) | Complete and offline, but 9–121 MB files plus an MMDB reader dependency | Rejected: too heavy for a plugin |
| **D. IPinfo Lite API** | Free, commercial OK, country + ASN in one call, needs a token and attribution, no city | **Chosen by the owner** |

## Decided with the owner

- Non-human traffic is shown separately; filtering is an opt-in toggle, not the default.
- IPinfo Lite replaces ipapi.co; no city.

## Design

### Data

Add four columns to `{prefix}ot_visits`:

- `traffic_class VARCHAR(12) NOT NULL DEFAULT ''` with index: `human`, `datacenter`, `bot`. Empty means "recorded before this feature".
- `traffic_reason VARCHAR(50) NOT NULL DEFAULT ''`: for example `ua:HeadlessChrome`, `webdriver`, `asn:14061`, `screen:0x0`.
- `asn VARCHAR(12) NOT NULL DEFAULT ''`: for example `AS14061`.
- `as_name VARCHAR(100) NOT NULL DEFAULT ''`: for example `DigitalOcean, LLC`.

Bump `SCHEMA_VERSION` and the plugin version to 1.3.0. Add the new columns to the CSV export in `OT_Reports`.

### Lookup (`OT_REST_API::geolocate_ip`)

- Replace the ipapi.co call with IPinfo Lite. Return country, ASN and AS name together.
- Keep the Cloudflare/Sucuri country headers as a country source, but still call IPinfo for the ASN when a token is set.
- Without a token: no external call; country from headers or `Unknown`, ASN empty.
- Keep the 1 s timeout, the per-IP transient (30 days is allowed by IPinfo's terms) and the short failure cache.

### Settings

Add a password-type field "IPinfo token" to the existing `OT_Settings` page, stored as option `ot_ipinfo_token`. Show a notice on the dashboard when it is empty, explaining that datacenter detection is off.

### Classification at hit time

Evaluated in this order; the first match wins:

1. `bot`: the user agent matches a known bot or automation pattern (`bot`, `crawl`, `spider`, `HeadlessChrome`, `PhantomJS`, `Playwright`, `puppeteer`, `GPTBot`, `ClaudeBot`, `CCBot`, `Bytespider`, empty UA, …), or the tracker reports `navigator.webdriver === true`, or the screen size is `0x0` or empty (real browsers always report a size).
2. `datacenter`: the ASN is on a curated list of hosting and cloud ASNs (Amazon, Google Cloud, Microsoft, DigitalOcean, Hetzner, OVH, Linode/Akamai, Vultr/Choopa, Contabo, Oracle, Alibaba, Tencent, Scaleway, Leaseweb, M247, …), or `as_name` contains a hosting keyword (`hosting`, `cloud`, `server`, `datacenter`, `data center`, `vps`).
3. `human`: everything else.

Only the first matching reason is stored. The list and the patterns live as constants in one small class (`OT_Traffic`), so they can be extended without touching the endpoint.

### Tracker script

`ot-tracker.js` sends one extra field in the hit payload: `webdriver: navigator.webdriver === true`. The endpoint accepts it as an optional boolean.

### Client IP

`get_client_ip()` now trusts `X-Forwarded-For` and similar headers from anyone. A scraper can send a fake residential IP and pass as human. Change it so forwarded headers are trusted only when `REMOTE_ADDR` is a private or loopback address (a reverse proxy on the same host). `CF-Connecting-IP` is trusted only when `REMOTE_ADDR` is in Cloudflare's ranges, or this rule is skipped for Cloudflare if no range list is available (builder's call; see below).

### Statistics and dashboard

- `OT_Stats` gets a "humans only" mode. When it is on, every visit query adds `AND traffic_class IN ('human', '')`. Pre-feature rows count as human so history does not vanish.
- The dashboard gets a toggle next to the 7d/30d/90d buttons, carried as `?humans=1` in the URL, and applied to all cards and charts on the page.
- New section "Humans vs. bots" (always over all traffic, ignoring the toggle):
  - counts and percentages per class for the selected period, with pre-feature rows as "unclassified";
  - top 10 networks (`as_name`) among non-human visits;
  - top reasons;
  - "suspicious behaviour": the number of sessions classified `human` (pre-feature rows excluded) with at least 10 page views in under 60 seconds, or with at least 3 page views and no heartbeat on any of them. Display only. A single page without a heartbeat is an ordinary bounce (the first heartbeat comes after 15 s), so it does not count.
  - the IPinfo attribution line.

### Tests

Add a PHP test in the style of `tests/test-external-tracking.php` for `OT_Traffic`: UA patterns, webdriver, ASN list, keyword match, order of precedence, and an empty ASN. Add one test for `get_client_ip()` header trust.

## Calls made by the designer (not confirmed by the owner)

- Screen `0x0`/empty counts as a full `bot` signal.
- The "suspicious behaviour" thresholds (10 pages < 60 s; ≥ 3 pages without heartbeat).
- Pre-feature rows count as human under the toggle.
- Forwarded IP headers are trusted only behind a local proxy.
- The monthly report stays unchanged.

## Left to the builder

- The exact ASN list and UA patterns (start with the providers named above).
- How to handle Cloudflare's IP ranges in `get_client_ip()`: a small bundled list or not trusting `CF-Connecting-IP` at all. The owner's sites run on a Contabo VPS behind Caddy.
- Layout of the new section, following the existing `ot-section` and `ot-grid-2` patterns in `templates/dashboard.php`.
