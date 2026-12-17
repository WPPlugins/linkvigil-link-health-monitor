<?php
/**
 * Unlink, Replace URL and Undo: exact, string-level edits of one post.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Safe post edits.
 */
class BLCB_Editor {

	/**
	 * How long Undo stays available, in seconds.
	 */
	const UNDO_TTL = DAY_IN_SECONDS;

	/**
	 * Load a stored link row.
	 *
	 * @param int $id Row ID.
	 * @return array|null
	 */
	public static function row( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', BLCB_DB::table(), $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Remove the link but keep its text.
	 *
	 * @param array $row Link row.
	 * @return array|WP_Error Undo info (token, post_id) or error.
	 */
	public static function unlink( $row ) {
		if ( 'a' !== $row['tag'] ) {
			return new WP_Error( 'blcb_not_link', __( 'Images cannot be unlinked. Use Replace URL or edit the post.', 'linkvigil-link-health-monitor' ) );
		}
		$raw   = $row['raw_url'];
		$found = 0;
		$skip  = false;

		$edit = function ( $content ) use ( $raw, &$found, &$skip ) {
			return preg_replace_callback(
				'#<a\b([^>]*)>(.*?)</a>#is',
				function ( $m ) use ( $raw, &$found, &$skip ) {
					$href = BLCB_Links::attr( $m[1], 'href' );
					if ( null === $href || ! BLCB_Editor::same_url( $href, $raw ) ) {
						return $m[0];
					}
					$class = (string) BLCB_Links::attr( $m[1], 'class' );
					if ( false !== strpos( $class, 'wp-block-button__link' ) || false !== strpos( $class, 'wp-element-button' ) ) {
						$skip = true; // A button block needs its <a>; leave it to the editor.
						return $m[0];
					}
					++$found;
					return $m[2];
				},
				$content
			);
		};

		return self::apply_edit( $row, $edit, $found, $skip );
	}

	/**
	 * Replace the URL of the link or image with a new one.
	 *
	 * @param array  $row     Link row.
	 * @param string $new_url New URL.
	 * @return array|WP_Error
	 */
	public static function replace( $row, $new_url ) {
		$new_url = esc_url_raw( trim( $new_url ), array( 'http', 'https' ) );
		if ( '' === $new_url || ! preg_match( '#^https?://[^/\s]+#i', $new_url ) ) {
			return new WP_Error( 'blcb_bad_url', __( 'Please enter a full web address that starts with http:// or https://.', 'linkvigil-link-health-monitor' ) );
		}

		$raw   = $row['raw_url'];
		$attr  = 'img' === $row['tag'] ? 'src' : 'href';
		$tag   = 'img' === $row['tag'] ? 'img' : 'a';
		$value = esc_url( $new_url );
		$found = 0;
		$skip  = false;

		$edit = function ( $content ) use ( $raw, $attr, $tag, $value, &$found ) {
			return preg_replace_callback(
				'#<' . $tag . '\b[^>]*>#i',
				function ( $m ) use ( $raw, $attr, $value, &$found ) {
					$pattern = '/(\s' . $attr . '\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
					return preg_replace_callback(
						$pattern,
						function ( $a ) use ( $raw, $value, &$found ) {
							$old = isset( $a[4] ) && '' !== $a[4] ? $a[4] : ( isset( $a[3] ) && '' !== $a[3] ? $a[3] : $a[2] );
							if ( ! BLCB_Editor::same_url( $old, $raw ) ) {
								return $a[0];
							}
							++$found;
							return $a[1] . '"' . $value . '"';
						},
						$m[0],
						1
					);
				},
				$content
			);
		};

		return self::apply_edit( $row, $edit, $found, $skip );
	}

	/**
	 * Whether two raw attribute values point to the same URL.
	 *
	 * @param string $a Raw value.
	 * @param string $b Raw value.
	 * @return bool
	 */
	public static function same_url( $a, $b ) {
		if ( $a === $b ) {
			return true;
		}
		$da = trim( html_entity_decode( $a, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$db = trim( html_entity_decode( $b, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return $da === $db;
	}

	/**
	 * Whether the URL also sits inside block comment attributes (for example a Cover block),
	 * where a string edit of the HTML alone would make the block invalid.
	 *
	 * @param string $content Post content.
	 * @param string $raw     Raw URL.
	 * @return bool
	 */
	private static function in_block_attributes( $content, $raw ) {
		if ( ! preg_match_all( '/<!--\s+wp:[a-z0-9\/\-]+\s+(\{.*?\})\s+\/?-->/s', $content, $m ) ) {
			return false;
		}
		$decoded  = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$json     = substr( serialize_block_attributes( array( 'u' => $decoded ) ), 5, -1 );
		$escaped  = str_replace( '/', '\\/', $json );
		$needles  = array_unique( array_filter( array( $raw, $decoded, trim( $json, '"' ), trim( $escaped, '"' ) ) ) );
		$all_json = implode( "\n", $m[1] );
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $all_json, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block names in order, to make sure an edit did not change the block structure.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function block_signature( $content ) {
		$names = array();
		$walk  = function ( $blocks ) use ( &$walk, &$names ) {
			foreach ( $blocks as $block ) {
				$names[] = (string) $block['blockName'];
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $content ) );
		return md5( implode( '|', $names ) );
	}

	/**
	 * Run an edit on the post, check it, save it (revision), store Undo data.
	 *
	 * @param array    $row   Link row.
	 * @param callable $edit  Function content => new content.
	 * @param int      $found Matches, by reference from $edit.
	 * @param bool     $skip  Set by $edit when a match had to be left alone.
	 * @return array|WP_Error
	 */
	private static function apply_edit( $row, $edit, &$found, &$skip ) {
		$post = get_post( (int) $row['post_id'] );
		if ( ! $post ) {
			return new WP_Error( 'blcb_no_post', __( 'That post no longer exists.', 'linkvigil-link-health-monitor' ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'blcb_cap', __( 'You are not allowed to edit this post.', 'linkvigil-link-health-monitor' ) );
		}

		$old    = $post->post_content;
		$manual = new WP_Error( 'blcb_manual', __( 'This link is part of a block that must be changed in the editor. Use Edit post.', 'linkvigil-link-health-monitor' ) );

		if ( self::in_block_attributes( $old, $row['raw_url'] ) ) {
			return $manual;
		}

		$new = call_user_func( $edit, $old );
		if ( null === $new ) {
			return new WP_Error( 'blcb_regex', __( 'The post could not be read. Use Edit post.', 'linkvigil-link-health-monitor' ) );
		}
		if ( ! $found ) {
			return $skip ? $manual : new WP_Error( 'blcb_not_found', __( 'The link is no longer in this post. Run a new scan.', 'linkvigil-link-health-monitor' ) );
		}
		if ( self::block_signature( $old ) !== self::block_signature( $new ) ) {
			return $manual;
		}
		if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $new ) !== $new ) {
			return new WP_Error( 'blcb_kses', __( 'Saving would remove other code from this post. Use Edit post.', 'linkvigil-link-health-monitor' ) );
		}

		$saved = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_slash( $new ),
			),
			true
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$after = get_post( $post->ID );
		$token = wp_generate_password( 20, false );
		set_transient(
			'blcb_undo_' . $token,
			array(
				'post_id' => $post->ID,
				'user_id' => get_current_user_id(),
				'old'     => $old,
				'new_md5' => md5( $after->post_content ),
				'row'     => array_intersect_key( $row, array_flip( array( 'url_hash', 'result', 'reason', 'http_code', 'detail', 'fail_count', 'first_failed_gmt', 'last_checked_gmt', 'broken_since_gmt', 'checked_scan', 'notified' ) ) ),
			),
			self::UNDO_TTL
		);

		return array(
			'token'   => $token,
			'post_id' => $post->ID,
			'count'   => $found,
		);
	}

	/**
	 * Put the post back as it was before our edit (saved as a new revision).
	 *
	 * @param string $token Undo token.
	 * @return int|WP_Error Post ID.
	 */
	public static function undo( $token ) {
		global $wpdb;
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
		$data  = $token ? get_transient( 'blcb_undo_' . $token ) : false;
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'blcb_undo_gone', __( 'Undo is no longer available. Use the post revisions instead.', 'linkvigil-link-health-monitor' ) );
		}
		$post = get_post( (int) $data['post_id'] );
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'blcb_cap', __( 'You are not allowed to edit this post.', 'linkvigil-link-health-monitor' ) );
		}
		if ( md5( $post->post_content ) !== $data['new_md5'] ) {
			return new WP_Error( 'blcb_changed', __( 'The post was changed after the fix, so it was not undone. Use the post revisions instead.', 'linkvigil-link-health-monitor' ) );
		}

		$saved = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_slash( $data['old'] ),
			),
			true
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		delete_transient( 'blcb_undo_' . $token );

