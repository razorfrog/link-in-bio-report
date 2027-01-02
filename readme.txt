=== Link in Bio Report ===
Contributors: razorfrog
Tags: link in bio, click tracking, link tracking, analytics, email report
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.2
Stable tag: 2.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Counts taps on your link-in-bio pages without cookies and emails you a weekly or monthly report, with a section for each page.

== Description ==

Your Instagram or TikTok bio points to a page on your own site, like `example.com/links/`. Link in Bio Report tells you how many people visited that page and which buttons they tapped, and emails you the numbers every week or month. There's nothing new to log in to and no outside service.

* **Works with the page you already have.** Build the links page with the block editor, any theme or any page builder. Every outbound link on it is tracked automatically, including buttons you add later.
* **Instagram, TikTok or somewhere else.** Give each app its own bio address (`/links/?from=tiktok`) and the report shows how many people came from each. Visits from other sites are sorted by where they came from on their own.
* **Numbers right in WordPress.** The settings screen shows the last 7 days (visits, taps and the top links), so you can see it working before the first email arrives.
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
4. The report lists, for each page, how many people visited, how many visits and taps there were, the share of visitors who tapped a link, every link by taps, and where visitors came from.

The slug and the label in the report come from the nearest heading plus the button text, so "Order online" under two different locations is counted separately.

== Installation ==

1. Install and activate the plugin, then go to **Settings → Link in Bio Report**.
2. Click **Create a links page**, or choose a page you already have (a page at `/links/` is picked automatically).
3. Point each button straight at where it should go (your shop, menu, map) and publish the page. Don't add `/go/` yourself: the plugin does that when the page is shown.
4. Copy the address shown under **Getting started** into your Instagram or TikTok bio.
5. Check who gets the report and when, and click **Save and send a test report now** to see one.

If a security plugin blocks the REST API for visitors, allow `/wp-json/link-in-bio-report/v1/view` so visits can be counted.

== Frequently Asked Questions ==

= Do I need to change the links on my page? =

No. Leave the real URLs in place. The plugin rewrites them to `/go/` links when the page is shown, and leaves links that already point at `/go/` alone.

= What happens if a report can't be sent? =

It's tried again after 1, 4 and 12 hours. If it still can't be sent, the next report covers the missed days too (up to 5 weeks, or 3 months for monthly reports). Until a report goes out, the Dashboard and the settings screen say what WordPress's mailer answered.

= What isn't counted? =

Logged-in editors, page previews, obvious bots and link previews, browser prefetches of `/go/` links, taps that didn't come from your own site (crawlers and link scanners; Extra links count from anywhere), double taps within a minute, refreshes within 30 minutes, and more than 30 visits or 100 taps in the same hour from one IP address. The buttons keep working either way; only the counting stops.

= How long is the data kept? =

Two years, then it's deleted. Deactivating the plugin keeps the data; deleting the plugin removes its table and settings.

= Can I track a /go/ link that isn't on a links page? =

Yes. Open **Advanced** and add it under **Extra links**, one per line: `Label | slug | https://destination-url`. It then works at `/go/slug/` anywhere, such as in an email or on a flyer QR code, and is counted under the main links page. Some email security tools open every link in a message, so numbers for a link in an email can run a little high.

= Does it work with my consent plugin? =

GDPR Cookie Compliance is supported out of the box. For another consent plugin, add a callback that hides its banner with the `link_in_bio_report_consent_handlers` filter:

`add_filter( 'link_in_bio_report_consent_handlers', function ( $handlers ) {
	$handlers['my-consent-plugin'] = function ( $page_id ) {
		add_filter( 'my_consent_plugin_show_banner', '__return_false' );
	};
	return $handlers;
} );`

Each callback runs on the `wp` action of a links page and receives the page ID. To keep the banner on a particular page, return false from `link_in_bio_report_hide_cookie_banner`, which receives the setting and the page ID.

= My site is behind Cloudflare or another proxy. Do visitor counts still work? =

The plugin reads the visitor's address only from the server's connection (REMOTE_ADDR), because proxy headers can be faked. Most hosts restore the real address there for Cloudflare traffic. If yours doesn't, every visitor looks like the proxy, and you can pass the address your server trusts with the `link_in_bio_report_client_ip` filter. The address is only used to build an anonymous, salted key and is never stored.

= Can the links page leave out my site's header and menu? =

Yes. **Show the links pages on their own** (on by default) shows only the page content, with your theme's fonts and colors but without its header, footer and page title. Turn it off to show the page like any other. Developers can decide per page with the `link_in_bio_report_own_page` filter.

= How do I tell Instagram and TikTok visitors apart? =

Put a different address in each bio: `example.com/links/?from=instagram` in Instagram and `example.com/links/?from=tiktok` in TikTok. The settings screen has these ready to copy under **In more than one app's bio?**. Any name works after `from=`. Visits that come from another website are counted under that site (Google, Facebook, "Other websites") without any setup, and the rest are "Direct or unknown".

