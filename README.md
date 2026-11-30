# SitePulse – Site Health & Fix Monitor

SitePulse is a free, open-source WordPress plugin that finds broken links, missing images, 404 errors, outdated plugins and themes, performance problems and PHP errors, explains each problem in plain language, and recommends the safest fix. It runs entirely inside your WordPress site: no external service, account, API key or tracking.

**It never changes your site automatically.** Every "fix" is a link to the right WordPress screen; you decide.

| | |
| --- | --- |
| Requires | WordPress 6.5+, PHP 8.0+ (tested with PHP 8.0 and 8.3, WordPress 7.0 and 7.1, MySQL 8.0 and SQLite) |
| License | GPL-2.0-or-later |
| Plugin slug | `sitepulse-health-monitor` |

## Features

- **Broken link scanner**: internal and external links in published content, classified as *confirmed broken*, *redirected*, *temporarily unavailable* (retried) or *blocked/inconclusive*. Malformed and private-network links are detected without requesting them.
- **Missing image scanner**: missing upload files (checked on disk), broken or "soft 404" external images, missing or empty alt text, deleted media references, featured images, and Media Library items without a file.
- **404 monitoring**: real visitor 404s, aggregated and counted, with suggested redirect targets. No IP addresses or user agents stored; query strings dropped by default.
- **Plugin and theme monitoring**: updates, inactive plugins, unused themes, requirement mismatches, "tested up to" age, broken themes, plus a documented conflict-diagnosis process.
- **Performance**: memory and execution limits, autoloaded data, database size, plugin count, WP-Cron health, server response time (median of three loopback requests). Optional Core Web Vitals measured in administrators' browsers, reported only when measured.
- **PHP error monitoring** (opt-in): a chained error handler that preserves existing handlers and PHP's own behaviour, with redaction; plus a `debug.log` viewer.
- **WordPress health**: core Site Health tests plus extra checks (errors displayed to visitors, public `debug.log`, privileged open registration, file editor, search visibility).
- **Dashboard**: transparent health score with a per-category breakdown, severity and category charts, score trend and scan history.
- **Issue management**: search, filters, sorting, pagination, bulk status changes, per-issue recheck and details. Issues are only resolved by verification or explicit admin action.
- **Reports**: printable HTML report (save as PDF from the browser) and CSV export.
- **Notifications**: optional `wp_mail()` alerts for new critical issues (no duplicates), weekly summaries, scan completion. Off by default.
- **Scheduled and manual scans**: resumable batch queue that survives timeouts, avoids overlaps, supports cancellation, and progresses through WP-Cron, the open dashboard, or WP-CLI.

## Repository layout

```
sitepulse-health-monitor/   The plugin (this folder is what gets zipped and installed)
tests/integration/          PHPUnit integration tests against a real WordPress install
tests/e2e/                  Playwright end-to-end tests of the admin UI
docs/                       Architecture, user and developer documentation
bin/                        Build and release scripts
```

## Documentation

- [Installation](docs/installation.md)
- [Features](docs/features.md)
- [Settings](docs/settings.md)
- [Troubleshooting](docs/troubleshooting.md)
- [Developer guide](docs/developer.md) (hooks, REST API, WP-CLI, adding a scanner)
- [Architecture and database schema](docs/ARCHITECTURE.md)
- [Testing](docs/testing.md)
- [Security review](docs/security-review.md)
- [WordPress.org submission checklist](docs/wordpress-org-submission.md)
- [Security policy](SECURITY.md) · [Contributing](CONTRIBUTING.md) · [Changelog](CHANGELOG.md)

## Quick start (development)

```bash
# Link or copy the plugin into a WordPress test site
ln -s "$PWD/sitepulse-health-monitor" /path/to/wordpress/wp-content/plugins/
wp plugin activate sitepulse-health-monitor
wp sitepulse scan

# Integration tests (uses a separate database file with the SQLite drop-in;
# with MySQL use a dedicated test database, never a production site)
WP_ROOT=/path/to/wordpress php phpunit.phar

# End-to-end tests (Playwright, uses your installed Chrome)
cd tests/e2e && npm install
WP_URL=http://localhost:8089 WP_USER=admin WP_PASS=admin node node_modules/@playwright/test/cli.js test

# Build the installable ZIP
python bin/build-zip.py
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
