=== HealthWarden ===
Contributors: nouman662
Tags: broken links, site health, 404, monitoring, performance
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links, missing images, 404s, outdated plugins, slow pages and PHP errors in one dashboard, with clear, safe fixes. Free and private.

== Description ==

HealthWarden checks your website for the problems that quietly hurt visitors, search rankings and security, explains each one in plain language and tells you the safest way to fix it.

It never changes your site on its own: no automatic redirects, no deleting media, no deactivating plugins. You stay in control.

= What HealthWarden checks =

* **Broken links** in posts, pages and other content types. Results distinguish *confirmed broken* (404/410, unknown domain), *redirected*, *temporarily unavailable* (server errors and timeouts are retried) and *blocked or inconclusive* (sites that refuse automated checks are never reported as broken).
* **Missing images**: image files missing from your uploads folder, broken external images (including "soft 404" pages served instead of an image), images without alt text, images that refer to deleted media items, missing featured images, and Media Library items whose file is gone.
* **404 errors** from real visitors, grouped and counted, with a suggested redirect target when a page with a similar address exists. No IP addresses are stored.
* **Plugins and themes**: available updates, inactive plugins, unused themes, PHP/WordPress version requirements, plugins not tested with recent WordPress versions, and broken themes.
* **Performance**: memory and execution limits, autoloaded data, database size, number of plugins, WP-Cron health and your home page's server response time. Optional: Core Web Vitals (LCP, CLS, INP) measured in your own browser, shown only when actually measured.
* **PHP errors** (optional): a safe error monitor that records errors without changing how your site handles or displays them, plus a viewer for WordPress's debug.log.
* **WordPress health**: WordPress's own Site Health tests, plus checks for errors shown to visitors, a publicly downloadable debug log, risky registration settings and more.

= Built for trust =

* **Transparent health score.** The dashboard shows exactly how the score is calculated and which issues reduce it.
* **Verified resolutions.** An issue is only marked resolved when a completed scan or a recheck confirms the problem is gone, or when you change its status yourself.
* **Gentle on your server.** Scans run in short, resumable batches, check each distinct URL once, cache results and never request more than you allow. They work even when WP-Cron is unreliable: keep the dashboard open, or use WP-CLI.
* **Secure by design.** Every action checks capabilities and nonces. Link checks refuse private network addresses and validate every redirect (SSRF protection). Logs never contain passwords, tokens, cookies or full server paths.
* **Private.** No account, no API key, no tracking, no "pro" version. Your data stays in your database.

= Reports and notifications =

* Printable HTML report (save it as PDF from your browser) with the health summary, all issues and recommendations, resolved issues, scan history and a configuration summary.
* CSV export of issues.
* Optional email alerts for new critical issues (each sent once), weekly summaries and scan-completion messages, all through wp_mail(). Off by default.

= For developers =

* WP-CLI: `wp healthwarden scan`, `wp healthwarden process`, `wp healthwarden status`, `wp healthwarden cancel`.
* REST API under `healthwarden/v1` (administrators only).
* Filters to add scanners, adjust score weights, change the required capability and more. See the developer documentation in the GitHub repository.

== External services ==

HealthWarden does not use any third-party API or service of its own. It only makes outbound requests as part of the checks you run:

* **Link and image checks** send a HEAD (or GET) request to each distinct web address that is linked or embedded in your published content, to find out whether it still works. Only the address itself is requested; no data about your site or visitors is sent, apart from a user agent string identifying HealthWarden and your site's home URL. You can turn off external link checks or exclude addresses in Settings.
* **Plugin and theme update checks** use WordPress core's built-in update functions (wp_update_plugins / wp_update_themes), which contact WordPress.org exactly as your Dashboard → Updates screen does. See the [WordPress.org privacy policy](https://wordpress.org/about/privacy/).
* **The server response time check and the debug-log exposure check** request pages of your own website.

Core Web Vitals measurement (optional, off by default) runs in logged-in administrators' browsers and sends results only to your own site's REST API.

== Installation ==

1. In your dashboard go to **Plugins → Add New**, search for "HealthWarden", then install and activate it. (Or upload the `healthwarden` folder to `/wp-content/plugins/` and activate it.)
2. Open **HealthWarden** in the admin menu and click **Start full scan**.
3. Review the issues, starting with critical and high severity.
4. Optional: in **HealthWarden → Settings**, enable daily or weekly scans and email notifications.

Requirements: WordPress 6.5 or newer and PHP 8.0 or newer. No shell access, external account or special server configuration is needed.

== Frequently Asked Questions ==

= Will HealthWarden change or break my site? =

No. HealthWarden only reads your site and reports. Every fix is a link to the right WordPress screen, and you decide what to change. It never edits content, deletes media, deactivates plugins, switches themes, creates redirects or edits configuration files.

= Will scanning slow down my site? =

Scans run in short batches (about 20 seconds at most, and a configurable number of web requests per batch), check each address only once and cache results. On the front end, HealthWarden only adds one lightweight check when a visitor hits a 404 page.

= Why is a link marked "blocked or inconclusive" instead of broken? =

Some websites (for example social networks) refuse automated requests or require a login. HealthWarden does not guess: those links are informational and do not lower your health score. Open them in your browser to confirm.

= My host disables WP-Cron. Can I still use HealthWarden? =

Yes. Scans also progress while the HealthWarden dashboard is open in your browser, and you can run them with WP-CLI (`wp healthwarden scan`) or a server cron job. See **HealthWarden → Tools → Background processing**.

= Does HealthWarden support multisite? =

Yes, per site: each site has its own dashboard, settings and data. There is no network-wide dashboard yet.

= What happens to my data if I delete the plugin? =

By default your HealthWarden data is kept so a reinstall continues where you left off. To remove everything, choose "Delete all HealthWarden data" under **Settings → Data & privacy** before deleting the plugin. Deactivating never deletes data.

= Is there a premium version? =

No. HealthWarden is completely free and open source (GPL), with no paid features, licence keys or upsells.

== Screenshots ==

1. Dashboard with the health score, the score breakdown, issue charts and scan history.
2. Issues list with filters, search and bulk actions.
3. Issue details with a plain-language explanation, recommended action and safe fix links.
4. Settings, organised in accessible tabs.
5. Logs: 404 requests with suggested redirect targets.
6. Printable health report.

== Changelog ==

= 1.0.0 =
* Initial release: broken link, image, 404, plugin, theme, performance, PHP error and WordPress health scanners; transparent health score; issue management; reports; notifications; WP-CLI commands.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
