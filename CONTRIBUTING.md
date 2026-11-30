# Contributing to SitePulse

Thanks for helping! SitePulse aims to be a trustworthy, lightweight health monitor that thousands of sites can depend on, so contributions are held to a few firm principles:

1. **Never change a site automatically.** Report and recommend; the administrator acts.
2. **Never overstate certainty.** If a result can be wrong (blocked requests, single measurements), say so.
3. **No external services, tracking or paid features.**
4. **Short, resumable work.** Anything that can take long must run through the queue.

## Getting started

1. Fork and clone the repository.
2. Link `sitepulse-health-monitor/` into the `wp-content/plugins` folder of a local WordPress 6.5+ site with PHP 8.0+.
3. Activate the plugin and run `wp sitepulse scan` to check that it works.

## Coding standards

- Follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/) (PHP, JavaScript, CSS) and keep compatibility with PHP 8.0.
- Escape late, sanitize early, prepare every query (use `%i` for table names), and check capabilities and nonces on every privileged action.
- All user-facing strings must be translatable with the `sitepulse-health-monitor` text domain.
- No build step: plain PHP, vanilla JavaScript and CSS.

## Tests

Every change needs tests. See [docs/testing.md](docs/testing.md).

```bash
WP_ROOT=/path/to/test/wordpress php phpunit.phar        # integration tests
cd tests/e2e && node node_modules/@playwright/test/cli.js test  # browser tests
```

Also run the official [Plugin Check](https://wordpress.org/plugins/plugin-check/) plugin: `wp plugin check sitepulse-health-monitor`.

## Pull requests

- One topic per pull request, with a clear description of what changed and why.
- Small, focused commits with descriptive messages.
- Update `CHANGELOG.md` and documentation when behaviour changes.
- Security issues: see [SECURITY.md](SECURITY.md). Please do not open public issues for vulnerabilities.

## Translations

Once the plugin is on WordPress.org, translations are managed at translate.wordpress.org.
