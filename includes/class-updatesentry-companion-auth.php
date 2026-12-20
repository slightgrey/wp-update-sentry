<?php
/**
 * HMAC request authentication for every companion route except `/pair`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Verifies the app's request signature.
 *
 * Signed string (lines joined with "\n"):
 *
 *     METHOD
 *     ROUTE?CANONICAL_QUERY
 *     TIMESTAMP
 *     NONCE
 *     SHA256_HEX(BODY)
 *
 * - ROUTE is the REST route (`/updatesentry/v1/status`), the same for `/wp-json/...` and `?rest_route=` URLs.
 * - CANONICAL_QUERY: query parameters without `rest_route`, sorted by key (byte order),
 *   each `rawurlencode(key)=rawurlencode(value)`, joined with `&`. Values must be scalars.
 * - Signature: lowercase hex HMAC-SHA256 of the signed string with the shared secret.
 */
class UpdateSentry_Companion_Auth {

	/**
	 * Largest accepted difference between the app's clock and the server's, in seconds.
	 */
	public const MAX_SKEW = 300;

	/**
	 * Table holding recently used nonces, without the WordPress prefix.
	 */
	public const NONCE_TABLE = 'updatesentry_nonces';

	/**
	 * How long a nonce is remembered: the whole window in which its timestamp is accepted.
	 */
	private const NONCE_TTL = 2 * self::MAX_SKEW;

	/**
	 * Minimum seconds between "last request" updates in wp-admin.
	 */
	private const LAST_SEEN_INTERVAL = 60;

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Raw query parameters of companion requests, by request object id, captured
	 * before WordPress sanitizes declared args (e.g. `refresh=0` becomes `false`).
	 *
	 * @var array<int, array<int|string, mixed>>
	 */
	private static array $raw_queries = array();

	/**
	 * Sets up the verifier.
	 *
	 * @param UpdateSentry_Companion_Pairing $pairing Pairing store that holds the secret.
	 */
	public function __construct( UpdateSentry_Companion_Pairing $pairing ) {
		$this->pairing = $pairing;
	}

