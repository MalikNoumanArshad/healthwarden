# Features

## Dashboard

- **Health score (0–100)** with a breakdown table showing exactly which categories and how many issues reduce it. Rules: each open issue deducts critical 25, high 10, medium 3, low 1, informational 0 points; each category deducts at most 30. Ignored and resolved issues do not count.
- Cards for critical issues, warnings, passed checks, last scan, next scheduled scan and issues resolved in the last 30 days.
- Charts: open issues by severity, by category, and the health score trend over completed scans. Every chart has an accessible text alternative.
- Scan history with status, duration, number of web requests and score.

## Scanning

A scan runs the enabled modules (or the ones you choose) in short, resumable batches:

- Each batch stops after about 20 seconds or after the configured number of web requests, whichever comes first.
- Only one scan and one batch run at a time (locks prevent overlap between WP-Cron, browser tabs and WP-CLI).
- If PHP is killed mid-task, the task is retried automatically (up to 3 attempts).
- Progress is saved continuously; scans resume after interruptions and can be cancelled at any time.
- Scans progress through WP-Cron, while the dashboard is open in a browser, or with WP-CLI.

### Broken links

Reads published content of the selected post types and checks every distinct link once per scan.

| Result | Meaning | Severity |
| --- | --- | --- |
| Confirmed broken | 404/410, unknown domain (confirmed by a retry), redirect loop | High (internal), Medium (external) |
| Redirected | Works, but redirects to another address | Low |
| Temporarily unavailable | Server error or timeout (retried once during the scan); escalates after 3 consecutive failed scans | Low → Medium |
| Blocked or inconclusive | 401/403/429, bot protection, SSL problems | Informational |
| Malformed | Not a valid web address (`htp://`, `http:/x`) | Medium |
| Private address | Points to a local/private network; never requested | Informational |

Results are cached (24 hours by default; problem URLs are re-checked sooner), so a URL used on 1,000 pages is requested once.

### Images

- Images in your uploads folder are checked **on disk** (fast and exact).
- Other images are requested; a "200 OK" web page served instead of an image (soft 404) counts as broken.
- Missing alt attribute (low) and empty alt text (informational, because it is correct for decorative images).
- References to deleted media items; featured images missing or deleted; Media Library items whose file is gone. Media stored on a CDN/offload service is not reported as missing.

### 404 monitoring

Records real visitor "page not found" requests on the front end (not admin, REST, AJAX, cron or non-GET requests). Stored: path, hit count, first/last seen, last referrer (without its query string). **Not stored:** IP addresses, user agents, cookies. Query strings are dropped unless you enable them, and sensitive parameters are always removed. Issues are created for addresses reached from your own pages, and for addresses requested at least the configured number of times. Each issue suggests an existing page with a similar address as a manual redirect target.

### Plugins and themes

Available updates (from WordPress core's own update data), inactive plugins, unused themes (one default theme is kept as a recommended fallback), PHP/WordPress requirements not met, plugins whose "Tested up to" is more than three WordPress releases old, broken or incomplete themes. HealthWarden cannot prove a plugin conflict by reading files; **Tools → Diagnosing plugin and theme conflicts** describes a safe process.

### Performance

PHP memory limit, admin memory limit, execution time, autoloaded options size, database size (MySQL/MariaDB), active plugin count, overdue WP-Cron events, and home page server response time (median of 3 loopback requests). The response time measures how long the server takes to produce the page; it excludes network latency and browser rendering and is **not** a Core Web Vitals score.

**Core Web Vitals (optional):** when enabled, LCP, CLS and an INP approximation are measured with the browser's PerformanceObserver API in logged-in administrators' browsers only. Results (75th percentile) appear after at least 5 samples and are labelled with the sample count. Nothing is estimated.

### PHP errors

The optional monitor adds an error handler that records errors and then passes them on unchanged to any previously registered handler and to PHP itself, so logging and display settings keep working. It respects the site's configured `error_reporting` level (it never calls or changes `error_reporting()`, so warnings silenced with `@` are recorded too), stores at most 25 distinct errors per request, groups identical errors, shortens server paths and redacts secrets. Fatal errors are captured at shutdown. Errors raised before HealthWarden loads cannot be captured; the **Logs → debug.log** tab shows WordPress's own log when `WP_DEBUG_LOG` is enabled.

### WordPress health

Runs WordPress core's Site Health "direct" tests (critical → high, recommended → low) and adds: errors displayed to visitors on production sites, publicly downloadable debug.log (critical), "Anyone can register" with a privileged default role (critical), search engines discouraged on production (medium), file editor enabled (low).

## Issue management

Each issue has a title, description, category, severity, affected URL, source (post, media item, plugin, theme or configuration), detection and last-checked dates, recommended action and status: **Open**, **In progress**, **Resolved** or **Ignored**.

- Search, filter by status/severity/category, sort, paginate (per-page in Screen Options).
- Bulk status changes and bulk recheck (up to 20 at a time).
- Recheck verifies a single issue immediately. It is marked resolved only if the problem is verifiably gone.
- Issues are automatically resolved only when a *completed* scan of their module no longer detects them. Cancelled scans, failed checks and skipped modules never resolve anything.
- Ignored issues stay ignored even when detected again, and do not affect the score.
- Fix buttons only open the relevant WordPress screen (edit post, media item, Updates, Plugins, Themes, Site Health, settings).

## Reports

- **Printable HTML report** (open or download): health summary, score breakdown, open issues with recommendations, issues resolved in the last 30 days, scan history and configuration summary. Use the browser's "Save as PDF" for a PDF; no external PDF service is used.
- **CSV export** of open, resolved, all or filtered issues (spreadsheet formula injection is neutralised).

## Notifications

Off by default. When enabled: alerts for new critical issues (each issue is emailed once while it stays unresolved), a weekly summary, and/or a message after each scan, sent with `wp_mail()` to the configured address (default: site admin email). A test button verifies delivery.
