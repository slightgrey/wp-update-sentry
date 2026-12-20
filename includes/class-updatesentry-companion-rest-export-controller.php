<?php
/**
 * Base class for export routes, which need a signed request inside an open clone session.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Export controller: signature + clone session gate, and audit logging of each export.
 *
 * @phpstan-import-type Session from UpdateSentry_Companion_Clone_Session
 */
abstract class UpdateSentry_Companion_REST_Export_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Session store.
	 *
	 * @var UpdateSentry_Companion_Clone_Session
	 */
	protected UpdateSentry_Companion_Clone_Session $sessions;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth          $auth     Request verifier.
	 * @param UpdateSentry_Companion_Clone_Session $sessions Session store.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Clone_Session $sessions ) {
		parent::__construct( $auth );
		$this->sessions = $sessions;
	}

	/**
	 * Permission callback: valid signature and an open clone session named in `X-US-Session`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return true|WP_Error True when allowed.
	 */
	public function authorize_export( WP_REST_Request $request ) {
		$authorized = $this->authorize( $request );

		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}

		$session = $this->sessions->from_request( $request );

		return is_wp_error( $session ) ? $session : true;
	}

	/**
	 * Returns the request's session; only call after `authorize_export()` passed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array Session.
	 * @phpstan-return Session
	 *
	 * @throws \RuntimeException If the session closed in between.
	 */
	protected function session( WP_REST_Request $request ): array {
		$session = $this->sessions->from_request( $request );

		if ( is_wp_error( $session ) ) {
			throw new \RuntimeException( 'Clone session closed during the request.' );
		}

		return $session;
	}
}
