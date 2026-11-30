# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 1.0.x | Yes |

## Reporting a vulnerability

Please report security problems **privately**. Do not open a public issue.

- Use GitHub's private vulnerability reporting for this repository ("Security" tab → "Report a vulnerability"), or
- report through the [WordPress.org plugin security process](https://developer.wordpress.org/plugins/wordpress-org/plugin-security/reporting-plugin-security-issues/) once the plugin is published there.

Please include the affected version, steps to reproduce, and the impact you observed. We aim to acknowledge reports within 3 working days and to release a fix for confirmed issues as quickly as their severity requires. We credit reporters in the changelog unless you prefer otherwise.

## Security model (summary)

- All admin screens, form handlers and REST routes require the `manage_options` capability (filterable via `healthwarden_capability`). Every state-changing request is protected by a WordPress nonce (`check_admin_referer` for forms; the `wp_rest` nonce for cookie-authenticated REST requests).
- All database access uses `$wpdb` with prepared statements; identifiers in ORDER BY clauses come from whitelists.
- All output is escaped at the point of output; the standalone HTML report is served with a restrictive Content-Security-Policy.
- Outbound requests (link checks) are SSRF-protected: http/https only, standard ports, no credentials in URLs, every host resolved and rejected if any address is private, loopback, link-local, multicast or reserved, redirects followed manually and re-validated at every hop, and the connection pinned to the validated IP address (`CURLOPT_RESOLVE`) to prevent DNS rebinding.
- Logs never store IP addresses, cookies or passwords. Error messages are redacted (passwords, tokens, Bearer/JWT values, emails, long secrets) and server paths are shortened.
- The plugin never writes files, never edits `wp-config.php` or server configuration, and never modifies content, media, plugins or themes.

The full review is in [docs/security-review.md](docs/security-review.md).
