<?php
/**
 * Plugin Name:       LinkVigil Link Health Monitor
 * Plugin URI:        https://brightsteptech.com/apps/link-health-monitor/
 * Description:       Finds broken links and missing images in your posts and pages, and lets you fix them in one click. Runs on your own site, no account needed. Nothing is checked until you press Scan now.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Brightstep Tech Inc
 * Author URI:        https://brightsteptech.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       linkvigil-link-health-monitor
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BLCB_VERSION', '1.0.0' );
define( 'BLCB_DB_VERSION', '1' );
define( 'BLCB_FILE', __FILE__ );
define( 'BLCB_DIR', plugin_dir_path( __FILE__ ) );
define( 'BLCB_URL', plugin_dir_url( __FILE__ ) );

require_once BLCB_DIR . 'includes/class-blcb-db.php';
require_once BLCB_DIR . 'includes/class-blcb-links.php';
require_once BLCB_DIR . 'includes/class-blcb-checker.php';
require_once BLCB_DIR . 'includes/class-blcb-scanner.php';
require_once BLCB_DIR . 'includes/class-blcb-editor.php';
require_once BLCB_DIR . 'includes/class-blcb-admin.php';

register_activation_hook( __FILE__, array( 'BLCB_Scanner', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BLCB_Scanner', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'BLCB_DB', 'maybe_upgrade' ) );
BLCB_Scanner::init();
BLCB_Admin::init();
