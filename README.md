# OpenTracker

A privacy-first WordPress plugin for local analytics and uptime monitoring. All data is stored in your own database — no third-party services, no external tracking.

## Features

### 📊 Visitor Analytics
- Track page views and unique visitors
- Measure time-on-page using a heartbeat mechanism (15-second intervals)
- Record traffic sources via HTTP referrer
- All IP addresses are anonymised before storage
- Separates humans from bots and datacenter traffic (see below)

### ⏱ Uptime Monitor
- Automatic health checks every 5 minutes via WP-Cron
- Logs HTTP status codes and response times
- Visual timeline in the dashboard showing the last 24 hours
- Downtime event log with error details
- Shows "—" instead of a percentage when no checks ran
- Limitation: the site checks itself, so if the whole server is down no check runs and the outage is a gap, not a red bar. Use an external monitor to catch those

### 📈 Admin Dashboard
- Clean, modern interface inside the WordPress admin panel
- Stat cards: total visits, unique visitors, average retention, uptime percentage
- Interactive line charts (Chart.js) showing visits, unique visitors and average time on page per day — for the whole site or, after clicking a page, for that page
- Top pages and top referrers tables
- Countries listed separately for humans and for machines (datacenter + bots)
- Landing pages from search engines (search engines do not pass on the search terms; use Google Search Console for those)
- Date range filter (7 / 30 / 90 days)

### 📧 Monthly Reports
- Automated email report sent to the site administrator
- Includes a CSV attachment with raw visit data
- Old data (13+ months) is cleaned up after each report

## Installation

