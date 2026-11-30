# WordPress.org submission checklist

What is needed to publish HealthWarden in the WordPress.org plugin directory, and where the project stands. Requirements come from the [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) and the [plugin submission process](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/).

## 1. Automated checks

| Requirement | Status |
| --- | --- |
| Official **Plugin Check** (PCP) plugin reports no errors | Done: 0 errors. Run `wp plugin check healthwarden` before every submission. |
| Valid `readme.txt` (header fields, short description ≤ 150 characters, ≤ 5 tags, Stable tag, Tested up to) | Done |
| Plugin name respects trademarks and is distinctive | Done: "HealthWarden". The first names were rejected: "WordPress" is a trademark, and "SitePulse" is used by an existing WordPress monitoring plugin and is a registered trademark. Check new names with a web search and the WordPress.org directory before submitting. |
| Unique slug not used by another plugin | Done: `healthwarden` (verified free on WordPress.org on 2026-11-30). |
| Text domain equals the slug | Done: `healthwarden` |
| Plugin Name produces the slug | Done: WordPress.org derives the initial slug from the `Plugin Name` header, so the name is exactly "HealthWarden" (→ `healthwarden`). Adding words to the name would change the slug and cause text-domain errors on upload. |
| GPL-compatible license, declared in plugin header and readme | Done: GPL-2.0-or-later, full text in `LICENSE` |

## 2. Guideline requirements (manual review)

| Guideline | How HealthWarden meets it |
| --- | --- |
| No tracking or phoning home without consent | No telemetry. Outbound requests only happen during checks the admin runs (documented under "External services" in readme.txt). |
| External services must be documented | Done: "External services" section in readme.txt. |
| No obfuscated code; human-readable source | Done: no minification, no build step. |
| No "trialware", locked features or licence keys | Done: everything is free. |
| No external loading of scripts/styles | Done: all assets are bundled. |
| Security: sanitize input, escape output, nonces, capability checks, prepared SQL | Done: see [security-review.md](security-review.md). |
| Use WordPress APIs (HTTP API, Settings API, WP-Cron, wp_mail) | Done |
| Unique prefixes for functions, classes, options, hooks | Done: `HealthWarden\` namespace, `healthwarden_` prefix. |
| Don't spam the admin (notices, nags, upsells) | Done: one dismissible onboarding panel on HealthWarden's own dashboard only. |
| Don't load assets on every admin page | Done: admin CSS/JS only load on HealthWarden screens. |
| Uninstall cleans up (or gives the choice) | Done: `uninstall.php` honours the "Delete all data" setting. |

## 3. Things only you can do

1. **WordPress.org account.** Log in at wordpress.org with the account whose username is in `Contributors:` in readme.txt (`nouman662`). The Contributors field must contain WordPress.org usernames, not GitHub names. Enable two-factor authentication (required for committers).
2. **Submit the ZIP** at https://wordpress.org/plugins/developers/add/. Build it with `python bin/build-zip.py`; it contains only the plugin folder (no tests, docs or node_modules). Review typically takes several weeks; reviewers reply by email to the account's address.
3. **Answer the reviewer's email** promptly; most plugins get at least one round of requested changes.
4. **After approval**, you receive SVN access:
   - commit the plugin files to `/trunk`, copy to `/tags/1.0.0`;
   - upload screenshots and banner/icon images to `/assets` (`screenshot-1.png` … matching the "Screenshots" section, `banner-772x250.png`, `banner-1544x500.png`, `icon-128x128.png`, `icon-256x256.png`). Screenshots of the real interface are in `.wordpress-org/`.
5. **Keep "Tested up to" current** with each WordPress release, or the directory shows an "untested" warning.

## 4. Before every release

- [ ] `WP_ROOT=… php phpunit.phar` passes (integration tests)
- [ ] Playwright E2E tests pass
- [ ] `wp plugin check healthwarden` shows 0 errors
- [ ] Version bumped in `healthwarden.php` (header and `HEALTHWARDEN_VERSION`), `readme.txt` (Stable tag) and `CHANGELOG.md`
- [ ] `HEALTHWARDEN_DB_VERSION` bumped if the schema changed (upgrade runs automatically)
- [ ] ZIP rebuilt and smoke-tested on a clean site
