<?php
/**
 * REST route `GET /updatesentry/v1/ping`: cheap signed health check.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Ping endpoint. The app uses it to test the connection and the signature, and to
 * check the site is still up during a deploy, without the cost of `/status`.
 */
class UpdateSentry_Companion_REST_Ping_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/ping',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'ping' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);
	}

	/**
	 * Returns the server time and plugin version.
	 *
	 * @return WP_REST_Response Response.
	 */
	public function ping(): WP_REST_Response {
		return UpdateSentry_Companion_REST_Status_Controller::add_host_cookies(
			$this->no_store(
				array(
					'ok'             => true,
					'server_time'    => time(),
					'plugin_version' => UPDATESENTRY_COMPANION_VERSION,
				)
			)
		);
	}
}
