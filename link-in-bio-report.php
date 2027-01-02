<?php
/**
 * Plugin Name:       Link in Bio Report
 * Plugin URI:        https://razorfrog.com/link-in-bio-report/
 * Description:       Counts taps on your link-in-bio pages without cookies and emails you a weekly or monthly report, with a section for each page. Works with any theme or page builder.
 * Version:           2.3.1
 * Requires at least: 6.2
 * Requires PHP:      7.2
 * Author:            Razorfrog Web Design
 * Author URI:        https://razorfrog.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       link-in-bio-report
 *
 * @package Link_In_Bio_Report
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

// Another copy is already active in a second plugin folder.
// A constant, not class_exists(): PHP declares the class below before this line runs.
if ( defined( 'LINK_IN_BIO_REPORT_FILE' ) ) {
	return;
}
define( 'LINK_IN_BIO_REPORT_FILE', __FILE__ );

/**
 * The whole plugin: /go/ redirects, the visit beacon, the report email and the settings screen.
 */
class Link_In_Bio_Report {

	const OPTION     = 'link_in_bio_report_settings';
	const CRON_HOOK  = 'link_in_bio_report_send_report';
	const VERSION    = '2.3.1';
	const DB_VERSION = '3'; // 3 added the source column.

	/** Daily cleanup of old rows, separate from the report so it runs even when no report goes out. */
	const CLEANUP_HOOK = 'link_in_bio_report_cleanup';

	/**
	 * What the schedule is doing: due (when the next report is for), end and frequency (the last
	 * period reported), tries, error and failed_at (when a report couldn't be sent).
	 */
	const STATE_OPTION = 'link_in_bio_report_state';

	/** When a report can't be sent, how long to wait before each new try, in hours. */
	const RETRY_HOURS = array( 1, 4, 12 );

	/** Rows older than this are deleted by the daily cleanup. */
	const RETENTION_DAYS = 730;

	/** Most visits counted per IP address per clock hour; the rest are ignored. */
	const VIEW_LIMIT_PER_HOUR = 30;

	/** Most taps counted per IP address per clock hour. The links keep working past it. */
	const CLICK_LIMIT_PER_HOUR = 100;

	/** Links found on the links pages (built when a page is shown): slug => label, url, seen, page. */
	const AUTO_OPTION = 'link_in_bio_report_auto_links';

	/**
	 * Settings format version. 2 added links_page_id, auto_track and hide_cookie_banner;
	 * 3 added links_page_ids; 4 added the schedule, from_name and show_footer; 5 replaced
	 * show_footer with footer_text; 6 added own_page.
	 */
	const SETTINGS_VERSION = '6';

	/**
	 * Where a visit came from, for the source breakdown: hosts in a referrer, and the short names
	 * people put in a bio address (/links/?from=ig), mapped to one key each.
	 */
	const SOURCE_HOSTS = array(
		'instagram' => array( 'instagram.com', 'ig.me' ),
		'tiktok'    => array( 'tiktok.com' ),
		'facebook'  => array( 'facebook.com', 'fb.com', 'fb.me', 'messenger.com' ),
		'threads'   => array( 'threads.net', 'threads.com' ),
		'x'         => array( 'x.com', 'twitter.com', 't.co' ),
		'linkedin'  => array( 'linkedin.com', 'lnkd.in' ),
		'youtube'   => array( 'youtube.com', 'youtu.be' ),
		'pinterest' => array( 'pinterest.com', 'pin.it' ),
		'snapchat'  => array( 'snapchat.com' ),
		'google'    => array( 'google.com' ),
	);

	/** Short names for the same sources. */
	const SOURCE_ALIASES = array(
		'ig'        => 'instagram',
		'insta'     => 'instagram',
		'tt'        => 'tiktok',
		'fb'        => 'facebook',
		'twitter'   => 'x',
		'yt'        => 'youtube',
		'li'        => 'linkedin',
		'pin'       => 'pinterest',
		'snap'      => 'snapchat',
	);

	/** Auto-found links that left the page drop out of the report after this many days (unless clicked). */
	const AUTO_FORGET_DAYS = 30;

	/** Header band and tint for each page's block in the report email, in page order. */
	const BLOCK_COLORS = array(
		array( '#2f6fb3', '#eef4fb' ), // Blue.
		array( '#2e7d4f', '#edf7f0' ), // Green.
		array( '#a35716', '#fdf3e7' ), // Orange.
		array( '#6b46c1', '#f3effa' ), // Purple.
		array( '#b83250', '#fbeff2' ), // Rose.
		array( '#0f7c86', '#e9f6f7' ), // Teal.
	);

	/**
	 * Fully-qualified table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * One-time admin notice: array( 'type' => 'success|error', 'msg' => string ).
	 *
	 * @var array|null
	 */
	private $notice = null;

	/**
	 * Why the last report email failed, from WordPress's wp_mail_failed hook ('' if it didn't say).
	 *
	 * @var string
	 */
	private $mail_error = '';

	/** Hooks everything up. */
	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'link_in_bio_report_clicks';

