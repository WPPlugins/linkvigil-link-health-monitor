<?php
/**
 * Checks one URL and says in plain words what happened.
 *
 * @package LinkVigilLinkHealthMonitor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP link check.
 */
class BLCB_Checker {

	/**
	 * Longest wait for one request, in seconds.
	 */
	const TIMEOUT = 10;

	/**
	 * Request arguments: browser-like, redirects followed.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	private static function args( $url ) {
		$args = array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 5,
			'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
			'headers'     => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
			),
		);

		/**
		 * Filters the request arguments used to check a link.
		 *
		 * @param array  $args Arguments for wp_safe_remote_head() and wp_safe_remote_get().
		 * @param string $url  URL being checked.
		 */
		return apply_filters( 'blcb_request_args', $args, $url );
	}

	/**
	 * Check a URL: HEAD first, then GET when HEAD does not say "fine".
	 *
	 * @param string $url      Absolute http(s) URL.
	 * @param float  $deadline Unix time (microtime) by which the check must end.
	 * @return array|null Result array (result, reason, code, detail), or null when there was no time left.
	 */
	public static function check( $url, $deadline ) {
		$left = $deadline - microtime( true );
		if ( $left < 3 ) {
			return null;
		}

		$args            = self::args( $url );
		$args['timeout'] = min( (float) $args['timeout'], $left );
		$response        = wp_safe_remote_head( $url, $args );

		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 400 ) {
				return self::result( 'ok', '', $code, '' );
			}
		} elseif ( self::is_timeout( $response ) ) {
			return self::classify( $response, $url );
		}

		// Many servers answer HEAD wrongly: ask again with GET, reading only the start of the page.
		$left = $deadline - microtime( true );
		if ( $left < 2 ) {
			return null;
		}
		$args['timeout']             = min( (float) self::TIMEOUT, $left );
		$args['limit_response_size'] = 65536;
		$response                    = wp_safe_remote_get( $url, $args );

		return self::classify( $response, $url );
	}

	/**
	 * Whether an error is a timeout.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private static function is_timeout( $error ) {
		$message = strtolower( $error->get_error_message() );
		return false !== strpos( $message, 'curl error 28' ) || false !== strpos( $message, 'timed out' );
	}

	/**
	 * Build a result array.
	 *
	 * @param string $result ok, broken or unknown.
	 * @param string $reason Reason key.
	 * @param int    $code   HTTP status code, 0 when none.
	 * @param string $detail Technical detail.
	 * @return array
	 */
	private static function result( $result, $reason, $code, $detail ) {
		return array(
			'result' => $result,
			'reason' => $reason,
			'code'   => (int) $code,
			'detail' => mb_substr( (string) $detail, 0, 250 ),
		);
	}

	/**
	 * Turn a response into ok / broken / unknown.
	 *
	 * Rule: "broken" only when the answer is clear (404, 410, 5xx, no such site, refused).
	 * Anything that can be bot blocking or a slow host becomes "unknown" ("Could not check").
	 *
	 * @param array|WP_Error $response Response.
	 * @param string         $url      URL.
	 * @return array
	 */
	public static function classify( $response, $url ) {
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$lower   = strtolower( $message );
			$host    = (string) wp_parse_url( $url, PHP_URL_HOST );

			if ( self::is_timeout( $response ) ) {
				return self::result( 'unknown', 'timeout', 0, $message );
			}
			if ( false !== strpos( $lower, 'curl error 6:' ) || false !== strpos( $lower, 'could not resolve' ) || false !== strpos( $lower, 'a valid url was not provided' ) ) {
				if ( self::host_missing( $host ) ) {
					return self::result( 'broken', 'no_host', 0, $message );
				}
				if ( false !== strpos( $lower, 'a valid url was not provided' ) ) {
					return self::result( 'unknown', 'unsafe', 0, $message );
				}
				return self::result( 'unknown', 'dns', 0, $message );
			}
			if ( false !== strpos( $lower, 'curl error 7:' ) ) {
				return self::result( 'broken', 'refused', 0, $message );
			}
			if ( false !== strpos( $lower, 'redirect' ) || false !== strpos( $lower, 'curl error 47' ) ) {
				return self::result( 'unknown', 'redirects', 0, $message );
			}
			if ( preg_match( '/curl error (35|51|58|60):/', $lower ) || false !== strpos( $lower, 'ssl' ) ) {
				return self::result( 'unknown', 'ssl', 0, $message );
			}
			return self::result( 'unknown', 'error', 0, $message );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code >= 200 && $code < 400 ) {
			return self::result( 'ok', '', $code, '' );
		}
		if ( '' !== (string) wp_remote_retrieve_header( $response, 'cf-mitigated' ) ) {
			return self::result( 'unknown', 'blocked', $code, 'Bot challenge' );
		}
		if ( 404 === $code || 410 === $code ) {
			return self::result( 'broken', 'not_found', $code, '' );
		}
		if ( in_array( $code, array( 401, 403, 407, 999 ), true ) ) {
			return self::result( 'unknown', 'blocked', $code, '' );
		}
		if ( 429 === $code ) {
			return self::result( 'unknown', 'rate_limited', $code, '' );
		}
		if ( 503 === $code || ( $code >= 520 && $code <= 530 ) ) {
			return self::result( 'unknown', 'busy', $code, '' );
		}
		if ( $code >= 500 && $code < 600 ) {
			return self::result( 'broken', 'server_error', $code, '' );
		}
		return self::result( 'unknown', 'other', $code, '' );
	}

	/**
	 * True only when DNS works here and the host has no A, AAAA or CNAME record (checked twice).
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function host_missing( $host ) {
		if ( '' === $host || ! function_exists( 'dns_get_record' ) || ! self::dns_works() ) {
			return false;
		}
		for ( $i = 0; $i < 2; $i++ ) {
			foreach ( array( DNS_A, DNS_AAAA, DNS_CNAME ) as $type ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record() warns on NXDOMAIN; the empty result is what we read.
				$records = @dns_get_record( $host, $type );
				if ( ! empty( $records ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Whether DNS lookups work on this server (a known name resolves). Cached for a day.
	 *
	 * @return bool
	 */
	private static function dns_works() {
		$cached = get_transient( 'blcb_dns_works' );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See above.
		$records = @dns_get_record( 'wordpress.org', DNS_A );
		$works   = ! empty( $records );
		set_transient( 'blcb_dns_works', $works ? 'yes' : 'no', DAY_IN_SECONDS );
		return $works;
	}

	/**
	 * Status in plain words.
	 *
	 * @param string $result Result.
	 * @param string $reason Reason.
	 * @return string
	 */
	public static function label( $result, $reason ) {
		if ( 'broken' === $result ) {
			switch ( $reason ) {
				case 'not_found':
					return __( 'Page not found', 'linkvigil-link-health-monitor' );
				case 'no_host':
					return __( 'Site does not exist', 'linkvigil-link-health-monitor' );
				default:
					return __( 'Server error', 'linkvigil-link-health-monitor' );
			}
		}
		if ( 'unknown' === $result ) {
			return __( 'Could not check', 'linkvigil-link-health-monitor' );
		}
		if ( 'suspect' === $result ) {
			return __( 'Checking again', 'linkvigil-link-health-monitor' );
		}
		if ( 'ok' === $result ) {
			return __( 'Works', 'linkvigil-link-health-monitor' );
		}
		return __( 'Not checked yet', 'linkvigil-link-health-monitor' );
	}

	/**
	 * One plain sentence explaining the status.
	 *
	 * @param string $reason Reason key.
	 * @param int    $code   HTTP code.
	 * @return string
	 */
	public static function explain( $reason, $code ) {
		$code_text = $code ? ' (' . (int) $code . ')' : '';
		switch ( $reason ) {
			case 'not_found':
				return __( 'This page does not exist.', 'linkvigil-link-health-monitor' ) . $code_text;
			case 'no_host':
				return __( 'No website answers at this address.', 'linkvigil-link-health-monitor' );
			case 'refused':
				return __( 'The server refused the connection.', 'linkvigil-link-health-monitor' );
			case 'server_error':
				return __( 'The site answered with an error.', 'linkvigil-link-health-monitor' ) . $code_text;
			case 'timeout':
				return __( 'The site took too long to answer.', 'linkvigil-link-health-monitor' );
			case 'blocked':
				return __( 'The site does not allow automatic checks. Open it yourself to be sure.', 'linkvigil-link-health-monitor' ) . $code_text;
			case 'rate_limited':
				return __( 'The site asked us to slow down. We will try again next scan.', 'linkvigil-link-health-monitor' ) . $code_text;
			case 'busy':
				return __( 'The site was busy or behind a firewall.', 'linkvigil-link-health-monitor' ) . $code_text;
			case 'ssl':
				return __( 'The site has a security certificate problem.', 'linkvigil-link-health-monitor' );
			case 'redirects':
				return __( 'The address redirects too many times.', 'linkvigil-link-health-monitor' );
			case 'unsafe':
				return __( 'Your server does not allow checking this address (private network or unusual port).', 'linkvigil-link-health-monitor' );
			case 'dns':
				return __( 'The site name could not be looked up.', 'linkvigil-link-health-monitor' );
			case 'other':
				return __( 'The site gave an unusual answer.', 'linkvigil-link-health-monitor' ) . $code_text;
			default:
				return __( 'The check did not finish.', 'linkvigil-link-health-monitor' );
		}
	}
}
