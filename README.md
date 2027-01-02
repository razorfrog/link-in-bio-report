# Link in Bio Report

Link in Bio Report is a WordPress plugin that counts taps on a site's link-in-bio pages (like `example.com/links/`, the page an Instagram or TikTok bio points to) without cookies, and emails a weekly or monthly report with a section for each page. No outside services: everything is logged in the plugin's own table and sent with `wp_mail`.

- **WordPress.org:** https://wordpress.org/plugins/link-in-bio-report/ (2.3.0 released 2026-11-28, SVN r3832004)
- **Current version in git:** 2.3.1 (not released yet) · requires WordPress 6.2 and PHP 7.2 · tested up to WordPress 7.2
- **License:** GPLv2 or later

`readme.txt` is the WordPress.org plugin page (description, FAQ, changelog). `.wordpress-org/` holds the plugin directory's banner, icon and screenshots (SVN `assets/`).

## How it works

1. **Pick the links pages** in **Settings → Link in Bio Report**. The first is the main page; the report lists the pages in that order.
2. **Every link on those pages is tracked automatically.** When a page is shown, each `http(s)` link is pointed at `/go/{slug}` (`?link_in_bio_report_go={slug}` with Plain permalinks), except in previews and page builder editors. The page keeps its real URLs, so it can be edited in any page builder and new buttons are tracked with no setup. The slug and report label come from the nearest h2/h3 heading plus the button text (`/go/san-francisco-order-to-go/`). On every page but the main one, slugs start with the page's address (`/go/links-berkeley-order-to-go/`).
3. **A tap on `/go/{slug}`** is logged when its Referer is this site (an Extra link counts from anywhere), then 302-redirected to the destination with no-cache headers. `rel="noreferrer"` on a tracked link is swapped for `referrerpolicy="same-origin"`, so this site gets the Referer and the destination doesn't (unless the server adds its own `Referrer-Policy` header to the redirect, as GridPane does: then it sees the site's address, not the page's). A link keeps its slug as long as its address and label stay the same; no two links share one.
4. **Visits** are logged by a small beacon (`/wp-json/link-in-bio-report/v1/view`), so they count even when the page comes from a full-page cache or CDN.
5. **The report** goes out weekly (chosen day and hour, covering the 7 days before) or monthly (the 1st, covering the month before). Each report is a single WP-Cron event; the next one is scheduled after it runs and whenever the settings are saved. The period goes by the time the report was due, not when WP-Cron ran. A failed send is tried again after 1, 4 and 12 hours; after that the next report starts where the last sent one ended.
6. **No cookie banner on the links pages.** GDPR Cookie Compliance is handled out of the box; other consent plugins can be added with the `link_in_bio_report_consent_handlers` filter (see the FAQ in `readme.txt`).
7. **Starter links page.** A "Links page" block pattern (offered when a new page is created in the block editor), and a button on the settings screen that creates a draft page from it and adds it to the links pages.

## Before 2.2

Versions up to 2.1 were a private plugin, Razorfrog Link Report, in a `link-report-tracker` folder with `lrt_` names. 2.2 renamed everything to `link-in-bio-report` / `link_in_bio_report_`. `tools/migrate-from-2.1.php` (`wp eval-file`, run between deactivating the old plugin and activating the new one) moves a site's table and options to the new names. It isn't shipped, and only those private installs need it. If two copies of the plugin are ever active, the second steps aside instead of crashing.

## Hooks

| Hook | Type | Use |
|---|---|---|
| `link_in_bio_report_consent_handlers` | filter | Array of name => callback; each runs on a links page (gets the page ID) to hide a consent plugin's banner. `gdpr-cookie-compliance` is built in. |
| `link_in_bio_report_hide_cookie_banner` | filter | Bool, per page: return false to keep the banner on that page. Gets the setting and the page ID. |
| `link_in_bio_report_client_ip` | filter | The visitor IP used for the hourly limits and the anonymous visitor key. Defaults to `REMOTE_ADDR` only; proxy headers aren't trusted. IPv6 addresses are cut to their /64 network afterwards, since Safari can send the visit and the tap from different addresses in it. |
| `link_in_bio_report_own_page` | filter | Bool, per page: return false to show a links page with the theme's own template even when "Show the links pages on their own" is on. Gets the page ID. |

## Data

- Table `{prefix}link_in_bio_report_clicks` (`event_type`, `slug`, `visitor`, `source`, `created_at`), rows kept 2 years. A visit's `slug` is `page:{ID}`; before 2.3.1 it was the page's path, and the report still reads those rows.
- Options `link_in_bio_report_settings`, `link_in_bio_report_auto_links`, `link_in_bio_report_db_version`, `link_in_bio_report_settings_version`, `link_in_bio_report_state` (when the next report is due, the last period sent, failed tries); transients `link_in_bio_report_rl_*` (per-IP caps: 30 visits, 100 taps an hour); the WP-Cron hooks `link_in_bio_report_send_report` and `link_in_bio_report_cleanup` (daily).
- Deactivating stops the reports and keeps the data. Deleting the plugin runs `uninstall.php`, which drops the table, the options and the transients.

## Checks

Every push runs `.github/workflows/check.yml`:

- `php -l` on every PHP file under PHP 7.2 and 8.4
- PHP_CodeSniffer with `phpcs.xml.dist`: PHP 7.2+ compatibility (PHPCompatibilityWP) plus WordPress security sniffs (output escaping, nonces, input sanitizing, prepared SQL, deprecated functions)

Run the same locally with `phpcs` from the repo root once WPCS and PHPCompatibilityWP are installed. Before a release, also run [Plugin Check](https://wordpress.org/plugins/plugin-check/) on a copy without the `.distignore` files.
