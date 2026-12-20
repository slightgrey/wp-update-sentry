<?php
/**
 * Base class for the HMAC-signed REST routes.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Signed REST controller: every route uses `authorize()` as its permission callback.
 */
abstract class UpdateSentry_Companion_REST_Controller extends WP_REST_Controller {

	/**
	 * Request verifier.
	 *
	 * @var UpdateSentry_Companion_Auth
	 */
	protected UpdateSentry_Companion_Auth $auth;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth $auth Request verifier.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth ) {
		$this->namespace = UpdateSentry_Companion::REST_NAMESPACE;
		$this->auth      = $auth;
	}

	/**
	 * Permission callback: allows the request only when its HMAC signature is valid.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return true|WP_Error True when authentic.
	 */
	public function authorize( WP_REST_Request $request ) {
		return $this->auth->verify( $request );
	}

	/**
	 * Wraps data in a response that intermediaries must not cache.
	 *
	 * @param mixed $data   Response body.
	 * @param int   $status HTTP status.
	 *
	 * @return WP_REST_Response Response.
	 */
	protected function no_store( $data, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}
}