### Option A: Upload via Admin Panel
1. Download `open-tracker.zip` from the [Releases](https://github.com/lieuwe89/OpenTracker/releases) page
2. Go to **Plugins → Add New → Upload Plugin**
3. Choose the zip file and click **Install Now**
4. Click **Activate**

### Option B: Manual Installation
1. Clone this repository:
   ```bash
   git clone https://github.com/lieuwe89/OpenTracker.git
   ```
2. Copy the `open-tracker/` directory into `wp-content/plugins/`
3. Activate the plugin in **Plugins → Installed Plugins**

## Usage

After activation, the plugin starts working immediately:

- **Dashboard**: Navigate to **OpenTracker** in the admin sidebar
- **Tracking**: The front-end script is automatically added to all public pages
- **External static sites**: Copy the generated tracker snippet into each HTTPS subdomain; add unrelated external origins in **OpenTracker → Settings**
- **Uptime checks**: Run every 5 minutes via WP-Cron
- **Reports**: Sent on the first day of each month

> **Note on WP-Cron**: WordPress cron only fires on page load. For accurate 5-minute uptime checks on low-traffic sites, add a real server cron job:
> ```
> */5 * * * * curl -s https://yoursite.com/wp-cron.php > /dev/null 2>&1
> ```

## Privacy

OpenTracker is designed with privacy in mind:

- **IP anonymisation**: The last octet (IPv4) or last 80 bits (IPv6) are zeroed before hashing. Raw IP addresses are never stored.
- **First-party analytics cookies**: The tracker stores an `ot_visitor` identifier for up to 365 days and an `ot_session` identifier for the browser session. Both use `SameSite=Lax` and stay on the tracked site.
- **External requests**: All data stays in your database. Chart.js is loaded from a CDN for the admin dashboard. If you set an IPinfo token, the shortened visitor IP (last octet, or last 80 bits for IPv6, zeroed) is sent to IPinfo Lite to look up its country and network. The result is cached for 30 days under a hash of that shortened address; the full IP never leaves your site.
- **Admin exclusion**: Logged-in administrators are not tracked.
- **External tracking boundary**: HTTPS subdomains of the WordPress site are trusted automatically; unrelated static/custom sites must be approved explicitly in the plugin settings.
- **Auto-cleanup**: Raw data older than 13 months is deleted after each monthly report.

## Bot and Datacenter Traffic

Every visit is labelled `human`, `datacenter` or `bot`:

- **bot**: crawler or automation user agent (Googlebot, GPTBot, HeadlessChrome, …), `navigator.webdriver`, or no screen size.
- **datacenter**: the visitor's network (ASN) belongs to a cloud or hosting provider (AWS, Google Cloud, DigitalOcean, Hetzner, …). VPN users can land here too, so they are not counted as bots.
- **human**: everything else.

The dashboard shows the split, the networks sending the most non-human traffic, and the reasons. **Only humans** filters every statistic on the page; it is off by default. Visits recorded before v1.3.0 are shown as unclassified and count as human.

Datacenter detection needs a free [IPinfo Lite](https://ipinfo.io/signup) token under **OpenTracker → Settings**. Without it, only the user-agent and browser signals are used. IP address data is powered by [IPinfo](https://ipinfo.io).

**Proxies:** OpenTracker trusts `CF-Connecting-IP` only from Cloudflare's published edge ranges, and `X-Forwarded-For` / `X-Real-IP` only from a private or loopback proxy (taking the rightmost untrusted `X-Forwarded-For` entry). A site behind another public load balancer will see that balancer's address.

## External Static Site Tracking

OpenTracker can also collect analytics from static or custom subdomains while keeping the WordPress site as the single analytics collector.

1. Go to **OpenTracker → Settings** in WordPress.
2. HTTPS subdomains of the WordPress site domain are accepted automatically. For unrelated external sites, add one approved origin per line, for example:
   ```text
   https://analytics.example.com
   https://projects.example.net
   ```
3. Save the settings.
4. Copy the generated tracker snippet from the same settings page.
5. Paste it before the closing `</body>` tag on each approved static/custom site.

The same snippet works on every HTTPS subdomain and explicitly approved external origin. OpenTracker records the full page URL, so dashboard entries remain separated by host and path. HTTP subdomains and lookalike domains are not trusted automatically.

### Guarded static deployments

`tools/opentracker_static_release.py` prevents a static deployment from removing or duplicating the tracker. It verifies every generated HTML file, uploads into a versioned `versies/` directory, and changes the live `dist` symlink only after validation succeeds. The five newest releases are retained.

Typical server-side lifecycle:

```bash
/home/deploy/bin/opentracker-static-release prepare /srv/example release-id
rsync -az --delete /absolute/path/to/dist/ deploy@example:/srv/example/versies/release-id/
/home/deploy/bin/opentracker-static-release activate /srv/example release-id
```

Use `rollback /srv/example` to reactivate the previous valid release. Deployment wrappers should run `discard /srv/example release-id` from an exit trap so a failed upload cannot leave an unactivated candidate behind. For a one-time conversion of an existing direct `dist` directory, use `migrate /srv/example initial-release`; migration is refused unless every current HTML file already contains exactly one valid tracker tag.

## Database Tables

The plugin creates four custom tables (prefixed with your WordPress table prefix):

| Table | Purpose |
|---|---|
| `ot_visits` | Page views with referrer, anonymised IP hash, and user agent |
| `ot_heartbeats` | Retention pings linked to visits (one row per 15-second interval) |
| `ot_uptime_checks` | Uptime check history with status codes and response times |
| `ot_monthly_reports` | Archive of sent monthly reports |

## REST API

The plugin registers two public REST endpoints for the tracking script:

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/wp-json/open-tracker/v1/hit` | Records a page visit |
| `POST` | `/wp-json/open-tracker/v1/heartbeat` | Records a retention heartbeat |

## File Structure

```
open-tracker/
├── open-tracker.php              # Plugin entry point
├── assets/
│   ├── css/
│   │   └── ot-admin.css          # Dashboard styles
│   └── js/
│       ├── ot-tracker.js         # Front-end tracking script (~2 KB)
│       └── ot-admin.js           # Dashboard chart initialisation
├── includes/
│   ├── class-ot-database.php     # Table creation & IP anonymisation
│   ├── class-ot-plugin.php       # Main controller
│   ├── class-ot-external-tracking.php # External origin validation & snippet generation
│   ├── class-ot-rest-api.php     # REST API endpoints
│   ├── class-ot-tracker.php      # Front-end script enqueue
│   ├── class-ot-admin.php        # Admin menu & dashboard
│   ├── class-ot-settings.php     # Settings page for external tracking
│   ├── class-ot-stats.php        # Query helpers for analytics data
│   ├── class-ot-uptime.php       # WP-Cron uptime monitor
│   └── class-ot-reports.php      # Monthly report & data cleanup
└── templates/
    └── dashboard.php             # Admin dashboard template
```

## Requirements

- WordPress 5.9 or later
- PHP 7.4 or later
- MySQL 5.7 or later

## License

GPL-2.0-or-later
