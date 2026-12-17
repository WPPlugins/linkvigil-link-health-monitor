<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop the plugin's own table on uninstall.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'blcb_links' ) );

foreach ( array( 'blcb_settings', 'blcb_state', 'blcb_ignored', 'blcb_db_version', 'blcb_lock' ) as $blcb_option ) {
	delete_option( $blcb_option );
}

// Transients: notices, undo data, DNS probe, ping throttle.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of the plugin's transients.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_blcb_' ) . '%', $wpdb->esc_like( '_transient_timeout_blcb_' ) . '%' ) );

wp_clear_scheduled_hook( 'blcb_weekly_scan' );
wp_clear_scheduled_hook( 'blcb_continue_scan' );
