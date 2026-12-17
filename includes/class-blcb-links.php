<?php
/**
 * Finds links in post content and keeps the links table in step with posts.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Link extraction and storage.
 */
class BLCB_Links {

	/**
	 * Most links read from one post.
	 */
	const MAX_PER_POST = 500;

	/**
	 * Find the links (a href) and images (img src) in a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array[] Keyed by url hash: url, raw, host, tag, text.
	 */
	public static function extract( $post ) {
		$content = (string) $post->post_content;
		if ( '' === $content ) {
			return array();
		}

		// Comments (block delimiters included), scripts and styles hold no visible links.
		$content = preg_replace( '/<!--.*?-->/s', '', $content );
		$content = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $content );

		$base  = get_permalink( $post );
		$base  = $base ? $base : home_url( '/' );
		$links = array();

		if ( preg_match_all( '#<a\b([^>]*)>(.*?)</a>#is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$raw = self::attr( $m[1], 'href' );
				if ( null === $raw ) {
					continue;
				}
				$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $m[2] ) ) );
				if ( '' === $text && preg_match( '#<img\b#i', $m[2] ) ) {
					$text = __( '(image link)', 'linkvigil-link-health-monitor' );
				}
				self::add( $links, $raw, 'a', $text, $base );
			}
		}

		if ( preg_match_all( '#<img\b([^>]*)>#i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$raw = self::attr( $m[1], 'src' );
				if ( null === $raw ) {
					continue;
				}
				$alt = self::attr( $m[1], 'alt' );
				$alt = null === $alt ? '' : html_entity_decode( $alt, ENT_QUOTES, 'UTF-8' );
				self::add( $links, $raw, 'img', '' !== $alt ? $alt : __( '(image)', 'linkvigil-link-health-monitor' ), $base );
			}
		}

		return array_slice( $links, 0, self::MAX_PER_POST, true );
	}

	/**
	 * Read one attribute value (raw, as written in the HTML) from an attribute string.
	 *
	 * @param string $attrs Attribute part of a tag.
	 * @param string $name  Attribute name.
	 * @return string|null
	 */
	public static function attr( $attrs, $name ) {
		$pattern = '/(?:^|\s)' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i';
		if ( ! preg_match( $pattern, $attrs, $m ) ) {
			return null;
		}
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			return $m[3];
		}
		if ( isset( $m[2] ) && '' !== $m[2] ) {
			return $m[2];
		}
		return $m[1];
	}

	/**
	 * Normalize and add one link to the list.
	 *
	 * @param array  $links List, by reference.
	 * @param string $raw   Raw attribute value.
	 * @param string $tag   a or img.
	 * @param string $text  Link text.
	 * @param string $base  Base URL for relative links.
	 */
	private static function add( &$links, $raw, $tag, $text, $base ) {
		$url = self::normalize( $raw, $base );
		if ( '' === $url ) {
			return;
		}
		$hash = md5( $url );
		if ( isset( $links[ $hash ] ) ) {
			return;
		}
		$links[ $hash ] = array(
			'url'  => $url,
			'raw'  => $raw,
			'host' => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			'tag'  => $tag,
			'text' => mb_substr( $text, 0, 250 ),
		);
	}

	/**
	 * Turn a raw href/src into an absolute http(s) URL without fragment, or '' to skip it.
	 *
	 * @param string $raw  Raw attribute value.
	 * @param string $base Base URL.
	 * @return string
	 */
	public static function normalize( $raw, $base ) {
		$url = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $url || '#' === $url[0] || strlen( $url ) > 2000 ) {
			return '';
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) ) {
			$scheme = strtolower( $m[1] );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return ''; // Skip mail, phone, script and data links.
			}
		} elseif ( 0 === strpos( $url, '//' ) ) {
			$url = ( is_ssl() || 0 === strpos( home_url(), 'https:' ) ? 'https:' : 'http:' ) . $url;
		} else {
			$url = WP_Http::make_absolute_url( $url, $base );
		}

		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$url = substr( $url, 0, $hash_pos );
		}
		$url = str_replace( ' ', '%20', $url );

		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$rest   = substr( $url, strpos( $url, '//' ) + 2 + strlen( $parts['host'] ) );
		return $scheme . '://' . $host . $rest;
	}

	/**
	 * Post types to scan.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$settings = BLCB_Scanner::settings();
		$types    = array_values( array_filter( (array) $settings['post_types'], 'post_type_exists' ) );
		return $types ? $types : array( 'post', 'page' );
	}

	/**
	 * Whether a post should be scanned.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_scannable( $post ) {
		return $post && 'publish' === $post->post_status && in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * Store the links of one post. Removes rows for links no longer in the post.
	 *
	 * @param WP_Post $post    Post.
	 * @param int     $scan_id Scan that saw the links.
	 * @return int Number of new links stored.
	 */
	public static function sync_post( $post, $scan_id ) {
		global $wpdb;
		$table = BLCB_DB::table();
		$links = self::is_scannable( $post ) ? self::extract( $post ) : array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, always fresh.
		$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT url_hash FROM %i WHERE post_id = %d', $table, $post->ID ) );
		$existing = array_flip( $existing );
		$ignored  = (array) get_option( 'blcb_ignored', array() );
		$added    = 0;

		foreach ( $links as $hash => $link ) {
			if ( isset( $existing[ $hash ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
				$wpdb->update(
					$table,
					array(
						'seen_scan' => $scan_id,
						'raw_url'   => $link['raw'],
						'tag'       => $link['tag'],
						'link_text' => $link['text'],
					),
					array(
						'post_id'  => $post->ID,
						'url_hash' => $hash,
					)
				);
				unset( $existing[ $hash ] );
				continue;
			}

			$row = array(
				'post_id'   => $post->ID,
				'url_hash'  => $hash,
				'url'       => $link['url'],
				'raw_url'   => $link['raw'],
				'host'      => mb_substr( $link['host'], 0, 191 ),
				'tag'       => $link['tag'],
				'link_text' => $link['text'],
				'seen_scan' => $scan_id,
				'ignored'   => isset( $ignored[ $hash ] ) ? 1 : 0,
			);

			// Same URL already checked in another post: reuse that result.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$known = $wpdb->get_row( $wpdb->prepare( 'SELECT result, reason, http_code, detail, fail_count, first_failed_gmt, last_checked_gmt, broken_since_gmt, checked_scan FROM %i WHERE url_hash = %s AND result <> %s LIMIT 1', $table, $hash, 'pending' ), ARRAY_A );
			if ( $known ) {
				$row = array_merge( $row, array_filter( $known, 'is_scalar' ) );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$wpdb->insert( $table, $row );
			++$added;
		}

		foreach ( array_keys( $existing ) as $gone ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			$wpdb->delete(
				$table,
				array(
					'post_id'  => $post->ID,
					'url_hash' => $gone,
				)
			);
		}

		return $added;
	}

	/**
	 * Delete all rows of a post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function forget_post( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( BLCB_DB::table(), array( 'post_id' => (int) $post_id ) );
	}
}
