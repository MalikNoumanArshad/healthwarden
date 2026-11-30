# Testing

SitePulse has two automated test suites and a release checklist.

## Integration tests (PHPUnit)

The tests run against a **real WordPress installation**, not mocks of WordPress. Outbound HTTP requests and DNS lookups are mocked per test (`pre_http_request`, `sitepulse_pre_resolve_host`) so results are deterministic and no real website is contacted.

Requirements: PHP 8.0+, PHPUnit 9.6 (`phpunit.phar`), a WordPress 6.5+ installation used only for testing.

```bash
WP_ROOT=/path/to/test-wordpress php phpunit.phar
```

- With the SQLite database integration, the tests use a separate database file (`.ht.sitepulse-tests.sqlite`, override with `SITEPULSE_TEST_DB_FILE`) and install WordPress into it automatically.
- With MySQL/MariaDB, point `WP_ROOT` at a dedicated test installation. **The tests create and delete posts, options and SitePulse data; never run them against a production site.**

### What is covered

| Area | Test class |
| --- | --- |
| Activation, deactivation, database install and upgrade, uninstall (keep vs delete) | `LifecycleTest` |
| Capabilities, nonces on every admin handler, REST permissions and validation, settings sanitisation | `PermissionsTest` |
| SSRF protection, redaction, URL cleaning | `SecurityTest` |
| Link/image extraction, malformed URLs, exclusions | `ContentParserTest` |
| HTTP classification: redirects, loops, 4xx/5xx, timeouts, DNS failures, SSL, private redirects | `HttpCheckerTest` |
| Broken links end to end: classification, retries, caching, resolution, cancelled/failed scans, exclusions, recheck, empty sites | `LinkScannerTest` |
| Missing images, alt text, deleted media, featured images, soft 404 images | `ImageScannerTest` |
| 404 logging privacy, aggregation, row cap, request filtering, scanner, suggestions, retention | `NotFoundTest` |
| Queue, locks, overlap, batch limits, resume, stale scans, scans without WP-Cron, **3,000-post site** | `ScanEngineTest` |
| Issue lifecycle, search/filter/sort/pagination, SQL injection attempts, health score | `IssuesTest` |
| HTML report escaping, CSV injection, notifications (off by default, no duplicates), scheduling | `ReportsNotificationsTest` |
| Plugin/theme/performance/health/PHP error scanners, unreachable WordPress.org, Web Vitals thresholds, error handler chaining | `ConfigScannersTest` |
| Regression tests for every security review finding (SSRF to internal ports, IPv6-embedded IPv4, DNS pinning, deadlines, forged referrers, log caps, CSP, CSV) | `SecurityReviewTest` |

Current result: **175 tests, all passing** on PHP 8.3 with WordPress 7.1.5 (SQLite). All files also lint cleanly on PHP 8.0.

Runtime check on the minimum PHP version: a full scan of all eight modules ran on **PHP 8.0.30** (WordPress 7.0, MySQL 8.0.35) with `E_ALL` errors displayed and produced no warnings or notices. (The PHPUnit suite itself cannot run on that PHP 8.0 build because its bundled SQLite 3.33 is too old for the SQLite database drop-in.)

> **Why the end-to-end tests also run on MySQL:** SQLite accepts some SQL that MySQL's strict mode rejects. Comparing a DATETIME column with `''` passed every SQLite-based test but failed on MySQL 8; the Playwright suite on a MySQL site caught it. Run the E2E suite against a MySQL/MariaDB site before every release.

## End-to-end tests (Playwright)

Browser tests drive the real admin UI: every page renders without PHP/JS errors, a scan started in the browser completes with live progress, issue filters/search/bulk actions/detail/recheck, settings tabs and server-side validation, confirmation dialogs, reports and CSV download, nonce rejection, phone-width layout, and anonymous 404 logging.

```bash
cd tests/e2e
npm install
# Username/password login:
WP_URL=http://localhost:8089 WP_USER=admin WP_PASS=admin node node_modules/@playwright/test/cli.js test
# Or a one-click login URL (e.g. Local by Flywheel):
WP_URL=http://example.local WP_LOGIN_URL="http://example.local/wp-admin/?localwp_auto_login=1" node node_modules/@playwright/test/cli.js test
```

It uses the installed Google Chrome (`PW_CHANNEL=msedge` for Edge). The suite changes one setting temporarily and restores it, and deletes the 404 entry it creates.

Current result: **9 tests passing** on a Local (nginx, PHP 8.2, MySQL 8.0.35, WordPress 7.0) site.

## Static checks

```bash
# Syntax on the minimum supported PHP version
find sitepulse-health-monitor -name '*.php' -exec php8.0 -l {} \;

# WordPress.org Plugin Check (install the "Plugin Check" plugin first)
wp plugin check sitepulse-health-monitor
```

## Manual checks before a release

- Activate on a clean site; run a full scan from the dashboard; confirm no PHP notices in debug.log.
- Repeat with `DISABLE_WP_CRON` set: the scan must finish with the dashboard open.
- Network-activate on a multisite install and open a sub-site's dashboard.
- Delete the plugin with "Keep data" and again with "Delete all data"; confirm the tables remain / are removed.

## Known limitations of the automated tests

- Multisite is not covered by the automated suite (the test installation is single-site). It was verified manually on a subdirectory network (WordPress 7.1.5, SQLite): network activation creates separate tables and settings per site (`wp_`, `wp_2_`); a site created after network activation is set up on its first admin request; scans and issues are isolated per site; network deactivation removes scheduled events on every site; uninstall applies each site's own keep/delete choice (verified: the site that chose deletion lost its tables and settings, the others kept theirs).
- Real outbound link checks are verified manually (the automated suite mocks HTTP for determinism).
