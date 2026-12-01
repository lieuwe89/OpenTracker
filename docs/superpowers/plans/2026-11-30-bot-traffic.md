# Bot and Datacenter Traffic Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Label every new visit as `human`, `datacenter` or `bot`, show the split on the dashboard, and offer an opt-in "humans only" filter.

**Architecture:** A new pure-PHP class `OT_Traffic` holds the classifier, the client-IP resolution and the IPinfo Lite lookup. `OT_REST_API::handle_hit` calls it and stores four new columns. `OT_Stats` gets a humans-only mode and four new queries; the dashboard renders a new section and a toggle.

**Tech Stack:** WordPress plugin (PHP 7.4+, `$wpdb`, `dbDelta`, transients), vanilla JS tracker, plain-PHP and Node test scripts in `tests/`.

**Spec:** `docs/superpowers/specs/2026-11-30-bot-traffic-design.md`

## Global Constraints

- Never store a raw IP. Only `OT_Database::anonymise_ip()` output and derived labels.
- Class values exactly: `human`, `datacenter`, `bot`. Pre-feature rows keep `''`.
- Humans-only clause exactly: `traffic_class IN ('human', '')`.
- IPinfo endpoint: `https://api.ipinfo.io/lite/{ip}?token={token}`, timeout 1 s, option name `ot_ipinfo_token`.
- Attribution copy exactly: `IP address data is powered by IPinfo`, linked to `https://ipinfo.io`.
- No ipapi.co call remains anywhere.
- Missing/invalid token or a failed lookup must never stop a hit from being recorded.
- Plugin version and `SCHEMA_VERSION` → `1.3.0` (`open-tracker/open-tracker.php` header + `OT_VERSION`, `OT_Database::SCHEMA_VERSION`).
- The monthly report (`OT_Reports`, `*_range` stats methods) stays unchanged.
- Tests run as `php tests/<file>.php` and `node tests/<file>.js`; each prints a "passed" line and exits non-zero on failure (follow `tests/test-external-tracking.php`).

## Review Focus

1. A real Chrome user on a VPN/iCloud Private Relay (Cloudflare/Akamai ASN): must be `datacenter`, never `bot`. Test in Task 1.
2. IPinfo returns 429/500/garbage JSON or times out: hit is still stored with empty ASN and country `Unknown`. Test in Task 3.
3. A request with a forged `X-Forwarded-For` from a public `REMOTE_ADDR`: the forged value is ignored. Test in Task 2.
4. Dashboard with only pre-feature rows: section shows them as "unclassified", no division-by-zero. Test in Task 5 (`get_traffic_classes` on empty/'' rows).
5. IPv6 client addresses: lookup and classification work the same. Test in Task 3.

---

### Task 1: Traffic classifier

**Files:**
- Create: `open-tracker/includes/class-ot-traffic.php`
- Modify: `open-tracker/open-tracker.php` (require the new class before `class-ot-rest-api.php`)
- Test: `tests/test-traffic.php`

**Interfaces:**
- Produces: `OT_Traffic::classify( string $user_agent, bool $webdriver, string $screen, string $asn, string $as_name ): array` returning `array( 'class' => string, 'reason' => string )`. Reason is at most 50 chars.
- Produces constants: `OT_Traffic::BOT_UA_PATTERNS` (array of case-insensitive substrings), `OT_Traffic::HOSTING_ASNS` (array of `'AS<n>'` strings), `OT_Traffic::HOSTING_KEYWORDS`.

- [ ] **Step 1: Write the failing tests** in `tests/test-traffic.php` (same `ot_assert_same` helpers as the external-tracking test):
  - `classify('Mozilla/5.0 ... HeadlessChrome/120', false, '1920x1080', '', '')` → `class` `bot`, `reason` starts with `ua:`
  - `classify('', false, '1920x1080', '', '')` → `bot`, reason `ua:empty`
  - real Chrome UA, `webdriver=true` → `bot`, reason `webdriver`
  - real Chrome UA, screen `0x0` → `bot`, reason `screen:0x0`; screen `''` → `bot`, reason `screen:empty`
  - real Chrome UA, `'AS14061'`, `'DigitalOcean, LLC'` → `datacenter`, reason `asn:AS14061`
  - real Chrome UA, `'AS99999'`, `'Example Cloud Hosting BV'` → `datacenter`, reason `keyword:hosting`
  - real Chrome UA, `'AS13335'`, `'Cloudflare, Inc.'` → `datacenter` (VPN user, not bot)
  - `GPTBot` UA from `'AS8075'` → `bot` (UA beats ASN)
  - real Chrome UA, `'AS1136'`, `'KPN B.V.'` → `human`, reason `''`
  - real Chrome UA, empty ASN and name → `human`

