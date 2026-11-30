# Installation

## Requirements

- WordPress 6.5 or newer
- PHP 8.0 or newer
- MySQL 5.7+ / MariaDB 10.3+ (or the official SQLite database integration)
- No shell access, external account or API key is needed.

If the requirements are not met, SitePulse stays inactive and shows an admin notice explaining why. It never causes a fatal error.

## Install from the WordPress dashboard

1. Go to **Plugins → Add New** and search for "SitePulse".
2. Click **Install Now**, then **Activate**.

## Install from a ZIP file

1. Go to **Plugins → Add New → Upload Plugin**.
2. Choose `sitepulse-health-monitor.zip` and click **Install Now**, then **Activate**.

## Install manually

Upload the `sitepulse-health-monitor` folder to `wp-content/plugins/` and activate it on the Plugins screen.

## After activation

1. Open **SitePulse** in the admin menu.
2. Click **Start full scan**. Keep the page open for the fastest result; the scan also continues in the background.
3. Review the issues, starting with critical and high severity.
4. Optional: in **SitePulse → Settings**, enable scheduled scans and email notifications.

What activation does: it creates six database tables (prefix `wp_sitepulse_`), stores default settings and schedules a daily maintenance task. It does not schedule scans or send email until you enable them.

## Multisite

SitePulse can be activated per site or network-activated. Each site has its own tables, settings, schedule and dashboard. On network activation the first 50 sites are set up immediately; others are set up automatically the first time an administrator opens their dashboard. There is no network-wide dashboard in version 1.0.

## Updating

Updates are applied automatically on the next admin page load: the database schema is upgraded in place and your issues, history and settings are kept.

## Uninstalling

- **Deactivate**: background tasks stop. All data is kept.
- **Delete**: by default, data is still kept so a reinstall continues where you left off. To remove everything, first choose **Settings → Data & privacy → Delete all SitePulse data and database tables**, then delete the plugin.