		// Table and settings upgrades (the activation hook doesn't rerun on update), and the report schedule.
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );

		// Keep browsers/optimizers from prefetching the /go/ links (each prefetch was logged as a click).
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( $this, 'exclude_from_speculation' ) );
		add_filter( 'rocket_delay_js_exclusions', array( $this, 'exclude_beacon_from_delay' ) );
		add_filter( 'rocket_exclude_defer_js', array( $this, 'exclude_beacon_from_delay' ) );

		// Redirect endpoint (/go/{slug}).
		add_action( 'init', array( $this, 'add_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_action( 'template_redirect', array( $this, 'handle_request' ) );

		// Cache-proof pageview beacon (works even when the links page is served from cache).
		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
		add_action( 'wp_footer', array( $this, 'print_beacon' ) );

		// On the links pages: send their links through /go/, and hide the cookie banner.
		add_filter( 'the_content', array( $this, 'filter_content' ), 1000 );
		add_filter( 'template_include', array( $this, 'own_page_template' ), 99 );
		add_action( 'wp', array( $this, 'maybe_hide_cookie_banner' ) );

		// The scheduled report.
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_report' ) );
		add_action( self::CLEANUP_HOOK, array( $this, 'purge_old_rows' ) );

		// Admin settings screen.
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'admin_notices', array( $this, 'activation_notice' ) );
		add_action( 'admin_notices', array( $this, 'report_failed_notice' ) );
		add_action( 'admin_post_link_in_bio_report_create_page', array( $this, 'create_starter_page' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
		add_action( 'wp_after_insert_post', array( $this, 'scan_on_save' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_notice' ) );
		add_action( 'admin_notices', array( $this, 'classic_editor_notice' ) );

		// Starter links page layout, offered when a new page is created in the block editor.
		add_action( 'init', array( $this, 'register_pattern' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds a "Settings" link to this plugin's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url      = admin_url( 'options-general.php?page=link-in-bio-report' );
		$settings = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'link-in-bio-report' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * WP 6.8+ Speculative Loading: never prefetch/prerender the tracking redirects.
	 *
	 * @param array $paths Excluded paths.
	 * @return array
	 */
	public function exclude_from_speculation( $paths ) {
		$paths[] = '/go/*';
		return $paths;
	}

	/**
	 * WP Rocket: don't hold the pageview beacon until user interaction.
	 *
	 * @param array $exclusions Excluded scripts.
	 * @return array
	 */
	public function exclude_beacon_from_delay( $exclusions ) {
		$exclusions[] = 'link-in-bio-report/v1/view';
		return $exclusions;
	}

	/** Runs table and settings upgrades, and makes sure the next report is scheduled. */
	public function maybe_upgrade() {
		if ( get_option( 'link_in_bio_report_db_version' ) !== self::DB_VERSION ) {
			$this->create_table();
			// Only mark the upgrade done once the new column is there; otherwise try again next load.
			if ( $this->has_source_column() ) {
				update_option( 'link_in_bio_report_db_version', self::DB_VERSION );
			}
		}
		if ( get_option( 'link_in_bio_report_settings_version' ) !== self::SETTINGS_VERSION ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$s      = $this->get_settings();
			// 1.x knew the links page only by its path; find the page it points at.
			if ( empty( $s['links_page_id'] ) && '' !== trim( $s['links_path'], '/' ) ) {
				$page               = get_page_by_path( trim( $s['links_path'], '/' ), OBJECT, 'page' );
				$s['links_page_id'] = $page ? (int) $page->ID : 0;
			}
			// 2.0 had one links page; 2.1 keeps a list, with that page first.
			if ( empty( $s['links_page_ids'] ) && ! empty( $s['links_page_id'] ) ) {
				$s['links_page_ids'] = array( (int) $s['links_page_id'] );
			}
			// Before 2.2 every report ended with "Sent automatically by Razorfrog."; sites that had
			// that line (or the show_footer switch on) keep it as their footer text.
			if ( ! array_key_exists( 'footer_text', $stored ) && ( ! array_key_exists( 'show_footer', $stored ) || ! empty( $stored['show_footer'] ) ) ) {
				$s['footer_text'] = 'Sent automatically by Razorfrog.';
			}
			unset( $s['show_footer'] );
			// 2.2.1 can show links pages without the theme's header and footer. Sites updating
			// keep their pages as they are; new installs get it on.
			if ( ! array_key_exists( 'own_page', $stored ) ) {
				$s['own_page'] = 0;
			}
			update_option( self::OPTION, $s );
			update_option( 'link_in_bio_report_settings_version', self::SETTINGS_VERSION );
			// Before 2.2 the report was a recurring weekly event; 2.2 schedules each report on its own.
			$this->schedule_next();
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$this->schedule_next();
		}
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/* ---------------------------------------------------------------------
	 * Activation / deactivation
	 * ------------------------------------------------------------------- */

	/** Creates the table, seeds the settings and schedules the first report. */
	public static function activate() {
		$self = new self();
		$self->create_table();
		update_option( 'link_in_bio_report_db_version', self::DB_VERSION );

		// Seed default settings if none exist.
		if ( ! get_option( self::OPTION ) ) {
			$page = get_page_by_path( 'links', OBJECT, 'page' );
			update_option( 'link_in_bio_report_settings_version', self::SETTINGS_VERSION );
			update_option(
				self::OPTION,
				array_merge(
					$self->default_settings(),
					array(
						'links_page_id'  => $page ? (int) $page->ID : 0,
						'links_page_ids' => $page ? array( (int) $page->ID ) : array(),
					)
				)
			);
		}

		$self->add_rewrite();
		flush_rewrite_rules();
		$self->schedule_next();
		set_transient( 'link_in_bio_report_activated', 1, 5 * MINUTE_IN_SECONDS );
	}

	/** Once, right after activation: points to the settings screen. */
	public function activation_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_transient( 'link_in_bio_report_activated' ) ) {
			return;
		}
		delete_transient( 'link_in_bio_report_activated' );
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_link-in-bio-report' === $screen->id ) {
			return;
		}
		printf(
			'<div class="notice notice-success is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Link in Bio Report is on.', 'link-in-bio-report' ),
			esc_url( admin_url( 'options-general.php?page=link-in-bio-report' ) ),
			esc_html__( 'Set up your links page', 'link-in-bio-report' )
		);
	}

	/** Stops the reports. The logged data stays until the plugin is deleted. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		flush_rewrite_rules();
	}

	/**
	 * Whether the clicks table has the source column (added in 2.3).
	 *
	 * @return bool
	 */
	private function has_source_column() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Checking the plugin's own table during an upgrade.
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $this->table ) );
		return in_array( 'source', (array) $columns, true );
	}

	/** Creates or updates the clicks table. */
	private function create_table() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$this->table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(10) NOT NULL DEFAULT 'click',
			slug VARCHAR(191) NOT NULL DEFAULT '',
			visitor CHAR(16) NOT NULL DEFAULT '',
			source VARCHAR(20) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY type_time (event_type, created_at),
			KEY slug_time (slug, created_at),
			KEY visitor_time (visitor, created_at)
		) $charset;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/* ---------------------------------------------------------------------
	 * Rewrite rules + request handling
	 * ------------------------------------------------------------------- */

	/** Adds the /go/{slug} rewrite rule. */
	public function add_rewrite() {
		add_rewrite_rule( '^go/([^/]+)/?$', 'index.php?link_in_bio_report_go=$matches[1]', 'top' );
	}

	/**
	 * Registers the link_in_bio_report_go query var.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public function add_query_var( $vars ) {
		$vars[] = 'link_in_bio_report_go';
		return $vars;
	}

	/** A /go/{slug} redirect link was hit. (Pageviews are logged by the beacon, so they survive page caching.) */
	public function handle_request() {
		$slug = get_query_var( 'link_in_bio_report_go' );
		// Anyone can send ?link_in_bio_report_go[]=x, so check it's text. "0" is a valid slug.
		if ( is_string( $slug ) && '' !== $slug ) {
			$this->handle_go( sanitize_title( $slug ) );
		}
	}

	/**
	 * Logs the tap and redirects to the link's destination.
	 *
	 * @param string $slug Link slug.
	 */
	private function handle_go( $slug ) {
		// Never let a CDN/page cache store the redirect itself.
		nocache_headers();

		$links = $this->parse_links();
		if ( ! isset( $links[ $slug ] ) ) {
			// Unknown slug: don't log, send them home rather than 404 into a redirect.
			wp_safe_redirect( home_url( '/' ), 302 );
			exit;
		}

		// Browser prefetch/prerender (speculation rules, instant.page, WP Rocket
		// "preload links", etc.). Answer with a non-2xx so the browser discards
		// the prefetch and makes a real request if the visitor actually taps.
		if ( $this->is_prefetch() ) {
			status_header( 403 );
			exit;
		}

		// Only count taps that came from our own site (the links page). Crawlers
		// and link scanners that fetch /go/ URLs directly send no Referer. Extra links are
		// made for emails and QR codes, which send none either, so those count from anywhere.
		$extra = isset( $this->parse_manual_links( $this->get_settings() )[ $slug ] );
		if ( ! $this->is_bot() && ( $extra || $this->is_from_site() ) && ! current_user_can( 'edit_posts' ) ) {
			$this->log( 'click', $slug, MINUTE_IN_SECONDS, $this->click_source(), self::CLICK_LIMIT_PER_HOUR );
		}

		// wp_redirect() drops | ' and $ from an address, so send them as codes.
		$url = strtr(
			esc_url_raw( $links[ $slug ]['url'] ),
			array(
				'|' => '%7C',
				"'" => '%27',
				'$' => '%24',
			)
		);
		// These are outbound links, so the destination is usually another site.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Off-site destinations set by an admin on the links page.
		wp_redirect( $url, 302 );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Cache-proof pageview beacon
	 * ------------------------------------------------------------------- */

	/** Registers the visit beacon endpoint. */
	public function register_rest() {
		register_rest_route(
			'link-in-bio-report/v1',
			'/view',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => '__return_true', // Public on purpose: every visitor's browser calls it.
				'callback'            => array( $this, 'rest_view' ),
			)
		);
	}

	/**
	 * Logs one pageview. Called by the beacon, so it runs on every (cached) load.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function rest_view( $request ) {
		nocache_headers();
		if ( ! $this->is_bot() ) {
			$ids     = $this->page_ids();
			$page    = $request->get_param( 'page' );
			$page_id = is_scalar( $page ) ? absint( $page ) : 0;
			if ( ! $ids || null === $page ) {
				// Cached copies from 2.0 send no page: count them for the main (first) page.
				$page_id = $ids ? $ids[0] : 0;
			} elseif ( ! in_array( $page_id, $ids, true ) ) {
				$page_id = -1; // A cached copy of a page that's no longer a links page.
			}
			if ( $page_id >= 0 ) {
				// A refresh or back-button return within 30 min counts as one visit.
				$this->log( 'view', $this->view_key( $page_id ), 30 * MINUTE_IN_SECONDS, $this->normalize_source( $this->string_param( $request, 'from' ), $this->string_param( $request, 'ref' ) ), self::VIEW_LIMIT_PER_HOUR );
			}
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * A request parameter as a string ('' when it's missing or not a string).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter.
	 * @return string
	 */
	private function string_param( $request, $name ) {
		$value = $request->get_param( $name );
		return is_string( $value ) ? $value : '';
	}

	/** Prints the beacon on the links pages only. Baked into the cached HTML, it fires in the browser. */
	public function print_beacon() {
		$page_id = $this->is_links_page();
		if ( ! $page_id || is_preview() || current_user_can( 'edit_posts' ) ) {
			return; // Only real visitors to a published links page.
		}
		$url     = add_query_arg( 'page', $page_id, rest_url( 'link-in-bio-report/v1/view' ) );
		// Where the visit came from: the bio address's ?from= (or a utm_source the app added), else
		// the referring site. It goes with the visit, and onto the page's /go/ links so taps carry it too.
		$js = '(function(){var u=' . wp_json_encode( esc_url_raw( $url ) ) . ',q,f="",r="";'
			. "try{q=new URLSearchParams(location.search);f=(q.get('from')||q.get('utm_source')||'').slice(0,40);}catch(e){}"
			. "try{if(document.referrer){r=new URL(document.referrer).hostname;if(r===location.hostname){r='';}}}catch(e){}"
			. "u+='&from='+encodeURIComponent(f)+'&ref='+encodeURIComponent(r);"
			. "var s=f||r;try{if(s){document.querySelectorAll('a[href*=\"/go/\"],a[href*=\"link_in_bio_report_go=\"]').forEach(function(a){try{var l=new URL(a.href);"
			. 'if(l.hostname===location.hostname&&(l.searchParams.has("link_in_bio_report_go")||' . wp_json_encode( $this->go_paths() ) . '.some(function(p){return l.pathname.indexOf(p)===0;}))){l.searchParams.set("from",s);a.href=l.toString();}}catch(e){}});}}catch(e){}'
			. 'try{if(navigator.sendBeacon){navigator.sendBeacon(u);}'
			. "else{fetch(u,{method:'POST',keepalive:true,credentials:'same-origin'});}}catch(e){}})();";
		// The data attributes keep caching and optimization plugins from delaying or merging it.
		wp_print_inline_script_tag(
			$js,
			array(
				'id'                => 'link-in-bio-report-beacon',
				'data-no-optimize'  => '1',
				'data-no-defer'     => '1',
				'data-no-minify'    => '1',
				'data-cfasync'      => 'false',
				'nowprocket'        => true,
			)
		);
	}

	/**
	 * Logs an event. If the same visitor logged the same event+slug within
	 * $dedupe seconds, skip it (double taps, refreshes, back-button returns).
	 *
	 * @param string $type   'click' or 'view'.
	 * @param string $slug   Link slug, or the page path for a view.
	 * @param int    $dedupe Seconds.
	 * @param string $source Where the visit came from (see normalize_source()), or ''.
	 * @param int    $limit  Most events of this type to count per IP address per hour (0 for no limit).
	 */
	private function log( $type, $slug, $dedupe = 0, $source = '', $limit = 0 ) {
		global $wpdb;
		$visitor = $this->visitor_id();

		if ( $dedupe > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; must see the latest rows.
			$recent = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE visitor = %s AND event_type = %s AND slug = %s AND created_at >= %s LIMIT 1',
					$this->table,
					$visitor,
					$type,
					$slug,
					wp_date( 'Y-m-d H:i:s', time() - $dedupe )
				)
			);
			if ( $recent ) {
				return;
			}
		}
		// After the dedupe, so refreshes don't use up the limit.
		if ( $limit > 0 && ! $this->under_limit( $type, $limit ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
		$wpdb->insert(
			$this->table,
			array(
				'event_type' => $type,
				'slug'       => $slug,
				'visitor'    => $visitor,
				'source'     => substr( (string) $source, 0, 20 ),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * The visitor's IP address, used only to build hashed keys; never stored.
	 *
	 * Only REMOTE_ADDR is trusted: proxy headers like CF-Connecting-IP or X-Forwarded-For can be
	 * sent by anyone. Behind Cloudflare or another proxy, the web server should restore the real
	 * address into REMOTE_ADDR (most hosts do); a site that can't can supply the address it trusts
	 * with the `link_in_bio_report_client_ip` filter. An IPv6 address is cut to its network.
	 *
	 * @return string
	 */
	private function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';

		/**
		 * Filters the visitor IP used for the visit rate limit and the anonymous visitor key.
		 *
		 * @param string $ip The REMOTE_ADDR address, or '' when it isn't a valid IP.
		 */
		$filtered = apply_filters( 'link_in_bio_report_client_ip', $ip );
		return $this->ip_network( is_string( $filtered ) && filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $ip );
	}

	/**
	 * An IPv6 address's network (its first half, /64); an IPv4 address as it is. Phones and computers
	 * change the second half often, and Safari can send a visit's beacon and the taps after it from
	 * different ones, which would count one person as two.
	 *
	 * @param string $ip A valid IP address, or ''.
	 * @return string
	 */
	private function ip_network( $ip ) {
		if ( false === strpos( $ip, ':' ) ) {
			return $ip;
		}
		$bytes = inet_pton( $ip );
		if ( 0 === strpos( $bytes, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return inet_ntop( substr( $bytes, 12 ) ); // An IPv4 address written as IPv6 (::ffff:192.0.2.1).
		}
		return inet_ntop( substr( $bytes, 0, 8 ) . str_repeat( "\0", 8 ) );
	}

	/**
	 * Turns a bio address's ?from= value (or utm_source) and a referring host into one source key:
	 * "instagram", "tiktok" and so on, "web" for any other site, or "" when there's no sign of one.
	 *
	 * @param string $from     The from= or utm_source value.
	 * @param string $referrer The referring host (or URL).
	 * @return string
	 */
	public function normalize_source( $from, $referrer = '' ) {
		$from = strtolower( trim( sanitize_text_field( $from ) ) );
		if ( '' !== $from ) {
			if ( false !== strpos( $from, '.' ) ) {
				// A host: the beacon passes on the referring site this way, or someone put a domain in from=.
				$host = false !== strpos( $from, '/' ) ? (string) wp_parse_url( $from, PHP_URL_HOST ) : $from;
				if ( '' === $host || $this->same_host( 'https://' . $host . '/' ) ) {
					return '';
				}
				$known = $this->source_for_host( $host );
				return '' !== $known ? $known : 'web';
			} else {
				$from = substr( sanitize_key( $from ), 0, 20 );
				$from = isset( self::SOURCE_ALIASES[ $from ] ) ? self::SOURCE_ALIASES[ $from ] : $from;
			}
			if ( '' !== $from ) {
				return $from;
			}
		}
		$referrer = strtolower( trim( sanitize_text_field( $referrer ) ) );
		if ( '' === $referrer ) {
			return '';
		}
		$host = false !== strpos( $referrer, '/' ) ? (string) wp_parse_url( $referrer, PHP_URL_HOST ) : $referrer;
		if ( '' === $host || $this->same_host( 'https://' . $host . '/' ) ) {
			return '';
		}
		$known = $this->source_for_host( $host );
		return '' !== $known ? $known : 'web';
	}

	/**
	 * The source key for a host (l.instagram.com is "instagram"), or "" when it isn't a known one.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	private function source_for_host( $host ) {
		$host = preg_replace( '/^www\./', '', strtolower( (string) $host ) );
		foreach ( self::SOURCE_HOSTS as $key => $domains ) {
			foreach ( $domains as $domain ) {
				if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
					return $key;
				}
			}
		}
		// Google search on country domains (google.de, google.co.uk).
		return preg_match( '/(^|\.)google\.[a-z.]+$/', $host ) ? 'google' : '';
	}

	/**
	 * Where a tap on a /go/ link came from: the from= the beacon added to the link, or else the
	 * from= or utm_source on the links page address it was tapped on (the Referer), or else, for an
	 * Extra link, the other site it was tapped on.
	 *
	 * @return string
	 */
	private function click_source() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A public redirect link; the value is only matched to a known key.
		$from = isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		if ( '' === $from ) {
			$query = (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_QUERY );
			parse_str( $query, $args );
			foreach ( array( 'from', 'utm_source' ) as $key ) {
				if ( ! empty( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
					$from = $args[ $key ];
					break;
				}
			}
		}
		return $this->normalize_source( $from, (string) wp_get_raw_referer() );
	}

	/**
	 * A source key's name for the report: "Instagram", "TikTok", "Other websites".
	 *
	 * @param string $key Source key.
	 * @return string
	 */
	private function source_label( $key ) {
		$names = array(
			''          => __( 'Direct or unknown', 'link-in-bio-report' ),
			'web'       => __( 'Other websites', 'link-in-bio-report' ),
			'instagram' => 'Instagram',
			'tiktok'    => 'TikTok',
			'facebook'  => 'Facebook',
			'threads'   => 'Threads',
			'x'         => 'X',
			'linkedin'  => 'LinkedIn',
			'youtube'   => 'YouTube',
			'pinterest' => 'Pinterest',
			'snapchat'  => 'Snapchat',
			'google'    => 'Google',
		);
		return isset( $names[ $key ] ) ? $names[ $key ] : ucwords( str_replace( array( '-', '_' ), ' ', $key ) );
	}

	/**
	 * Per-IP cap on what's counted. Changing the user agent changes the visitor key,
	 * so the dedupe alone doesn't stop a flood from one address.
	 * The counter is a transient keyed by a hash of the IP and the clock hour, so no IP is
	 * stored and a steady trickle of visitors from a shared address never adds up to a block.
	 *
	 * @param string $type  'click' or 'view'.
	 * @param int    $limit Most events per hour.
	 * @return bool
	 */
	private function under_limit( $type, $limit ) {
		$key   = 'link_in_bio_report_rl_' . substr( hash_hmac( 'sha256', $type . '|' . gmdate( 'YmdH' ) . '|' . $this->client_ip(), wp_salt( 'auth' ) ), 0, 16 );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Anonymous, salted visitor key (IP + user agent). Not reversible; no IP is stored.
	 *
	 * @return string
	 */
	private function visitor_id() {
		return substr( hash_hmac( 'sha256', $this->client_ip() . '|' . $this->user_agent(), wp_salt( 'auth' ) ), 0, 16 );
	}

	/**
	 * The request's user agent.
	 *
	 * @return string
	 */
	private function user_agent() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	}

	/* ---------------------------------------------------------------------
	 * The links pages: automatic /go/ links and no cookie banner
	 * ------------------------------------------------------------------- */

	/**
	 * With "own_page" on, a links page is shown with only its content: no theme header,
	 * footer or page title. The theme's styles still load through wp_head().
	 *
	 * @param string $template Template the theme chose.
	 * @return string
	 */
	public function own_page_template( $template ) {
		$s = $this->get_settings();
		if ( empty( $s['own_page'] ) || ! is_page() || ! $this->is_links_page() ) {
			return $template;
		}
		/**
		 * Filters whether a links page is shown without the theme's header and footer.
		 *
		 * @param bool $own_page Whether to use the plugin's own page template.
		 * @param int  $page_id  The links page.
		 */
		if ( ! apply_filters( 'link_in_bio_report_own_page', true, (int) get_queried_object_id() ) ) {
			return $template;
		}
		return __DIR__ . '/templates/links-page.php';
	}

	/**
	 * While a links page is being shown (published or previewed): its page ID. Otherwise 0.
	 *
	 * @return int
	 */
	private function is_links_page() {
		if ( is_admin() || is_feed() ) {
			return 0;
		}
		$ids = $this->page_ids();
		if ( $ids ) {
			foreach ( $ids as $id ) {
				if ( is_page( $id ) ) {
					return $id;
				}
			}
			return 0;
		}
		$s    = $this->get_settings();
		$path = trim( $s['links_path'], '/' );
		return ( '' !== $path && $this->current_path() === $path ) ? max( 1, (int) get_queried_object_id() ) : 0;
	}

	/**
	 * The links pages, in report order. The first is the main page.
	 *
	 * @return int[]
	 */
	private function page_ids() {
		$s   = $this->get_settings();
		$ids = is_array( $s['links_page_ids'] ) ? $s['links_page_ids'] : array();
		if ( ! $ids && ! empty( $s['links_page_id'] ) ) {
			$ids = array( $s['links_page_id'] );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * What a page's visits are logged under: "page:12". Before 2.3.1 it was the page's path, so
	 * a page that got a new address lost its earlier visits; the report still reads those rows.
	 *
	 * @param int $page_id Page ID, or 0 when no page is chosen.
	 * @return string
	 */
	private function view_key( $page_id ) {
		return $page_id ? 'page:' . (int) $page_id : $this->view_slug( 0 );
	}

	/**
	 * A page's title as plain text. get_the_title() turns apostrophes and dashes into entities
	 * like &#8217;, which would show as they are once escaped.
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	private function page_title( $page_id ) {
		return html_entity_decode( get_the_title( $page_id ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * A page's path, like "links" or "links-berkeley".
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	private function view_slug( $page_id ) {
		$uri = $page_id ? trim( (string) get_page_uri( $page_id ), '/' ) : '';
		if ( '' === $uri ) {
			$uri = trim( $this->get_settings()['links_path'], '/' );
		}
		return '' !== $uri ? $uri : 'links';
	}

	/**
	 * Start of the /go/ slugs for links on a page. The main (first) page has none, so
	 * its slugs stay as they were in 2.0; the others start with the page's path
	 * (/go/links-berkeley-order-to-go/), so two pages never share a slug.
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	private function slug_prefix( $page_id ) {
		$ids = $this->page_ids();
		if ( ! $ids || (int) $page_id === $ids[0] ) {
			return '';
		}
		return sanitize_title( str_replace( '/', '-', $this->view_slug( $page_id ) ) );
	}

	/**
	 * On a links page, every outbound button or link is pointed at /go/{slug}, so
	 * the page itself keeps its real URLs (anyone can edit it in the page builder)
	 * and new buttons are tracked with no setup. Links already on /go/ are left alone.
	 *
	 * @param string $html Post content.
	 * @return string
	 */
	public function filter_content( $html ) {
		$page_id = $this->is_links_page();
		if ( ! $page_id || ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$s = $this->get_settings();
		if ( empty( $s['auto_track'] ) ) {
			return $html;
		}
		$global_post = get_post();
		if ( $global_post && $this->page_ids() && (int) $global_post->ID !== $page_id ) {
			return $html; // Some other post's content shown on the page (a widget, a related post).
		}

		// A preview keeps its real links: saving them would change where the live page's buttons go.
		if ( $this->is_previewing( $page_id ) ) {
			return $html;
		}

		$found = array();
		$html  = $this->process_html( $html, $found, $page_id );
		$this->remember_auto_links( $found, $page_id );
		return $html;
	}

	/**
	 * Whether the page is shown as a draft, a preview or inside a page builder's editor, where
	 * its links may not be the published ones.
	 *
	 * @param int $page_id Page ID.
	 * @return bool
	 */
	private function is_previewing( $page_id ) {
		if ( is_preview() || is_customize_preview() ) {
			return true;
		}
		// Elementor, Divi and WPBakery's front-end editors.
		foreach ( array( 'elementor-preview', 'et_fb', 'vc_editable' ) as $arg ) {
			if ( isset( $_GET[ $arg ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only checks that it's there.
				return true;
			}
		}
		$status = get_post_status( $page_id );
		return $status && ! in_array( $status, array( 'publish', 'private' ), true );
	}

	/**
	 * Points each http(s) link in the page HTML at its /go/ address. Returns the new HTML (or the
	 * HTML as it was, when it can't be read); $found gets slug => label, url.
	 *
	 * @param string $html    Page HTML.
	 * @param array  $found   Filled with the links found.
	 * @param int    $page_id Page ID.
	 * @return string
	 */
	private function process_html( $html, &$found, $page_id ) {
		$section = '';
		$links   = array();
		$marked  = $this->mark_links( $html, $section, $links );
		if ( null === $marked || ! $links ) {
			return null === $marked ? $html : $marked;
		}
		// Slugs are given out once all the links are known, so one that's moved keeps its own.
		$swap = array();
		foreach ( $this->assign_slugs( $links, $page_id ) as $i => $slug ) {
			$swap[ $this->link_marker( $i ) ] = esc_url( $this->go_url( $slug ) );
			$found[ $slug ]                   = array(
				'label' => $links[ $i ]['label'],
				'url'   => $links[ $i ]['url'],
			);
		}
		return strtr( $marked, $swap );
	}

	/**
	 * Stands in for a link's /go/ address until its slug is known.
	 *
	 * @param int $i Position in the list of links.
	 * @return string
	 */
	private function link_marker( $i ) {
		return '%%link-in-bio-report-' . $i . '%%';
	}

	/**
	 * Walks the HTML in order, collecting its http(s) links and putting a marker in each one's href.
	 * h2/h3 headings set the section, so "Order to go" under San Francisco and under Oakland stay apart.
	 *
	 * @param string $html    HTML.
	 * @param string $section Nearest heading so far.
	 * @param array  $links   Gets label, url, base (slug) and host_base (see below) for each link.
	 * @return string|null Null when the HTML can't be read.
	 */
	private function mark_links( $html, &$section, &$links ) {
		return preg_replace_callback(
			'#<h([23])\b([^>]*)>(.*?)</h\1>|<a\b([^>]*)>(.*?)</a>#is',
			function ( $m ) use ( &$section, &$links ) {
				if ( '' !== $m[1] ) {
					$out = $m[0];
					if ( false !== stripos( $m[3], '<a' ) ) {
						// A linked heading: the heading's text is the link's label.
						$none  = '';
						$inner = $this->mark_links( $m[3], $none, $links );
						if ( null !== $inner ) {
							$out = substr_replace( $m[0], $inner, strlen( '<h2' . $m[2] . '>' ), strlen( $m[3] ) );
						}
					}
					$section = $this->clean_text( $m[3] );
					return $out;
				}
				$attrs = $m[4];
				if ( ! preg_match( '#(?<![\w-])href\s*=\s*(["\'])(.*?)\1#is', $attrs, $hm, PREG_OFFSET_CAPTURE ) ) {
					return $m[0];
				}
				$url = html_entity_decode( trim( $hm[2][0] ), ENT_QUOTES, 'UTF-8' );
				if ( ! preg_match( '#^https?://#i', $url ) ) {
					return $m[0]; // Same-page anchors, mailto:, tel:.
				}
				if ( $this->is_go_url( $url ) ) {
					return '<a' . $this->allow_referrer( $attrs ) . '>' . $m[5] . '</a>'; // Already tracked.
				}

				$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
				$label = $this->clean_text( $m[5] );
				if ( '' === $label && preg_match( '#(?<![\w-])aria-label\s*=\s*(["\'])(.*?)\1#is', $attrs, $am ) ) {
					$label = $this->clean_text( $am[2] );
				}
				// Before 2.3, a link with no text or aria-label was named after its host. 2.3 tries its
				// title and the image's alt text first, but a link already counted keeps its old slug.
				$by_host = '' === $label;
				foreach ( array( array( $attrs, 'title' ), array( $m[5], 'alt' ) ) as $try ) {
					if ( '' === $label && preg_match( '#(?<![\w-])' . $try[1] . '\s*=\s*(["\'])(.*?)\1#is', $try[0], $am ) ) {
						$label = $this->clean_text( $am[2] );
					}
				}
				if ( '' === $label ) {
					$label = $host;
				}

				// Slug from the plain words only: sanitize_title() would keep the "·" as %c2%b7.
				$base = $this->slug_base( $section, $label );
				if ( '' === $base ) {
					return $m[0];
				}
				$i       = count( $links );
				$links[] = array(
					'label'     => '' !== $section ? $section . ' · ' . $label : $label,
					'url'       => $url,
					'base'      => $base,
					'host_base' => $by_host ? $this->slug_base( $section, $host ) : '',
				);
				$attrs   = substr_replace( $attrs, 'href=' . $hm[1][0] . $this->link_marker( $i ) . $hm[1][0], $hm[0][1], strlen( $hm[0][0] ) );
				return '<a' . $this->allow_referrer( $attrs ) . '>' . $m[5] . '</a>';
			},
			$html
		);
	}

	/**
	 * A tap only counts when the browser says it came from this site, and rel="noreferrer" (which
	 * some editors add to links that open in a new tab) stops it saying so. Swaps it for
	 * referrerpolicy="same-origin", which tells this site but not the one the link goes to. (A server
	 * that adds its own Referrer-Policy header to the redirect overrides that; with the usual
	 * strict-origin-when-cross-origin, the other site sees this site's address but not the page's.)
	 *
	 * @param string $attrs The <a> tag's attributes.
	 * @return string
	 */
	private function allow_referrer( $attrs ) {
		$changed = false;
		if ( preg_match( '#(?<![\w-])rel\s*=\s*(["\'])(.*?)\1#is', $attrs, $m, PREG_OFFSET_CAPTURE ) ) {
			$rel  = preg_split( '/\s+/', strtolower( trim( $m[2][0] ) ) );
			$keep = array_diff( $rel, array( 'noreferrer' ) );
			if ( count( $keep ) !== count( $rel ) ) {
				$keep[]  = 'noopener'; // noreferrer implied it.
				$attrs   = substr_replace( $attrs, 'rel="' . esc_attr( implode( ' ', array_unique( $keep ) ) ) . '"', $m[0][1], strlen( $m[0][0] ) );
				$changed = true;
			}
		}
		$without = preg_replace( '#\s*(?<![\w-])referrerpolicy\s*=\s*(["\']?)no-referrer\1(?=\s|/|$)#i', '', $attrs );
		if ( null !== $without && $without !== $attrs ) {
			$attrs   = $without;
			$changed = true;
		}
		if ( $changed && ! preg_match( '#(?<![\w-])referrerpolicy\s*=#i', $attrs ) ) {
			$attrs = ' referrerpolicy="same-origin"' . $attrs;
		}
		return $attrs;
	}

	/**
	 * Gives each link on a page its /go/ slug. A link that was counted before keeps the slug it had,
	 * and no slug is shared with a different link on this page, another links page or the Extra
	 * links, so cached copies of a page and past clicks stay with the right link.
	 *
	 * @param array $links   From mark_links().
	 * @param int   $page_id Page ID.
	 * @return string[] Slugs, in the same order as the links.
	 */
	private function assign_slugs( $links, $page_id ) {
		$saved  = get_option( self::AUTO_OPTION, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$manual = $this->parse_manual_links( $this->get_settings() );
		$ids    = $this->page_ids();
		$prefix = $this->slug_prefix( $page_id );
		$urls   = array_flip( wp_list_pluck( $links, 'url' ) );
		$taken  = array(); // Slug => url.
		$slugs  = array();
		// Links found before 2.1 have no page: the main page.
		$owner = function ( $link ) use ( $ids ) {
			return ! empty( $link['page'] ) ? (int) $link['page'] : ( $ids ? $ids[0] : 0 );
		};
		$free = function ( $slug, $url ) use ( &$taken, $manual ) {
			return ( ! isset( $taken[ $slug ] ) || $taken[ $slug ] === $url ) && ( ! isset( $manual[ $slug ] ) || $manual[ $slug ]['url'] === $url );
		};

		// First, links that already have a slug: the same address and label on the same page.
		foreach ( $links as $i => $link ) {
			$best  = null;
			$base  = $this->prefixed( $prefix, $link['base'] );
			$hosts = '' !== $link['host_base'] ? '/^' . preg_quote( $this->prefixed( $prefix, $link['host_base'] ), '/' ) . '(-\d+)?$/' : '';
			foreach ( $saved as $slug => $old ) {
				$slug = (string) $slug; // PHP turns a key like "2026" into a number.
				if ( $old['url'] !== $link['url'] || $owner( $old ) !== (int) $page_id || ! $free( $slug, $link['url'] ) ) {
					continue;
				}
				if ( $old['label'] !== $link['label'] && ( '' === $hosts || ! preg_match( $hosts, $slug ) ) ) {
					continue;
				}
				if ( sanitize_title( $slug ) !== $slug ) {
					continue; // Cut in the middle of a letter before 2.3.1, so its address never worked.
				}
				// Several: the one seen last, then the plain one.
				$rank = $old['seen'] . ( $slug === $base ? '1' : '0' );
				if ( null === $best || strcmp( $rank, $best[1] ) > 0 ) {
					$best = array( $slug, $rank );
				}
			}
			if ( $best ) {
				$slugs[ $i ]         = $best[0];
				$taken[ $best[0] ] = $link['url'];
			}
		}

		// Then the rest get the first free one: order-online, order-online-2 and so on.
		foreach ( $links as $i => $link ) {
			if ( isset( $slugs[ $i ] ) ) {
				continue;
			}
			$base = $this->prefixed( $prefix, $link['base'] );
			for ( $n = 1; ; $n++ ) {
				$slug = 1 === $n ? $base : $base . '-' . $n;
				if ( ! $free( $slug, $link['url'] ) ) {
					continue;
				}
				if ( isset( $taken[ $slug ] ) || ! isset( $saved[ $slug ] ) ) {
					break;
				}
				$old  = $saved[ $slug ];
				$mine = $owner( $old ) === (int) $page_id;
				if ( $old['url'] === $link['url'] && ( $mine || ! in_array( $owner( $old ), $ids, true ) ) ) {
					break;
				}
				// This page's own slug, and its old address is gone from the page: the button was given a new one.
				if ( $mine && ! isset( $urls[ $old['url'] ] ) ) {
					break;
				}
			}
			$slugs[ $i ]    = $slug;
			$taken[ $slug ] = $link['url'];
		}
		ksort( $slugs );
		return $slugs;
	}

	/**
	 * A link's section and label in plain words, for its /go/ slug.
	 *
	 * @param string $section Nearest heading.
	 * @param string $label   Link label.
	 * @return string '' when there are no usable words.
	 */
	private function slug_base( $section, $label ) {
		return $this->cut_slug( sanitize_title( remove_accents( $section . ' ' . $label ) ), 60 );
	}

	/**
	 * A slug with the page's prefix in front.
	 *
	 * @param string $prefix Slug prefix for the page, or ''.
	 * @param string $base   Slug.
	 * @return string
	 */
	private function prefixed( $prefix, $base ) {
		return '' !== $prefix ? $this->cut_slug( $prefix . '-' . $base, 90 ) : $base;
	}

	/**
	 * Shortens a slug. WordPress writes non-Latin letters as %d0%b7, so a plain cut can land in
	 * the middle of one and leave an address that doesn't work.
	 *
	 * @param string $slug Slug.
	 * @param int    $max  Most characters.
	 * @return string
	 */
	private function cut_slug( $slug, $max ) {
		if ( strlen( $slug ) > $max ) {
			$slug = preg_replace( '/%[0-9a-f]?$/', '', substr( $slug, 0, $max ) );
			while ( preg_match( '/(?:%[0-9a-f]{2})+$/', $slug, $m ) && ! preg_match( '//u', rawurldecode( $m[0] ) ) ) {
				$slug = substr( $slug, 0, -3 );
			}
		}
		return trim( $slug, '-' );
	}

	/**
	 * Stores the links found on a page. Old ones are kept so cached copies of the page still redirect.
	 *
	 * @param array $found   Slug => label, url.
	 * @param int   $page_id Page ID.
	 */
	private function remember_auto_links( $found, $page_id ) {
		if ( empty( $found ) ) {
			return;
		}
		$saved   = get_option( self::AUTO_OPTION, array() );
		$saved   = is_array( $saved ) ? $saved : array();
		$changed = false;
		$today   = current_time( 'Y-m-d' );
		foreach ( $found as $slug => $link ) {
			$new = array(
				'label' => $link['label'],
				'url'   => $link['url'],
				'seen'  => $today,
				'page'  => (int) $page_id,
			);
			if ( ! isset( $saved[ $slug ] ) || $saved[ $slug ] !== $new ) {
				$saved[ $slug ] = $new;
				$changed        = true;
			}
		}
		if ( $changed ) {
			update_option( self::AUTO_OPTION, $saved, false );
		}
	}

	/**
	 * When a published links page is saved, finds its links right away, so the Tracked
	 * links table is filled before anyone views the page.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public function scan_on_save( $post_id, $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( in_array( (int) $post_id, $this->page_ids(), true ) ) {
			$this->scan_page( (int) $post_id );
		}
	}

	/**
	 * Renders a published links page's content and stores the links on it.
	 *
	 * @param int $page_id Page ID.
	 */
	private function scan_page( $page_id ) {
		$s    = $this->get_settings();
		$page = get_post( $page_id );
		if ( empty( $s['auto_track'] ) || ! $page || 'publish' !== $page->post_status ) {
			return;
		}

		$this->load_builder_shortcodes();
		global $post;
		$previous = $post;
		$post     = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below; shortcodes and blocks read it while rendering.
		setup_postdata( $page );
		try {
			$html = (string) apply_filters( 'the_content', $page->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		} catch ( Throwable $e ) {
			$html = '';
		}
		$post = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Putting it back.
		if ( $previous instanceof WP_Post ) {
			setup_postdata( $previous );
		}

		$found = array();
		$this->process_html( $html, $found, $page_id );
		$this->remember_auto_links( $found, $page_id );
	}

	/**
	 * Page builders that only register their shortcodes on the front end (WPBakery, Divi) are loaded
	 * here, so a links page saved from the editor is scanned the same way it's shown to visitors.
	 */
	private function load_builder_shortcodes() {
		try {
			$this->load_builders();
		} catch ( Throwable $e ) {
			return; // The page is still saved; its links are found on the first visit instead.
		}
		/**
		 * Fires before a links page is rendered to find its links, for loading other builders' shortcodes.
		 */
		do_action( 'link_in_bio_report_before_scan' );
	}

	/** Loads WPBakery's and Divi's shortcodes when they aren't loaded yet. */
	private function load_builders() {
		if ( class_exists( 'WPBMap' ) && method_exists( 'WPBMap', 'addAllMappedShortcodes' ) && ! shortcode_exists( 'vc_row' ) ) {
			WPBMap::addAllMappedShortcodes();
		}
		if ( function_exists( 'et_builder_add_main_elements' ) && function_exists( 'et_builder_should_load_framework' ) && ! did_action( 'et_builder_ready' ) && et_builder_should_load_framework() ) {
			if ( function_exists( 'et_builder_init_global_settings' ) ) {
				et_builder_init_global_settings();
			}
			et_builder_add_main_elements();
		}
	}

	/** Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide). */
	public function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Link in Bio Report counts visits to the links pages and taps on their links. It sets no cookies and sends nothing to outside services.', 'link-in-bio-report' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'link-in-bio-report' ) . ' </strong>'
			. esc_html__( 'When you visit our links page or tap a link on it, we record the page or link, the time and, when known, the app or website you came from (such as Instagram), with an anonymous visitor code. The code is a one-way, salted hash of your IP address and browser details, so it can’t be turned back into either; your IP address itself is never stored. This lets us count how many different people visited without using cookies. These records stay on our website, are used only for our own visit and tap counts, and are deleted after two years.', 'link-in-bio-report' )
			. '</p>';
		wp_add_privacy_policy_content( 'Link in Bio Report', wp_kses_post( $text ) );
	}

	/**
	 * How many buttons or links on a page still point at "#", as each editor saves them. Block
	 * buttons are counted by their HTML (href="#"), and social icons by their settings, since they
	 * save no HTML; WPBakery, Divi and Elementor keep links in their own formats.
	 *
	 * @param int $page_id Page ID.
	 * @return int
	 */
	private function placeholder_count( $page_id ) {
		$elementor = get_post_meta( $page_id, '_elementor_data', true );
		if ( is_string( $elementor ) && '' !== $elementor && 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true ) ) {
			return (int) preg_match_all( '/"url":"#"/', $elementor ); // Elementor's own data; post_content is only a copy.
		}
		$content = (string) get_post_field( 'post_content', $page_id );
		$count   = (int) preg_match_all( '/href="#"/', $content ); // Block buttons and plain HTML.
		$count  += (int) preg_match_all( '/<!-- wp:(?:social-link|navigation-link)\b[^>]*"url":"#"/', $content ); // Blocks without saved HTML.
		$count  += (int) preg_match_all( '/(?<![\w-])link="url:%23\|/', $content ); // WPBakery.
		$count  += (int) preg_match_all( '/(?<![\w-])(?:button_url|url|link_option_url)="#"/', $content ); // Divi.
		return $count;
	}

	/**
	 * Whether a URL is already one of this site's /go/ links.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_go_url( $url ) {
		if ( ! $this->same_host( $url ) ) {
			return false;
		}
		foreach ( $this->go_paths() as $path ) {
			if ( 0 === strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), $path ) ) {
				return true;
			}
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return isset( $args['link_in_bio_report_go'] );
	}

	/**
	 * Where /go/ links live on this site, including a site in a subfolder.
	 *
	 * @return string[] Paths.
	 */
	private function go_paths() {
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		return array( $home . '/go/', $home . '/index.php/go/' );
	}

	/**
	 * A link's tracked address: /go/{slug}/, or a query string when the site's permalinks are
	 * set to Plain (and /index.php/go/{slug}/ when they start with index.php).
	 *
	 * @param string $slug Link slug.
	 * @return string
	 */
	private function go_url( $slug ) {
		$structure = (string) get_option( 'permalink_structure' );
		if ( '' === $structure ) {
			return add_query_arg( 'link_in_bio_report_go', $slug, home_url( '/' ) );
		}
		return home_url( ( 0 === strpos( $structure, '/index.php/' ) ? '/index.php/go/' : '/go/' ) . $slug . '/' );
	}

	/**
	 * Whether a URL is on this site (www. or not).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function same_host( $url ) {
		$host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		$site = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		return '' !== $host && $host === $site;
	}

	/**
	 * Plain text from a bit of HTML, whitespace squeezed.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function clean_text( $html ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Hides the cookie consent banner on the links pages. The pages set no cookies of
	 * their own (this plugin's counting is cookieless), and scripts that wait for
	 * consent simply stay off there, as they do before anyone clicks Accept.
	 *
	 * Each consent plugin is handled by a callback from the
	 * `link_in_bio_report_consent_handlers` filter; GDPR Cookie Compliance is built in.
	 */
	public function maybe_hide_cookie_banner() {
		$page_id = $this->is_links_page();
		if ( ! $page_id ) {
			return;
		}
		$s = $this->get_settings();

		/**
		 * Whether to hide the cookie banner on this links page.
		 *
		 * @param bool $hide    The "Hide the cookie banner" setting.
		 * @param int  $page_id The links page being shown.
		 */
		if ( ! apply_filters( 'link_in_bio_report_hide_cookie_banner', ! empty( $s['hide_cookie_banner'] ), $page_id ) ) {
			return;
		}

		/**
		 * Callbacks that hide a consent plugin's banner, keyed by a name of your choice.
		 * Each runs on the `wp` action of a links page and gets the page ID. Add one
		 * for another consent plugin, or unset 'gdpr-cookie-compliance'.
		 *
		 * @param callable[] $handlers Name => callback.
		 * @param int        $page_id  The links page being shown.
		 */
		$handlers = apply_filters(
			'link_in_bio_report_consent_handlers',
			array( 'gdpr-cookie-compliance' => array( $this, 'hide_gdpr_cookie_compliance' ) ),
			$page_id
		);
		foreach ( (array) $handlers as $handler ) {
			if ( is_callable( $handler ) ) {
				call_user_func( $handler, $page_id );
			}
		}
	}

	/**
	 * Whether a consent plugin the cookie banner setting works with is active:
	 * GDPR Cookie Compliance, or one added with the `link_in_bio_report_consent_handlers` filter.
	 *
	 * @return bool
	 */
	private function has_consent_plugin() {
		if ( defined( 'MOOVE_GDPR_VERSION' ) || function_exists( 'gdpr_cookie_is_accepted' ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'gdpr-cookie-compliance/gdpr-cookie-compliance.php' ) || has_filter( 'link_in_bio_report_consent_handlers' );
	}

	/** GDPR Cookie Compliance (Moove): no banner, settings popup or script. */
	public function hide_gdpr_cookie_compliance() {
		add_filter( 'gdpr_template_html_load', '__return_false', 99 );
		add_action(
			'wp_enqueue_scripts',
			function () {
				wp_dequeue_script( 'moove_gdpr_frontend' );
				wp_dequeue_style( 'moove_gdpr_frontend' );
			},
			1001
		);
	}

	/* ---------------------------------------------------------------------
	 * Schedule
	 * ------------------------------------------------------------------- */

	/**
	 * Cron callback: sends the report, then schedules the next one. A report that can't be sent
	 * is tried again after 1, 4 and 12 hours; if it still fails, the next one covers its days too.
	 */
	public function run_scheduled_report() {
		$window = $this->report_window( true );
		$state  = $this->state();
		$same   = $state['frequency'] === $window['frequency'];
		if ( $same && $state['end'] >= $window['end_time'] ) {
			$this->schedule_next(); // This period was already sent.
			return;
		}

		$done = array(
			'end'       => $window['end_time'],
			'frequency' => $window['frequency'],
			'tries'     => 0,
			'error'     => '',
			'failed_at' => 0,
		);
		// Nothing to report until a links page is published.
		if ( ! $this->published_page_ids() || $this->send_report( false, $window ) ) {
			$this->update_state( $done );
			$this->schedule_next();
			return;
		}

		$tries = $state['tries'] + 1;
		$this->update_state(
			array(
				// Where the next report has to start from, if there was none before this one.
				'end'       => $same && $state['end'] ? $state['end'] : $window['start_time'],
				'frequency' => $window['frequency'],
				'error'     => '' !== $this->mail_error ? $this->mail_error : __( 'No reason given.', 'link-in-bio-report' ),
				'failed_at' => time(),
			)
		);
		$hours = self::RETRY_HOURS;
		if ( isset( $hours[ $tries - 1 ] ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_schedule_single_event( time() + $hours[ $tries - 1 ] * HOUR_IN_SECONDS, self::CRON_HOOK );
			$this->update_state(
				array(
					'due'   => $state['due'],
					'tries' => $tries,
				)
			);
		} else {
			$this->schedule_next();
		}
	}

	/**
	 * The schedule's state (see STATE_OPTION).
	 *
	 * @return array
	 */
	private function state() {
		$state = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'due'       => 0,
				'end'       => 0,
				'frequency' => '',
				'tries'     => 0,
				'error'     => '',
				'failed_at' => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Changes part of the schedule's state.
	 *
	 * @param array $changes New values.
	 */
	private function update_state( $changes ) {
		update_option( self::STATE_OPTION, array_merge( $this->state(), $changes ), false );
	}

	/** On the Dashboard and the settings screen: the last scheduled report couldn't be sent. */
	public function report_failed_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'settings_page_link-in-bio-report' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = $this->state();
		if ( '' === $state['error'] ) {
			return;
		}
		$format = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
		$next   = wp_next_scheduled( self::CRON_HOOK );
		echo '<div class="notice notice-error"><p>';
		/* translators: %s: date and time. */
		echo esc_html( sprintf( __( 'Link in Bio Report couldn’t send its report on %s.', 'link-in-bio-report' ), wp_date( $format, $state['failed_at'] ) ) );
		if ( $next ) {
			/* translators: %s: date and time. */
			echo ' ' . esc_html( sprintf( __( 'It will try again on %s, and that report will include the missed days.', 'link-in-bio-report' ), wp_date( $format, $next ) ) );
		}
		/* translators: %s: the error from WordPress's mailer. */
		echo ' ' . esc_html( sprintf( __( 'WordPress said: %s', 'link-in-bio-report' ), $state['error'] ) );
		if ( 'dashboard' === $screen->id ) {
			echo ' <a href="' . esc_url( admin_url( 'options-general.php?page=link-in-bio-report' ) ) . '">' . esc_html__( 'Send a test report', 'link-in-bio-report' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * The links pages that are published, in report order.
	 *
	 * @return int[]
	 */
	private function published_page_ids() {
		return array_values(
			array_filter(
				$this->page_ids(),
				function ( $id ) {
					return 'publish' === get_post_status( $id );
				}
			)
		);
	}

	/** Replaces any scheduled report with one at the next send time from the settings. */
	private function schedule_next() {
		$next = $this->next_run();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( $next, self::CRON_HOOK );
		$this->update_state(
			array(
				'due'   => $next,
				'tries' => 0,
			)
		);
	}

	/**
	 * Next send time: the chosen weekday and hour, or the 1st of the month at that hour.
	 *
	 * @return int Unix timestamp.
	 */
	private function next_run() {
		$s    = $this->get_settings();
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$hour = (int) $s['send_hour'];
		if ( 'monthly' === $s['frequency'] ) {
			$next = $now->modify( 'first day of this month' )->setTime( $hour, 0 );
			if ( $next <= $now ) {
				$next = $now->modify( 'first day of next month' )->setTime( $hour, 0 );
			}
		} else {
			$days = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
			$next = $now->modify( 'this ' . $days[ (int) $s['weekday'] % 7 ] )->setTime( $hour, 0 );
			if ( $next <= $now ) {
				$next = $next->modify( '+1 week' );
			}
		}
		return $next->getTimestamp();
	}

	/**
	 * The period a report covers: 7 days, or the last calendar month. A scheduled report goes by
	 * the time it was due, not the time WP-Cron got to it, and starts where the last one ended if
	 * one in between was missed.
	 *
	 * @param bool $scheduled Whether this is the scheduled report (not a test).
	 * @return array start, end (site-time 'Y-m-d H:i:s', end not included), start_time, end_time
	 *               (timestamps), label, monthly, frequency.
	 */
	private function report_window( $scheduled = false ) {
		$monthly   = 'monthly' === $this->get_settings()['frequency'];
		$frequency = $monthly ? 'monthly' : 'weekly';
		$now       = new DateTimeImmutable( 'now', wp_timezone() );
		$last      = null;
		if ( $scheduled ) {
			$state = $this->state();
			if ( $state['end'] && $state['frequency'] === $frequency ) {
				$last = $now->setTimestamp( $state['end'] );
			}
		}
		if ( $monthly ) {
			$month = _x( 'F Y', 'monthly report period', 'link-in-bio-report' );
			$end   = $now->modify( 'first day of this month' )->setTime( 0, 0 );
			$start = $end->modify( '-1 month' );
			// Up to 3 months when earlier reports were missed.
			if ( $last && $last < $start ) {
				$start = max( $last->modify( 'first day of this month' )->setTime( 0, 0 ), $end->modify( '-3 months' ) );
			}
			$from  = wp_date( $month, $start->getTimestamp() );
			$to    = wp_date( $month, $end->modify( '-1 day' )->getTimestamp() );
			$label = $from === $to ? $to : $from . ' – ' . $to;
		} else {
			$end = $now->modify( '+1 minute' ); // A test includes taps logged in the last moments.
			if ( $scheduled ) {
				// Not stored yet for the first report after updating to 2.3.1: the latest send time.
				$due = $state['due'] ? $now->setTimestamp( $state['due'] ) : $now->setTimestamp( $this->next_run() )->modify( '-1 week' );
				$end = min( $due, $now );
				while ( $end->modify( '+1 week' ) <= $now ) {
					$end = $end->modify( '+1 week' );
				}
			}
			$start = $scheduled ? $end->modify( '-7 days' ) : $now->modify( '-7 days' );
			// Up to 5 weeks when earlier reports were missed.
			if ( $last && $last < $start ) {
				$start = max( $last, $end->modify( '-35 days' ) );
			}
			$label = sprintf(
				/* translators: 1: first day, 2: last day of the report period. */
				_x( '%1$s – %2$s', 'weekly report period', 'link-in-bio-report' ),
				wp_date( _x( 'M j', 'weekly report day', 'link-in-bio-report' ), $start->getTimestamp() ),
				wp_date( _x( 'M j', 'weekly report day', 'link-in-bio-report' ), $end->getTimestamp() )
			);
		}
		return array(
			'start'      => $start->format( 'Y-m-d H:i:s' ),
			'end'        => $end->format( 'Y-m-d H:i:s' ),
			'start_time' => $start->getTimestamp(),
			'end_time'   => $end->getTimestamp(),
			'label'      => $label,
			'monthly'    => $monthly,
			'frequency'  => $frequency,
		);
	}

	/* ---------------------------------------------------------------------
	 * The report
	 * ------------------------------------------------------------------- */

	/** Daily cron callback: deletes rows older than RETENTION_DAYS. */
	public function purge_old_rows() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE event_type IN ( 'click', 'view' ) AND created_at < %s", // Both types, so it can use the type_time index.
				$this->table,
				wp_date( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * The numbers for a report period, one section per links page (plus "Other links" when
	 * links outside the pages were tapped). Used by the email and the settings screen.
	 *
	 * @param string $start Site-time 'Y-m-d H:i:s'.
	 * @param string $end   Site-time 'Y-m-d H:i:s' (not included).
	 * @return array sections, totals (visitors, clicks, pages).
	 */
	private function report_data( $start, $end ) {
		global $wpdb;
		// Rows logged before v1.4 have no visitor key and include prefetches and
		// crawler hits, so they're left out (visitor <> '').
		$settings = $this->get_settings();

		// Clicks per slug and the visitors behind them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read once per report.
		$click_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT slug, visitor, source FROM %i WHERE event_type = 'click' AND visitor <> '' AND created_at >= %s AND created_at < %s",
				$this->table,
				$start,
				$end
			),
			ARRAY_A
		);
		// Visits per page slug and the visitors behind them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, read once per report.
		$view_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT slug, visitor, source FROM %i WHERE event_type = 'view' AND visitor <> '' AND created_at >= %s AND created_at < %s",
				$this->table,
				$start,
				$end
			),
			ARRAY_A
		);

		// Which page each link belongs to. Links found before 2.1 have no page: the main page.
		$ids       = array_values( array_filter( $this->page_ids(), 'get_post' ) ); // Not pages deleted since.
		$main      = $ids ? $ids[0] : 0;
		$auto      = get_option( self::AUTO_OPTION, array() );
		$auto      = is_array( $auto ) ? $auto : array();
		$current   = $this->parse_links( true );
		$all_links = $this->parse_links();
		$manual    = $this->parse_manual_links( $settings );
		// Extra (manual) links count under the main page, as in 2.0; unknown slugs go to "Other links".
		$page_of = function ( $slug ) use ( $auto, $manual, $ids, $main ) {
			if ( isset( $manual[ $slug ] ) ) {
				return $main;
			}
			if ( ! isset( $auto[ $slug ] ) ) {
				return 'other';
			}
			$p = isset( $auto[ $slug ]['page'] ) ? (int) $auto[ $slug ]['page'] : 0;
			if ( ! $p ) {
				return $main;
			}
			return in_array( $p, $ids, true ) ? $p : 'other'; // Its page is no longer a links page.
		};

		// One section per links page, in settings order, then "Other links" if any were clicked.
		$empty    = array(
			'counts'   => array(),
			'clickers' => array(),
			'views'    => 0,
			'visitors' => array(),
			'sources'  => array(), // Source => visitors (set), clicks.
		);
		$sections = array();
		foreach ( $ids ? $ids : array( 0 ) as $id ) {
			$sections[ $id ] = array_merge(
				$empty,
				array(
					'title' => $id ? $this->page_title( $id ) : __( 'Links page', 'link-in-bio-report' ),
					'url'   => $id ? get_permalink( $id ) : home_url( '/' . $this->view_slug( 0 ) . '/' ),
				)
			);
		}
		$sections['other'] = array_merge(
			$empty,
			array(
				'title' => __( 'Other links', 'link-in-bio-report' ),
				'url'   => '',
			)
		);

		// Every current link is counted, even at 0 clicks, so the email can say how many had none.
		foreach ( $current as $slug => $link ) {
			$p = $page_of( $slug );
			if ( 'other' !== $p ) {
				$sections[ $p ]['counts'][ $slug ] = 0;
			}
		}
		foreach ( $click_rows as $r ) {
			$p = $page_of( $r['slug'] );
			$sections[ $p ]['counts'][ $r['slug'] ]      = ( isset( $sections[ $p ]['counts'][ $r['slug'] ] ) ? $sections[ $p ]['counts'][ $r['slug'] ] : 0 ) + 1;
			$sections[ $p ]['clickers'][ $r['visitor'] ] = true;
			$src = (string) $r['source'];
			if ( ! isset( $sections[ $p ]['sources'][ $src ] ) ) {
				$sections[ $p ]['sources'][ $src ] = array(
					'visitors' => array(),
					'clicks'   => 0,
				);
			}
			++$sections[ $p ]['sources'][ $src ]['clicks'];
		}
		// Visits are logged as "page:12"; rows from before 2.3.1 have the page's path. A draft can have
		// the same path as a live page, so published pages come first.
		$published = $this->published_page_ids();
		$by_view   = array();
		foreach ( array_merge( array_intersect( $ids, $published ), array_diff( $ids, $published ) ) as $id ) {
			$by_view[ $this->view_key( $id ) ] = $id;
			$path = trim( (string) get_page_uri( $id ), '/' );
			if ( '' !== $path && ! isset( $by_view[ $path ] ) ) {
				$by_view[ $path ] = $id;
			}
		}
		if ( ! $ids ) {
			$by_view[ $this->view_key( 0 ) ] = 0;
		}
		$all_visitors = array();
		foreach ( $view_rows as $r ) {
			if ( ! isset( $by_view[ $r['slug'] ] ) ) {
				continue; // A page that's no longer in the list.
			}
			$key = $by_view[ $r['slug'] ];
			++$sections[ $key ]['views'];
			$sections[ $key ]['visitors'][ $r['visitor'] ] = true;
			$all_visitors[ $r['visitor'] ]                 = true;
			$src = (string) $r['source'];
			if ( ! isset( $sections[ $key ]['sources'][ $src ] ) ) {
				$sections[ $key ]['sources'][ $src ] = array(
					'visitors' => array(),
					'clicks'   => 0,
				);
			}
			$sections[ $key ]['sources'][ $src ]['visitors'][ $r['visitor'] ] = true;
		}

		// Shape each section for the email.
		$out = array();
		foreach ( $sections as $key => $sec ) {
			if ( 'other' === $key && empty( $sec['counts'] ) ) {
				continue;
			}
			// An unpublished page only gets a section if it was visited or tapped (or nothing is published yet).
			if ( $published && 'other' !== $key && ! in_array( $key, $published, true ) && ! $sec['views'] && ! array_sum( $sec['counts'] ) ) {
				continue;
			}
			$rows = array();
			$idle = 0;
			foreach ( $sec['counts'] as $slug => $c ) {
				if ( 0 === $c ) {
					++$idle; // Links with no clicks are left out of the table and counted in a line below it.
					continue;
				}
				$rows[] = array(
					'label'  => isset( $all_links[ $slug ] ) ? $all_links[ $slug ]['label'] : $slug,
					'clicks' => $c,
				);
			}
			usort(
				$rows,
				function ( $a, $b ) {
					return $b['clicks'] - $a['clicks'];
				}
			);
			// Sources, most visitors first. Only worth showing when at least one visit had a source.
			$sources = array();
			foreach ( $sec['sources'] as $src => $info ) {
				$sources[] = array(
					'key'      => (string) $src,
					'label'    => $this->source_label( (string) $src ),
					'visitors' => count( $info['visitors'] ),
					'clicks'   => $info['clicks'],
				);
			}
			usort(
				$sources,
				function ( $a, $b ) {
					if ( '' === $a['key'] || '' === $b['key'] ) {
						return '' === $a['key'] ? 1 : -1; // "Direct or unknown" last.
					}
					$diff = $b['visitors'] - $a['visitors'];
					return 0 !== $diff ? $diff : $b['clicks'] - $a['clicks'];
				}
			);
			if ( ! array_filter( wp_list_pluck( $sources, 'key' ) ) ) {
				$sources = array();
			}
			// Anyone can make up a from= value, so past the first 6 named sources the rest share a row.
			$named = array();
			$more  = null;
			$tail  = array();
			foreach ( $sources as $src ) {
				if ( '' === $src['key'] ) {
					$tail[] = $src;
				} elseif ( count( $named ) < 6 ) {
					$named[] = $src;
				} else {
					$more = $more ? $more : array(
						'key'      => 'more',
						'label'    => __( 'Other sources', 'link-in-bio-report' ),
						'visitors' => 0,
						'clicks'   => 0,
					);
					$more['visitors'] += $src['visitors'];
					$more['clicks']   += $src['clicks'];
				}
			}
			$sources = array_merge( $named, $more ? array( $more ) : array(), $tail );
			$out[] = array(
				'title'    => $sec['title'],
				'url'      => $sec['url'],
				'is_page'  => 'other' !== $key,
				'views'    => $sec['views'],
				'visitors' => count( $sec['visitors'] ),
				'tapped'   => count( array_intersect_key( $sec['visitors'], $sec['clickers'] ) ),
				'clicks'   => array_sum( $sec['counts'] ),
				'rows'     => $rows,
				'idle'     => $idle,
				'sources'  => $sources,
			);
		}

		return array(
			'sections' => $out,
			'totals'   => array(
				'visitors' => count( $all_visitors ),
				'clicks'   => count( $click_rows ),
				'pages'    => count( array_filter( wp_list_pluck( $out, 'is_page' ) ) ),
			),
		);
	}

	/**
	 * Builds and sends the report email. Also used by the "send test" button.
	 *
	 * @param bool       $is_test When true, the subject starts with [TEST].
	 * @param array|null $window  From report_window(). Leave out for the period ending now.
	 * @return bool wp_mail result.
	 */
	public function send_report( $is_test = false, $window = null ) {
		$settings   = $this->get_settings();
		$recipients = array_filter( array_map( 'trim', explode( ',', $this->recipient( $settings ) ) ) );
		if ( empty( $recipients ) ) {
			return false;
		}

		$window = $window ? $window : $this->report_window();
		$data   = $this->report_data( $window['start'], $window['end'] );
		$out    = $data['sections'];
		$totals = $data['totals'];

		// Decode entities so the subject line shows a plain apostrophe, not &#039;.
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$subject = sprintf(
			/* translators: 1: site name, 2: report period, like "Nov 11 – Nov 18" or "October 2026". */
			__( 'Link report for %1$s (%2$s)', 'link-in-bio-report' ),
			$site,
			$window['label']
		);
		if ( $is_test ) {
			$subject = '[' . __( 'TEST', 'link-in-bio-report' ) . '] ' . $subject;
		}

		$html     = $this->render_email( $site, $window, $out, $totals, $settings['footer_text'] );
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		// Blank: replies go to the site's admin email rather than the usual no-reply From address.
		$reply_to = sanitize_email( '' !== trim( (string) $settings['reply_to'] ) ? $settings['reply_to'] : get_option( 'admin_email' ) );
		if ( $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$from_name = trim( (string) $settings['from_name'] );
		$from_name = '' !== $from_name ? $from_name : $site;
		$set_from  = function () use ( $from_name ) {
			return $from_name;
		};
		$catch = function ( $error ) {
			$this->mail_error = is_wp_error( $error ) ? $error->get_error_message() : '';
		};
		add_filter( 'wp_mail_from_name', $set_from, 20 );
		add_action( 'wp_mail_failed', $catch );
		$sent = wp_mail( $recipients, $subject, $html, $headers );
		remove_action( 'wp_mail_failed', $catch );
		remove_filter( 'wp_mail_from_name', $set_from, 20 );
		return $sent;
	}

	/**
	 * The report email's HTML.
	 *
	 * @param string $site        Site name.
	 * @param array  $window      From report_window().
	 * @param array  $sections    One per links page (plus "Other links").
	 * @param array  $totals      visitors, clicks, pages.
	 * @param string $footer_text A line to end the email with (blank for none).
	 * @return string
	 */
	private function render_email( $site, $window, $sections, $totals, $footer_text ) {
		$multi = $totals['pages'] > 1;
		$td    = 'padding:8px 0;border-bottom:1px solid #f0f2f4;';

		ob_start();
		?>
		<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;max-width:520px;margin:0 auto;color:#1f2933;">
			<h2 style="margin:0 0 4px;font-size:18px;"><?php echo esc_html( $window['monthly'] ? __( 'Monthly link report', 'link-in-bio-report' ) : __( 'Weekly link report', 'link-in-bio-report' ) ); ?></h2>
			<p style="margin:0 0 20px;color:#616e7c;font-size:13px;"><?php echo esc_html( $site ); ?> &middot; <?php echo esc_html( $window['label'] ); ?></p>

			<?php if ( $multi ) : ?>
				<p style="margin:0 0 24px;font-size:14px;">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: number of links pages, 2: people who visited, 3: link clicks. */
							__( 'All %1$s links pages together: %2$s visited, %3$s.', 'link-in-bio-report' ),
							esc_html( number_format_i18n( $totals['pages'] ) ),
							sprintf(
								/* translators: %s: number of people, in bold. */
								_n( '<strong>%s</strong> person', '<strong>%s</strong> people', $totals['visitors'], 'link-in-bio-report' ),
								esc_html( number_format_i18n( $totals['visitors'] ) )
							),
							sprintf(
								/* translators: %s: number of clicks, in bold. */
								_n( '<strong>%s</strong> link click', '<strong>%s</strong> link clicks', $totals['clicks'], 'link-in-bio-report' ),
								esc_html( number_format_i18n( $totals['clicks'] ) )
							)
						),
						array( 'strong' => array() )
					);
					?>
				</p>
			<?php endif; ?>

			<?php
			foreach ( array_values( $sections ) as $i => $sec ) :
				// Share of visitors who tapped at least one link. Someone whose visit wasn't
				// counted (a blocked beacon) isn't in it, though their taps are in the clicks.
				$ctr = $sec['visitors'] > 0 ? round( ( $sec['tapped'] / $sec['visitors'] ) * 100 ) : 0;
				// With several pages (or an "Other links" section), each gets a colored block:
				// a solid header band and a light tint of the same color behind its numbers.
				$block = $multi || ! $sec['is_page'];
				if ( $block ) {
					$c      = $sec['is_page'] ? self::BLOCK_COLORS[ $i % count( self::BLOCK_COLORS ) ] : array( '#616e7c', '#f5f7fa' );
					$row_td = 'padding:8px 0;border-bottom:1px solid rgba(31,41,51,0.08);';
				} else {
					$row_td = $td;
				}
				$head_border = $block ? 'rgba(31,41,51,0.15)' : '#e4e7eb';
				?>
				<?php if ( $block ) : ?>
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:separate;margin:20px 0 0;background:<?php echo esc_attr( $c[1] ); ?>;border-radius:8px;">
					<tr>
						<td style="background:<?php echo esc_attr( $c[0] ); ?>;color:#ffffff;padding:10px 14px;border-radius:8px 8px 0 0;">
							<strong style="font-size:16px;color:#ffffff;"><?php echo esc_html( $sec['title'] ); ?></strong>
							<?php if ( $sec['url'] ) : ?>
								<a href="<?php echo esc_url( $sec['url'] ); ?>" style="font-size:12px;color:#ffffff;opacity:0.85;margin-left:6px;"><?php echo esc_html( preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( $sec['url'] ) ) ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td style="padding:12px 14px 14px;">
				<?php endif; ?>

				<?php if ( $sec['is_page'] ) : ?>
					<p style="margin:0 0 6px;font-size:15px;">
						<?php
						$big = '<strong style="font-size:22px;">' . esc_html( number_format_i18n( $sec['visitors'] ) ) . '</strong>';
						echo wp_kses(
							sprintf(
								$multi
									/* translators: %s: number of people, in large bold type. */
									? _n( '%s person visited this page', '%s people visited this page', $sec['visitors'], 'link-in-bio-report' )
									/* translators: %s: number of people, in large bold type. */
									: _n( '%s person visited the links page', '%s people visited the links page', $sec['visitors'], 'link-in-bio-report' ),
								$big
							),
							array( 'strong' => array( 'style' => array() ) )
						);
						?>
					</p>
					<p style="margin:0 0 14px;color:#52606d;font-size:13px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: visits, 2: link clicks, 3: percent of visitors who tapped a link. */
								__( '%1$s visits · %2$s link clicks · %3$s%% of visitors tapped a link', 'link-in-bio-report' ),
								number_format_i18n( $sec['views'] ),
								number_format_i18n( $sec['clicks'] ),
								number_format_i18n( $ctr )
							)
						);
						?>
					</p>
				<?php endif; ?>

				<table style="width:100%;border-collapse:collapse;font-size:14px;">
					<thead>
						<tr>
							<th style="text-align:left;padding:8px 0;border-bottom:2px solid <?php echo esc_attr( $head_border ); ?>;"><?php esc_html_e( 'Link', 'link-in-bio-report' ); ?></th>
							<th style="text-align:right;padding:8px 0;border-bottom:2px solid <?php echo esc_attr( $head_border ); ?>;"><?php esc_html_e( 'Clicks', 'link-in-bio-report' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $sec['rows'] as $row ) : ?>
						<tr>
							<td style="<?php echo esc_attr( $row_td ); ?>"><?php echo esc_html( $row['label'] ); ?></td>
							<td style="<?php echo esc_attr( $row_td ); ?>text-align:right;font-variant-numeric:tabular-nums;"><?php echo esc_html( number_format_i18n( $row['clicks'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if ( ! $sec['rows'] && ! $sec['idle'] ) : ?>
						<tr><td colspan="2" style="<?php echo esc_attr( $row_td ); ?>color:#7b8794;"><?php esc_html_e( 'No links found on this page yet.', 'link-in-bio-report' ); ?></td></tr>
					<?php elseif ( ! $sec['rows'] ) : ?>
						<tr><td colspan="2" style="<?php echo esc_attr( $row_td ); ?>color:#7b8794;"><?php esc_html_e( 'No link clicks on this page.', 'link-in-bio-report' ); ?></td></tr>
					<?php endif; ?>
					</tbody>
				</table>
				<?php if ( $sec['rows'] && $sec['idle'] ) : ?>
					<p style="margin:8px 0 0;color:#7b8794;font-size:13px;">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of links with no clicks. */
								_n( '%s more link had no clicks.', '%s more links had no clicks.', $sec['idle'], 'link-in-bio-report' ),
								number_format_i18n( $sec['idle'] )
							)
						);
						?>
					</p>
				<?php endif; ?>

				<?php if ( $sec['sources'] ) : ?>
					<table style="width:100%;border-collapse:collapse;font-size:13px;margin:14px 0 0;">
						<thead>
							<tr>
								<th style="text-align:left;padding:6px 0;border-bottom:2px solid <?php echo esc_attr( $head_border ); ?>;"><?php esc_html_e( 'Came from', 'link-in-bio-report' ); ?></th>
								<th style="text-align:right;padding:6px 0;border-bottom:2px solid <?php echo esc_attr( $head_border ); ?>;"><?php esc_html_e( 'People', 'link-in-bio-report' ); ?></th>
								<th style="text-align:right;padding:6px 0;border-bottom:2px solid <?php echo esc_attr( $head_border ); ?>;"><?php esc_html_e( 'Clicks', 'link-in-bio-report' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $sec['sources'] as $src ) : ?>
							<tr>
								<td style="<?php echo esc_attr( $row_td ); ?>padding:6px 0;"><?php echo esc_html( $src['label'] ); ?></td>
								<td style="<?php echo esc_attr( $row_td ); ?>padding:6px 0;text-align:right;font-variant-numeric:tabular-nums;"><?php echo esc_html( number_format_i18n( $src['visitors'] ) ); ?></td>
								<td style="<?php echo esc_attr( $row_td ); ?>padding:6px 0;text-align:right;font-variant-numeric:tabular-nums;"><?php echo esc_html( number_format_i18n( $src['clicks'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<?php if ( $block ) : ?>
						</td>
					</tr>
				</table>
				<?php endif; ?>
			<?php endforeach; ?>

			<p style="margin:22px 0 0;color:#9aa5b1;font-size:11px;">
				<?php
				if ( '' !== trim( (string) $footer_text ) ) {
					echo esc_html( trim( $footer_text ) ) . ' ';
				}
				esc_html_e( 'Bots are excluded from these counts.', 'link-in-bio-report' );
				?>
			</p>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ---------------------------------------------------------------------
	 * Admin settings
	 * ------------------------------------------------------------------- */

	/** Adds Settings → Link in Bio Report. */
	public function admin_menu() {
		add_options_page(
			__( 'Link in Bio Report', 'link-in-bio-report' ),
			__( 'Link in Bio Report', 'link-in-bio-report' ),
			'manage_options',
			'link-in-bio-report',
			array( $this, 'settings_page' )
		);
	}

	/**
	 * Loads the settings screen's stylesheet, on that screen only.
	 *
	 * @param string $hook_suffix Current admin screen.
	 */
	public function admin_assets( $hook_suffix ) {
		if ( 'settings_page_link-in-bio-report' !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'link-in-bio-report-admin', plugins_url( 'assets/admin.css', __FILE__ ), array(), self::VERSION );
		wp_register_script( 'link-in-bio-report-admin', false, array(), self::VERSION, true );
		wp_enqueue_script( 'link-in-bio-report-admin' );
		wp_add_inline_script(
			'link-in-bio-report-admin',
			"document.addEventListener('click',function(e){var b=e.target.closest('.lbr-copy');if(!b){return;}"
			. "var f=document.getElementById(b.getAttribute('data-target'));if(!f){return;}f.select();"
			. "var t=b.textContent,done=function(){b.textContent=b.getAttribute('data-done');setTimeout(function(){b.textContent=t;},2000);};"
			. "var legacy=function(){try{document.execCommand('copy');done();}catch(x){}};"
			. "if(navigator.clipboard){navigator.clipboard.writeText(f.value).then(done,legacy);}else{legacy();}});"
		);
	}

	/**
	 * The links page being edited on this screen, or 0.
	 *
	 * @return int
	 */
	private function edited_links_page() {
		$post = get_post();
		return ( $post && 'page' === $post->post_type && in_array( (int) $post->ID, $this->page_ids(), true ) ) ? (int) $post->ID : 0;
	}

	/**
	 * The editor notice's text for a links page: that it's counted, and its bio address.
	 *
	 * @param int $page_id Page ID.
	 * @return string Plain text.
	 */
	private function editor_notice_text( $page_id ) {
		if ( 'publish' !== get_post_status( $page_id ) ) {
			return __( 'This is a links page for Link in Bio Report. Once it’s published, visits and taps on its buttons are counted. Point the buttons at their real addresses.', 'link-in-bio-report' );
		}
		return sprintf(
			/* translators: %s: the page's address. */
			__( 'This is a links page for Link in Bio Report: visits and taps on its buttons are counted. Its bio address is %s', 'link-in-bio-report' ),
			get_permalink( $page_id )
		);
	}

	/**
	 * In the block editor, on a links page: a notice that the page is counted, with its bio
	 * address, and a warning while any button still links to "#".
	 */
	public function editor_notice() {
		$page_id = $this->edited_links_page();
		if ( ! $page_id || ! current_user_can( 'edit_post', $page_id ) ) {
			return;
		}
		$data = array(
			'text'     => $this->editor_notice_text( $page_id ),
			'settings' => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php?page=link-in-bio-report' ) : '',
			'label'    => __( 'Link in Bio Report settings', 'link-in-bio-report' ),
			/* translators: %d: number of buttons. */
			'one'      => __( '%d button or icon on this page still links to “#”. Give it a real address so its taps are counted.', 'link-in-bio-report' ),
			/* translators: %d: number of buttons. */
			'many'     => __( '%d buttons or icons on this page still link to “#”. Give them real addresses so their taps are counted.', 'link-in-bio-report' ),
		);
		wp_register_script( 'link-in-bio-report-editor', false, array( 'wp-data', 'wp-dom-ready', 'wp-notices', 'wp-editor' ), self::VERSION, true );
		wp_enqueue_script( 'link-in-bio-report-editor' );
		wp_add_inline_script(
			'link-in-bio-report-editor',
			'(function(d){var n=wp.data.dispatch("core/notices"),last=-1,timer=0;'
			. 'wp.domReady(function(){n.createNotice("info",d.text,{id:"lbr-links-page",isDismissible:true,'
			. 'actions:d.settings?[{label:d.label,url:d.settings}]:[]});'
			. 'var check=function(){var c=wp.data.select("core/editor").getEditedPostContent()||"",'
			. 'm=function(r){return(c.match(r)||[]).length;},k=m(/href="#"/g)+m(/<!-- wp:(?:social-link|navigation-link)\\b[^>]*"url":"#"/g)+m(/(^|[^\\w-])link="url:%23\\|/g)+m(/(^|[^\\w-])(?:button_url|url|link_option_url)="#"/g);if(k===last){return;}last=k;'
			. 'if(k){n.createNotice("warning",(k===1?d.one:d.many).replace("%d",k),{id:"lbr-placeholders",isDismissible:false});}'
			. 'else{n.removeNotice("lbr-placeholders");}};'
			. 'check();wp.data.subscribe(function(){clearTimeout(timer);timer=setTimeout(check,800);});});'
			. '})(' . wp_json_encode( $data ) . ');'
		);
	}

	/**
	 * The same notice on the classic editor screen (and page builders that use it), read from the saved page.
	 */
	public function classic_editor_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) ) {
			return;
		}
		$page_id = $this->edited_links_page();
		if ( ! $page_id || ! current_user_can( 'edit_post', $page_id ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html( $this->editor_notice_text( $page_id ) ) . '</p></div>';
		$count = $this->placeholder_count( $page_id );
		if ( $count ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of buttons. */
					_n( '%d button or icon on this page still links to “#”. Give it a real address so its taps are counted.', '%d buttons or icons on this page still link to “#”. Give them real addresses so their taps are counted.', $count, 'link-in-bio-report' ),
					$count
				)
			) . '</p></div>';
		}
	}

	/** Registers the starter links page as a block pattern, offered for new pages. */
	public function register_pattern() {
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		register_block_pattern_category(
			'link-in-bio-report',
			array( 'label' => __( 'Link in Bio Report', 'link-in-bio-report' ) )
		);
		register_block_pattern(
			'link-in-bio-report/links-page',
			array(
				'title'       => __( 'Links page', 'link-in-bio-report' ),
				'description' => __( 'A simple link-in-bio page: logo, name, a short line, a column of buttons and social icons.', 'link-in-bio-report' ),
				'categories'  => array( 'link-in-bio-report' ),
				'postTypes'   => array( 'page' ),
				'blockTypes'  => array( 'core/post-content' ),
				'content'     => $this->pattern_content(),
			)
		);
	}

	/**
	 * Block markup for the starter links page. Headings split the buttons into
	 * sections, which keeps two "Order online" buttons apart in the report.
	 *
	 * @return string
	 */
	private function pattern_content( $name = '' ) {
		$button = function ( $label ) {
			return '<!-- wp:button {"width":100} --><div class="wp-block-button has-custom-width wp-block-button__width-100"><a class="wp-block-button__link wp-element-button" href="#">'
				. esc_html( $label ) . '</a></div><!-- /wp:button -->';
		};
		$buttons = function ( $labels ) use ( $button ) {
			return '<!-- wp:buttons {"layout":{"type":"flex","orientation":"vertical","justifyContent":"stretch"}} --><div class="wp-block-buttons">'
				. implode( '', array_map( $button, $labels ) ) . '</div><!-- /wp:buttons -->';
		};
		$heading = function ( $text ) {
			return '<!-- wp:heading {"textAlign":"center","fontSize":"medium"} --><h2 class="wp-block-heading has-text-align-center has-medium-font-size">'
				. esc_html( $text ) . '</h2><!-- /wp:heading -->';
		};

		return '<!-- wp:group {"layout":{"type":"constrained","contentSize":"480px"}} --><div class="wp-block-group">'
			. '<!-- wp:site-logo {"width":96,"isLink":false,"align":"center"} /-->'
			. '<!-- wp:heading {"textAlign":"center","level":1} --><h1 class="wp-block-heading has-text-align-center">' . esc_html( '' !== $name ? $name : __( 'Your name', 'link-in-bio-report' ) ) . '</h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center">' . esc_html__( 'A line about you or your business.', 'link-in-bio-report' ) . '</p><!-- /wp:paragraph -->'
			. $buttons( array( __( 'Shop online', 'link-in-bio-report' ), __( 'Sign up for our newsletter', 'link-in-bio-report' ) ) )
			. $heading( __( 'Visit us', 'link-in-bio-report' ) )
			. $buttons( array( __( 'Directions', 'link-in-bio-report' ), __( 'Hours and menu', 'link-in-bio-report' ) ) )
			. '<!-- wp:social-links {"layout":{"type":"flex","justifyContent":"center"}} --><ul class="wp-block-social-links">'
			. '<!-- wp:social-link {"url":"#","service":"instagram"} /--><!-- wp:social-link {"url":"#","service":"tiktok"} /--><!-- wp:social-link {"url":"#","service":"facebook"} /-->'
			. '</ul><!-- /wp:social-links -->'
			. '</div><!-- /wp:group -->';
	}

	/** Creates a draft "Links" page from the starter layout, adds it to the links pages and opens it. */
	public function create_starter_page() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'link-in-bio-report' ) );
		}
		check_admin_referer( 'link_in_bio_report_create_page' );

		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => __( 'Links', 'link-in-bio-report' ),
				// WordPress lets a draft share a live page's address until it's published.
				'post_name'    => get_page_by_path( 'links', OBJECT, 'page' ) ? '' : 'links',
				'post_content' => $this->pattern_content( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			),
			true
		);
		if ( is_wp_error( $page_id ) ) {
			wp_die( esc_html( $page_id->get_error_message() ) );
		}

		$s                    = $this->get_settings();
		$s['links_page_ids']  = array_values( array_unique( array_merge( $this->page_ids(), array( (int) $page_id ) ) ) );
		$s['links_page_id']   = $s['links_page_ids'][0];
		$s['links_path']      = get_page_uri( $s['links_page_id'] );
		update_option( self::OPTION, $s );

		wp_safe_redirect( get_edit_post_link( $page_id, 'raw' ) );
		exit;
	}

	/** Saves the settings form, and sends a test report when asked. */
	public function handle_admin_actions() {
		if ( ! isset( $_POST['link_in_bio_report_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'link_in_bio_report_save' );

		$action    = sanitize_key( wp_unslash( $_POST['link_in_bio_report_action'] ) );
		$ids       = isset( $_POST['link_in_bio_report_links_page_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['link_in_bio_report_links_page_ids'] ) ) : array();
		$ids       = array_values( array_unique( array_filter( $ids ) ) );
		$page_id   = $ids ? $ids[0] : 0;
		$frequency = isset( $_POST['link_in_bio_report_frequency'] ) ? sanitize_key( wp_unslash( $_POST['link_in_bio_report_frequency'] ) ) : 'weekly';
		$settings  = array(
			'recipient'          => isset( $_POST['link_in_bio_report_recipient'] ) ? sanitize_text_field( wp_unslash( $_POST['link_in_bio_report_recipient'] ) ) : '',
			'reply_to'           => isset( $_POST['link_in_bio_report_reply_to'] ) ? sanitize_email( wp_unslash( $_POST['link_in_bio_report_reply_to'] ) ) : '',
			'from_name'          => isset( $_POST['link_in_bio_report_from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['link_in_bio_report_from_name'] ) ) : '',
			'frequency'          => 'monthly' === $frequency ? 'monthly' : 'weekly',
			'weekday'            => isset( $_POST['link_in_bio_report_weekday'] ) ? absint( $_POST['link_in_bio_report_weekday'] ) % 7 : 1,
			'send_hour'          => isset( $_POST['link_in_bio_report_send_hour'] ) ? min( 23, absint( $_POST['link_in_bio_report_send_hour'] ) ) : 8,
			'footer_text'        => isset( $_POST['link_in_bio_report_footer_text'] ) ? sanitize_text_field( wp_unslash( $_POST['link_in_bio_report_footer_text'] ) ) : '',
			'links_page_id'      => $page_id,
			'links_page_ids'     => $ids,
			'links_path'         => $page_id ? get_page_uri( $page_id ) : 'links',
			'auto_track'         => empty( $_POST['link_in_bio_report_auto_track'] ) ? 0 : 1,
			'hide_cookie_banner' => empty( $_POST['link_in_bio_report_hide_cookie_banner'] ) ? 0 : 1,
			'own_page'           => empty( $_POST['link_in_bio_report_own_page'] ) ? 0 : 1,
			'links_raw'          => isset( $_POST['link_in_bio_report_links_raw'] ) ? $this->clean_links_raw( wp_unslash( $_POST['link_in_bio_report_links_raw'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized line by line.
		);
		update_option( self::OPTION, $settings );
		foreach ( $ids as $id ) {
			$this->scan_page( $id ); // Fills Tracked links for pages just added.
		}

		// The /go/ rule never changes, but flushing keeps it in place after a permalink reset.
		$this->add_rewrite();
		flush_rewrite_rules();
		$this->schedule_next();

		if ( 'test' === $action ) {
			$sent         = $this->send_report( true );
			if ( $sent ) {
				$this->update_state( array( 'error' => '' ) ); // Email works again, so drop the warning.
			}
			$this->notice = $sent
				? array(
					'type' => 'success',
					'msg'  => __( 'Test report sent.', 'link-in-bio-report' ),
				)
				: array(
					'type' => 'error',
					'msg'  => $this->send_failed_message(),
					'html' => true,
				);
		} else {
			$this->notice = array(
				'type' => 'success',
				'msg'  => __( 'Settings saved.', 'link-in-bio-report' ),
			);
		}
	}

	/**
	 * The error shown when the test report couldn't be sent: what WordPress said, and what usually fixes it.
	 *
	 * @return string HTML (links and code only).
	 */
	private function send_failed_message() {
		$msg = esc_html__( 'Could not send the test report.', 'link-in-bio-report' );
		if ( '' !== $this->mail_error ) {
			/* translators: %s: the error from WordPress's mailer. */
			$msg .= ' ' . sprintf( esc_html__( 'WordPress said: %s', 'link-in-bio-report' ), '<code>' . esc_html( $this->mail_error ) . '</code>' );
		}
		if ( $this->has_smtp_plugin() ) {
			$msg .= ' ' . esc_html__( 'Check the settings of your email (SMTP) plugin, and the recipient address.', 'link-in-bio-report' );
		} else {
			$msg .= ' ' . esc_html__( 'Many hosts don’t deliver email sent by WordPress itself. An SMTP plugin, which sends through a real mail service, usually fixes it.', 'link-in-bio-report' );
			if ( current_user_can( 'install_plugins' ) ) {
				$msg .= ' <a href="' . esc_url( admin_url( 'plugin-install.php?s=smtp&tab=search&type=term' ) ) . '">' . esc_html__( 'Find an SMTP plugin', 'link-in-bio-report' ) . '</a>';
			}
		}
		return $msg;
	}

	/**
	 * Whether a plugin that sends WordPress email through SMTP or a mail service is active.
	 *
	 * @return bool
	 */
	private function has_smtp_plugin() {
		// SMTP plugins either hook into PHPMailer, take over wp_mail() before it sends, or replace it.
		$found = defined( 'WPMS_PLUGIN_VER' ) || defined( 'FLUENTMAIL' ) || defined( 'POST_SMTP_VER' )
			|| has_action( 'phpmailer_init' ) || has_filter( 'pre_wp_mail' );
		if ( ! $found && function_exists( 'wp_mail' ) ) {
			try {
				$file  = wp_normalize_path( (string) ( new ReflectionFunction( 'wp_mail' ) )->getFileName() );
				$found = '' !== $file && wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' ) !== $file;
			} catch ( ReflectionException $e ) {
				$found = false;
			}
		}
		/**
		 * Filters whether the site sends email through an SMTP plugin or mail service.
		 *
		 * @param bool $found Whether a known one is active.
		 */
		return (bool) apply_filters( 'link_in_bio_report_has_smtp_plugin', $found );
	}

	/**
	 * The "Last 7 days" box on the settings screen: visits, taps and the top links of each
	 * page, so it's clear the counting works before the first report arrives.
	 */
	private function recent_panel() {
		if ( ! $this->published_page_ids() ) {
			return;
		}
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$data = $this->report_data( $now->modify( '-7 days' )->format( 'Y-m-d H:i:s' ), $now->modify( '+1 minute' )->format( 'Y-m-d H:i:s' ) );
		$secs = $data['sections'];
		?>
		<div class="lbr-box lbr-recent">
			<h2><?php esc_html_e( 'Last 7 days', 'link-in-bio-report' ); ?></h2>
			<p class="lbr-recent-totals">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: people who visited, 2: link clicks. */
						__( '%1$s visited, %2$s.', 'link-in-bio-report' ),
						sprintf(
							/* translators: %s: number of people, in bold. */
							_n( '<strong>%s</strong> person', '<strong>%s</strong> people', $data['totals']['visitors'], 'link-in-bio-report' ),
							esc_html( number_format_i18n( $data['totals']['visitors'] ) )
						),
						sprintf(
							/* translators: %s: number of clicks, in bold. */
							_n( '<strong>%s</strong> link click', '<strong>%s</strong> link clicks', $data['totals']['clicks'], 'link-in-bio-report' ),
							esc_html( number_format_i18n( $data['totals']['clicks'] ) )
						)
					),
					array( 'strong' => array() )
				);
				?>
			</p>
			<?php foreach ( $secs as $sec ) : ?>
				<?php if ( count( $secs ) > 1 ) : ?>
					<h3><?php echo esc_html( $sec['title'] ); ?>
						<?php if ( $sec['is_page'] ) : ?>
							<span><?php echo esc_html( sprintf( /* translators: 1: people, 2: clicks. */ __( '%1$s people · %2$s clicks', 'link-in-bio-report' ), number_format_i18n( $sec['visitors'] ), number_format_i18n( $sec['clicks'] ) ) ); ?></span>
						<?php endif; ?>
					</h3>
				<?php endif; ?>
				<?php if ( $sec['rows'] ) : ?>
					<table class="widefat striped lbr-recent-table">
						<thead><tr><th><?php esc_html_e( 'Top links', 'link-in-bio-report' ); ?></th><th class="num"><?php esc_html_e( 'Clicks', 'link-in-bio-report' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( array_slice( $sec['rows'], 0, 5 ) as $row ) : ?>
							<tr><td><?php echo esc_html( $row['label'] ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( $row['clicks'] ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'No link clicks yet.', 'link-in-bio-report' ); ?></p>
				<?php endif; ?>
				<?php if ( $sec['sources'] ) : ?>
					<p class="lbr-recent-sources">
						<?php
						$parts = array();
						foreach ( $sec['sources'] as $src ) {
							$parts[] = $src['label'] . ' ' . number_format_i18n( $src['visitors'] );
						}
						/* translators: %s: sources and their visitor counts, like "Instagram 12 · TikTok 4". */
						echo esc_html( sprintf( __( 'Came from: %s', 'link-in-bio-report' ), implode( ' · ', $parts ) ) );
						?>
					</p>
				<?php endif; ?>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Your own visits and taps while logged in aren’t counted. To check that counting works, open the page in a private window.', 'link-in-bio-report' ); ?></p>
		</div>
		<?php
	}

	/** Settings → Link in Bio Report. */
	public function settings_page() {
		$s        = $this->get_settings();
		$next     = wp_next_scheduled( self::CRON_HOOK );
		$next_str = $next
			? wp_date( 'l, ' . get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $next )
			: __( 'not scheduled', 'link-in-bio-report' );
		$weekdays = array(
			__( 'Sunday', 'link-in-bio-report' ),
			__( 'Monday', 'link-in-bio-report' ),
			__( 'Tuesday', 'link-in-bio-report' ),
			__( 'Wednesday', 'link-in-bio-report' ),
			__( 'Thursday', 'link-in-bio-report' ),
			__( 'Friday', 'link-in-bio-report' ),
			__( 'Saturday', 'link-in-bio-report' ),
		);
		$midnight = new DateTimeImmutable( 'today', wp_timezone() );
		?>
		<div class="wrap lbr-wrap">
			<div class="lbr-header">
				<img src="<?php echo esc_url( plugins_url( 'assets/razorfrog-icon.png', __FILE__ ) ); ?>" alt="" width="48" height="48" />
				<div>
					<h1><?php esc_html_e( 'Link in Bio Report', 'link-in-bio-report' ); ?></h1>
					<p>
						<?php
						printf(
							/* translators: %s: Razorfrog, linked to its website. */
							esc_html__( 'by %s', 'link-in-bio-report' ),
							'<a href="https://razorfrog.com/" target="_blank" rel="noopener noreferrer">Razorfrog</a>'
						);
						?>
						&middot; <?php echo esc_html( sprintf( /* translators: %s: plugin version. */ __( 'Version %s', 'link-in-bio-report' ), self::VERSION ) ); ?>
					</p>
				</div>
			</div>
			<?php if ( $this->notice ) : ?>
				<div class="notice notice-<?php echo 'error' === $this->notice['type'] ? 'error' : 'success'; ?> is-dismissible"><p><?php echo empty( $this->notice['html'] ) ? esc_html( $this->notice['msg'] ) : wp_kses( $this->notice['msg'], array( 'a' => array( 'href' => array() ), 'code' => array() ) ); ?></p></div>
			<?php endif; ?>

			<p class="lbr-intro"><?php esc_html_e( 'Make a links page for your Instagram, TikTok or other social bios. Every button on it is counted, and a report of visits and taps is emailed to you. Nothing is stored in visitors’ browsers, and your own visits while logged in aren’t counted.', 'link-in-bio-report' ); ?></p>

			<div class="lbr-layout">
			<div class="lbr-main">
			<?php $this->getting_started( $s, $next_str ); ?>
			<?php $this->recent_panel(); ?>
			<form method="post">
				<?php wp_nonce_field( 'link_in_bio_report_save' ); ?>
				<h2 class="title" id="lbr-links-pages"><?php esc_html_e( 'Links pages', 'link-in-bio-report' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Links pages', 'link-in-bio-report' ); ?></th>
						<td>
						<?php
						$ids   = $this->page_ids();
						$ids[] = 0; // An empty picker to add another page.
						echo '<div class="lbr-pages">';
						foreach ( $ids as $i => $id ) {
							$field = 'link_in_bio_report_links_page_ids_' . absint( $i );
							if ( 0 === $i ) {
								$label = __( 'Main page', 'link-in-bio-report' );
								$none  = __( '— Choose a page —', 'link-in-bio-report' );
							} elseif ( $id ) {
								/* translators: %d: position of the page in the report (2, 3, ...). */
								$label = sprintf( __( 'Page %d', 'link-in-bio-report' ), $i + 1 );
								$none  = __( '— Remove this page —', 'link-in-bio-report' );
							} else {
								$label = __( 'Add a page', 'link-in-bio-report' );
								$none  = __( '— Choose a page —', 'link-in-bio-report' );
							}
							echo '<div class="lbr-page-row' . ( 0 === $i ? ' is-main' : '' ) . ( $id ? '' : ' is-empty' ) . '">';
							echo '<label class="lbr-page-label" for="' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label>';
							wp_dropdown_pages(
								array(
									'name'              => 'link_in_bio_report_links_page_ids[]',
									'id'                => esc_attr( $field ),
									'selected'          => (int) $id,
									'show_option_none'  => esc_html( $none ),
									'option_none_value' => 0,
									'post_status'       => array( 'publish', 'draft', 'pending', 'private' ),
								)
							);
							if ( $id && get_post( $id ) ) {
								echo '<span class="lbr-page-links">';
								if ( 'publish' === get_post_status( $id ) ) {
									echo '<a href="' . esc_url( get_permalink( $id ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View', 'link-in-bio-report' ) . '</a>';
								} else {
									echo '<span class="lbr-draft">' . esc_html__( 'Not published', 'link-in-bio-report' ) . '</span>';
								}
								$edit = get_edit_post_link( $id );
								if ( $edit ) {
									echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'link-in-bio-report' ) . '</a>';
								}
								echo '</span>';
							}
							echo '</div>';
						}
						echo '</div>';
						?>
						<p class="description"><?php esc_html_e( 'The page your bio links to. Have more than one bio, such as one per location? Add a page for each; the report has a section for each, in this order.', 'link-in-bio-report' ); ?></p>
						<?php if ( current_user_can( 'publish_pages' ) && $this->page_ids() ) : ?>
							<p class="lbr-starter">
								<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=link_in_bio_report_create_page' ), 'link_in_bio_report_create_page' ) ); ?>"><?php esc_html_e( 'Create a links page from the starter layout', 'link-in-bio-report' ); ?></a>
								<span class="description"><?php esc_html_e( 'Adds a draft page with your logo, name, buttons and social icons, and opens it in the editor. In the block editor it’s also offered as the “Links page” pattern.', 'link-in-bio-report' ); ?></span>
							</p>
						<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On the links pages', 'link-in-bio-report' ); ?></th>
						<td>
							<label><input name="link_in_bio_report_auto_track" type="checkbox" value="1" <?php checked( ! empty( $s['auto_track'] ) ); ?> /> <?php esc_html_e( 'Count taps on every link on the page (you keep the real addresses on the page; the plugin swaps in its own /go/ addresses when the page is shown)', 'link-in-bio-report' ); ?></label><br />
							<label><input name="link_in_bio_report_own_page" type="checkbox" value="1" <?php checked( ! empty( $s['own_page'] ) ); ?> /> <?php esc_html_e( 'Show the links pages on their own, without the site’s header, footer and page title', 'link-in-bio-report' ); ?></label>
							<?php if ( $this->has_consent_plugin() ) : ?>
								<br /><label><input name="link_in_bio_report_hide_cookie_banner" type="checkbox" value="1" <?php checked( ! empty( $s['hide_cookie_banner'] ) ); ?> /> <?php esc_html_e( 'Hide the cookie banner (the pages set no cookies, so visitors aren’t asked)', 'link-in-bio-report' ); ?></label>
							<?php elseif ( ! empty( $s['hide_cookie_banner'] ) ) : ?>
								<input name="link_in_bio_report_hide_cookie_banner" type="hidden" value="1" />
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tracked links', 'link-in-bio-report' ); ?></th>
						<td>
						<?php
						$manual = $this->parse_manual_links( $s );
						$auto   = array_diff_key( $this->parse_links( true ), $manual );
						if ( empty( $auto ) ) {
							echo '<p class="description">' . esc_html__( 'None yet. The buttons on your links pages show up here once a page is published.', 'link-in-bio-report' ) . '</p>';
						} else {
							$stored = get_option( self::AUTO_OPTION, array() );
							$pages  = $this->page_ids();
							echo '<table class="widefat striped lbr-tracked"><thead><tr><th>' . esc_html__( 'Link', 'link-in-bio-report' ) . '</th><th>' . esc_html__( 'Page', 'link-in-bio-report' ) . '</th><th>' . esc_html__( 'Counted as', 'link-in-bio-report' ) . '</th></tr></thead><tbody>';
							foreach ( $auto as $slug => $link ) {
								$p = isset( $stored[ $slug ]['page'] ) ? (int) $stored[ $slug ]['page'] : 0;
								if ( $p && ! in_array( $p, $pages, true ) ) {
									continue; // Its page is no longer a links page.
								}
								$p = $p ? $p : ( $pages ? $pages[0] : 0 );
								echo '<tr><td>' . esc_html( $link['label'] ) . '<small>' . esc_html( $link['url'] ) . '</small></td><td>' . esc_html( $p ? $this->page_title( $p ) : '' ) . '</td><td><code>' . esc_html( wp_make_link_relative( $this->go_url( $slug ) ) ) . '</code></td></tr>';
							}
							echo '</tbody></table>';
							echo '<p class="description">' . esc_html__( 'Nothing to copy here: the plugin points each button at its “Counted as” address when the page is shown. Keep the real addresses on the page.', 'link-in-bio-report' ) . '</p>';
						}
						?>
						</td>
					</tr>
				</table>
				<details class="lbr-advanced"<?php echo '' !== trim( (string) $s['links_raw'] ) ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'Advanced', 'link-in-bio-report' ); ?></summary>
					<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="link_in_bio_report_links_raw"><?php esc_html_e( 'Extra links (optional)', 'link-in-bio-report' ); ?></label></th>
						<td>
							<textarea name="link_in_bio_report_links_raw" id="link_in_bio_report_links_raw" rows="6" class="large-text code"><?php echo esc_textarea( $s['links_raw'] ); ?></textarea>
							<p class="description">
								<?php
								printf(
									/* translators: %s: the line format. */
									esc_html__( 'For /go/ links used somewhere other than the links pages, like an email or a QR code, or to name a slug yourself. Taps on these count wherever the link is. One per line: %s', 'link-in-bio-report' ),
									'<code>Label | slug | https://destination-url</code>'
								);
								?>
							</p>
						</td>
					</tr>
					</table>
				</details>
				<h2 class="title"><?php esc_html_e( 'Report email', 'link-in-bio-report' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="link_in_bio_report_recipient"><?php esc_html_e( 'Send report to', 'link-in-bio-report' ); ?></label></th>
						<td><input name="link_in_bio_report_recipient" id="link_in_bio_report_recipient" type="text" class="regular-text" value="<?php echo esc_attr( $s['recipient'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Separate several addresses with commas. Leave blank to send it to the site’s admin email.', 'link-in-bio-report' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'When', 'link-in-bio-report' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'When to send the report', 'link-in-bio-report' ); ?></legend>
								<label for="link_in_bio_report_frequency" class="screen-reader-text"><?php esc_html_e( 'How often', 'link-in-bio-report' ); ?></label>
								<select name="link_in_bio_report_frequency" id="link_in_bio_report_frequency">
									<option value="weekly" <?php selected( $s['frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'link-in-bio-report' ); ?></option>
									<option value="monthly" <?php selected( $s['frequency'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'link-in-bio-report' ); ?></option>
								</select>
								<label for="link_in_bio_report_weekday" class="screen-reader-text"><?php esc_html_e( 'Day of the week', 'link-in-bio-report' ); ?></label>
								<select name="link_in_bio_report_weekday" id="link_in_bio_report_weekday">
									<?php foreach ( $weekdays as $n => $day ) : ?>
										<option value="<?php echo esc_attr( $n ); ?>" <?php selected( (int) $s['weekday'], $n ); ?>><?php echo esc_html( $day ); ?></option>
									<?php endforeach; ?>
								</select>
								<label for="link_in_bio_report_send_hour" class="screen-reader-text"><?php esc_html_e( 'Time', 'link-in-bio-report' ); ?></label>
								<select name="link_in_bio_report_send_hour" id="link_in_bio_report_send_hour">
									<?php for ( $h = 0; $h < 24; $h++ ) : ?>
										<option value="<?php echo esc_attr( $h ); ?>" <?php selected( (int) $s['send_hour'], $h ); ?>><?php echo esc_html( wp_date( get_option( 'time_format' ), $midnight->setTime( $h, 0 )->getTimestamp() ) ); ?></option>
									<?php endfor; ?>
								</select>
								<p class="description"><?php esc_html_e( 'A weekly report covers the 7 days before it is sent, on the day you choose. A monthly report goes out on the 1st at the time you choose and covers the month before. Times are in the site’s time zone.', 'link-in-bio-report' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="link_in_bio_report_from_name"><?php esc_html_e( 'From name', 'link-in-bio-report' ); ?></label></th>
						<td><input name="link_in_bio_report_from_name" id="link_in_bio_report_from_name" type="text" class="regular-text" value="<?php echo esc_attr( $s['from_name'] ); ?>" placeholder="<?php echo esc_attr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Leave blank to use the site title.', 'link-in-bio-report' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="link_in_bio_report_reply_to"><?php esc_html_e( 'Reply-To', 'link-in-bio-report' ); ?></label></th>
						<td><input name="link_in_bio_report_reply_to" id="link_in_bio_report_reply_to" type="email" class="regular-text" value="<?php echo esc_attr( $s['reply_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Replies to the report go here. Leave blank to use the site’s admin email.', 'link-in-bio-report' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="link_in_bio_report_footer_text"><?php esc_html_e( 'Footer line', 'link-in-bio-report' ); ?></label></th>
						<td><input name="link_in_bio_report_footer_text" id="link_in_bio_report_footer_text" type="text" class="regular-text" value="<?php echo esc_attr( $s['footer_text'] ); ?>" placeholder="<?php esc_attr_e( 'Sent automatically by your web team.', 'link-in-bio-report' ); ?>" />
						<p class="description"><?php esc_html_e( 'An optional line at the end of the email, such as who set up the report. Leave blank for none.', 'link-in-bio-report' ); ?></p></td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" name="link_in_bio_report_action" value="save" class="button button-primary"><?php esc_html_e( 'Save changes', 'link-in-bio-report' ); ?></button>
					<button type="submit" name="link_in_bio_report_action" value="test" class="button"><?php esc_html_e( 'Save and send a test report now', 'link-in-bio-report' ); ?></button>
				</p>
			</form>
			</div>
			<?php $this->sidebar(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The "Getting started" box: the steps from no page to a counted bio link, with the
	 * address to put in the bio once a page is published.
	 *
	 * @param array  $s        Settings.
	 * @param string $next_str When the next report goes out.
	 */
	private function getting_started( $s, $next_str ) {
		$ids       = $this->page_ids();
		$published = $this->published_page_ids();
		$problems  = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$edit = get_edit_post_link( $id );
			if ( 'publish' !== $post->post_status ) {
				$problems[] = sprintf(
					/* translators: 1: page title, 2: link to edit the page. */
					__( '%1$s isn’t published yet, so nothing on it is counted. %2$s', 'link-in-bio-report' ),
					'<strong>' . esc_html( $this->page_title( $id ) ) . '</strong>',
					$edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit and publish it', 'link-in-bio-report' ) . '</a>' : ''
				);
			}
			$placeholders = $this->placeholder_count( $id );
			if ( $placeholders ) {
				$problems[] = sprintf(
					/* translators: 1: number of links, 2: page title, 3: link to edit the page. */
					_n( '%1$d button or icon on %2$s still links to “#”. Give it a real address. %3$s', '%1$d buttons or icons on %2$s still link to “#”. Give them real addresses. %3$s', $placeholders, 'link-in-bio-report' ),
					(int) $placeholders,
					'<strong>' . esc_html( $this->page_title( $id ) ) . '</strong>',
					$edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit the page', 'link-in-bio-report' ) . '</a>' : ''
				);
			}
		}
		$allowed = array(
			'a'      => array( 'href' => array() ),
			'strong' => array(),
		);
		$ready   = $published && ! $problems;
		?>
		<div class="lbr-box lbr-start<?php echo $ready ? ' is-ready' : ''; ?>">
			<h2><?php echo $ready ? esc_html__( 'Your links page is counting', 'link-in-bio-report' ) : esc_html__( 'Getting started', 'link-in-bio-report' ); ?></h2>
			<?php if ( ! $ids ) : ?>
				<ol>
					<li>
						<?php esc_html_e( 'Make your links page.', 'link-in-bio-report' ); ?>
						<?php if ( current_user_can( 'publish_pages' ) ) : ?>
							<a class="button button-primary lbr-start-button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=link_in_bio_report_create_page' ), 'link_in_bio_report_create_page' ) ); ?>"><?php esc_html_e( 'Create a links page', 'link-in-bio-report' ); ?></a>
						<?php endif; ?>
						<span class="description"><?php esc_html_e( 'Or choose a page you already have under Links pages below.', 'link-in-bio-report' ); ?></span>
					</li>
					<li><?php esc_html_e( 'Point each button straight at where it should go (your shop, menu, map), then publish the page. Use the real addresses: the plugin counts the taps for you.', 'link-in-bio-report' ); ?></li>
					<li><?php esc_html_e( 'Copy its address from here into your Instagram or TikTok bio.', 'link-in-bio-report' ); ?></li>
				</ol>
			<?php else : ?>
				<?php foreach ( $problems as $problem ) : ?>
					<p class="lbr-warning"><?php echo wp_kses( $problem, $allowed ); ?></p>
				<?php endforeach; ?>
				<?php foreach ( $published as $id ) : ?>
					<?php $field = 'lbr-bio-url-' . (int) $id; ?>
					<p class="lbr-bio">
						<label for="<?php echo esc_attr( $field ); ?>">
							<?php
							if ( 1 === count( $published ) ) {
								esc_html_e( 'Put this address in your bio:', 'link-in-bio-report' );
							} else {
								/* translators: %s: page title. */
								echo esc_html( sprintf( __( 'Bio address for %s:', 'link-in-bio-report' ), $this->page_title( $id ) ) );
							}
							?>
						</label>
						<input type="text" readonly class="regular-text code" id="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( get_permalink( $id ) ); ?>" />
						<button type="button" class="button lbr-copy" data-target="<?php echo esc_attr( $field ); ?>" data-done="<?php esc_attr_e( 'Copied', 'link-in-bio-report' ); ?>"><?php esc_html_e( 'Copy', 'link-in-bio-report' ); ?></button>
						<a href="<?php echo esc_url( get_permalink( $id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'link-in-bio-report' ); ?></a>
					</p>
					<details class="lbr-apps">
						<summary><?php esc_html_e( 'In more than one app’s bio?', 'link-in-bio-report' ); ?></summary>
						<p class="description"><?php esc_html_e( 'Give each app its own address, and the report shows how many people came from each. Visits from other sites are sorted by where they came from on their own.', 'link-in-bio-report' ); ?></p>
						<?php foreach ( array( 'instagram', 'tiktok', 'facebook' ) as $app ) : ?>
							<?php $app_field = $field . '-' . $app; ?>
							<p class="lbr-bio lbr-app">
								<label for="<?php echo esc_attr( $app_field ); ?>"><?php echo esc_html( $this->source_label( $app ) ); ?></label>
								<input type="text" readonly class="regular-text code" id="<?php echo esc_attr( $app_field ); ?>" value="<?php echo esc_attr( add_query_arg( 'from', $app, get_permalink( $id ) ) ); ?>" />
								<button type="button" class="button lbr-copy" data-target="<?php echo esc_attr( $app_field ); ?>" data-done="<?php esc_attr_e( 'Copied', 'link-in-bio-report' ); ?>"><?php esc_html_e( 'Copy', 'link-in-bio-report' ); ?></button>
							</p>
						<?php endforeach; ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: example address ending. */
								esc_html__( 'For any other app, add %s with its name.', 'link-in-bio-report' ),
								'<code>?from=</code>'
							);
							?>
						</p>
					</details>
				<?php endforeach; ?>
			<?php endif; ?>
			<p class="lbr-next">
				<?php
				if ( ! $published ) {
					esc_html_e( 'Reports start once a links page is published.', 'link-in-bio-report' );
				} else {
					printf(
						/* translators: 1: when the next report is sent, 2: who gets it. */
						esc_html__( 'Next report: %1$s, to %2$s.', 'link-in-bio-report' ),
						esc_html( $next_str ),
						esc_html( $this->recipient( $s ) )
					);
				}
				?>
			</p>
		</div>
		<?php
	}

	/** The settings screen's sidebar: who makes the plugin, where to get help, and our other plugins. */
	private function sidebar() {
		$wporg   = 'https://wordpress.org/plugins/';
		$plugins = array(
			'cinza-grid'                  => array( 'Cinza Grid', __( 'A minimal grid plugin built with Isotope.', 'link-in-bio-report' ) ),
			'cinza-slider'                => array( 'Cinza Slider', __( 'A minimal slider plugin built with Flickity.', 'link-in-bio-report' ) ),
			'easy-content-lists'          => array( 'Easy Content Lists', __( 'Shortcodes for listing your pages, posts, taxonomies and tags.', 'link-in-bio-report' ) ),
			'woo-product-dropdown-widget' => array( 'Product Dropdown Widget for WooCommerce', __( 'A dropdown of WooCommerce products, by category, sorted by price, reviews or more.', 'link-in-bio-report' ) ),
			'bulk-convert-post-format'    => array( 'Bulk Convert Post Format', __( 'Converts all posts in a category to a chosen post format.', 'link-in-bio-report' ) ),
			'spinitron-player'            => array( 'Spinitron Player', __( 'A streaming player for radio stations that use Spinitron.', 'link-in-bio-report' ) ),
			'accessible-restaurant-menus' => array( 'Accessible Restaurant Menus', __( 'Restaurant menus your staff can keep up to date, printed as accessible HTML.', 'link-in-bio-report' ) ),
		);
		?>
		<div class="lbr-sidebar">
			<div class="lbr-box lbr-about">
				<a href="https://razorfrog.com/" target="_blank" rel="noopener noreferrer" class="lbr-logo">
					<img src="<?php echo esc_url( plugins_url( 'assets/razorfrog-icon.png', __FILE__ ) ); ?>" alt="" width="40" height="40" />
					<span>Razorfrog</span>
				</a>
				<p><?php esc_html_e( 'Link in Bio Report is a free plugin by Razorfrog, a web agency in San Francisco.', 'link-in-bio-report' ); ?></p>
				<p class="lbr-buttons">
					<a class="button" href="https://wordpress.org/support/plugin/link-in-bio-report/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get help', 'link-in-bio-report' ); ?></a>
					<a class="button" href="https://wordpress.org/support/plugin/link-in-bio-report/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'link-in-bio-report' ); ?></a>
				</p>
			</div>
			<div class="lbr-box">
				<h2><?php esc_html_e( 'More free plugins from Razorfrog', 'link-in-bio-report' ); ?></h2>
				<ul class="lbr-plugins">
					<?php foreach ( $plugins as $slug => $plugin ) : ?>
						<li>
							<a href="<?php echo esc_url( $wporg . $slug . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $plugin[0] ); ?></a>
							<span><?php echo esc_html( $plugin[1] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Settings for a new install.
	 *
	 * @return array
	 */
	private function default_settings() {
		return array(
			'recipient'          => '',
			'reply_to'           => '',
			'from_name'          => '',
			'frequency'          => 'weekly',
			'weekday'            => 1, // Monday.
			'send_hour'          => 8,
			'footer_text'        => '',
			'links_path'         => 'links',
			'links_page_id'      => 0,
			'links_page_ids'     => array(),
			'auto_track'         => 1,
			'hide_cookie_banner' => 1,
			'own_page'           => 1,
			'links_raw'          => '',
		);
	}

	/**
	 * Who gets the report: the saved addresses, or the site's admin email when blank.
	 *
	 * @param array $s Settings.
	 * @return string Comma-separated addresses.
	 */
	private function recipient( $s ) {
		$to = trim( (string) $s['recipient'] );
		return '' !== $to ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Saved settings over the defaults.
	 *
	 * @return array
	 */
	private function get_settings() {
		return wp_parse_args( get_option( self::OPTION, array() ), $this->default_settings() );
	}

	/**
	 * Every trackable link: those found on the links pages, plus the manual
	 * "Label | slug | url" list (which wins when both use the same slug).
	 *
	 * @param bool $current_only Leave out found links not seen on the published page lately.
	 * @return array Slug => label, url.
	 */
	private function parse_links( $current_only = false ) {
		$s      = $this->get_settings();
		$out    = array();
		$auto   = get_option( self::AUTO_OPTION, array() );
		$cutoff = wp_date( 'Y-m-d', time() - self::AUTO_FORGET_DAYS * DAY_IN_SECONDS );
		foreach ( is_array( $auto ) ? $auto : array() as $slug => $link ) {
			// Before 2.3.1, links only seen in a preview were saved too, with seen = ''.
			if ( $current_only && $link['seen'] < $cutoff ) {
				continue;
			}
			$out[ $slug ] = array(
				'label' => $link['label'],
				'url'   => $link['url'],
			);
		}
		// Not array_merge(), which renumbers slugs like "2026".
		return array_replace( $out, $this->parse_manual_links( $s ) );
	}

	/**
	 * Sanitizes the "Label | slug | url" textarea. The address gets its own cleaning, because
	 * sanitize_textarea_field() drops codes like %20 from it.
	 *
	 * @param mixed $raw Submitted text.
	 * @return string
	 */
	private function clean_links_raw( $raw ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', is_string( $raw ) ? $raw : '' ) as $line ) {
			$parts = explode( '|', $line, 3 );
			$url   = isset( $parts[2] ) ? esc_url_raw( trim( $parts[2] ) ) : '';
			// A line that isn't complete yet is kept as typed, so it can be fixed.
			$lines[] = '' !== $url
				? sanitize_text_field( $parts[0] ) . ' | ' . sanitize_text_field( $parts[1] ) . ' | ' . $url
				: sanitize_text_field( $line );
		}
		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Parses the "Label | slug | url" textarea into a slug-keyed map.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private function parse_manual_links( $s ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $s['links_raw'] ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line, 3 ) ); // An address can have a | of its own.
			if ( count( $parts ) < 3 || '' === esc_url_raw( $parts[2] ) ) {
				continue;
			}
			$slug = sanitize_title( $parts[1] );
			if ( '' === $slug ) {
				continue;
			}
			$out[ $slug ] = array(
				'label' => $parts[0],
				'url'   => $parts[2],
			);
		}
		return $out;
	}

	/**
	 * The request path, without slashes at either end.
	 *
	 * @return string
	 */
	private function current_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
	}

	/**
	 * True for browser prefetch/prerender requests (not a real tap).
	 *
	 * @return bool
	 */
	private function is_prefetch() {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $h ) {
			$value = isset( $_SERVER[ $h ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ) : '';
			if ( preg_match( '/prefetch|prerender|preview/i', $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when the Referer is this site (the visitor tapped a button on our page).
	 *
	 * @return bool
	 */
	private function is_from_site() {
		$ref = wp_get_raw_referer();
		return $ref && $this->same_host( $ref );
	}

	/**
	 * True for crawlers, link previews and requests with no user agent.
	 *
	 * @return bool
	 */
	private function is_bot() {
		$ua = $this->user_agent();
		if ( '' === $ua ) {
			return true;
		}
		return (bool) preg_match( '/bot|crawl|spider|slurp|bing|preview|facebookexternalhit|whatsapp|telegram|monitor|ping|headless/i', $ua );
	}
}

new Link_In_Bio_Report();

register_activation_hook( __FILE__, array( 'Link_In_Bio_Report', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Link_In_Bio_Report', 'deactivate' ) );
