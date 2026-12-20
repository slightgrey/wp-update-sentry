<?php
/**
 * REST route: POST /update.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Installs one update from a pinned package (PRD FR6, FR10). The app calls it in the clone first and
 * then, with the same package, on the live site.
 */
class UpdateSentry_Companion_REST_Update_Controller extends UpdateSentry_Companion_REST_Controller {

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
			'/update',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update' ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => array(
					'run_id'  => array(
						'description' => __( 'Run the update belongs to; names the folder with its packages and backups.', 'updatesentry-companion' ),
						'type'        => 'string',
						'pattern'     => UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN,
						'required'    => true,
					),
					'type'    => array(
						'description' => __( 'What to update. core_db upgrades the database after a core update.', 'updatesentry-companion' ),
						'type'        => 'string',
						'enum'        => array( 'plugin', 'theme', 'core', 'core_db' ),
						'required'    => true,
					),
					'target'  => array(
						'description' => __( 'Plugin file or theme stylesheet.', 'updatesentry-companion' ),
						'type'        => 'string',
						'default'     => '',
					),
					'version' => array(
						'description' => __( 'Version the package holds.', 'updatesentry-companion' ),
						'type'        => 'string',
						'maxLength'   => 100,
						'default'     => '',
					),
					'sha256'  => array(
						'description' => __( 'SHA-256 of the package in the packages folder of the run.', 'updatesentry-companion' ),
						'type'        => 'string',
						'default'     => '',
					),
					'locale'  => array(
						'description' => __( 'Locale of a core package.', 'updatesentry-companion' ),
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9_]{2,30}$',
						'default'     => 'en_US',
					),
				),
			)
		);
	}

	/**
	 * Installs the update. An installation that failed is an answer (`ok` false with `errors`), not an HTTP error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Outcome.
	 */
	public function update( WP_REST_Request $request ) {
		$started = microtime( true );
		$type    = (string) $request->get_param( 'type' );
		$version = (string) $request->get_param( 'version' );
		$sha256  = (string) $request->get_param( 'sha256' );

		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$error  = self::not_possible( $deploy );
		if ( null !== $error ) {
			return $error;
		}
		$lock = $deploy->store()->ensure() ? UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 ) : null;
		if ( null === $lock ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::busy();
		}

		if ( 'core_db' === $type ) {
			$result = UpdateSentry_Companion_Installer::upgrade_core_db();
		} else {
			if ( '' === $version || 1 !== preg_match( '/' . UpdateSentry_Companion_Backup_Store::SHA256_PATTERN . '/D', $sha256 ) ) {
				return new WP_Error( 'updatesentry_bad_request', __( 'version and sha256 are required.', 'updatesentry-companion' ), array( 'status' => 400 ) );
			}

			$installer = new UpdateSentry_Companion_Installer( $deploy );
			$result    = $installer->install( $type, (string) $request->get_param( 'target' ), $version, $sha256, (string) $request->get_param( 'locale' ) );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		UpdateSentry_Companion_Installer::end_maintenance();
		$result['duration_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		$this->audit->log(
			'update_installed',
			array(
				'type'   => $type,
				'target' => (string) $request->get_param( 'target' ),
				'from'   => $result['from_version'],
				'to'     => $result['to_version'],
				'ok'     => $result['ok'],
			),
			(string) $request->get_param( 'run_id' )
		);

		return $this->no_store( $result );
	}

	/**
	 * Checks whether a deploy may go on. In the app's clone there is no deploy, only a package.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 *
	 * @return WP_Error|null Why not.
	 */
	public static function not_possible( UpdateSentry_Companion_Deploy $deploy ): ?WP_Error {
		$state = $deploy->state();
		if ( null === $state ) {
			return null;
		}
		if ( ! $deploy->is_running() || ! UpdateSentry_Companion_Backup::is_done( $state ) ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}

		$undone = $deploy->undone_by_watchdog();
		if ( '' !== $undone ) {
			/* translators: %s: plugin file, theme or file. */
			return new WP_Error( 'updatesentry_undone', sprintf( __( 'The site broke after %s was changed, so the old version was put back.', 'updatesentry-companion' ), $undone ), array( 'status' => 409 ) );
		}
		$deploy->touch();

		return null;
	}
}