- [ ] **Step 2: Run** `php tests/test-traffic.php` — Expected: fatal "Class OT_Traffic not found".

- [ ] **Step 3: Implement `OT_Traffic::classify`.** Order: UA pattern / empty UA → webdriver → screen → ASN list → keyword → human. Seed `HOSTING_ASNS` with at least: Amazon 16509, 14618; Google 15169, 396982; Microsoft 8075; DigitalOcean 14061; Hetzner 24940; OVH 16276; Linode/Akamai 63949; Vultr/Choopa 20473; Contabo 51167; Oracle 31898; Alibaba 45102; Tencent 132203; Scaleway 12876; Leaseweb 60781, 16265; M247 9009; Cloudflare 13335. Keywords: `hosting`, `cloud`, `server`, `datacenter`, `data center`, `vps`. UA patterns per the spec list plus `bot`, `crawl`, `spider`.

- [ ] **Step 4: Run** `php tests/test-traffic.php` — Expected: `Traffic tests passed.`

- [ ] **Step 5: Commit** `feat: add traffic classifier`

### Task 2: Trusted client IP

**Files:**
- Modify: `open-tracker/includes/class-ot-traffic.php`, `open-tracker/includes/class-ot-rest-api.php` (`get_client_ip()` delegates)
- Test: `tests/test-traffic.php`

**Interfaces:**
- Produces: `OT_Traffic::resolve_client_ip( array $server ): string` — takes a `$_SERVER`-shaped array, returns an IP or `'0.0.0.0'`.

- [ ] **Step 1: Add failing tests:**
  - `REMOTE_ADDR` `127.0.0.1` + `HTTP_X_FORWARDED_FOR` `203.0.113.7, 10.0.0.1` → `203.0.113.7`
  - `REMOTE_ADDR` `10.0.0.5` + `HTTP_CF_CONNECTING_IP` `198.51.100.2` → `198.51.100.2`
  - `REMOTE_ADDR` `45.55.1.1` (public) + `HTTP_X_FORWARDED_FOR` `81.204.1.1` → `45.55.1.1`
  - `REMOTE_ADDR` `::1` + `HTTP_X_REAL_IP` `2001:db8::5` → `2001:db8::5`
  - no keys → `0.0.0.0`; forwarded header with garbage → falls through to `REMOTE_ADDR`

- [ ] **Step 2: Run** — Expected: FAIL (undefined method).

