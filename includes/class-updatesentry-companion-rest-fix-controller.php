<?php
/**
 * REST route: POST /fix.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Runs one fix of the playbook. Only named fixes: the app can't send code or commands.
 */
class UpdateSentry_Companion_REST_Fix_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth      $auth  Request verifier.
	 * @param UpdateSentry_Companion_Audit_Log $audit Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Audit_Log $audit ) {
		parent::__construct( $auth );
		$this->audit = $audit;
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/fix',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'fix' ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => array(
					'fix' => array(
						'description' => __( 'Fix to run.', 'updatesentry-companion' ),
						'type'        => 'string',
						'enum'        => UpdateSentry_Companion_Fixes::ids(),
						'required'    => true,
					),
				),
			)
		);
	}

	/**
	 * Runs the fix. One that failed is an answer (`ok` false), not an HTTP error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Outcome.
	 */
	public function fix( WP_REST_Request $request ) {
		$started = microtime( true );
		$id      = (string) $request->get_param( 'fix' );
		$result  = ( new UpdateSentry_Companion_Fixes() )->run( $id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['fix']         = $id;
		$result['duration_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		$this->audit->log(
			'fix_run',
			array(
				'fix'     => $id,
				'ok'      => $result['ok'],
				'pending' => $result['pending'],
			)
		);

		return $this->no_store( $result );
	}
}
