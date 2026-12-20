<?php
/**
 * REST routes of a deploy: /deploy, /backup, /update/prepare, /rollback and /cleanup.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Everything around `/update` and `/fix` on the live site (PRD FR10, FR10a):
 *
 * - `POST /backup` starts a deploy and saves what it may have to put back; repeated until `done`.
 * - `POST /update/prepare` puts a tested package on the site; repeated until `done`.
 * - `POST /rollback` puts everything back; repeated until `done`.
 * - `POST /cleanup` ends the deploy.
 * - `GET /deploy` tells where a deploy stands; `POST /deploy` also keeps it open.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 */
class UpdateSentry_Companion_REST_Deploy_Controller extends UpdateSentry_Companion_REST_Controller {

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
		$run_id = array(
			'run_id' => array(
				'description' => __( 'Run the deploy belongs to; names the folder with its packages and backups.', 'updatesentry-companion' ),
				'type'        => 'string',
				'pattern'     => UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN,
				'required'    => true,
			),
		);

		register_rest_route(
			$this->namespace,
			'/deploy',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => array( $this, 'authorize' ),
					'args'                => $run_id,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'keep' ),
					'permission_callback' => array( $this, 'authorize' ),
					'args'                => $run_id + array(
						'pause_checkout' => array(
							'description' => __( 'Closes or opens the checkout of the shop.', 'updatesentry-companion' ),
							'type'        => 'boolean',
						),
					),
				),
			)
		);

		$this->post(
			'/backup',
			'backup',
			$run_id + array(
				'tables'         => array(
					'description' => __( 'Tables the updates changed when they were tested.', 'updatesentry-companion' ),
					'type'        => 'array',
					'maxItems'    => 1000,
					'default'     => array(),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'name'           => array(
								'type'     => 'string',
								'required' => true,
							),
							'schema_changed' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
					),
				),
				'core'           => array(
					'description' => __( 'Whether WordPress itself is going to be updated.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
				'pause_checkout' => array(
					'description' => __( 'Closes the checkout of the shop until the deploy is done.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
				'pages'          => array(
					'description' => __( 'Only pages are going to change: no tables are saved, and no recovery script is needed.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
				'max_seconds'    => array(
					'description' => __( 'Stops after this many seconds, if the server allows more.', 'updatesentry-companion' ),
					'type'        => 'number',
					'minimum'     => 1,
				),
			)
		);

		$this->post(
			'/update/prepare',
			'prepare',
			$run_id + array(
				'sha256' => array(
					'description' => __( 'SHA-256 of the tested package.', 'updatesentry-companion' ),
					'type'        => 'string',
					'pattern'     => UpdateSentry_Companion_Backup_Store::SHA256_PATTERN,
					'required'    => true,
				),
				'size'   => array(
					'description' => __( 'Size of the package in bytes.', 'updatesentry-companion' ),
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 1073741824,
					'required'    => true,
				),
				'url'    => array(
					'description' => __( 'Address of the package on downloads.wordpress.org.', 'updatesentry-companion' ),
					'type'        => 'string',
					'default'     => '',
				),
				'offset' => array(
					'description' => __( 'Position of the data in the package.', 'updatesentry-companion' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'default'     => 0,
				),
				'data'   => array(
					'description' => __( 'A piece of the package, as Base64. Without data and url, the answer only tells how much is there.', 'updatesentry-companion' ),
					'type'        => 'string',
					'default'     => '',
				),
			)
		);

		$this->post(
			'/rollback',
			'rollback',
			$run_id + array(
				'options'     => array(
					'description' => __( 'Whether to restore the settings, and tables whose structure changed, if nothing was added to them.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => true,
				),
				'lose_pages'  => array(
					'description' => __( 'Pages to put back although somebody edited them after the deploy.', 'updatesentry-companion' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'integer' ),
					'default'     => array(),
				),
				'lose_tables' => array(
					'description' => __( 'Tables to restore although rows written since the backup are lost.', 'updatesentry-companion' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'default'     => array(),
				),
			)
		);

		$this->post(
			'/cleanup',
			'cleanup',
			$run_id + array(
				'delete'    => array(
					'description' => __( 'Whether to delete the backup of this run as well.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
				'keep_days' => array(
					'description' => __( 'Days other backups are kept.', 'updatesentry-companion' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'default'     => UpdateSentry_Companion_Deploy::KEEP_DAYS,
				),
			)
		);
	}

	/**
	 * Registers a signed POST route.
	 *
	 * @param string               $route  Route.
	 * @param string               $method Method of this class.
	 * @param array<string, mixed> $args   Arguments.
	 *
	 * @return void
	 */
	private function post( string $route, string $method, array $args ): void {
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

	/**
	 * Tells where a deploy stands.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Its state, with the rows that tables got since the backup.
	 */
	public function status( WP_REST_Request $request ) {
		$deploy   = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$recovery = $deploy->recovery();
		if ( null === $recovery ) {
			return self::unknown_run();
		}

		return $this->no_store(
			array(
				'running'  => $deploy->is_running(),
				'busy'     => ! self::is_free(),
				'state'    => $recovery->state(),
				'new_rows' => (object) $recovery->new_rows(),
			)
		);
	}

	/**
	 * Tells whether nothing is being installed or put back now.
	 *
	 * @return bool True when the deploy lock is free.
	 */
	private static function is_free(): bool {
		$lock = UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root() );
		if ( null === $lock ) {
			return false;
		}
		flock( $lock, LOCK_UN );

		return true;
	}

	/**
	 * Keeps a deploy open, and opens or closes the checkout.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error As status().
	 */
	public function keep( WP_REST_Request $request ) {
		$pause = $request->get_param( 'pause_checkout' );
		( new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) ) )->touch( null === $pause ? null : (bool) $pause );

		return $this->status( $request );
	}

	/**
	 * Starts a deploy or goes on with its backup.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Progress; with `recovery` when it is done.
	 */
	public function backup( WP_REST_Request $request ) {
		UpdateSentry_Companion_Installer::load_admin_includes();
		$pages = (bool) $request->get_param( 'pages' );
		if ( ! $pages && ! wp_is_file_mod_allowed( 'updatesentry_companion_update' ) ) {
			return new WP_Error( 'updatesentry_file_mods_off', __( 'This site does not allow updates (DISALLOW_FILE_MODS).', 'updatesentry-companion' ), array( 'status' => 403 ) );
		}

		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$error  = $deploy->begin( (bool) $request->get_param( 'pause_checkout' ) );
		if ( null !== $error ) {
			return $error;
		}
		$lock = UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 );
		if ( null === $lock ) {
			return self::busy();
		}

		$tables = array();
		foreach ( (array) $request->get_param( 'tables' ) as $table ) {
			$tables[] = array(
				'name'           => (string) $table['name'],
				'schema_changed' => ! empty( $table['schema_changed'] ),
			);
		}

		$new    = null === $deploy->state();
		$budget = new UpdateSentry_Companion_Time_Budget( null === $request->get_param( 'max_seconds' ) ? null : (float) $request->get_param( 'max_seconds' ) );
		$backup = new UpdateSentry_Companion_Backup( $deploy, $budget );
		$state  = $pages ? $backup->run_pages() : $backup->run( $tables, (bool) $request->get_param( 'core' ) );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( $new ) {
			$this->audit->log( 'deploy_started', array( 'run' => $state['run'] ) );
		}

		$done   = UpdateSentry_Companion_Backup::is_done( $state );
		$answer = array(
			'done'     => $done,
			'tables'   => array_map(
				static function ( array $table ): array {
					return array_intersect_key( $table, array_flip( array( 'name', 'policy', 'schema_changed', 'status', 'rows', 'bytes' ) ) );
				},
				$state['tables']
			),
			'core'     => null === $state['core'] ? null : $state['core']['copied'],
			'recovery' => null,
			'watchdog' => false,
		);
		if ( $done && ! isset( $state['pages'] ) ) {
			$missing = $deploy->arm( $state );
			if ( ! in_array( 'recovery_script', $missing, true ) ) {
				$answer['recovery'] = array(
					'url' => site_url( '/' . $state['recovery']['file'] ),
					'key' => $state['recovery']['key'],
				);
			}
			$answer['watchdog'] = ! in_array( 'watchdog', $missing, true );
		}

		return $this->no_store( $answer );
	}

	/**
	 * Puts a package on the site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Whether it is complete, and how much is there.
	 */
	public function prepare( WP_REST_Request $request ) {
		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		if ( ! $deploy->is_running() ) {
			return self::not_running();
		}
		$deploy->touch();
		$lock = UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 );
		if ( null === $lock ) {
			return self::busy();
		}

		$package = new UpdateSentry_Companion_Package_Prepare( $deploy->store(), (string) $request->get_param( 'sha256' ) );
		$size    = (int) $request->get_param( 'size' );
		$url     = (string) $request->get_param( 'url' );
		$done    = $package->is_ready();
		if ( ! $done && '' !== $url ) {
			if ( ! UpdateSentry_Companion_Package_Prepare::is_allowed( $url ) ) {
				return new WP_Error( 'updatesentry_bad_request', __( 'Packages are only downloaded from downloads.wordpress.org.', 'updatesentry-companion' ), array( 'status' => 400 ) );
			}
			$done = $package->download( $url, $size, new UpdateSentry_Companion_Time_Budget() );
		} elseif ( ! $done && '' !== (string) $request->get_param( 'data' ) ) {
			$data = base64_decode( (string) $request->get_param( 'data' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary data in JSON.
			if ( false === $data ) {
				return new WP_Error( 'updatesentry_bad_request', __( 'data is not Base64.', 'updatesentry-companion' ), array( 'status' => 400 ) );
			}
			$done = $package->receive( $data, (int) $request->get_param( 'offset' ), $size );
		}
		if ( is_wp_error( $done ) ) {
			return $done;
		}

		return $this->no_store(
			array(
				'done'     => $done,
				'received' => $package->received(),
			)
		);
	}

	/**
	 * Puts everything back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error What was done.
	 */
	public function rollback( WP_REST_Request $request ) {
		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		if ( null === $deploy->state() ) {
			return self::unknown_run();
		}

		UpdateSentry_Companion_Installer::prepare_request();
		$deploy->touch();
		$lock = UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 10.0 );
		if ( null === $lock ) {
			return self::busy();
		}
		$recovery = $deploy->recovery(); // After the lock: an update may just have ended.
		if ( null === $recovery ) {
			return self::unknown_run();
		}

		$budget = new UpdateSentry_Companion_Time_Budget();
		$until  = microtime( true ) + max( 1.0, $budget->remaining() - 3.0 );
		UpdateSentry_Companion_Code_Changes::deactivate( $deploy );
		$steps = array_merge( $recovery->rollback_files( 'plugin' ), $recovery->rollback_core( 'plugin' ), $recovery->restore_files(), $recovery->remove_maintenance() );
		$done  = true;

		if ( isset( $recovery->state()['pages'] ) ) {
			UpdateSentry_Companion_Installer::load_admin_includes();
			ob_start(); // Plugins may print notices.
			$result = ( new UpdateSentry_Companion_Page_Changes( $deploy ) )->undo( array_map( 'intval', (array) $request->get_param( 'lose_pages' ) ), $until );
			ob_end_clean();
			$steps = array_merge( $steps, $result['steps'] );
			$done  = $result['done'];
		}
		if ( $done && (bool) $request->get_param( 'options' ) ) {
			$result = $recovery->restore_tables( array(), $until );
			$steps  = array_merge( $steps, $result['steps'] );
			$done   = $result['done'];
		}
		$names = array_map( 'strval', (array) $request->get_param( 'lose_tables' ) );
		if ( $done && array() !== $names ) {
			$result = $recovery->restore_tables( $names, $until );
			$steps  = array_merge( $steps, $result['steps'] );
			$done   = $result['done'];
		}
		wp_cache_flush();

		$failed = array_filter(
			$steps,
			static function ( array $step ): bool {
				return 'failed' === $step['result'];
			}
		);
		if ( $done ) {
			$this->audit->log(
				'deploy_rolled_back',
				array(
					'run' => (string) $request->get_param( 'run_id' ),
					'ok'  => array() === $failed,
				)
			);
		}

		return $this->no_store(
			array(
				'ok'    => array() === $failed,
				'done'  => $done,
				'steps' => $steps,
			)
		);
	}

	/**
	 * Ends a deploy and deletes old backups.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response What could not be removed, and the backups deleted.
	 */
	public function cleanup( WP_REST_Request $request ): WP_REST_Response {
		$run     = (string) $request->get_param( 'run_id' );
		$deploy  = new UpdateSentry_Companion_Deploy( $run );
		$was     = $deploy->is_running();
		$left    = $deploy->finish();
		$deleted = UpdateSentry_Companion_Deploy::prune( (int) $request->get_param( 'keep_days' ), array( $run ) );

		if ( (bool) $request->get_param( 'delete' ) && is_dir( $deploy->store()->dir() ) ) {
			$deploy->store()->delete();
			$deleted[] = $run;
		}
		if ( $was ) {
			$this->audit->log( 'deploy_ended', array( 'run' => $run ) );
		}

		return $this->no_store(
			array(
				'ok'      => array() === $left,
				'left'    => $left,
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * Says that another request works on the deploy.
	 *
	 * @return WP_Error Error.
	 */
	public static function busy(): WP_Error {
		return new WP_Error( 'updatesentry_busy', __( 'The site is still working on the last request.', 'updatesentry-companion' ), array( 'status' => 409 ) );
	}

	/**
	 * Says that no such deploy is running.
	 *
	 * @return WP_Error Error.
	 */
	public static function not_running(): WP_Error {
		return new WP_Error( 'updatesentry_no_deploy', __( 'This deploy is not running (any more).', 'updatesentry-companion' ), array( 'status' => 409 ) );
	}

	/**
	 * Says that there is no backup.
	 *
	 * @return WP_Error Error.
	 */
	private static function unknown_run(): WP_Error {
		return new WP_Error( 'updatesentry_no_backup', __( 'This site has no backup of this run.', 'updatesentry-companion' ), array( 'status' => 404 ) );
	}
}
