<?php
/**
 * Admin screen (Tools > Broken Links), dashboard widget, AJAX and form handlers.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class BLCB_Admin {

	const PAGE = 'blcb-broken-links';

	/**
	 * Most links shown in one list.
	 */
	const LIST_LIMIT = 100;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_action( 'wp_ajax_blcb_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_blcb_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_blcb_ping', array( __CLASS__, 'ajax_ping' ) );
		add_action( 'admin_post_blcb_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_blcb_save_settings', array( __CLASS__, 'handle_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BLCB_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Page URL.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'tools.php?page=' . self::PAGE );
	}

	/**
	 * Summary numbers.
	 *
	 * @return array broken, pages, unknown, suspects, total.
	 */
	public static function summary() {
		global $wpdb;
		$table = BLCB_DB::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$broken = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS links, COUNT(DISTINCT post_id) AS pages FROM %i WHERE result = %s AND ignored = 0', $table, 'broken' ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$unknown = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE result = %s AND ignored = 0', $table, 'unknown' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE result <> %s', $table, 'pending' ) );
		return array(
			'broken'   => (int) $broken['links'],
			'pages'    => (int) $broken['pages'],
			'unknown'  => $unknown,
			'suspects' => BLCB_Scanner::count_suspects(),
			'total'    => $total,
		);
	}

	/**
	 * "3 broken links on 2 pages" or "No broken links found".
	 *
	 * @param array $s Summary.
	 * @return string
	 */
	public static function headline( $s ) {
		if ( ! $s['broken'] ) {
			return __( 'No broken links found', 'linkvigil-link-health-monitor' );
		}
		$links = sprintf(
			/* translators: %d: number of broken links. */
			_n( '%d broken link', '%d broken links', $s['broken'], 'linkvigil-link-health-monitor' ),
			$s['broken']
		);
		$pages = sprintf(
			/* translators: %d: number of pages. */
			_n( '%d page', '%d pages', $s['pages'], 'linkvigil-link-health-monitor' ),
			$s['pages']
		);
		/* translators: 1: number of broken links with the word links, 2: number of pages with the word pages. */
		return sprintf( __( '%1$s on %2$s', 'linkvigil-link-health-monitor' ), $links, $pages );
	}

	/**
	 * "Last scan: 5 mins ago" text.
	 *
	 * @param array $state State.
	 * @return string
	 */
	public static function last_scan_text( $state ) {
		if ( empty( $state['finished'] ) ) {
			return __( 'Not scanned yet', 'linkvigil-link-health-monitor' );
		}
		/* translators: %s: time, like "5 mins". */
		return sprintf( __( 'Last scan: %s ago', 'linkvigil-link-health-monitor' ), human_time_diff( (int) $state['finished'] ) );
	}

	/**
	 * Tools menu entry with a count bubble.
	 */
	public static function menu() {
		$title = __( 'Broken Links', 'linkvigil-link-health-monitor' );
		$menu  = $title;
		if ( current_user_can( 'manage_options' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, one indexed count.
			$broken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE result = %s AND ignored = 0', BLCB_DB::table(), 'broken' ) );
			if ( $broken ) {
				$menu .= ' <span class="awaiting-mod"><span class="pending-count">' . number_format_i18n( $broken ) . '</span></span>';
			}
		}
		add_management_page( $title, $menu, 'manage_options', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Check links', 'linkvigil-link-health-monitor' ) . '</a>' );
		return $links;
	}

	/**
	 * Scripts and styles.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$is_page = ( 'tools_page_' . self::PAGE === $hook );

		if ( $is_page || 'index.php' === $hook ) {
			wp_enqueue_style( 'blcb-admin', BLCB_URL . 'assets/admin.css', array(), BLCB_VERSION );
		}

		if ( $is_page ) {
			$state = BLCB_Scanner::state();
			wp_enqueue_script( 'blcb-admin', BLCB_URL . 'assets/admin.js', array(), BLCB_VERSION, true );
			wp_localize_script(
				'blcb-admin',
				'BLCB_DATA',
				array(
					'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'blcb_ajax' ),
					'running'  => (bool) $state['running'],
					'progress' => BLCB_Scanner::progress( $state ),
					'i18n'     => array(
						'starting' => __( 'Starting scan', 'linkvigil-link-health-monitor' ),
						'error'    => __( 'The scan stopped. Reload the page to continue.', 'linkvigil-link-health-monitor' ),
						'unlink'   => __( 'Remove this link from the post? The text stays. You can undo this.', 'linkvigil-link-health-monitor' ),
					),
				)
			);
			return;
		}

		// Catch-up when WP-Cron is late or off: one quiet background request from an admin page.
		if ( BLCB_Scanner::catch_up_due() && ! get_transient( 'blcb_ping_sent' ) ) {
			set_transient( 'blcb_ping_sent', 1, 2 * MINUTE_IN_SECONDS );
			wp_enqueue_script( 'blcb-catchup', BLCB_URL . 'assets/catchup.js', array(), BLCB_VERSION, true );
			wp_localize_script(
				'blcb-catchup',
				'BLCB_PING',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'blcb_ajax' ),
				)
			);
		}
	}

	/**
	 * Check AJAX nonce and capability.
	 */
	private static function ajax_guard() {
		check_ajax_referer( 'blcb_ajax' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'linkvigil-link-health-monitor' ) ), 403 );
		}
	}

	/**
	 * Data sent back to the page after a step.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function step_response( $state ) {
		$progress = BLCB_Scanner::progress( $state );
		return array(
			'running' => (bool) $state['running'],
			'busy'    => ! empty( $state['busy'] ),
			'percent' => $progress['percent'],
			'message' => $progress['message'],
		);
	}

	/**
	 * AJAX: start a manual scan.
	 */
	public static function ajax_start() {
		self::ajax_guard();
		$state = BLCB_Scanner::start( 'manual' );
		BLCB_Scanner::schedule_next( $state ); // Goes on through WP-Cron if the page is closed.
		wp_send_json_success( self::step_response( $state ) );
	}

	/**
	 * AJAX: run one short step.
	 */
	public static function ajax_step() {
		self::ajax_guard();
		BLCB_Scanner::take_over();
		$state = BLCB_Scanner::step( 3, 25 );
		wp_send_json_success( self::step_response( $state ) );
	}

	/**
	 * AJAX: background catch-up ping.
	 */
	public static function ajax_ping() {
		self::ajax_guard();
		$state = BLCB_Scanner::catch_up();
		wp_send_json_success( self::step_response( $state ) );
	}

	/**
	 * Save a notice for the next page view.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message.
	 * @param array  $undo    Optional undo info (token, post_id).
	 */
	private static function notice( $type, $message, $undo = array() ) {
		set_transient(
			'blcb_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'undo'    => $undo,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Row buttons: unlink, replace, ignore, unignore, recheck, undo.
	 */
	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'linkvigil-link-health-monitor' ), 403 );
		}
		check_admin_referer( 'blcb_action' );

		$do  = isset( $_POST['blcb_do'] ) ? sanitize_key( wp_unslash( $_POST['blcb_do'] ) ) : '';
		$id  = isset( $_POST['blcb_row'] ) ? absint( $_POST['blcb_row'] ) : 0;
		$row = $id ? BLCB_Editor::row( $id ) : null;

		if ( 'undo' === $do ) {
			$token = isset( $_POST['blcb_token'] ) ? sanitize_text_field( wp_unslash( $_POST['blcb_token'] ) ) : '';
			$done  = BLCB_Editor::undo( $token );
			if ( is_wp_error( $done ) ) {
				self::notice( 'error', $done->get_error_message() );
			} else {
				self::notice( 'success', __( 'Undone. The post is back as it was.', 'linkvigil-link-health-monitor' ) );
			}
		} elseif ( 'unignore' === $do ) {
			$hash = isset( $_POST['blcb_hash'] ) ? sanitize_key( wp_unslash( $_POST['blcb_hash'] ) ) : '';
			if ( preg_match( '/^[a-f0-9]{32}$/', $hash ) ) {
				BLCB_Editor::unignore( $hash );
				BLCB_Scanner::schedule_next( BLCB_Scanner::state() );
				self::notice( 'success', __( 'This link will be checked again.', 'linkvigil-link-health-monitor' ) );
			}
		} elseif ( ! $row ) {
			self::notice( 'error', __( 'That link is no longer in the list. Run a new scan.', 'linkvigil-link-health-monitor' ) );
		} elseif ( 'ignore' === $do ) {
			BLCB_Editor::ignore( $row['url_hash'], $row['url'] );
			self::notice( 'success', __( 'Ignored. This link will not be shown or checked any more.', 'linkvigil-link-health-monitor' ) );
		} elseif ( 'recheck' === $do ) {
			$result = BLCB_Editor::recheck( $row );
			if ( 'ok' === $result['result'] ) {
				self::notice( 'success', __( 'This link works now.', 'linkvigil-link-health-monitor' ) );
			} else {
				/* translators: %s: status in plain words, like "Page not found". */
				self::notice( 'error', sprintf( __( 'Checked again: %s.', 'linkvigil-link-health-monitor' ), BLCB_Checker::label( 'broken' === $result['result'] ? 'broken' : $result['result'], $result['reason'] ) ) . ' ' . BLCB_Checker::explain( $result['reason'], $result['code'] ) );
			}
		} elseif ( 'unlink' === $do || 'replace' === $do ) {
			if ( ! current_user_can( 'edit_post', (int) $row['post_id'] ) ) {
				wp_die( esc_html__( 'You are not allowed to edit this post.', 'linkvigil-link-health-monitor' ), 403 );
			}
			if ( 'unlink' === $do ) {
				$done = BLCB_Editor::unlink( $row );
			} else {
				$new  = isset( $_POST['blcb_new_url'] ) ? sanitize_text_field( wp_unslash( $_POST['blcb_new_url'] ) ) : '';
				$done = BLCB_Editor::replace( $row, $new );
			}
			if ( is_wp_error( $done ) ) {
				self::notice( 'error', $done->get_error_message() );
			} else {
				$title   = get_the_title( $done['post_id'] );
				$message = 'unlink' === $do
					/* translators: %s: post title. */
					? sprintf( __( 'Link removed from "%s". The text stays.', 'linkvigil-link-health-monitor' ), $title )
					/* translators: %s: post title. */
					: sprintf( __( 'Link changed in "%s".', 'linkvigil-link-health-monitor' ), $title );
				self::notice( 'success', $message, $done );
			}
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Save "More options".
	 */
	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'linkvigil-link-health-monitor' ), 403 );
		}
		check_admin_referer( 'blcb_save_settings' );

		$types = isset( $_POST['blcb_post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['blcb_post_types'] ) ) : array();
		$types = array_values( array_intersect( $types, array_keys( self::public_post_types() ) ) );
		$email = isset( $_POST['blcb_email_to'] ) ? sanitize_email( wp_unslash( $_POST['blcb_email_to'] ) ) : '';

		update_option(
			'blcb_settings',
			array(
				'post_types' => $types ? $types : array( 'post', 'page' ),
				'weekly_on'  => empty( $_POST['blcb_weekly_on'] ) ? 0 : 1,
				'email_on'   => empty( $_POST['blcb_email_on'] ) ? 0 : 1,
				'email_to'   => $email,
			),
			false
		);
		BLCB_Scanner::sync_schedule();
		self::notice( 'success', __( 'Options saved. They apply from the next scan.', 'linkvigil-link-health-monitor' ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Public post types an owner can choose.
	 *
	 * @return array name => label.
	 */
	private static function public_post_types() {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$out[ $type->name ] = $type->labels->name;
		}
		return $out;
	}

	/**
	 * Links of one result kind.
	 *
	 * @param string $result broken or unknown.
	 * @return array[]
	 */
	private static function rows( $result ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE result = %s AND ignored = 0 ORDER BY post_id DESC, id ASC LIMIT %d', BLCB_DB::table(), $result, self::LIST_LIMIT ), ARRAY_A );
	}

	/**
	 * Hidden form fields for a row action.
	 *
	 * @param string $what Action.
	 * @param int    $row  Row ID.
	 */
	private static function form_fields( $what, $row ) {
		wp_nonce_field( 'blcb_action' );
		echo '<input type="hidden" name="action" value="blcb_action">';
		echo '<input type="hidden" name="blcb_do" value="' . esc_attr( $what ) . '">';
		echo '<input type="hidden" name="blcb_row" value="' . esc_attr( (string) $row ) . '">';
	}

	/**
	 * One link card.
	 *
	 * @param array $row Row.
	 */
	private static function render_item( $row ) {
		$post      = get_post( (int) $row['post_id'] );
		$title     = $post ? get_the_title( $post ) : '';
		$title     = '' !== $title ? $title : __( '(no title)', 'linkvigil-link-health-monitor' );
		$is_broken = 'broken' === $row['result'];
		$can_edit  = $post && current_user_can( 'edit_post', $post->ID );
		$action    = admin_url( 'admin-post.php' );
		$id        = (int) $row['id'];
		?>
		<li class="blcb-item">
			<div class="blcb-item__head">
				<span class="blcb-pill <?php echo $is_broken ? 'blcb-pill--bad' : 'blcb-pill--unknown'; ?>"><?php echo esc_html( BLCB_Checker::label( $row['result'], $row['reason'] ) ); ?></span>
				<a class="blcb-item__url" href="<?php echo esc_url( $row['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $row['url'] ); ?></a>
			</div>
			<p class="blcb-item__meta">
				<?php if ( 'img' === $row['tag'] ) : ?>
					<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
				<?php endif; ?>
				<?php if ( '' !== $row['link_text'] ) : ?>
					<span class="blcb-item__text">&ldquo;<?php echo esc_html( $row['link_text'] ); ?>&rdquo;</span>
				<?php endif; ?>
				<?php esc_html_e( 'in', 'linkvigil-link-health-monitor' ); ?>
				<?php if ( $post ) : ?>
					<a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $title ); ?></a>
				<?php endif; ?>
				<span class="blcb-item__why"><?php echo esc_html( BLCB_Checker::explain( $row['reason'], (int) $row['http_code'] ) ); ?></span>
			</p>
			<div class="blcb-item__actions">
				<?php if ( $can_edit ) : ?>
					<a class="button" href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php esc_html_e( 'Edit post', 'linkvigil-link-health-monitor' ); ?></a>
					<?php if ( 'a' === $row['tag'] ) : ?>
						<form method="post" action="<?php echo esc_url( $action ); ?>" class="blcb-inline blcb-confirm">
							<?php self::form_fields( 'unlink', $id ); ?>
							<button type="submit" class="button"><?php esc_html_e( 'Unlink', 'linkvigil-link-health-monitor' ); ?></button>
						</form>
					<?php endif; ?>
					<button type="button" class="button blcb-replace-toggle" aria-expanded="false" aria-controls="blcb-replace-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'Replace URL', 'linkvigil-link-health-monitor' ); ?></button>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( $action ); ?>" class="blcb-inline">
					<?php self::form_fields( 'recheck', $id ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Recheck', 'linkvigil-link-health-monitor' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( $action ); ?>" class="blcb-inline">
					<?php self::form_fields( 'ignore', $id ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Ignore', 'linkvigil-link-health-monitor' ); ?></button>
				</form>
			</div>
			<?php if ( $can_edit ) : ?>
				<form method="post" action="<?php echo esc_url( $action ); ?>" class="blcb-replace" id="blcb-replace-<?php echo esc_attr( (string) $id ); ?>" hidden>
					<?php self::form_fields( 'replace', $id ); ?>
					<label for="blcb-new-<?php echo esc_attr( (string) $id ); ?>"><?php esc_html_e( 'New web address', 'linkvigil-link-health-monitor' ); ?></label>
					<input type="url" required class="regular-text" id="blcb-new-<?php echo esc_attr( (string) $id ); ?>" name="blcb_new_url" placeholder="https://" value="">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'linkvigil-link-health-monitor' ); ?></button>
				</form>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Notice saved by the last action.
	 */
	private static function render_notice() {
		$key    = 'blcb_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$class = 'success' === $notice['type'] ? 'notice-success' : 'notice-error';
		?>
		<div class="notice <?php echo esc_attr( $class ); ?> blcb-notice">
			<div class="blcb-notice__body">
				<span><?php echo esc_html( $notice['message'] ); ?></span>
				<?php if ( ! empty( $notice['undo']['token'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blcb-inline">
						<?php wp_nonce_field( 'blcb_action' ); ?>
						<input type="hidden" name="action" value="blcb_action">
						<input type="hidden" name="blcb_do" value="undo">
						<input type="hidden" name="blcb_token" value="<?php echo esc_attr( $notice['undo']['token'] ); ?>">
						<button type="submit" class="button button-small"><?php esc_html_e( 'Undo', 'linkvigil-link-health-monitor' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The Broken Links page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state    = BLCB_Scanner::state();
		$s        = self::summary();
		$settings = BLCB_Scanner::settings();
		$never    = empty( $state['finished'] );
		$tone     = $never ? 'empty' : ( $s['broken'] ? 'bad' : 'good' );
		$icon     = 'good' === $tone ? 'yes-alt' : ( 'bad' === $tone ? 'editor-unlink' : 'admin-links' );
		?>
		<div class="wrap blcb">
			<h1><?php esc_html_e( 'Broken Links', 'linkvigil-link-health-monitor' ); ?></h1>
			<?php self::render_notice(); ?>

			<div class="blcb-hero blcb-hero--<?php echo esc_attr( $tone ); ?>">
				<span class="blcb-hero__icon dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<div class="blcb-hero__main">
					<p class="blcb-hero__title">
						<?php
						if ( $never && $state['running'] ) {
							esc_html_e( 'Scanning your site', 'linkvigil-link-health-monitor' );
						} elseif ( $never ) {
							esc_html_e( 'Find broken links on your site', 'linkvigil-link-health-monitor' );
						} else {
							echo esc_html( self::headline( $s ) );
						}
						?>
					</p>
					<p class="blcb-hero__sub">
						<?php
						if ( $never && $state['running'] ) {
							esc_html_e( 'The first scan takes a few minutes. You can leave this page; it goes on in the background.', 'linkvigil-link-health-monitor' );
						} elseif ( $never ) {
							esc_html_e( 'Press Scan now to check the links in your posts and pages. Nothing is checked before you do.', 'linkvigil-link-health-monitor' );
						} else {
							echo esc_html( self::last_scan_text( $state ) );
							if ( $s['total'] ) {
								echo ' &middot; ';
								/* translators: %s: number of links. */
								echo esc_html( sprintf( _n( '%s link checked', '%s links checked', $s['total'], 'linkvigil-link-health-monitor' ), number_format_i18n( $s['total'] ) ) );
							}
							echo ' &middot; ';
							if ( empty( $settings['weekly_on'] ) ) {
								esc_html_e( 'Weekly re-check: off (turn it on under More options)', 'linkvigil-link-health-monitor' );
							} else {
								esc_html_e( 'Weekly re-check: on', 'linkvigil-link-health-monitor' );
							}
						}
						?>
					</p>
				</div>
				<div class="blcb-hero__action">
					<button type="button" class="button button-primary button-hero" id="blcb-scan" <?php disabled( $state['running'] ); ?>><?php esc_html_e( 'Scan now', 'linkvigil-link-health-monitor' ); ?></button>
				</div>
				<div class="blcb-progress" id="blcb-progress" <?php echo $state['running'] ? '' : 'hidden'; ?>>
					<div class="blcb-progress__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span class="blcb-progress__bar"></span></div>
					<p class="blcb-progress__text" aria-live="polite"></p>
				</div>
			</div>

			<?php if ( $s['suspects'] ) : ?>
				<p class="blcb-note">
					<?php
					/* translators: %d: number of links. */
					echo esc_html( sprintf( _n( '%d link failed once. It will be checked again later before it is called broken.', '%d links failed once. They will be checked again later before they are called broken.', $s['suspects'], 'linkvigil-link-health-monitor' ), $s['suspects'] ) );
					?>
				</p>
			<?php endif; ?>

			<?php
			$broken = $s['broken'] ? self::rows( 'broken' ) : array();
			if ( $broken ) :
				?>
				<ul class="blcb-list">
					<?php
					foreach ( $broken as $row ) {
						self::render_item( $row );
					}
					?>
				</ul>
				<?php if ( $s['broken'] > count( $broken ) ) : ?>
					<p class="blcb-note">
						<?php
						/* translators: %d: number of links shown. */
						echo esc_html( sprintf( __( 'Showing the first %d. Fix or ignore these to see the rest.', 'linkvigil-link-health-monitor' ), count( $broken ) ) );
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( $s['unknown'] ) : ?>
				<details class="blcb-section">
					<summary>
						<?php
						/* translators: %d: number of links. */
						echo esc_html( sprintf( __( 'Could not check (%d)', 'linkvigil-link-health-monitor' ), $s['unknown'] ) );
						?>
					</summary>
					<p class="description"><?php esc_html_e( 'These sites did not let us check them (they block automatic visits, were slow, or asked us to wait). They are not counted as broken. Open a link to see it yourself.', 'linkvigil-link-health-monitor' ); ?></p>
					<ul class="blcb-list">
						<?php
						foreach ( self::rows( 'unknown' ) as $row ) {
							self::render_item( $row );
						}
						?>
					</ul>
				</details>
			<?php endif; ?>

			<?php self::render_options( $settings ); ?>
		</div>
		<?php
	}

	/**
	 * "More options": post types, e-mail, ignored links.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_options( $settings ) {
		$ignored = (array) get_option( 'blcb_ignored', array() );
		$to      = $settings['email_to'] ? $settings['email_to'] : get_option( 'admin_email' );
		?>
		<details class="blcb-section blcb-more">
			<summary><?php esc_html_e( 'More options', 'linkvigil-link-health-monitor' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'blcb_save_settings' ); ?>
				<input type="hidden" name="action" value="blcb_save_settings">
				<fieldset class="blcb-field">
					<legend><?php esc_html_e( 'Check links in', 'linkvigil-link-health-monitor' ); ?></legend>
					<?php foreach ( self::public_post_types() as $name => $label ) : ?>
						<label><input type="checkbox" name="blcb_post_types[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="blcb-field">
					<legend><?php esc_html_e( 'Weekly re-check', 'linkvigil-link-health-monitor' ); ?></legend>
					<label><input type="checkbox" name="blcb_weekly_on" id="blcb-weekly-on" value="1" <?php checked( ! empty( $settings['weekly_on'] ) ); ?>> <?php esc_html_e( 'Re-check links every week', 'linkvigil-link-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off by default. When on, your site requests the linked web addresses once a week in the background (WP-Cron), and checks links you add to posts. When off, links are checked only when you press Scan now or Recheck.', 'linkvigil-link-health-monitor' ); ?></p>
				</fieldset>
				<fieldset class="blcb-field">
					<legend><?php esc_html_e( 'Weekly e-mail', 'linkvigil-link-health-monitor' ); ?></legend>
					<label><input type="checkbox" name="blcb_email_on" value="1" <?php checked( ! empty( $settings['email_on'] ) ); ?>> <?php esc_html_e( 'E-mail me when the weekly re-check finds new broken links', 'linkvigil-link-health-monitor' ); ?></label>
					<p class="description"><?php esc_html_e( 'Only sent when the weekly re-check is on.', 'linkvigil-link-health-monitor' ); ?></p>
					<label class="blcb-block-label" for="blcb-email-to"><?php esc_html_e( 'Send to', 'linkvigil-link-health-monitor' ); ?></label>
					<input type="email" class="regular-text" id="blcb-email-to" name="blcb_email_to" value="<?php echo esc_attr( $to ); ?>">
				</fieldset>
				<?php submit_button( __( 'Save options', 'linkvigil-link-health-monitor' ), 'secondary', 'submit', false ); ?>
			</form>

			<?php if ( $ignored ) : ?>
				<h3><?php esc_html_e( 'Ignored links', 'linkvigil-link-health-monitor' ); ?></h3>
				<ul class="blcb-ignored">
					<?php foreach ( $ignored as $hash => $url ) : ?>
						<li>
							<span><?php echo esc_html( $url ); ?></span>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="blcb-inline">
								<?php wp_nonce_field( 'blcb_action' ); ?>
								<input type="hidden" name="action" value="blcb_action">
								<input type="hidden" name="blcb_do" value="unignore">
								<input type="hidden" name="blcb_hash" value="<?php echo esc_attr( $hash ); ?>">
								<button type="submit" class="button-link"><?php esc_html_e( 'Stop ignoring', 'linkvigil-link-health-monitor' ); ?></button>
							</form>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</details>
		<?php
	}

	/**
	 * Dashboard widget with the count.
	 */
	public static function dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'blcb_dashboard', __( 'Broken Links', 'linkvigil-link-health-monitor' ), array( __CLASS__, 'render_widget' ) );
	}

	/**
	 * Widget body.
	 */
	public static function render_widget() {
		$state = BLCB_Scanner::state();
		$s     = self::summary();
		$never = empty( $state['finished'] );
		?>
		<div class="blcb-widget blcb-widget--<?php echo esc_attr( $never ? 'empty' : ( $s['broken'] ? 'bad' : 'good' ) ); ?>">
			<p class="blcb-widget__title">
				<?php
				if ( $never ) {
					esc_html_e( 'Not scanned yet', 'linkvigil-link-health-monitor' );
				} else {
					echo esc_html( self::headline( $s ) );
				}
				?>
			</p>
			<?php if ( ! $never ) : ?>
				<p class="blcb-widget__sub"><?php echo esc_html( self::last_scan_text( $state ) ); ?></p>
			<?php endif; ?>
			<p><a class="button" href="<?php echo esc_url( self::page_url() ); ?>"><?php echo $s['broken'] ? esc_html__( 'Fix broken links', 'linkvigil-link-health-monitor' ) : esc_html__( 'Open Broken Links', 'linkvigil-link-health-monitor' ); ?></a></p>
		</div>
		<?php
	}
}
