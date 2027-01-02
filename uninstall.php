<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes the clicks table,
 * the plugin's options, its visit-counter transients and its scheduled jobs.
 * (Deactivating keeps everything.)
 *
 * @package Link_In_Bio_Report
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes this plugin's data from the current site.
 */
function link_in_bio_report_uninstall_site() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'link_in_bio_report_clicks' ) );

	foreach ( array( 'link_in_bio_report_settings', 'link_in_bio_report_auto_links', 'link_in_bio_report_db_version', 'link_in_bio_report_settings_version', 'link_in_bio_report_state' ) as $option ) {
		delete_option( $option );
	}

	// The per-IP visit counters (link_in_bio_report_rl_*) are short-lived transients; clear any left over.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API deletes transients by prefix.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( '_transient_link_in_bio_report_rl_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_link_in_bio_report_rl_' ) . '%'
		)
	);

	wp_clear_scheduled_hook( 'link_in_bio_report_send_report' );
	wp_clear_scheduled_hook( 'link_in_bio_report_cleanup' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $link_in_bio_report_site_id ) {
		switch_to_blog( $link_in_bio_report_site_id );
		link_in_bio_report_uninstall_site();
		restore_current_blog();
	}
} else {
	link_in_bio_report_uninstall_site();
}
