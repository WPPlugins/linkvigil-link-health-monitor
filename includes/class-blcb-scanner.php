<?php
/**
 * Scan state machine: read posts, check links, confirm failures, send the e-mail.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs scans in small time-boxed steps (AJAX while the page is open, WP-Cron otherwise).
 */
class BLCB_Scanner {

	/**
	 * Seconds between two failures before a background scan calls a link broken.
	 */
	const CONFIRM_WAIT_AUTO = 3600;

	/**
	 * Seconds between two failures in a scan started with "Scan now".
	 */
	const CONFIRM_WAIT_MANUAL = 10;

	/**
	 * Least seconds between two requests to the same host.
	 */
	const HOST_GAP = 1.0;

	/**
	 * Posts read per database batch.
	 */
	const POST_BATCH = 20;

	/**
	 * Hook names.
	 */
	const HOOK_WEEKLY   = 'blcb_weekly_scan';
	const HOOK_CONTINUE = 'blcb_continue_scan';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK_WEEKLY, array( __CLASS__, 'cron_weekly' ) );
		add_action( self::HOOK_CONTINUE, array( __CLASS__, 'cron_continue' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( 'BLCB_Links', 'forget_post' ) );
	}

	/**
	 * Activation: table and default settings only. Nothing is scheduled and no URL is requested:
	 * checks start only when an administrator presses "Scan now", and the weekly re-check
	 * runs only after the administrator turns it on under "More options".
	 */
	public static function activate() {
		BLCB_DB::install();
		add_option( 'blcb_settings', self::default_settings(), '', false );
	}

	/**
	 * Deactivation: remove scheduled events and turn the weekly re-check off,
	 * so a later activation again starts with nothing scheduled.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		wp_clear_scheduled_hook( self::HOOK_CONTINUE );
		delete_option( 'blcb_lock' );
		$settings = get_option( 'blcb_settings' );
		if ( is_array( $settings ) && ! empty( $settings['weekly_on'] ) ) {
			$settings['weekly_on'] = 0;
			update_option( 'blcb_settings', $settings, false );
		}
		$state = get_option( 'blcb_state' );
		if ( is_array( $state ) && ! empty( $state['running'] ) ) {
			$state['running'] = false;
			$state['phase']   = 'done';
			update_option( 'blcb_state', $state, false );
		}
	}

	/**
	 * Whether the administrator turned on the weekly re-check (off by default).
	 *
	 * @return bool
	 */
	public static function weekly_on() {
		$settings = self::settings();
		return ! empty( $settings['weekly_on'] );
	}

	/**
	 * Make the weekly WP-Cron event match the "Re-check links every week" option.
	 * On: schedule it (a week after the last scan, or in one hour if the last scan is older).
	 * Off: remove it, and remove pending background steps unless a scan is running.
	 */
	public static function sync_schedule() {
		$next = wp_next_scheduled( self::HOOK_WEEKLY );
		if ( self::weekly_on() ) {
			if ( ! $next ) {
				$state = self::state();
				$when  = (int) $state['finished'] + WEEK_IN_SECONDS;
				wp_schedule_event( max( time() + HOUR_IN_SECONDS, $when ), 'weekly', self::HOOK_WEEKLY );
			}
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		}
		$state = self::state();
		if ( ! $state['running'] ) {
			wp_clear_scheduled_hook( self::HOOK_CONTINUE );
		}
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'post_types' => array( 'post', 'page' ),
			'weekly_on'  => 0,
			'email_on'   => 1,
			'email_to'   => '',
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( 'blcb_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	/**
	 * Scan state.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( 'blcb_state', array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'scan_id'      => 0,
				'running'      => false,
				'mode'         => 'auto',
				'phase'        => 'done',
				'type_index'   => 0,
				'last_post_id' => 0,
				'posts_total'  => 0,
				'posts_done'   => 0,
				'started'      => 0,
				'finished'     => 0,
				'last_step'    => 0,
				'hosts'        => array(),
			)
		);
	}

	/**
	 * Save scan state.
	 *
	 * @param array $state State.
	 */
	private static function save_state( $state ) {
		update_option( 'blcb_state', $state, false );
	}

	/**
	 * Take the scan lock (atomic insert). Old locks (over 90 s) are taken over.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock, same pattern as WP_Upgrader::create_lock().
		$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", 'blcb_lock', time() ) );
		if ( $done ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the lock without cache.
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'blcb_lock' ) );
		if ( $since && $since < time() - 90 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Take over a stale lock atomically.
			$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", time(), 'blcb_lock', $since ) );
			return (bool) $taken;
		}
		return false;
	}

	/**
	 * Release the scan lock.
	 */
	private static function unlock() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row.
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'blcb_lock' ) );
		wp_cache_delete( 'blcb_lock', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Start a new full scan.
	 *
	 * @param string $mode manual or auto.
	 * @return array New state.
	 */
	public static function start( $mode ) {
		$state = self::state();
		$types = BLCB_Links::post_types();
		$count = 0;
		foreach ( $types as $type ) {
			$counts = wp_count_posts( $type );
			$count += isset( $counts->publish ) ? (int) $counts->publish : 0;
		}

		$state = array_merge(
			$state,
			array(
				'scan_id'      => (int) $state['scan_id'] + 1,
				'running'      => true,
				'mode'         => 'manual' === $mode ? 'manual' : 'auto',
				'phase'        => 'collect',
				'type_index'   => 0,
				'last_post_id' => 0,
				'posts_total'  => $count,
				'posts_done'   => 0,
				'started'      => time(),
				'last_step'    => time(),
				'hosts'        => array(),
			)
		);
		self::save_state( $state );
		return $state;
	}

	/**
	 * Run one time-boxed step of work.
	 *
	 * @param float $work_for Seconds during which new work may start.
	 * @param float $max_time Hard limit in seconds for the whole step.
	 * @return array State after the step, with 'busy' => true when another step holds the lock.
	 */
	public static function step( $work_for, $max_time ) {
		if ( ! self::lock() ) {
			$state         = self::state();
			$state['busy'] = true;
			return $state;
		}

		$t0       = microtime( true );
		$cutoff   = $t0 + $work_for;
		$deadline = $t0 + $max_time;

		try {
			$state = self::state();

			if ( $state['running'] && 'collect' === $state['phase'] ) {
				$state = self::collect( $state, $cutoff );
			}
			if ( $state['running'] && 'check' === $state['phase'] ) {
				$state = self::check_links( $state, $cutoff, $deadline, self::wait_for( $state ) );
			}
			if ( $state['running'] && 'confirm' === $state['phase'] ) {
				$state = self::confirm( $state, $cutoff, $deadline, self::wait_for( $state ) );
				if ( ! self::count_suspects() || ( 'auto' === $state['mode'] && ! self::count_suspects( self::CONFIRM_WAIT_AUTO ) ) ) {
					$state = self::finish( $state );
				}
			}
			if ( ! $state['running'] && self::weekly_on() ) {
				// Between scans (weekly re-check on only): new links from edited posts and pending second checks.
				$state = self::check_links( $state, $cutoff, $deadline, self::CONFIRM_WAIT_AUTO );
				$state = self::confirm( $state, $cutoff, $deadline, self::CONFIRM_WAIT_AUTO );
				// One e-mail per round: wait until every failed link had its second check.
				if ( ! self::is_page_request() && ! self::count_suspects() && ! self::count_pending() ) {
					self::maybe_send_email();
				}
			}

			$state['last_step'] = time();
			self::save_state( $state );
		} finally {
			self::unlock();
		}

		return $state;
	}

	/**
	 * True during an AJAX request from our admin page.
	 *
	 * @return bool
	 */
	private static function is_page_request() {
		return wp_doing_ajax() && ! empty( $_REQUEST['action'] ) && 'blcb_step' === $_REQUEST['action']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check; the handler verified the nonce.
	}

	/**
	 * Confirmation wait for this scan.
	 *
	 * @param array $state State.
	 * @return int
	 */
	private static function wait_for( $state ) {
		return 'manual' === $state['mode'] ? self::CONFIRM_WAIT_MANUAL : self::CONFIRM_WAIT_AUTO;
	}

	/**
	 * Phase 1: read published posts in batches and store their links.
	 *
	 * @param array $state  State.
	 * @param float $cutoff Stop starting new batches after this time.
	 * @return array
	 */
	private static function collect( $state, $cutoff ) {
		global $wpdb;
		$types = BLCB_Links::post_types();

		while ( microtime( true ) < $cutoff ) {
			$index = (int) $state['type_index'];
			if ( ! isset( $types[ $index ] ) ) {
				// All types read. Drop links of posts that are gone or no longer published.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE seen_scan < %d', BLCB_DB::table(), $state['scan_id'] ) );
				$state['phase'] = 'check';
				break;
			}

			// Keyset pagination: one post type at a time, by ID.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Light ID-only batch read, results change during the scan.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type = %s ORDER BY ID ASC LIMIT %d", (int) $state['last_post_id'], $types[ $index ], self::POST_BATCH ) );

			if ( empty( $ids ) ) {
				$state['type_index']   = $index + 1;
				$state['last_post_id'] = 0;
				continue;
			}

			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );
				if ( $post ) {
					BLCB_Links::sync_post( $post, (int) $state['scan_id'] );
				}
				$state['last_post_id'] = (int) $id;
				++$state['posts_done'];
			}
			self::save_state( $state );
		}

		return $state;
	}

	/**
	 * Phase 2: check each URL not yet checked in this scan, one request per host per second.
	 *
	 * @param array $state    State.
	 * @param float $cutoff   Stop starting new checks after this time.
	 * @param float $deadline Hard end.
	 * @param int   $wait     Seconds needed between two failures.
	 * @return array
	 */
	private static function check_links( $state, $cutoff, $deadline, $wait ) {
		global $wpdb;
		$table = BLCB_DB::table();

		while ( microtime( true ) < $cutoff ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$todo = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, MIN(url) AS url, MIN(host) AS host FROM %i WHERE checked_scan < %d AND ignored = 0 GROUP BY url_hash LIMIT 40', $table, $state['scan_id'] ), ARRAY_A );

			if ( empty( $todo ) ) {
				if ( $state['running'] && 'check' === $state['phase'] ) {
					$state['phase'] = 'confirm';
				}
				break;
			}

			$pick = self::pick_host( $todo, $state['hosts'] );
			if ( null === $pick ) {
				// Every host was asked less than a second ago: wait a moment, if time allows.
				if ( microtime( true ) + 0.5 >= $cutoff ) {
					break;
				}
				usleep( 300000 );
				continue;
			}

			$state['hosts'][ $pick['host'] ] = microtime( true );
			$result                          = BLCB_Checker::check( $pick['url'], $deadline );
			if ( null === $result ) {
				break;
			}
			self::apply( $pick['url_hash'], $result, $state, $wait );
		}

		// Keep only recent pacing entries.
		$now            = microtime( true );
		$state['hosts'] = array_filter(
			(array) $state['hosts'],
			function ( $t ) use ( $now ) {
				return $now - $t < 10;
			}
		);
		return $state;
	}

	/**
	 * Pick the first URL whose host was not asked in the last HOST_GAP seconds.
	 *
	 * @param array $todo  Candidate rows.
	 * @param array $hosts Host => last request time.
	 * @return array|null
	 */
	private static function pick_host( $todo, $hosts ) {
		$now = microtime( true );
		foreach ( $todo as $row ) {
			$last = isset( $hosts[ $row['host'] ] ) ? (float) $hosts[ $row['host'] ] : 0;
			if ( $now - $last >= self::HOST_GAP ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Phase 3: check failed links a second time, once enough time has passed since the first failure.
	 *
	 * @param array $state    State.
	 * @param float $cutoff   Stop starting new checks after this time.
	 * @param float $deadline Hard end.
	 * @param int   $wait     Seconds needed between the failures.
	 * @return array
	 */
	private static function confirm( $state, $cutoff, $deadline, $wait ) {
		global $wpdb;
		$table = BLCB_DB::table();

		while ( microtime( true ) < $cutoff ) {
			$before = gmdate( 'Y-m-d H:i:s', time() - $wait );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$todo = $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, MIN(url) AS url, MIN(host) AS host FROM %i WHERE result = %s AND ignored = 0 AND first_failed_gmt <= %s GROUP BY url_hash LIMIT 40', $table, 'suspect', $before ), ARRAY_A );
			if ( empty( $todo ) ) {
				break;
			}
			$pick = self::pick_host( $todo, $state['hosts'] );
			if ( null === $pick ) {
				if ( microtime( true ) + 0.5 >= $cutoff ) {
					break;
				}
				usleep( 300000 );
				continue;
			}
			$state['hosts'][ $pick['host'] ] = microtime( true );
			$result                          = BLCB_Checker::check( $pick['url'], $deadline );
			if ( null === $result ) {
				break;
			}
			self::apply( $pick['url_hash'], $result, $state, $wait );
		}
		return $state;
	}

	/**
	 * Store a check result for every row of a URL.
	 *
	 * A first failure makes the link "suspect". It becomes "broken" only when it fails again
	 * at least $wait seconds after the first failure.
	 *
	 * @param string $hash   URL hash.
	 * @param array  $result Result from BLCB_Checker::check().
	 * @param array  $state  State.
	 * @param int    $wait   Seconds needed between failures.
	 */
	public static function apply( $hash, $result, $state, $wait ) {
		global $wpdb;
		$table = BLCB_DB::table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$data = array(
			'result'           => $result['result'],
			'reason'           => $result['reason'],
			'http_code'        => $result['code'],
			'detail'           => $result['detail'],
			'last_checked_gmt' => $now,
			'checked_scan'     => (int) $state['scan_id'],
		);

		if ( 'broken' === $result['result'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$current = $wpdb->get_row( $wpdb->prepare( 'SELECT result, first_failed_gmt FROM %i WHERE url_hash = %s LIMIT 1', $table, $hash ), ARRAY_A );
			$prev    = $current ? $current['result'] : '';

			if ( 'broken' === $prev ) {
				unset( $data['result'] );
			} elseif ( 'suspect' === $prev && $current['first_failed_gmt'] && strtotime( $current['first_failed_gmt'] . ' UTC' ) <= time() - $wait ) {
				$data['fail_count']       = 2;
				$data['broken_since_gmt'] = $now;
				$data['notified']         = 0;
			} elseif ( 'suspect' === $prev ) {
				$data['result'] = 'suspect';
			} else {
				$data['result']           = 'suspect';
				$data['fail_count']       = 1;
				$data['first_failed_gmt'] = $now;
			}
		} else {
			$data['fail_count']       = 0;
			$data['first_failed_gmt'] = null;
			$data['broken_since_gmt'] = null;
			$data['notified']         = 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( $table, $data, array( 'url_hash' => $hash ) );
	}

	/**
	 * Number of URLs waiting for their second check.
	 *
	 * @param int $older_than Only count first failures at least this many seconds old (0 = all).
	 * @return int
	 */
	public static function count_suspects( $older_than = 0 ) {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - $older_than );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE result = %s AND ignored = 0 AND first_failed_gmt <= %s', BLCB_DB::table(), 'suspect', $before ) );
	}

	/**
	 * End the scan.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function finish( $state ) {
		global $wpdb;
		$state['running']  = false;
		$state['phase']    = 'done';
		$state['finished'] = time();
		if ( ! self::weekly_on() ) {
			// The background step queued for a closed page is no longer needed.
			wp_clear_scheduled_hook( self::HOOK_CONTINUE );
		}
		if ( 'manual' === $state['mode'] ) {
			// The owner saw these on screen; the e-mail is for links found in the background.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified = 1 WHERE result = %s', BLCB_DB::table(), 'broken' ) );
		}
		return $state;
	}

	/**
	 * Progress for the screen.
	 *
	 * @param array $state State.
	 * @return array percent (0-100), message.
	 */
	public static function progress( $state ) {
		global $wpdb;
		$table = BLCB_DB::table();

		if ( ! $state['running'] ) {
			return array(
				'percent' => 100,
				'message' => __( 'Scan finished.', 'linkvigil-link-health-monitor' ),
			);
		}
		if ( 'collect' === $state['phase'] ) {
			$total = max( 1, (int) $state['posts_total'] );
			$done  = min( $total, (int) $state['posts_done'] );
			return array(
				'percent' => (int) round( 2 + 13 * $done / $total ),
				/* translators: 1: posts read so far, 2: total posts. */
				'message' => sprintf( __( 'Reading posts: %1$d of %2$d', 'linkvigil-link-health-monitor' ), $done, $total ),
			);
		}
		if ( 'check' === $state['phase'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE ignored = 0', $table ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$done  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE ignored = 0 AND checked_scan >= %d', $table, $state['scan_id'] ) );
			$total = max( 1, $total );
			return array(
				'percent' => (int) round( 15 + 80 * min( $done, $total ) / $total ),
				/* translators: 1: links checked so far, 2: total links. */
				'message' => sprintf( __( 'Checking links: %1$d of %2$d', 'linkvigil-link-health-monitor' ), $done, $total ),
			);
		}
		$left = self::count_suspects();
		return array(
			'percent' => 97,
			/* translators: %d: number of links. */
			'message' => sprintf( _n( 'Checking %d failed link again to be sure', 'Checking %d failed links again to be sure', $left, 'linkvigil-link-health-monitor' ), $left ),
		);
	}

	/**
	 * Weekly WP-Cron event: start a background scan.
	 */
	public static function cron_weekly() {
		if ( ! self::weekly_on() ) {
			// Left over from a time the option was on: remove it and do nothing.
			self::sync_schedule();
			return;
		}
		$state = self::state();
		if ( ! $state['running'] ) {
			self::start( 'auto' );
		}
		self::cron_continue();
	}

	/**
	 * WP-Cron step (about 20 s at most), then schedule the next one if work remains.
	 */
	public static function cron_continue() {
		$state = self::state();
		if ( ! $state['running'] && ! self::weekly_on() ) {
			return;
		}
		$state = self::step( 10, 20 );
		self::schedule_next( $state );
	}

	/**
	 * Schedule the next background step when there is work left.
	 *
	 * @param array $state State.
	 */
	public static function schedule_next( $state ) {
		$when = 0;
		if ( ! $state['running'] && ! self::weekly_on() ) {
			// No scan started by the administrator and no weekly re-check: no background requests.
			return;
		}
		if ( $state['running'] || self::count_pending() ) {
			$when = time() + MINUTE_IN_SECONDS;
		} elseif ( self::count_suspects() ) {
			$when = self::next_confirm_time();
		}
		if ( ! $when ) {
			return;
		}
		$next = wp_next_scheduled( self::HOOK_CONTINUE );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK_CONTINUE );
		}
		wp_schedule_single_event( $when, self::HOOK_CONTINUE );
	}

	/**
	 * When the oldest suspect link may be checked again.
	 *
	 * @return int Unix time.
	 */
	private static function next_confirm_time() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$first = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(first_failed_gmt) FROM %i WHERE result = %s AND ignored = 0', BLCB_DB::table(), 'suspect' ) );
		$at    = $first ? strtotime( $first . ' UTC' ) + self::CONFIRM_WAIT_AUTO + 30 : time() + HOUR_IN_SECONDS;
		return max( time() + 30, $at );
	}

	/**
	 * Number of URLs never checked (for example, added by a post edit).
	 *
	 * @return int
	 */
	public static function count_pending() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE result = %s AND ignored = 0', BLCB_DB::table(), 'pending' ) );
	}

	/**
	 * Whether background work is late (cron off or not running). Used to fire a catch-up from admin pages.
	 *
	 * @return bool
	 */
	public static function catch_up_due() {
		$state = self::state();
		$now   = time();
		if ( $state['running'] ) {
			return $state['last_step'] < $now - 5 * MINUTE_IN_SECONDS;
		}
		if ( ! self::weekly_on() ) {
			return false;
		}
		if ( self::weekly_overdue() ) {
			return true;
		}
		if ( $state['last_step'] < $now - 10 * MINUTE_IN_SECONDS && ( self::count_pending() || self::count_suspects( self::CONFIRM_WAIT_AUTO + 10 * MINUTE_IN_SECONDS ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the weekly WP-Cron event is more than 15 minutes late (WP-Cron off or no traffic).
	 *
	 * @return bool
	 */
	private static function weekly_overdue() {
		$next = wp_next_scheduled( self::HOOK_WEEKLY );
		return $next && $next < time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Hand a running background scan to the open admin page: it then confirms failures after a short wait.
	 */
	public static function take_over() {
		$state = self::state();
		if ( $state['running'] && 'auto' === $state['mode'] ) {
			$state['mode'] = 'manual';
			self::save_state( $state );
		}
	}

	/**
	 * Catch-up work, called by the background AJAX ping from admin pages.
	 *
	 * @return array State.
	 */
	public static function catch_up() {
		$state = self::state();
		if ( ! $state['running'] && ! self::weekly_on() ) {
			return $state;
		}
		if ( ! $state['running'] && self::weekly_overdue() ) {
			// Run the missed weekly scan now and move the weekly event a week ahead.
			wp_clear_scheduled_hook( self::HOOK_WEEKLY );
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::HOOK_WEEKLY );
			self::start( 'auto' );
		}
		$state = self::step( 8, 20 );
		self::schedule_next( $state );
		return $state;
	}

	/**
	 * Re-read links when a post is saved; new links are checked by the next step.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! BLCB_Links::is_scannable( $post ) ) {
			BLCB_Links::forget_post( $post_id );
			return;
		}
		$state = self::state();
		$added = BLCB_Links::sync_post( $post, (int) $state['scan_id'] );
		if ( $added ) {
			self::schedule_next( $state );
		}
	}

	/**
	 * E-mail the site owner about broken links not reported before.
	 */
	public static function maybe_send_email() {
		global $wpdb;
		$settings = self::settings();
		if ( empty( $settings['email_on'] ) || empty( $settings['weekly_on'] ) ) {
			return;
		}
		$table = BLCB_DB::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, post_id, url, result, reason FROM %i WHERE result = %s AND notified = 0 AND ignored = 0 ORDER BY post_id LIMIT 200', $table, 'broken' ), ARRAY_A );
		if ( empty( $rows ) ) {
			return;
		}

		$to = is_email( $settings['email_to'] ) ? $settings['email_to'] : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return;
		}

		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$count = count( $rows );

		$lines = array();
		foreach ( $rows as $row ) {
			$title   = get_the_title( (int) $row['post_id'] );
			$lines[] = '- ' . $row['url'] . "\n  " . BLCB_Checker::label( $row['result'], $row['reason'] ) . ' / ' . wp_specialchars_decode( $title, ENT_QUOTES );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$all = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE result = %s AND notified = 0 AND ignored = 0', $table, 'broken' ) );
		if ( $all > $count ) {
			/* translators: %d: number of links not listed. */
			$lines[] = sprintf( __( '...and %d more.', 'linkvigil-link-health-monitor' ), $all - $count );
			$count   = $all;
		}
		/* translators: 1: number of links, 2: site name. */
		$subject = sprintf( _n( '%1$d new broken link on %2$s', '%1$d new broken links on %2$s', $count, 'linkvigil-link-health-monitor' ), $count, $site );

		$body = sprintf(
			/* translators: %s: site name. */
			__( 'The weekly check found new broken links on %s:', 'linkvigil-link-health-monitor' ),
			$site
		) . "\n\n" . implode( "\n", $lines ) . "\n\n";
		$body .= __( 'Fix them here:', 'linkvigil-link-health-monitor' ) . ' ' . admin_url( 'tools.php?page=blcb-broken-links' ) . "\n\n";
		$body .= __( 'To stop these e-mails, open "More options" on that page.', 'linkvigil-link-health-monitor' ) . "\n";

		if ( wp_mail( $to, $subject, $body ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified = 1 WHERE result = %s AND notified = 0 AND ignored = 0', $table, 'broken' ) );
		}
	}
}
