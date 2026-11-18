<?php
/**
 * One-time move from Razorfrog Link Report 2.1 (lrt_* names, folder link-report-tracker)
 * to Link in Bio Report 2.2. Only sites that ran the private 2.1 need it.
 *
 * Run with wp-cli after deactivating the old plugin and before activating the new one:
 *   wp eval-file migrate-from-2.1.php
 *
 * It renames the table, moves the four options to their new names, clears the old
 * scheduled report and the old visit-counter transients. Running it twice is harmless.
 *
 * @package Link_In_Bio_Report
 */

// phpcs:disable -- A wp-cli script, not part of the plugin.

global $wpdb;

$old_table = $wpdb->prefix . 'lrt_clicks';
$new_table = $wpdb->prefix . 'link_in_bio_report_clicks';
$has_old   = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) );
$has_new   = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) );

if ( $has_old && $has_new ) {
	WP_CLI::error( "Both $old_table and $new_table exist. Nothing changed; look at them by hand." );
}
if ( $has_old ) {
	$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $old_table ) );
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i RENAME TO %i', $old_table, $new_table ) );
	$moved = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) )
		? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new_table ) )
		: -1;
	if ( $moved !== $rows ) {
		WP_CLI::error( "Renaming $old_table to $new_table failed (expected $rows rows, found $moved). Options were not touched." );
	}
	WP_CLI::log( "Table: $old_table renamed to $new_table ($rows rows)." );
} else {
	WP_CLI::log( 'Table: no old table (already moved?).' );
}

$options = array(
	'lrt_settings'         => 'link_in_bio_report_settings',
	'lrt_auto_links'       => 'link_in_bio_report_auto_links',
	'lrt_db_version'       => 'link_in_bio_report_db_version',
	'lrt_settings_version' => 'link_in_bio_report_settings_version',
);
foreach ( $options as $old => $new ) {
	$value = get_option( $old, null );
	if ( null === $value ) {
		WP_CLI::log( "Option $old: not there." );
		continue;
	}
	if ( null !== get_option( $new, null ) ) {
		WP_CLI::warning( "Option $new already exists; left $old in place." );
		continue;
	}
	add_option( $new, $value, '', 'lrt_auto_links' === $old ? false : true );
	delete_option( $old );
	WP_CLI::log( "Option $old moved to $new." );
}

wp_clear_scheduled_hook( 'lrt_send_weekly_report' );
$wpdb->query(
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$wpdb->esc_like( '_transient_lrt_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_lrt_rl_' ) . '%'
	)
);
WP_CLI::success( 'Done. Now activate link-in-bio-report and check Settings → Link in Bio Report.' );