- [ ] **Step 3: Implement.** Forwarded headers (same order as today: CF-Connecting-IP, X-Forwarded-For first entry, X-Real-IP) are read only when `REMOTE_ADDR` fails `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`. Cloudflare ranges are not bundled (builder's call from the spec; add the code comment `shortcut: CF-Connecting-IP only trusted behind a local proxy, add Cloudflare ranges if a site sits directly behind Cloudflare`). Replace the body of `OT_REST_API::get_client_ip()` with a call to it, passing `$_SERVER`.

- [ ] **Step 4: Run** `php tests/test-traffic.php` and `php tests/test-external-tracking.php` — Expected: both pass.

- [ ] **Step 5: Before deploy, verify on Contabo** that PHP sees the real visitor in `REMOTE_ADDR` or a private proxy address (e.g. `ssh contabo` and check the Caddy `php_fastcgi`/`reverse_proxy` config for the WordPress site). Record the finding in `DEVLOG.md`.

- [ ] **Step 6: Commit** `fix: trust forwarded IP headers only behind local proxy`

### Task 3: IPinfo Lite lookup and token setting

**Files:**
- Modify: `open-tracker/includes/class-ot-traffic.php`, `open-tracker/includes/class-ot-rest-api.php` (remove `geolocate_ip()`), `open-tracker/includes/class-ot-settings.php`
- Test: `tests/test-traffic.php` (stub `get_option`, `get_transient`, `set_transient`, `wp_remote_get`, `wp_remote_retrieve_response_code`, `wp_remote_retrieve_body`, `is_wp_error`)

**Interfaces:**
- Produces: `OT_Traffic::lookup_network( string $ip ): array` returning `array( 'country_code' => string, 'asn' => string, 'as_name' => string )`. Country is a 2-letter code, `'Local'` for private IPs, or `'Unknown'`.
- Produces option: `ot_ipinfo_token` (string).

- [ ] **Step 1: Add failing tests:**
  - token set, stub returns 200 `{"asn":"AS14061","as_name":"DigitalOcean, LLC","country_code":"US"}` → those three values; second call hits the transient (stub counts calls: 1)
  - same for IPv6 `2604:a880::1`
  - stub returns 429 → `country_code` `Unknown`, `asn` `''`; failure cached (no second HTTP call)
  - stub returns 200 with body `not json` → same as failure
  - no token → no HTTP call; `$_SERVER['HTTP_CF_IPCOUNTRY']='NL'` → `country_code` `NL`, `asn` `''`
  - token set and CF header `NL` → country `NL` from header, ASN from IPinfo
  - `192.168.1.10` → `Local`, no HTTP call

- [ ] **Step 2: Run** — Expected: FAIL.

- [ ] **Step 3: Implement.** Transient key `ot_net_` . md5( $ip ); success cached 30 days, failure 12 hours (as today). `as_name` truncated to 100 chars, `asn` to 12. Delete `geolocate_ip()` from `OT_REST_API`.

- [ ] **Step 4: Add the settings field** in `OT_Settings::register_settings()` / `render_page()`: `register_setting( 'ot_settings', 'ot_ipinfo_token', sanitize_text_field )`, rendered as `<input type="password">` with a help line linking to `https://ipinfo.io/signup` and the attribution copy.

- [ ] **Step 5: Run** `php tests/test-traffic.php`, `php -l` on the changed files, and `grep -rn ipapi open-tracker/` — Expected: tests pass, no syntax errors, no grep hits.

- [ ] **Step 6: Commit** `feat: switch geolocation to IPinfo Lite with ASN`

### Task 4: Store the classification on each hit

**Files:**
- Modify: `open-tracker/includes/class-ot-database.php` (columns, `SCHEMA_VERSION`), `open-tracker/includes/class-ot-rest-api.php` (`/hit` arg, `handle_hit`), `open-tracker/assets/js/ot-tracker.js`, `open-tracker/includes/class-ot-reports.php` (CSV columns), `open-tracker/open-tracker.php` (version)
- Test: `tests/test-tracker-static.js`

**Interfaces:**
- Consumes: `OT_Traffic::classify`, `OT_Traffic::lookup_network`.
- Produces columns on `{prefix}ot_visits`: `traffic_class VARCHAR(12)`, `traffic_reason VARCHAR(50)`, `asn VARCHAR(12)`, `as_name VARCHAR(100)`, all `NOT NULL DEFAULT ''`, plus `KEY idx_traffic_class (traffic_class)`.

- [ ] **Step 1: Extend the JS test:** assert the `hit` request body contains `webdriver: false` by default and `true` when the fake `navigator.webdriver` is `true`.

- [ ] **Step 2: Run** `node tests/test-tracker-static.js` — Expected: FAIL on the new assertion.

- [ ] **Step 3: Tracker:** add `webdriver: !! ( window.navigator && navigator.webdriver )` to the hit payload.

- [ ] **Step 4: Endpoint and schema:** add `webdriver` arg (`required` false, `default` false, `rest_sanitize_boolean`); in `handle_hit` call `lookup_network` then `classify`, insert the four columns (extend the format array). Add columns and key to the `dbDelta` SQL, bump versions to `1.3.0`. Add `traffic_class, traffic_reason, asn, as_name` to the CSV `SELECT` and header (`Traffic Class`, `Traffic Reason`, `ASN`, `Network`).

- [ ] **Step 5: Run** `node tests/test-tracker-static.js`, all PHP tests, `php -l` on changed files — Expected: all pass.

- [ ] **Step 6: Commit** `feat: classify and store traffic on each hit (v1.3.0)`

### Task 5: Stats: humans-only mode and traffic queries

**Files:**
- Modify: `open-tracker/includes/class-ot-stats.php`
- Test: `tests/test-stats.php` (fake `$wpdb` that records `prepare()`/`get_*()` SQL and returns canned rows)

**Interfaces:**
- Produces: `OT_Stats::__construct( bool $humans_only = false )`.
- Produces: `get_traffic_classes( int $days ): array` → `array( 'human' => int, 'datacenter' => int, 'bot' => int, 'unclassified' => int, 'total' => int )`.
- Produces: `get_top_bot_networks( int $days, int $limit = 10 ): array` of objects `{ as_name, asn, visit_count }` where `traffic_class IN ('datacenter','bot')`.
- Produces: `get_top_traffic_reasons( int $days, int $limit = 10 ): array` of objects `{ traffic_reason, visit_count }`, non-empty reasons only.
- Produces: `get_suspicious_sessions( int $days ): int` — sessions whose visits are all `traffic_class = 'human'` and have ≥10 visits within 60 s of the first, or ≥3 visits and zero heartbeats.

- [ ] **Step 1: Write failing tests:**
  - `new OT_Stats( true )`: SQL of `get_total_visits(30)`, `get_top_pages(30)`, `get_avg_retention(30)`, `get_visits_per_day(30)`, `get_global_bounce_rate(30)` and `get_top_pdf_downloads(30)` each contains `traffic_class IN ('human', '')`
  - `new OT_Stats()`: none of them contains `traffic_class`
  - `get_total_visits_range(...)` never contains it, in either mode
  - `get_traffic_classes` with canned rows `[{traffic_class:'human',c:5},{traffic_class:'',c:2},{traffic_class:'bot',c:3}]` → `human 5, datacenter 0, bot 3, unclassified 2, total 10`; with no rows → all zeros
  - `get_traffic_classes`, `get_top_bot_networks`, `get_top_traffic_reasons`, `get_suspicious_sessions` SQL does not contain the humans-only clause even when `humans_only` is true

- [ ] **Step 2: Run** `php tests/test-stats.php` — Expected: FAIL.

- [ ] **Step 3: Implement.** Private helper `humans_clause( string $alias = '' ): string` returning `''` or `" AND {$alias}traffic_class IN ('human', '')"`; append it to the `WHERE` of every days-based method that reads `ot_visits` (for PDF downloads, join or sub-select on `visit_id`). `*_range` methods untouched.

- [ ] **Step 4: Run** all PHP tests — Expected: pass.

- [ ] **Step 5: Commit** `feat: add humans-only stats mode and traffic queries`

### Task 6: Dashboard section, toggle and notice

**Files:**
- Modify: `open-tracker/includes/class-ot-admin.php`, `open-tracker/templates/dashboard.php`, `open-tracker/assets/css/ot-admin.css` (only if the existing classes do not cover it)

**Interfaces:**
- Consumes: Task 5 methods; option `ot_ipinfo_token`.
- Produces: query arg `humans=1`; template data keys `humans_only`, `traffic_classes`, `bot_networks`, `traffic_reasons`, `suspicious_sessions`, `ipinfo_token_missing`.

- [ ] **Step 1: Admin:** read `humans` from `$_GET` (`'1' === …`), pass to `new OT_Stats( $humans_only )` in both the chart enqueue and `render_dashboard()`; add the new data keys.

- [ ] **Step 2: Template:** toggle link "Only humans" next to the 7d/30d/90d buttons that keeps `days` and flips `humans` (and the day buttons keep `humans`). New section "Humans vs. bots" using `ot-section` / `ot-grid-2`: class counts with percentages (guard `total = 0`), top networks table, top reasons table, suspicious-sessions number, attribution line. Admin notice when the token is missing, linking to the settings page. All output escaped (`esc_html`, `esc_url`).

- [ ] **Step 3: Verify:** `php -l` on changed files; all tests; then on the live or a staging site after deploy: dashboard renders with no PHP notices, the toggle changes the totals, the section lists networks, and a headless-browser visit from the Contabo VPS shows up as `bot` (HeadlessChrome UA), and again with a normal desktop UA override as `datacenter` (Contabo ASN 51167).

- [ ] **Step 4: Update `DEVLOG.md`** (gitignored) with the ipapi.co finding, the IPinfo choice and the IP-trust change.

- [ ] **Step 5: Commit** `feat: show human vs bot traffic on dashboard`
