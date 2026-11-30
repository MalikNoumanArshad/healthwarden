# Changelog

All notable changes to this project are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] – Unreleased

### Changed
- Renamed from "SitePulse" to "HealthWarden" (slug, text domain, prefixes, tables, REST namespace and WP-CLI command `wp healthwarden`) after WordPress.org review: "SitePulse" is used by an existing plugin and is a registered trademark.

### Added
- Broken link scanner with confirmed broken / redirected / temporarily unavailable / blocked-or-inconclusive classification, in-scan retry of transient failures, URL result caching and exclusion patterns.
- Missing image scanner: upload files checked on disk, external images (including soft-404 HTML responses), alt text, deleted media references, featured images, Media Library files.
- Privacy-friendly 404 monitor (no IPs, query strings dropped by default, row cap) and 404 scanner with redirect suggestions.
- Plugin and theme scanners: updates, inactive/unused items, requirement mismatches, "tested up to" age, broken themes, fallback theme.
- Performance scanner: memory/execution limits, autoloaded data, database size, plugin count, WP-Cron health, server response time; optional admin-only Core Web Vitals.
- Opt-in PHP error monitor that chains existing handlers, plus a redacted debug.log viewer.
- WordPress health scanner: core Site Health direct tests and additional security/configuration checks.
- Resumable batch queue with locking, leases, retries, cancellation, progress, and browser/WP-Cron/WP-CLI processing.
- Transparent health score with per-category caps and breakdown.
- Admin dashboard, issues list and detail, scans, logs, reports, settings and tools screens.
- Printable HTML report and CSV export; optional email notifications.
- REST API (`healthwarden/v1`) and WP-CLI commands (`wp healthwarden scan|process|status|cancel`).
- PHPUnit integration tests and Playwright end-to-end tests.

### Security
- SSRF protection for all outbound checks (address validation incl. IPv6-embedded IPv4, manual redirect validation, DNS pinning, internal-host port restriction, per-check deadline).
- Independent pre-release security review; all findings fixed with regression tests (see docs/security-review.md).
- Capped 404, PHP error and browser-metric logs; forged Referer headers are verified before being trusted.
- Capability and nonce checks on every privileged action; prepared SQL; late escaping; CSV formula-injection protection.
