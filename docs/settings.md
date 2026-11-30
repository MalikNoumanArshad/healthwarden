# Settings

All settings are under **HealthWarden → Settings** and are validated on the server; out-of-range values are clamped to the allowed range.

## Scanning

| Setting | Default | Allowed | Notes |
| --- | --- | --- | --- |
| Scan frequency | Manual only | Manual, Daily, Weekly | Scheduled scans start around 03:00 site time via WP-Cron. |
| Scan scope | All modules | Any combination | Modules: broken links, images, 404 errors, plugins, themes, performance, PHP errors, WordPress health. |
| Content to scan | Posts, Pages | Public post types | Only published content is scanned. |
| Maximum URLs per batch | 10 | 1–50 | Web requests one batch may make. |

## Links & images

| Setting | Default | Allowed | Notes |
| --- | --- | --- | --- |
| Internal links | On | On/Off | Links to this site. |
| External links | On | On/Off | Links to other websites. When off, existing external-link issues are left unchanged (not resolved). |
| Report images without alt text | On | On/Off | |
| Report missing featured images for | None | Scanned post types that support thumbnails | |
| Request timeout | 10 s | 3–30 s | Slow answers count as "temporarily unavailable". |
| Re-check working URLs after | 24 h | 1–168 h | Problem URLs are re-checked after at most 6 h. |
| Excluded URLs | Empty | Up to 200 lines | Substring match, `*` wildcard. Open issues for excluded URLs become "Ignored". |

## 404 monitoring

| Setting | Default | Allowed |
| --- | --- | --- |
| Record 404 requests | On | On/Off |
| Also store query strings | Off | On/Off (sensitive parameters always removed) |
| Report a 404 as an issue after | 3 requests | 1–1000 |
| Keep 404 log for | 30 days | 1–365 |
| Maximum distinct 404 URLs stored | 5000 | 100–50000 |

## PHP errors

| Setting | Default | Allowed |
| --- | --- | --- |
| Capture PHP errors | Off | On/Off |
| Error levels | Errors and warnings | Fatal only; errors and warnings; everything |
| Keep PHP errors for | 14 days | 1–90 |

## Performance

| Setting | Default | Notes |
| --- | --- | --- |
| Core Web Vitals | Off | Measures LCP/CLS/INP in logged-in administrators' browsers only. |

## Notifications

| Setting | Default | Notes |
| --- | --- | --- |
| Send email notifications | Off | Master switch. |
| Send to | Site admin email | Any valid address. |
| Critical issue alerts | On (when enabled) | Each issue emailed once while unresolved. |
| Weekly summary | Off | |
| Scan completion message | Off | |

## Data & privacy

| Setting | Default | Notes |
| --- | --- | --- |
| When HealthWarden is deleted | Keep data | Choose "Delete all HealthWarden data" to drop tables and options on uninstall. |

Automatic daily cleanup: 404 and PHP error entries past their retention period, browser metric samples older than 30 days, activity entries older than 90 days, resolved issues older than a year, scan history beyond the latest 100 scans, and cached results for URLs no longer used.
