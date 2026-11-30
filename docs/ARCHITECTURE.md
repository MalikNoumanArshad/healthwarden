# HealthWarden architecture

This document describes how HealthWarden is built: the module layout, the scan
engine, the database schema, and the rules every scanner follows. It is aimed
at developers who want to understand, audit or extend the plugin.

## Design principles

1. **Nothing leaves the site unless a scan needs it.** The only outbound HTTP
   requests are link/image checks, the loopback response-time measurement and
   the WordPress.org update checks that WordPress core already performs.
   There is no telemetry, licence check or remote API.
2. **Never change the site automatically.** HealthWarden reports and recommends.
   It never edits content, deletes media, deactivates plugins, switches themes,
   creates redirects or writes server configuration.
3. **Never overstate certainty.** Link results distinguish *broken*,
   *redirected*, *temporarily unavailable* and *blocked/inconclusive*.
   Browser metrics are only shown when they were actually measured.
4. **Short, resumable work units.** No scan runs in one long PHP request.

## Directory layout

```
healthwarden/                  (plugin folder = WordPress.org slug = text domain)
├── healthwarden.php                  Bootstrap, constants, requirement checks
├── uninstall.php                  Honours the "delete data on uninstall" choice
├── readme.txt                     WordPress.org readme
├── includes/
│   ├── class-autoloader.php       Class map autoloader
│   ├── class-plugin.php           Wires every component to WordPress hooks
│   ├── class-activator.php        Installs tables / defaults
│   ├── class-deactivator.php      Removes cron events (keeps data)
│   ├── class-database.php         Schema, versioned upgrades, table names
│   ├── class-settings.php         Defaults, validation, accessors
│   ├── class-security.php         Capability, SSRF validation, redaction
│   ├── class-lock.php             Expiring mutex built on the options table
│   ├── class-queue.php            Task queue (claim / complete / retry)
│   ├── class-scanner.php          Scan manager: start, batch, cancel, finalize
│   ├── class-scheduler.php        WP-Cron schedules and maintenance
│   ├── class-issues.php           Issue repository and lifecycle
│   ├── class-health-score.php     Transparent score calculation
│   ├── class-http-checker.php     Safe URL checking and classification
│   ├── class-url-store.php        URL result cache and post references
│   ├── class-content-parser.php   Extracts links/images from post HTML
│   ├── class-logger.php           Log table (404s, PHP errors, vitals, events)
│   ├── class-not-found-monitor.php Runtime 404 capture
│   ├── class-error-monitor.php    Runtime PHP error capture (opt-in)
│   ├── class-web-vitals.php       Opt-in admin-only browser metrics
│   ├── class-notifications.php    wp_mail() alerts and summaries
│   ├── class-reports.php          Dashboard data, HTML report, CSV export
│   ├── class-rest-api.php         healthwarden/v1 REST routes
│   ├── class-cli.php              WP-CLI commands
│   └── scanners/                  Scanner contracts, Url_Scanner/Check_Scanner bases, one class per scanner
├── admin/
│   ├── class-admin.php            Menus, assets, form handlers, notices
│   ├── class-issues-list-table.php WP_List_Table for issues
│   ├── class-view-helpers.php     Badges, fix links, accessible SVG charts
│   ├── views/                     Page templates
│   ├── css/admin.css
│   └── js/admin.js
└── assets/js/web-vitals.js        Opt-in, admin-only metric collector
```

## Scan engine

```
start()  ──► scans row (status=running) ──► each enabled scanner seeds tasks
                                                  │
     ┌────────────── process_batch() ◄────────────┘
     │   acquire lock → reset stale tasks → claim task → scanner handles it
     │   (time budget + max URL requests per batch) → release lock
     │
     ├── pending tasks remain → schedule next WP-Cron event
     └── queue empty → finalize(): scanners resolve unseen issues,
                       score snapshot stored, notifications sent
```

* **Entry points for batches:** WP-Cron (`healthwarden_process_queue`), the
  admin dashboard while open (REST `POST /scans/process`) and WP-CLI
  (`wp healthwarden scan`, `wp healthwarden process`). A lock guarantees only
  one batch runs at a time.