= Does it work with Elementor, Divi and WPBakery? =

Yes. Buttons, icons and image links made with Elementor, Divi or WPBakery are counted like any other link, and "Show the links pages on their own" keeps the builder's styles.

= What are the /go/ addresses in the Tracked links table? =

Each button is counted under an address like `/go/order-online/`, made from the nearest heading and the button text, so two "Order online" buttons under different headings are counted separately. On every links page but the first, the address starts with the page's own address. You never need to type these; the plugin points the buttons at them when the page is shown.

= Does it send data anywhere? =

No. Everything is stored in a table in your own WordPress database, and the report is sent with your site's own email (`wp_mail`).

== Privacy ==

The plugin sets no cookies and uses no outside services. For each visit or tap it stores the time, the page or link, where the visit came from when that's known (such as "instagram", from the bio address or the referring site's name; never the full referring address), and a 16-character visitor key: a salted one-way hash of the IP address and user agent that can't be turned back into either. IP addresses are never stored. A short-lived counter keyed by a hash of the IP address limits what's counted from one address to 30 visits and 100 taps an hour.

The plugin adds suggested text to **Settings → Privacy → Policy Guide** for your privacy policy.

== Screenshots ==

1. The weekly report email: visitors, taps and each link’s clicks.
2. Settings → Link in Bio Report.
3. A links page made from the starter layout.

== Changelog ==

= 2.3.1 =
* Fixed: taps on links with `rel="noreferrer"`, which some editors add to links that open in a new tab, weren't counted. At most, the site the link goes to sees your site's address, never the page's.
* Fixed: previewing changes to a links page could change where the live page's buttons went.
* Fixed: two buttons could end up sharing a /go/ address, or swap addresses when one was removed.
* Fixed: buttons named only with a number ("2026"), and some long names in non-Latin letters, went to the home page.
* Fixed: /go/ links didn't work on sites with Plain permalinks.
* Fixed: links inside headings weren't counted.
* Fixed: an Extra link's address lost codes like `%20`, and any link's address lost `|`, `'` and `$`.
* Fixed: taps on Extra links in an email, a QR code or another site weren't counted.
* Fixed: on IPv6 connections, one person could count as two, because browsers like Safari can use a different address for the visit and the tap.
* A report that can't be sent is tried again, and the next report covers any missed days. wp-admin shows a notice until one goes out.
* The report always covers whole weeks or months, even when WordPress runs it late.
* The share of visitors who tapped a link counts only people whose visit was counted.
* Changing a links page's address no longer loses its earlier visits (visits from before this update still go by the old address), and a page taken off the list no longer adds its taps to the main page.
* Refreshing a links page no longer uses up the hourly limit per IP address. Taps have a limit too: 100 an hour.
* Old records are cleaned up daily, even when no report goes out.
* Fixed: apostrophes in page titles showed as codes in the report.

= 2.3.0 =
* A "Last 7 days" box on the settings screen: visits, taps and the top links on each page.
* Where visitors came from: give each app its own bio address (`/links/?from=instagram`, `?from=tiktok`) and the report shows people and clicks for each. Visits from other sites are sorted by the referring site (Google, Facebook and others) on their own.
* In the editor, a links page says it's being counted and shows its bio address, and warns while a button or icon still links to "#". Works in the block editor and the classic editor, and spots "#" links in Elementor, Divi and WPBakery pages.
* Saving a WPBakery or Divi links page now fills in Tracked links right away (before, it waited for the first visit).
* Icon and image links with no text are named from their title or image description instead of the site they link to. Links already being counted keep their /go/ address, so their numbers carry on.
* When the test report can't be sent, the message shows WordPress's reason and suggests an SMTP plugin.
* Fixed: a block button linking to "#" was counted twice in the "Getting started" warning.

= 2.2.2 =
* The report leaves out links with no clicks and says how many there were ("3 more links had no clicks.").
* The plugin's page in Plugins links to its page on razorfrog.com.

= 2.2.1 =
* Send report to and Reply-To are blank on new installs: the report and its replies go to the site's admin email. Sites updating keep their addresses.
* A "Getting started" box on the settings screen: create the links page, then copy its address for your bio. It warns about a links page that isn't published yet and buttons that still link to "#".
* Links pages can be shown on their own, without the theme's header, footer and page title (on for new installs; sites updating keep their pages as they are).
* The links pages come first on the settings screen, and the starter page uses the site's name.
* No report is sent until a links page is published.
* The Tracked links list fills in when a links page is published or saved, without waiting for a visit.
* Suggested privacy policy text in Settings → Privacy → Policy Guide.
* The cookie banner setting shows only when GDPR Cookie Compliance (or a consent plugin added with the filter) is active.
* Extra links moved into a closed "Advanced" section.
* Security: the visit counter's rate limit uses only the server's connection address (REMOTE_ADDR), not proxy headers that a visitor can fake. New `link_in_bio_report_client_ip` filter for sites behind a proxy that doesn't pass on the real address.

= 2.2.0 =
* First release on WordPress.org.