	/**
	 * Returns the full nonce table name for the current site.
	 *
	 * @return string Table name including the WordPress prefix.
	 */
	public static function nonce_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::NONCE_TABLE;
	}

	/**
	 * Filter callback for `rest_pre_dispatch`: remembers the raw query of companion requests.
	 *
	 * Runs before WordPress validates and sanitizes the route's args, which would
	 * otherwise change the values the signature was computed over.
	 *
	 * @param mixed           $result  Pre-dispatch result, passed through unchanged.
	 * @param WP_REST_Server  $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The unchanged result.
	 */
	public function remember_raw_query( $result, WP_REST_Server $server, WP_REST_Request $request ) {
		if ( 0 === strpos( $request->get_route(), '/' . UpdateSentry_Companion::REST_NAMESPACE . '/' ) ) {
			self::$raw_queries[ spl_object_id( $request ) ] = (array) $request->get_query_params();
		}

		return $result;
	}

	/**
	 * Filter callback for `rest_post_dispatch`: keeps caches from storing any answer of this plugin.
	 *
	 * Some caching plugins and servers keep answers of the REST API by their address only. They would give a signed
	 * request's answer to the next one who asks, without a signature.
	 *
	 * @param mixed           $response Answer.
	 * @param WP_REST_Server  $server   REST server.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The answer.
	 */
	public function keep_private( $response, WP_REST_Server $server, WP_REST_Request $request ) {
		if ( 0 !== stripos( $request->get_route(), '/' . UpdateSentry_Companion::REST_NAMESPACE ) ) {
			return $response;
		}

		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Caching plugins look at it.
		do_action( 'litespeed_control_set_nocache', 'signed request' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own.
		if ( $response instanceof WP_HTTP_Response ) {
			$response->header( 'Cache-Control', 'no-store, private' );
		}

		return $response;
	}

	/**
	 * Checks a request's signature, timestamp and nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return true|WP_Error True when the request is authentic.
	 */
	public function verify( WP_REST_Request $request ) {
		$checked = $this->check_signature( $request );

		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		return $this->accept( (string) $request->get_header( 'x_us_nonce' ) );
	}

	/**
	 * Checks a request's signature and timestamp without claiming its nonce, so the
	 * request can still be verified (and its nonce claimed) once by verify().
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return true|WP_Error True when the signature is valid.
	 */
	public function check_signature( WP_REST_Request $request ) {
		$secret = $this->pairing->get_secret();

		if ( '' === $secret ) {
			return self::error( 'updatesentry_not_paired', __( 'This site is not paired with an app.', 'updatesentry-companion' ) );
		}

		$headers = self::read_headers( $request );

		if ( is_wp_error( $headers ) ) {
			return $headers;
		}

		if ( self::has_unsigned_data( $request ) ) {
			return self::error( 'updatesentry_bad_signature', __( 'The request holds data that its signature doesn\'t cover.', 'updatesentry-companion' ) );
		}

		$skew_error = self::check_skew( $headers['timestamp'] );

		if ( null !== $skew_error ) {
			return $skew_error;
		}

		$expected = self::sign( $secret, self::canonical_string( $request, $headers['timestamp'], $headers['nonce'] ) );

		if ( ! hash_equals( $expected, $headers['signature'] ) ) {
			return self::error( 'updatesentry_bad_signature', __( 'The request signature is not valid.', 'updatesentry-companion' ) );
		}

		return true;
	}

	/**
	 * Tells whether a request holds data that the signed string leaves out: lists in the query, and forms with parts, whose
	 * raw body PHP doesn't give out. The app sends neither.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool True when it does.
	 */
	private static function has_unsigned_data( WP_REST_Request $request ): bool {
		if ( array() !== array_filter( self::raw_query( $request ), 'is_array' ) || array() !== (array) $request->get_file_params() ) {
			return true;
		}

		return '' === (string) $request->get_body() && array() !== (array) $request->get_body_params();
	}

	/**
	 * Builds the string the app signs.
	 *
	 * @param WP_REST_Request $request   Request.
	 * @param int             $timestamp Unix timestamp from `X-US-Timestamp`.
	 * @param string          $nonce     Nonce from `X-US-Nonce`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string Signed string.
	 */
	public static function canonical_string( WP_REST_Request $request, int $timestamp, string $nonce ): string {
		return implode(
			"\n",
			array(
				strtoupper( $request->get_method() ),
				$request->get_route() . '?' . self::canonical_query( self::raw_query( $request ) ),
				(string) $timestamp,
				$nonce,
				hash( 'sha256', (string) $request->get_body() ),
			)
		);
	}

	/**
	 * Returns the request's query parameters as sent, before arg sanitizing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<int|string, mixed> Query parameters.
	 */
	private static function raw_query( WP_REST_Request $request ): array {
		return self::$raw_queries[ spl_object_id( $request ) ] ?? (array) $request->get_query_params();
	}

	/**
	 * Builds the canonical query string: `rest_route` removed, keys sorted, RFC 3986 encoding.
	 *
	 * @param array<int|string, mixed> $params Decoded query parameters.
	 *
	 * @return string Canonical query string, possibly empty.
	 */
	public static function canonical_query( array $params ): string {
		unset( $params['rest_route'] );
		ksort( $params, SORT_STRING );

		$pairs = array();
		foreach ( $params as $key => $value ) {
			$pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( is_scalar( $value ) ? (string) $value : '' );
		}

		return implode( '&', $pairs );
	}

	/**
	 * Computes the signature of a string.
	 *
	 * @param string $secret Shared secret.
	 * @param string $data   Signed string.
	 *
	 * @return string Lowercase hex HMAC-SHA256.
	 */
	public static function sign( string $secret, string $data ): string {
		return hash_hmac( 'sha256', $data, $secret );
	}

	/**
	 * Records the nonce and the app's last request once the signature is known to be valid.
	 *
	 * @param string $nonce Request nonce.
	 *
	 * @return true|WP_Error True, or an error when the nonce was already used.
	 */
	private function accept( string $nonce ) {
		$claimed = $this->claim_nonce( $nonce );

		if ( null === $claimed ) {
			return self::error( 'updatesentry_nonce_store', __( 'The request nonce could not be stored.', 'updatesentry-companion' ), 500 );
		}

		if ( false === $claimed ) {
			return self::error( 'updatesentry_replay', __( 'This request was already received (nonce reused).', 'updatesentry-companion' ) );
		}

		$this->pairing->seal_stored();
		$this->pairing->touch_last_seen( self::LAST_SEEN_INTERVAL );

		return true;
	}

	/**
	 * Reads and validates the three auth headers.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array{timestamp: int, nonce: string, signature: string}|WP_Error Headers, or an error when one is missing or malformed.
	 */
	private static function read_headers( WP_REST_Request $request ) {
		$timestamp = (string) $request->get_header( 'x_us_timestamp' );
		$nonce     = (string) $request->get_header( 'x_us_nonce' );
		$signature = strtolower( (string) $request->get_header( 'x_us_signature' ) );

		$valid = 1 === preg_match( '/^\d{1,12}$/', $timestamp )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]{22,128}$/', $nonce )
			&& 1 === preg_match( '/^[0-9a-f]{64}$/', $signature );

		if ( ! $valid ) {
			return self::error( 'updatesentry_missing_auth', __( 'The request is missing valid X-US-Timestamp, X-US-Nonce and X-US-Signature headers.', 'updatesentry-companion' ) );
		}

		return array(
			'timestamp' => (int) $timestamp,
			'nonce'     => $nonce,
			'signature' => $signature,
		);
	}

	/**
	 * Rejects timestamps too far from the server's clock.
	 *
	 * @param int $timestamp Unix timestamp sent by the app.
	 *
	 * @return WP_Error|null Error with the server time, or null when within the window.
	 */
	private static function check_skew( int $timestamp ): ?WP_Error {
		$now = time();

		if ( abs( $now - $timestamp ) <= self::MAX_SKEW ) {
			return null;
		}

		return new WP_Error(
			'updatesentry_clock_skew',
			__( 'The request timestamp is more than 5 minutes off the server clock. Check the computer\'s clock.', 'updatesentry-companion' ),
			array(
				'status'      => 401,
				'server_time' => $now,
			)
		);
	}

	/**
	 * Stores a nonce; the table's primary key makes a second insert of the same nonce fail.
	 *
	 * @param string $nonce Request nonce.
	 *
	 * @return bool|null True when new, false when already used, null on a database error.
	 */
	private function claim_nonce( string $nonce ): ?bool {
		global $wpdb;

		$table = self::nonce_table();
		$now   = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; name comes from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d LIMIT 1000", $now ) );
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (nonce, expires_at) VALUES (%s, %d)", hash( 'sha256', $nonce ), $now + self::NONCE_TTL ) );
		// phpcs:enable

		if ( false === $inserted ) {
			return null;
		}

		return 1 === $inserted;
	}

	/**
	 * Builds an authentication error.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the app.
	 * @param int    $status  HTTP status.
	 *
	 * @return WP_Error Error.
	 */
	private static function error( string $code, string $message, int $status = 401 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
