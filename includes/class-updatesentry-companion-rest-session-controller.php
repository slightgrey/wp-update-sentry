<?php
/**
 * REST route `/updatesentry/v1/session/clone`: open, renew and close clone sessions.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Clone session endpoint.
 *
 * - `POST` opens a session (201). With `X-US-Session` set to the open session's id it renews it instead (200).
 * - `DELETE` with `X-US-Session` closes it.
 */
class UpdateSentry_Companion_REST_Session_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Session store.
	 *
	 * @var UpdateSentry_Companion_Clone_Session
	 */
	private UpdateSentry_Companion_Clone_Session $sessions;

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
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/session/clone',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'open_session' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'close_session' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);
	}

	/**
	 * Opens or renews the clone session.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Response with the session id and expiry.
	 */
	public function open_session( WP_REST_Request $request ): WP_REST_Response {
		$result  = $this->sessions->open( (string) $request->get_header( 'x_us_session' ) );
		$session = $result['session'];

		return $this->no_store(
			array(
				'session_id' => $session['id'],
				'opened_at'  => $session['opened_at'],
				'expires_at' => $session['expires_at'],
				'ttl'        => UpdateSentry_Companion_Clone_Session::TTL,
				'renewed'    => $result['renewed'],
			),
			$result['renewed'] ? 200 : 201
		);
	}

	/**
	 * Closes the clone session named in `X-US-Session`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Response, or 404 when that session is not open.
	 */
	public function close_session( WP_REST_Request $request ) {
		if ( ! $this->sessions->close( (string) $request->get_header( 'x_us_session' ), 'finished' ) ) {
			return new WP_Error( 'updatesentry_no_session', __( 'That clone session is not open.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		return $this->no_store( array( 'closed' => true ) );
	}
}
