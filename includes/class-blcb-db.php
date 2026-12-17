<?php
/**
 * Database table for found links.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the links table.
 */
class BLCB_DB {

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'blcb_links';
	}

	/**
	 * Create or upgrade the table with dbDelta.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// One row per link per post. url_hash = md5 of the normalized absolute URL.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			url_hash char(32) NOT NULL DEFAULT '',
			url text NOT NULL,
			raw_url text NOT NULL,
			host varchar(191) NOT NULL DEFAULT '',
			tag varchar(8) NOT NULL DEFAULT 'a',
			link_text varchar(255) NOT NULL DEFAULT '',
			result varchar(20) NOT NULL DEFAULT 'pending',
			reason varchar(30) NOT NULL DEFAULT '',
			http_code smallint(5) NOT NULL DEFAULT 0,
			detail varchar(255) NOT NULL DEFAULT '',
			fail_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			first_failed_gmt datetime NULL DEFAULT NULL,
			last_checked_gmt datetime NULL DEFAULT NULL,
			broken_since_gmt datetime NULL DEFAULT NULL,
			checked_scan bigint(20) unsigned NOT NULL DEFAULT 0,
			seen_scan bigint(20) unsigned NOT NULL DEFAULT 0,
			notified tinyint(1) unsigned NOT NULL DEFAULT 0,
			ignored tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY post_url (post_id,url_hash),
			KEY url_hash (url_hash),
			KEY result (result,ignored),
			KEY checked_scan (checked_scan)
		) {$charset};";

		dbDelta( $sql );
		update_option( 'blcb_db_version', BLCB_DB_VERSION, false );
	}

	/**
	 * Run install when the stored schema version is old.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'blcb_db_version' ) !== BLCB_DB_VERSION ) {
			self::install();
		}
	}
}