* **Resume:** tasks stuck in `processing` past their lease are returned to
  `pending` (max 3 attempts). A scan never depends on a single request.
* **Overlap:** only one scan can be `running`.
* **Cancellation:** status becomes `cancelled`, pending tasks are removed and
  no issue is resolved.
* **Large sites:** content is collected in pages of posts (keyset pagination
  on ID). URLs are de-duplicated per scan by a unique queue key.

### Scanner contract

Every scanner implements `HealthWarden\Scanners\Scanner_Interface`:

| Method | Purpose |
| --- | --- |
| `get_id()` / `get_label()` | Identifier (also the issue category) and label |
| `seed( $scan_id )` | Enqueue initial tasks |
| `handle_task( $task, $scan_id )` | Process one task, may enqueue more; returns request cost |
| `finalize( $scan_id )` | Resolve issues no longer detected |
| `recheck( $issue )` | Re-verify a single issue on demand |

Configuration scanners (plugins, themes, performance, WordPress health,
PHP errors, 404s) run as a single `run_checks` task. Content scanners
(links, images) collect posts page by page.

## Issue lifecycle

Each finding has a deterministic fingerprint (`md5(scanner|type|object|url)`).

* New finding → issue `open`.
* Detected again → details refreshed. A `resolved` issue re-opens; an
  `ignored` issue stays ignored.
* Not detected by a **completed** scan of its scanner → `resolved`
  (resolution `not_detected`).
* Recheck confirms it is gone → `resolved` (resolution `recheck`).
* An admin may set any status explicitly (resolution `manual`).
* URL checks that *fail* (timeouts, errors in HealthWarden itself) never resolve
  an issue; affected issues are kept as they were.

## Health score

```
score = 100 − Σ over categories  min( category_cap, Σ weight(issue) )
```

Only `open` and `in_progress` issues count. Weights: critical 25,
high 10, medium 3, low 1, info 0. Each category is capped at 30 points so
that a single noisy category (for example hundreds of images without alt text)
cannot hide everything else. The dashboard shows each category's deduction.

## Database schema (prefix `{$wpdb->prefix}healthwarden_`)

| Table | Purpose | Key indexes |
| --- | --- | --- |
| `scans` | One row per scan: status, modules, progress, score, stats JSON | `status`, `started_at` |
| `queue` | Resumable tasks | unique `(scan_id, scanner, task, item_key)`, `(status, available_at)` |
| `issues` | Findings and their lifecycle | unique `fingerprint`, `status`, `scanner`, `severity`, `(object_type, object_id)` |
| `logs` | 404 hits, PHP errors, vitals samples, scan events | unique `(log_type, log_hash)`, `(log_type, last_seen)` |
| `urls` | Cached URL check results | unique `url_hash`, `state` |
| `url_refs` | Which post references which URL | unique `(url_id, post_id, ref_type)`, `scan_id` |

All queries use `$wpdb->prepare()` with the `%i` identifier placeholder for table
names and fixed SQL text (optional filters are expressed as `(%s = '' OR ...)`
conditions rather than concatenated fragments). Datetime columns are never compared
with empty strings, because MySQL strict mode rejects that.

Schema changes are applied with `dbDelta()` whenever the stored
`healthwarden_db_version` differs from the code's version. The check runs
on `admin_init` and during cron, so network-activated multisite installs
and newly created sub-sites get tables lazily.

## Multisite

HealthWarden runs per site. Each site has its own tables, settings and
schedule. There is no network-wide dashboard in 1.0. Uninstall iterates over
all sites and applies each site's data-retention choice.

## Extending

Filters:

* `healthwarden_capability` — capability required (default `manage_options`).
* `healthwarden_scanners` — add or remove scanner instances.
* `healthwarden_severity_weights`, `healthwarden_category_cap` — score tuning.
* `healthwarden_http_user_agent` — user agent for link checks.
* `healthwarden_is_url_excluded` — final say on whether a URL is checked.
* `healthwarden_php_eol_dates` — PHP end-of-life table.
