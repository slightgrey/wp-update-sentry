<?php
/**
 * Keeps the companion reachable when another plugin requires a login for the REST API.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * REST guard.
 *
 * Security plugins often offer "REST API for logged-in users only", implemented as a
 * `rest_authentication_errors` filter that returns a 401 error. The app never logs in,
 * so that setting would lock it out. This guard clears such an error, and only it, when:
 *
 * - the route is in the companion's namespace;
 * - the error is a 401 ("log in first"), never a 403 or other deliberate block;
 * - the request carries a valid HMAC signature (checked here without claiming the nonce;
 *   the route's permission callback still verifies it fully), or it is `POST /pair`
 *   while an admin-generated pairing code is active.
 *
 * Other routes stay blocked. Site owners can turn the guard off with the
 * `updatesentry_companion_override_rest_auth_errors` filter. When it overrides an error,
 * the error code is recorded (reported in `/status`, logged once per code).
 */
class UpdateSentry_Companion_REST_Guard {

	/**
	 * Option recording the last overridden error: `code`, `at`.
	 */
	public const OPTION = 'updatesentry_companion_rest_override';

	/**
	 * Seconds between updates of the recorded override.
	 */
	private const RECORD_INTERVAL = 3600;

	/**
	 * Request verifier.
	 *
	 * @var UpdateSentry_Companion_Auth
	 */
	private UpdateSentry_Companion_Auth $auth;

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the guard.
	 *
	 * @param UpdateSentry_Companion_Auth      $auth    Request verifier.
	 * @param UpdateSentry_Companion_Pairing   $pairing Pairing store.
	 * @param UpdateSentry_Companion_Audit_Log $audit   Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Pairing $pairing, UpdateSentry_Companion_Audit_Log $audit ) {
		$this->auth    = $auth;
		$this->pairing = $pairing;
		$this->audit   = $audit;
	}

	/**
	 * Filter callback for `rest_authentication_errors` (last priority).
	 *
	 * @param mixed $result Null, true, or a WP_Error from another plugin.
	 *
	 * @return mixed The result, or null when a login-required error is lifted for a companion request.
	 */
	public function allow_companion_requests( $result ) {
		if ( ! $result instanceof WP_Error || ! self::is_login_required( $result ) ) {
			return $result;
		}

		$route = self::current_route();
		if ( 0 !== strpos( $route, '/' . UpdateSentry_Companion::REST_NAMESPACE . '/' ) ) {
			return $result;
		}

		if ( ! apply_filters( 'updatesentry_companion_override_rest_auth_errors', true, $result ) ) {
			return $result;
		}

		if ( ! $this->is_pairing_attempt( $route ) && true !== $this->auth->check_signature( self::build_request( $route ) ) ) {
			return $result;
		}

		$this->record( (string) $result->get_error_code() );

		return null;
	}

	/**
	 * Returns the last overridden error, for `/status`.
	 *
	 * @return array{code: string, at: int}|null Override, or null when none was needed.
	 */
	public static function last_override(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || ! isset( $stored['code'], $stored['at'] ) ) {
			return null;
		}

		return array(
			'code' => (string) $stored['code'],
			'at'   => (int) $stored['at'],
		);
	}

	/**
	 * Tells whether an error means "log in first" (HTTP 401).
	 *
	 * @param WP_Error $error Error.
	 *
	 * @return bool True for a 401.
	 */
	private static function is_login_required( WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) && 401 === (int) $data['status'];
	}

	/**
	 * Tells whether this is a pairing request made while a pairing code is active.
	 *
	 * @param string $route REST route.
	 *
	 * @return bool True for `POST /pair` with an active code (the code itself is checked by the route).
	 */
	private function is_pairing_attempt( string $route ): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		return '/' . UpdateSentry_Companion::REST_NAMESPACE . '/pair' === $route && 'POST' === $method && null !== $this->pairing->get_active_code();
	}

	/**
	 * Returns the REST route of the current request, as WordPress will dispatch it.
	 *
	 * @return string Route, e.g. `/updatesentry/v1/ping`.
	 */
	private static function current_route(): string {
		global $wp;

		$route = $wp instanceof WP && isset( $wp->query_vars['rest_route'] ) ? untrailingslashit( (string) $wp->query_vars['rest_route'] ) : '';

		return '' === $route ? '/' : $route;
	}

	/**
	 * Rebuilds the request the REST server is about to dispatch (it is not passed to this filter).
	 *
	 * @param string $route REST route.
	 *
	 * @return WP_REST_Request Request.
	 * @phpstan-return WP_REST_Request<array<string, mixed>>
	 */
	private static function build_request( string $route ): WP_REST_Request {
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$request = new WP_REST_Request( $method, $route );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed request; the signature covers the raw query.
		$request->set_query_params( wp_unslash( $_GET ) );
		$request->set_body( WP_REST_Server::get_raw_data() );
		$request->set_headers( rest_get_server()->get_headers( wp_unslash( $_SERVER ) ) );

		return $request;
	}

	/**
	 * Records an override: stored for `/status` at most hourly, logged once per error code.
	 *
	 * @param string $code Overridden error code.
	 *
	 * @return void
	 */
	private function record( string $code ): void {
		$last = self::last_override();

		if ( null !== $last && $last['code'] === $code && time() - $last['at'] < self::RECORD_INTERVAL ) {
			return;
		}

		if ( null === $last || $last['code'] !== $code ) {
			$this->audit->log( 'rest_block_bypassed', array( 'code' => $code ) );
		}

		update_option(
			self::OPTION,
			array(
				'code' => $code,
				'at'   => time(),
			),
			false
		);
	}
}
