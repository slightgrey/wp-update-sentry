<?php
/**
 * REST route `GET /updatesentry/v1/updates`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Updates endpoint. Forces a fresh update check unless `refresh=0`.
 */
class UpdateSentry_Companion_REST_Updates_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/updates',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_updates' ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => array(
					'refresh' => array(
						'description' => __( 'Check wordpress.org and premium update servers now instead of using the cached result.', 'updatesentry-companion' ),
						'type'        => 'boolean',
						'default'     => true,
					),
				),
			)
		);
	}

	/**
	 * Returns the available updates.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Response.
	 */
	public function get_updates( WP_REST_Request $request ): WP_REST_Response {
		$updates = new UpdateSentry_Companion_Updates();

		return $this->no_store( $updates->collect( (bool) $request->get_param( 'refresh' ) ) );
	}
}
