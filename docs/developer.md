# Developer guide

See [ARCHITECTURE.md](ARCHITECTURE.md) for the module layout, scan engine and database schema.

## Hooks

### Filters

| Filter | Arguments | Purpose |
| --- | --- | --- |
| `healthwarden_capability` | `string $cap` (default `manage_options`) | Capability required for all HealthWarden screens, handlers and REST routes. |
| `healthwarden_scanners` | `Scanner_Interface[] $scanners` | Add, replace or remove scanners. |
| `healthwarden_severity_weights` | `array $weights` | Points deducted per open issue, by severity. |
| `healthwarden_category_cap` | `float $cap` (default 30) | Maximum deduction per category. |
| `healthwarden_http_user_agent` | `string $ua` | User agent for link checks. |
| `healthwarden_is_url_excluded` | `bool $excluded, string $url` | Final say on skipping a URL. |
| `healthwarden_pre_resolve_host` | `string[]\|null $ips, string $host` | Override DNS resolution for the SSRF check (tests, special networks). Returning addresses does **not** bypass the private-address check. |
| `healthwarden_retry_delay` | `int $seconds` (default 60) | Delay before a transiently failing URL is retried within a scan. |
| `healthwarden_log_404` | `bool $log` | Skip logging the current 404. |

### Actions

| Action | Arguments | When |
| --- | --- | --- |
| `healthwarden_scan_completed` | `int $scan_id, array $stats` | After a scan completed and issues were updated. |
| `healthwarden_db_upgraded` | `string $from, string $to` | After the schema was installed or upgraded. |

## Adding a scanner

Implement `HealthWarden\Scanners\Scanner_Interface`, or extend `Check_Scanner` for a fixed list of configuration checks:

```php
add_filter( 'healthwarden_scanners', function ( array $scanners ) {
	$scanners[] = new My_Robots_Scanner();
	return $scanners;
} );

class My_Robots_Scanner extends \HealthWarden\Scanners\Check_Scanner {
	public function get_id(): string { return 'robots'; }
	public function get_label(): string { return __( 'Robots', 'my-plugin' ); }

	public function run_checks(): array {
		$findings = array();
		if ( '0' === (string) get_option( 'blog_public' ) ) {
			$findings[] = $this->finding(
				'robots_blocked',            // Issue type.
				'medium',                    // critical|high|medium|low|info.
				__( 'Search engines blocked', 'my-plugin' ),
				__( 'Description…', 'my-plugin' ),
				__( 'Recommended action…', 'my-plugin' ),
				array( 'key' => 'blog_public' ) // Makes the fingerprint unique.
			);
		}
		return array( 'findings' => $findings, 'passed' => $findings ? 0 : 1, 'checked' => 1, 'cost' => 0 );
	}
}
```

Rules every scanner must follow:

- `handle_task()` must finish quickly; enqueue more tasks (`Queue::push`) for large workloads and return the number of outbound HTTP requests as `cost`.
- Report findings with deterministic data so the fingerprint stays stable between scans.
- `finalize()` resolves issues not seen in the completed scan. Never resolve issues you could not verify (see `Url_Scanner::finalize()`).
- `recheck()` returns `true` (still present), `false` (verifiably gone) or `null` (cannot be verified individually).
- Never modify site content, settings, plugins, themes or files.

Note: the scan module list in Settings is fixed to the built-in modules in 1.0. Custom scanners run when a scan is started with their id, for example `wp healthwarden scan --modules=robots`.

## REST API

Namespace `healthwarden/v1`. Every route requires the HealthWarden capability; cookie-authenticated requests need the `X-WP-Nonce` header (`wp_rest` nonce).

| Method | Route | Body | Result |
| --- | --- | --- | --- |
| GET | `/status` | | Dashboard data: score and breakdown, summary, categories, schedule, trend, history, active scan progress. |
| POST | `/scans` | `modules` (optional array) | Starts a scan. 409 if one is running. |
| POST | `/scans/process` | | Runs one batch (max 15 s). Returns `state` (`idle`, `busy`, `running`, `completed`, `failed`) and progress. |
| POST | `/scans/{id}/cancel` | | Cancels a running scan. |
| POST | `/issues/{id}/recheck` | | Re-verifies one issue: `result` = `resolved`, `present` or `unsupported`. |
| POST | `/issues/status` | `ids` (≤ 500), `status` | Explicit status change. |
| POST | `/vitals` | `path`, `lcp`, `cls`, `inp` | Stores a browser metrics sample (only when enabled). |

## WP-CLI

```bash
wp healthwarden scan [--modules=links,images] [--no-wait]   # start and run a scan to completion
wp healthwarden process [--max-seconds=240]                 # continue a running scan (server cron)
wp healthwarden status                                      # score, open issues, scan progress
wp healthwarden cancel                                      # cancel the running scan
```

Configuration checks run under WP-CLI describe the command-line PHP, which may differ from the web server's PHP.

## Data model

- Times are stored in UTC (`Y-m-d H:i:s`) and displayed in the site's timezone.
- `issues.fingerprint` = `md5(scanner|fingerprint_type or type|object_type|object_id|object_ref|affected_url|key)`.
- `issues.details` and `scans.stats` are JSON.
- Bump `HEALTHWARDEN_DB_VERSION` when changing the schema in `Database::install()`; `dbDelta()` applies the change on the next admin request. Add data migrations to `Database::run_migrations()`.
