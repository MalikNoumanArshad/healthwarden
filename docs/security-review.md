# Security review – HealthWarden 1.0.0

**Scope:** all PHP and JavaScript in `healthwarden/` (scan engine, link checker, logging, REST API, admin handlers and views, reports, uninstall).
**Method:** an independent, adversarial code review of every file, followed by verification of each finding against the code, fixes, and a regression test per finding (`tests/integration/SecurityReviewTest.php`). Automated checks: the WordPress.org Plugin Check (no errors or warnings) and 175 integration tests.

**Result:** no critical or high-severity vulnerabilities. Six confirmed low/medium issues, three conditional issues and six hardening items were found. All of them are fixed.

## Threat model

| Attacker | Can do | Must not be able to |
| --- | --- | --- |
| Anonymous visitor | Request any URL (404 logging), send any headers | Write anything but aggregated 404 rows; exhaust storage; inject content shown as trusted |
| Author / Editor | Publish posts with arbitrary links and images | Make the server request internal services (SSRF); run code in admin pages (XSS) |
| Owner of an external website that is linked from a post | Answer link checks with any status, headers, redirects, slow responses | Redirect checks into internal networks; tie up the server indefinitely |
| Logged-in user without the HealthWarden capability | Visit admin URLs, send forged requests | Read or change HealthWarden data or settings; trigger actions via CSRF |
| Sub-site administrator on multisite | Use HealthWarden on their own site | Read other sites' data (shared debug.log) |

## Findings and fixes

| ID | Severity | Finding | Fix |
| --- | --- | --- | --- |
| C1 | Low–Medium | Any port on the site's own host (e.g. `:6379`, `:9200`) skipped SSRF checks via the "internal URL" shortcut, also when reached through an external redirect. Blind, but usable as a port-scan oracle by Authors. | Internal shortcut limited to the scheme/port pairs of `home_url()`/`site_url()`; everything else goes through the full external checks and is refused. |
| C2 | Low | 404 row cap used a 5-minute cached count that was never incremented, so floods could overshoot the cap. | Counter incremented on every insert (`Logger::has_room()` / `count_inserted()`); full logs only update existing rows. |
| C3 | Low | A forged `Referer` made any visitor-chosen path appear as "Your site links to a missing page" (medium severity, bypassing the threshold). Escaped, so content injection rather than XSS. | The referrer is only trusted after verifying that the referring published post actually contains a link to the path; otherwise the hit threshold applies. Descriptions note that paths are visitor-supplied. |
| C4 | Low | `options.php` saves used WordPress's default `manage_options`, ignoring the `healthwarden_capability` filter. | `option_page_capability_healthwarden_settings_group` returns the HealthWarden capability. |
| C5 | Medium (multisite only) | Sub-site administrators could read the network-wide `debug.log` and system information. | On multisite, the debug.log viewer and system information require a super admin. |
| C6 | Low | A single URL check could take up to ~6 minutes (redirect chain × timeouts), outliving the batch lock and queue lease and causing overlapping batches. | Overall deadline per check (`2 × timeout`, max 60 s) with per-request timeouts trimmed to the remaining budget; batch lock sized to the worst-case task. |
| S1 | Low–Medium | The opt-in PHP error log had no row cap; warnings that echo request input could add many unique rows. | PHP error log capped at 2,000 distinct entries (enforced on insert and daily); browser metric samples capped at 5,000. |
| S2 | Low (not exploitable today) | `is_public_ip()` missed IPv4 embedded in IPv6 in hexadecimal or NAT64/6to4 form. | Embedded IPv4 (mapped, compatible, NAT64, 6to4) is extracted with `inet_pton` and checked; `FILTER_FLAG_GLOBAL_RANGE` used on PHP 8.2+. |
| S3 | Low | DNS pinning only works with cURL; hosts with a trailing dot did not match the pin. | External URLs are only checked when cURL can pin the connection (`healthwarden_can_pin_dns`); requests use the normalised host. |

### Hardening

- Printable report: inline `onclick` replaced with a script allowed by a SHA-256 CSP hash; CSP adds `base-uri 'none'` and `form-action 'none'`.
- CSV export: formulas preceded by whitespace or newlines are neutralised.
- Port 8443 links are now checked (previously rejected by WordPress's safe-port list and misreported as unsafe).
- Redaction: password hashes (phpass/bcrypt/argon2), URL-encoded emails, and absolute paths outside WordPress are shortened or removed.
- 404 paths are stored with emails and long tokens (for example unsubscribe tokens) redacted.
- Internal referrers keep non-sensitive query arguments (needed to verify plain-permalink links); external referrers never keep query strings.

## Verified as sound

- **CSRF:** every `admin_post_healthwarden_*` handler verifies capability and nonce (`check_admin_referer`); list-table bulk actions verify the `bulk-issues` nonce; settings use `settings_fields`; download links use `wp_nonce_url`; REST relies on WordPress core's `wp_rest` nonce for cookie authentication. No `admin_post_nopriv_` hooks exist.
- **Authorization:** all REST routes (including `/vitals`) and all screens require the HealthWarden capability. Views re-check it.
- **SQL injection:** every query uses `$wpdb->prepare()` with fixed SQL text; table names via `%i`; ORDER BY columns from whitelists via `%i`; `LIKE` values escaped with `esc_like()`.
- **XSS:** output escaped late in every view, list table, helper and the standalone report; admin JavaScript only uses `textContent`; notices come from a fixed map of codes.
- **Redirects:** fixed admin URLs or `wp_safe_redirect()` with the referer; no open redirect.
- **SSRF:** http/https only, credentials rejected, port allowlist, every resolved address must be public (IPv4 and IPv6), local TLDs rejected, every redirect hop re-validated, connections pinned to the validated address, 32 KB response limit.
- **Files:** no file writes, no `eval`, no `unserialize` of untrusted data, no includes built from input; upload paths are decoded before `..`/NUL checks; the debug.log path comes only from `WP_DEBUG_LOG`.
- **Email:** recipient validated with `is_email()`; no user-controlled headers.
- **Locks and queue:** atomic `INSERT IGNORE` / compare-and-swap lock and conditional claim update.
- **Uninstall:** deletes only HealthWarden's own prefixed tables and options, only when the administrator chose deletion; multisite applies each site's own choice.

## Residual risks and limitations

- **Outbound requests are inherent** to link checking: HealthWarden requests the public URLs that site authors link to. Administrators can disable external checks or exclude domains.
- **Visitor-supplied 404 paths** are untrusted text by nature. They are escaped everywhere, length-limited, redacted for obvious secrets, and capped in number.
- **PHP error capture starts when HealthWarden loads**; earlier errors are not captured (documented; `WP_DEBUG_LOG` covers them).
- **Very large networks:** uninstall iterates over all sites in one request and may need to be repeated on networks with thousands of sites.
