# Troubleshooting

## A scan never finishes or stays at the same percentage

HealthWarden processes scans in short batches. Batches run when:

1. WP-Cron runs (triggered by site visits), or
2. the HealthWarden dashboard or Scans page is open in a browser, or
3. WP-CLI runs `wp healthwarden process` or `wp healthwarden scan`.

On low-traffic sites or hosts with `DISABLE_WP_CRON`, WP-Cron may rarely run. Fixes:

- Keep the dashboard open while scanning, or click **Scans → Process next batch now**.
- Ask your host for a server cron job every 5 minutes: `wget -q -O - https://example.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1`, or `wp cron event run --due-now`.
- Use `wp healthwarden scan` to run a whole scan from the command line.

A scan that has not finished after 48 hours is stopped and marked failed (check **Logs → HealthWarden activity**). Its partial results are kept, but no issue is resolved by it.

## Many external links are "blocked or inconclusive"

Sites such as LinkedIn, Facebook, Amazon or anything behind Cloudflare bot protection refuse automated requests. These are informational and do not affect the health score. Open the link in a browser; if it works, ignore the issue or add the domain to **Settings → Excluded URLs**.

## Internal links are reported as temporarily unavailable or time out

The server could not reach itself (a "loopback" request). Common causes: HTTP authentication on a staging site, a security plugin or firewall blocking requests from the server's own IP, or a local development server that can only handle one request at a time. Check **Tools → Site Health** for loopback errors.

## Results from WP-CLI differ from scans started in the browser

WP-CLI uses the command-line PHP, which can have different settings (memory limit, extensions, opcode cache) from the web server's PHP. Configuration checks (Performance, WordPress health) describe the PHP that ran the scan. For the most accurate configuration results, run scans from the dashboard or WP-Cron.

## "Plugin update information could not be refreshed"

WordPress could not reach api.wordpress.org. Update results may be out of date. Go to **Dashboard → Updates → Check again**; if it fails, ask your host to allow outgoing HTTPS connections to api.wordpress.org.

## I don't receive notification emails

1. Check that **Send email notifications** and at least one type are enabled.
2. Use **Settings → Send test email**.
3. If the test fails or never arrives, your site cannot send email reliably. Install an SMTP plugin and check your spam folder.

## PHP errors are not captured

- Enable **Settings → PHP errors → Capture PHP errors**.
- Errors raised before HealthWarden loads (for example in plugins loaded earlier, or `wp-config.php`) cannot be captured by a plugin. Enable `WP_DEBUG_LOG` in `wp-config.php` and use **Logs → debug.log**.
- Error levels excluded by the site's `error_reporting` setting are intentionally ignored. Warnings that code silences with `@` are recorded, because HealthWarden never calls `error_reporting()`; if such an entry is expected behaviour of another plugin, you can ignore the issue.

## An issue I fixed is still open

Click **Recheck** on the issue. If the problem is really gone, it is marked resolved. Otherwise the next completed scan resolves it automatically. For PHP errors, clear the PHP error log after fixing; the next scan resolves the issue if the error does not happen again.

## Database tables are missing

Go to **Tools → Maintenance → Database tables → Repair**. This recreates missing tables without deleting data.

## The health score seems wrong

The dashboard's "How your score is calculated" table lists every category's deduction. Informational, ignored and resolved issues never count, and each category is capped at 30 points.
