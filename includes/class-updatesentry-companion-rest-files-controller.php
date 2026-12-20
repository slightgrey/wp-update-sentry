<?php
/**
 * REST routes: POST /files/check, /files/stage and /files/install.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Deploys the developer's own files (PRD FR12). The deploy around them is the one of updates: `/backup`
 * starts it, `/update/prepare` brings the package, `/rollback` takes everything back, `/cleanup` ends it.
 */
class UpdateSentry_Companion_REST_Files_Controller extends UpdateSentry_Companion_REST_Controller {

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
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$sha1   = array(
			'type'     => 'string',
			'pattern'  => '^([0-9a-f]{40})?$',
			'required' => true,
		);
		$run_id = array(
			'description' => __( 'Run id of the deploy.', 'updatesentry-companion' ),
			'type'        => 'string',
			'pattern'     => UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN,
			'required'    => true,
		);

		$routes = array(
			'check'   => array(
				'files' => array(
					'description' => __( 'File names: themes/…, plugins/… or mu-plugins/….', 'updatesentry-companion' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'maxItems'    => 1000,
					'required'    => true,
				),
			),
			'stage'   => array(
				'run_id' => $run_id,
				'sha256' => array(
					'description' => __( 'SHA-256 of the package with the files.', 'updatesentry-companion' ),
					'type'        => 'string',
					'pattern'     => UpdateSentry_Companion_Backup_Store::SHA256_PATTERN,
					'required'    => true,
				),
			),
			'install' => array(
				'run_id'   => $run_id,
				'files'    => array(
					'description' => __( 'Files, with the SHA-1 they have now (old) and get (new). Empty: not there.', 'updatesentry-companion' ),
					'type'        => 'array',
					'minItems'    => 1,
					'maxItems'    => UpdateSentry_Companion_Code_Changes::MAX_FILES,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'name' => array(
								'type'     => 'string',
								'required' => true,
							),
							'old'  => $sha1,
							'new'  => $sha1,
						),
					),
					'required'    => true,
				),
				'activate' => array(
					'description' => __( 'Plugin files to activate.', 'updatesentry-companion' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'default'     => array(),
				),
			),
		);
		foreach ( $routes as $method => $args ) {
			register_rest_route(
				$this->namespace,
				'/files/' . $method,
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
	 * Tells how files are on the live site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response `files`: SHA-1, whether it can be written, why it is refused.
	 */
	public function check( WP_REST_Request $request ): WP_REST_Response {
		$names = array_map( 'strval', (array) $request->get_param( 'files' ) );

		return $this->no_store( array( 'files' => (object) UpdateSentry_Companion_Code_Changes::check( $names ) ) );
	}

	/**
	 * Unpacks the files and reads their PHP, without touching the live ones.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Progress; the app repeats the request until `done`.
	 */
	public function stage( WP_REST_Request $request ) {
		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$lock   = self::begin( $deploy );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$result = ( new UpdateSentry_Companion_Code_Changes( $deploy ) )->stage( (string) $request->get_param( 'sha256' ), new UpdateSentry_Companion_Time_Budget() );

		return is_wp_error( $result ) ? $result : $this->no_store( $result );
	}

	/**
	 * Installs the files. What couldn't be written is an answer (`ok` false with `errors`), not an HTTP error; the
	 * old files are back then.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Outcome.
	 */
	public function install( WP_REST_Request $request ) {
		$files = array();
		foreach ( (array) $request->get_param( 'files' ) as $file ) {
			$files[] = array(
				'name' => (string) $file['name'],
				'old'  => (string) $file['old'],
				'new'  => (string) $file['new'],
			);
		}

		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$lock   = self::begin( $deploy );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$result = ( new UpdateSentry_Companion_Code_Changes( $deploy ) )->install( $files, array_map( 'strval', (array) $request->get_param( 'activate' ) ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->audit->log(
			'code_installed',
			array(
				'files'     => count( $files ),
				'first'     => $files[0]['name'],
				'activated' => implode( ', ', $result['activated'] ),
				'ok'        => $result['ok'],
			),
			(string) $request->get_param( 'run_id' )
		);

		return $this->no_store( $result );
	}

	/**
	 * Gets the request ready for a step of the running deploy, alone.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 *
	 * @return resource|WP_Error Lock to keep, or why the step isn't possible.
	 */
	private static function begin( UpdateSentry_Companion_Deploy $deploy ) {
		if ( null === $deploy->state() ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}
		$error = UpdateSentry_Companion_REST_Update_Controller::not_possible( $deploy );
		if ( null !== $error ) {
			return $error;
		}
		UpdateSentry_Companion_Installer::load_admin_includes();
		UpdateSentry_Companion_Installer::prepare_request();

		return UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 ) ?? UpdateSentry_Companion_REST_Deploy_Controller::busy();
	}
}
