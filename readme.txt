=== Link in Bio Report ===
Contributors: razorfrog
Tags: link in bio, click tracking, link tracking, analytics, email report
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.2
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Counts taps on your link-in-bio pages without cookies and emails you a weekly or monthly report, with a section for each page.

== Description ==

Your Instagram or TikTok bio points to a page on your own site, like `example.com/links/`. Link in Bio Report tells you how many people visited that page and which buttons they tapped, and emails you the numbers every week or month. There's nothing new to log in to and no outside service.

* **Works with the page you already have.** Build the links page with the block editor, any theme or any page builder. Every outbound link on it is tracked automatically, including buttons you add later.
* **Several links pages, one report.** One page per Instagram account or per location, say. The email has a colored section for each page plus a total.
* **Weekly or monthly.** Pick the day and time, or have it sent on the 1st for the month before.
* **No cookies.** Nothing is stored in visitors' browsers. A visitor is a salted one-way hash of IP address and browser, and the IP address is never stored.
* **Honest numbers.** Bots, link previews, browser prefetches, your own logged-in visits and repeat taps are left out.
* **Works with page caching.** Visits are counted by a small beacon, so they're counted even when the page comes from a cache or CDN.
* **A starter links page.** No links page yet? Create one from the starter layout (logo, name, buttons and social icons) with one click, or pick the "Links page" pattern in the block editor.
* **No cookie banner on the links page.** The page sets no cookies of its own, so the banner from GDPR Cookie Compliance is left off there (it stays on everywhere else). Other consent plugins can be added with a filter.

= How it works =

1. In **Settings → Link in Bio Report**, choose your links pages and who gets the report.
2. When a links page is shown, each `http(s)` link on it is pointed at `/go/{slug}` on your site. The page itself keeps its real URLs, so you edit it as usual.
3. A tap on `/go/{slug}` is counted, then the visitor is sent on to the real destination.
4. The report lists, for each page, how many people visited, how many visits and taps there were, the share of visitors who tapped a link, and every link by taps.

The slug and the label in the report come from the nearest heading plus the button text, so "Order online" under two different locations is counted separately.

== Installation ==

1. Install and activate the plugin from the Plugins screen.
2. Go to **Settings → Link in Bio Report**. Choose your links page (a page with the address `/links/` is picked automatically), set who gets the report and when, and click **Save and send a test report now**.
3. View the links page once (a preview is enough). The **Tracked links** table then lists every link it found and its tracking URL.

If a security plugin blocks the REST API for visitors, allow `/wp-json/link-in-bio-report/v1/view` so visits can be counted.

== Frequently Asked Questions ==

= Do I need to change the links on my page? =

No. Leave the real URLs in place. The plugin rewrites them to `/go/` links when the page is shown, and leaves links that already point at `/go/` alone.

= What isn't counted? =

Logged-in editors, page previews, obvious bots and link previews, browser prefetches of `/go/` links, taps that didn't come from your own site (crawlers and link scanners), double taps within a minute, refreshes within 30 minutes, and more than 30 visits an hour from one IP address.

= How long is the data kept? =

Two years, then it's deleted. Deactivating the plugin keeps the data; deleting the plugin removes its table and settings.

= Can I track a /go/ link that isn't on a links page? =

Yes. Add it under **Extra links**, one per line: `Label | slug | https://destination-url`. It then works at `/go/slug/` anywhere, such as in an email or on a flyer QR code, and is counted under the main links page.

= Does it work with my consent plugin? =

GDPR Cookie Compliance is supported out of the box. For another consent plugin, add a callback that hides its banner with the `link_in_bio_report_consent_handlers` filter:

`add_filter( 'link_in_bio_report_consent_handlers', function ( $handlers ) {
	$handlers['my-consent-plugin'] = function ( $page_id ) {
		add_filter( 'my_consent_plugin_show_banner', '__return_false' );
	};
	return $handlers;
} );`

Each callback runs on the `wp` action of a links page and receives the page ID. To keep the banner on a particular page, return false from `link_in_bio_report_hide_cookie_banner`, which receives the setting and the page ID.

= Does it send data anywhere? =

No. Everything is stored in a table in your own WordPress database, and the report is sent with your site's own email (`wp_mail`).

== Privacy ==

The plugin sets no cookies and uses no outside services. For each visit or tap it stores the time, the page or link, and a 16-character visitor key: a salted one-way hash of the IP address and user agent that can't be turned back into either. IP addresses are never stored. A short-lived counter keyed by a hash of the IP address limits visits counted from one address to 30 an hour.

== Screenshots ==

1. The weekly report email: visitors, taps and each link’s clicks.
2. Settings → Link in Bio Report.
3. A links page made from the starter layout.

== Changelog ==

= 2.2.0 =
* First release on WordPress.org.
