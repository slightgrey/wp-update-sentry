<?php
/**
 * REST route `GET /updatesentry/v1/status`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Status endpoint: versions, server, database, paths, plugins, themes and deploy blockers.
 */
class UpdateSentry_Companion_REST_Status_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);
	}

	/**
	 * Returns the site status.
	 *
	 * @return WP_REST_Response Response.
	 */
	public function get_status(): WP_REST_Response {
		$status = new UpdateSentry_Companion_Site_Status();

		return $this->no_store( $status->collect( new UpdateSentry_Companion_Time_Budget() ) );
	}
}