		// The save hook stored the link again as new; give it back its earlier status.
		$restore = $data['row'];
		$hash    = $restore['url_hash'];
		unset( $restore['url_hash'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update(
			BLCB_DB::table(),
			$restore,
			array(
				'post_id'  => $post->ID,
				'url_hash' => $hash,
			)
		);

		return $post->ID;
	}

	/**
	 * Ignore a URL everywhere (until "Stop ignoring").
	 *
	 * @param string $hash URL hash.
	 * @param string $url  URL.
	 */
	public static function ignore( $hash, $url ) {
		global $wpdb;
		$ignored          = (array) get_option( 'blcb_ignored', array() );
		$ignored[ $hash ] = $url;
		update_option( 'blcb_ignored', $ignored, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( BLCB_DB::table(), array( 'ignored' => 1 ), array( 'url_hash' => $hash ) );
	}

	/**
	 * Stop ignoring a URL.
	 *
	 * @param string $hash URL hash.
	 */
	public static function unignore( $hash ) {
		global $wpdb;
		$ignored = (array) get_option( 'blcb_ignored', array() );
		unset( $ignored[ $hash ] );
		update_option( 'blcb_ignored', $ignored, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update(
			BLCB_DB::table(),
			array(
				'ignored'      => 0,
				'checked_scan' => 0,
			),
			array( 'url_hash' => $hash )
		);
	}

	/**
	 * Check one URL again now.
	 *
	 * @param array $row Link row.
	 * @return array Result.
	 */
	public static function recheck( $row ) {
		$result = BLCB_Checker::check( $row['url'], microtime( true ) + 25 );
		if ( null === $result ) {
			$result = array(
				'result' => 'unknown',
				'reason' => 'timeout',
				'code'   => 0,
				'detail' => '',
			);
		}
		$state = BLCB_Scanner::state();
		BLCB_Scanner::apply( $row['url_hash'], $result, $state, BLCB_Scanner::CONFIRM_WAIT_MANUAL );
		BLCB_Scanner::schedule_next( $state );
		return $result;
	}
}
