<?php
/**
 * REST routes: POST /app and /self-update.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Lets the paired app change how it's called in wp-admin, and update this plugin to its newest release.
 */
class UpdateSentry_Companion_REST_App_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Updates of this plugin.
	 *
	 * @var UpdateSentry_Companion_Self_Update
	 */
	private UpdateSentry_Companion_Self_Update $updates;

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth        $auth    Request verifier.
	 * @param UpdateSentry_Companion_Pairing     $pairing Pairing store.
	 * @param UpdateSentry_Companion_Self_Update $updates Updates of this plugin.
	 * @param UpdateSentry_Companion_Audit_Log   $audit   Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Pairing $pairing, UpdateSentry_Companion_Self_Update $updates, UpdateSentry_Companion_Audit_Log $audit ) {
		parent::__construct( $auth );
		$this->pairing = $pairing;
		$this->updates = $updates;
		$this->audit   = $audit;
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$routes = array(
			'/app'         => array( 'change_app', array( 'app' => array( 'required' => true ) + UpdateSentry_Companion_REST_Pair_Controller::app_schema() ) ),
			'/self-update' => array( 'update', array() ),
		);
		foreach ( $routes as $route => list( $method, $args ) ) {
			register_rest_route(
				$this->namespace,
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => array( $this, 'authorize' ),
					'args'                => $args,
				)
			);
		}
	}

	/**
	 * Changes the app's name, version and computer name on the settings page.
	 *
	 * @param WP_REST_Request $request Request with `app`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The details as stored.
	 */
	public function change_app( WP_REST_Request $request ): WP_REST_Response {
		$app = UpdateSentry_Companion_REST_Pair_Controller::app_details( $request );
		$this->pairing->change_app( $app );

		return $this->no_store( $app );
	}

	/**
	 * Updates this plugin. The app can't say to what: it's always the newest release of the plugin's own repository.
	 *
	 * @return WP_REST_Response|WP_Error Outcome; one that failed is an answer (`ok` false with `errors`), not an HTTP error.
	 */
	public function update() {
		$result = $this->updates->install();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->audit->log(
			'plugin_updated',
			array(
				'from' => $result['from_version'],
				'to'   => $result['to_version'],
				'ok'   => $result['ok'],
			)
		);

		return $this->no_store(
			array(
				'ok'           => $result['ok'],
				'from_version' => $result['from_version'],
				'to_version'   => $result['to_version'],
				'errors'       => $result['errors'],
			)
		);
	}
}
