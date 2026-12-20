<?php
/**
 * The deploy that is running on this site, and what guards it.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * One deploy of the app: its state file, the marker that says it is running, the recovery script in
 * the site's root and the watchdog in `mu-plugins`.
 *
 * The marker `updatesentry-backups/deploy.php` exists from the first `/backup` call until `/cleanup`.
 * Each call of the app moves its end; when the app never comes back, the watchdog removes all three.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 * @phpstan-type Marker array{run: string, dir: string, created: int, expires: int, script: string, watchdog: string, pause_checkout: bool}
 */
class UpdateSentry_Companion_Deploy {

	/**
	 * Seconds a deploy stays open after the app's last call.
	 */
	public const TTL = 3600;

	/**
	 * Days a finished deploy's backup is kept.
	 */
	public const KEEP_DAYS = 14;

	/**
	 * Cron hook that deletes old backups.
	 */
	public const PRUNE_HOOK = 'updatesentry_companion_prune_backups';

	/**
	 * File name of the watchdog.
	 */
	private const WATCHDOG = 'updatesentry-watchdog.php';

	/**
	 * Run id.
	 *
	 * @var string
	 */
	private string $run;

	/**
	 * Files of the run.
	 *
	 * @var UpdateSentry_Companion_Backup_Store
	 */
	private UpdateSentry_Companion_Backup_Store $store;

	/**
	 * Sets up the deploy of a run.
	 *
	 * @param string $run Run id matching UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN.
	 */
	public function __construct( string $run ) {
		$this->run   = $run;
		$this->store = new UpdateSentry_Companion_Backup_Store( $run );
	}

	/**
	 * Returns the folder of all backups.
	 *
	 * @return string Path.
	 */
	public static function root(): string {
		return WP_CONTENT_DIR . '/' . UpdateSentry_Companion_Backup_Store::DIR;
	}

	/**
	 * Returns the marker of the running deploy.
	 *
	 * @return array|null Marker, or null when there is none.
	 * @phpstan-return Marker|null
	 */
	public static function marker(): ?array {
		$marker = UpdateSentry_Recovery::read( self::root() . '/deploy.php' );

		return isset( $marker['run'], $marker['dir'], $marker['expires'] ) ? $marker : null;
	}

	/**
	 * Returns the files of the run.
	 *
	 * @return UpdateSentry_Companion_Backup_Store Store.
	 */
	public function store(): UpdateSentry_Companion_Backup_Store {
		return $this->store;
	}

	/**
	 * Opens the run's recovery.
	 *
	 * @return UpdateSentry_Recovery|null Null when nothing was backed up for this run.
	 */
	public function recovery(): ?UpdateSentry_Recovery {
		return UpdateSentry_Recovery::open( $this->store->dir() );
	}

	/**
	 * Reads the run's state file.
	 *
	 * @return array|null State, or null when the run has none (an update in the app's clone).
	 * @phpstan-return State|null
	 */
	public function state(): ?array {
		$state = UpdateSentry_Recovery::read( $this->store->dir() . '/state.php' );

		return isset( $state['run'], $state['moves'] ) ? $state : null;
	}

	/**
	 * Writes the run's state file.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 *
	 * @return bool False when it can't be written.
	 */
	public function save( array $state ): bool {
		return UpdateSentry_Recovery::write( $this->store->dir() . '/state.php', $state );
	}

	/**
	 * Starts the deploy, or goes on with it.
	 *
	 * @param bool $pause_checkout Whether the shop takes no orders while it runs.
	 *
	 * @return WP_Error|null Why it can't start.
	 */
	public function begin( bool $pause_checkout ): ?WP_Error {
		$marker = self::marker();
		if ( null !== $marker && $this->run !== $marker['run'] ) {
			if ( time() <= $marker['expires'] ) {
				return new WP_Error( 'updatesentry_deploy_running', __( 'Another deploy is running on this site.', 'updatesentry-companion' ), array( 'status' => 409 ) );
			}
			self::remove_guards( $marker );
			$marker = null;
		}

		$marker                   = $marker ?? array(
			'run'      => $this->run,
			'dir'      => $this->store->dir(),
			'created'  => time(),
			'expires'  => 0,
			'script'   => '',
			'watchdog' => '',
		);
		$marker['expires']        = time() + self::TTL;
		$marker['pause_checkout'] = $pause_checkout;

		if ( ! $this->store->ensure() || ! UpdateSentry_Recovery::write( self::root() . '/deploy.php', $marker ) ) {
			return new WP_Error( 'updatesentry_no_filesystem', __( 'The site cannot write to wp-content.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Tells whether this run's deploy is the running one.
	 *
	 * @return bool True when its marker exists.
	 */
	public function is_running(): bool {
		$marker = self::marker();

		return null !== $marker && $this->run === $marker['run'];
	}

	/**
	 * Moves the end of the running deploy: the app is still there.
	 *
	 * @param bool|null $pause_checkout Opens (false) or closes (true) the shop's checkout as well.
	 *
	 * @return void
	 */
	public function touch( ?bool $pause_checkout = null ): void {
		$marker = self::marker();
		if ( null === $marker || $this->run !== $marker['run'] ) {
			return;
		}

		$marker['expires']        = time() + self::TTL;
		$marker['pause_checkout'] = $pause_checkout ?? $marker['pause_checkout'];
		UpdateSentry_Recovery::write( self::root() . '/deploy.php', $marker );
	}

	/**
	 * Writes the recovery script and the watchdog.
	 *
	 * @param array $state State with the key and name of the script.
	 * @phpstan-param State $state
	 *
	 * @return string[] What could not be written: `recovery_script`, `watchdog`.
	 */
	public function arm( array $state ): array {
		$marker = self::marker();
		if ( null === $marker || $this->run !== $marker['run'] ) {
			return array( 'recovery_script', 'watchdog' );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes the plugin's own PHP files; a folder that can't be written is an answer here.
		$source  = UPDATESENTRY_COMPANION_DIR . 'includes/recovery/';
		$class   = (string) file_get_contents( $source . 'class-updatesentry-recovery.php' );
		$missing = array();

		$config = "\ndefine( 'UPDATESENTRY_RECOVERY_KEY', " . var_export( $state['recovery']['key'], true ) . " );\n"
			. "define( 'UPDATESENTRY_RECOVERY_DIR', " . var_export( $this->store->dir(), true ) . " );\n";
		$strict = 'declare( strict_types=1 );'; // Has to come first in the file.
		$script = "<?php\n// Put here by WP Update Sentry while it installs updates; it is removed when they are done.\n"
			. implode( $strict . $config, explode( $strict, self::without_tag( $class ), 2 ) )
			. self::without_tag( (string) file_get_contents( $source . 'script.php' ) );
		$file   = $state['root'] . '/' . $state['recovery']['file'];
		if ( strlen( $script ) === @file_put_contents( $file, $script ) ) {
			@chmod( $file, 0644 );
			$marker['script'] = $file;
		} else {
			$missing[] = 'recovery_script';
		}

		// The marker first: without it, the watchdog removes itself.
		$file               = WPMU_PLUGIN_DIR . '/' . self::WATCHDOG;
		$marker['watchdog'] = $file;
		UpdateSentry_Recovery::write( self::root() . '/deploy.php', $marker );

		$watchdog = (string) file_get_contents( $source . 'watchdog.php' );
		$copied   = strlen( $class ) === @file_put_contents( $this->store->dir() . '/recovery.php', $class );
		if ( ! $copied || ! wp_mkdir_p( WPMU_PLUGIN_DIR ) || strlen( $watchdog ) !== @file_put_contents( $file, $watchdog ) ) {
			$missing[]          = 'watchdog';
			$marker['watchdog'] = '';
			UpdateSentry_Recovery::write( self::root() . '/deploy.php', $marker );
		}
		// phpcs:enable

		return $missing;
	}

	/**
	 * Removes the opening tag of PHP code.
	 *
	 * @param string $code Code.
	 *
	 * @return string Code without it.
	 */
	private static function without_tag( string $code ): string {
		return (string) preg_replace( '/^<\?php\s/', '', $code );
	}

	/**
	 * Ends the deploy: removes the recovery script, the watchdog and the marker. The backup stays for a while.
	 *
	 * @return string[] Files that could not be removed.
	 */
	public function finish(): array {
		$marker = self::marker();
		$left   = null !== $marker && $this->run === $marker['run'] ? self::remove_guards( $marker ) : array();

		// Also without a marker: the script of this run must not stay.
		$state = $this->state();
		if ( null !== $state && '' !== $state['recovery']['file'] && is_file( $state['root'] . '/' . $state['recovery']['file'] ) ) {
			wp_delete_file( $state['root'] . '/' . $state['recovery']['file'] );
		}

		if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_single_event( time() + self::KEEP_DAYS * DAY_IN_SECONDS + HOUR_IN_SECONDS, self::PRUNE_HOOK );
		}

		return $left;
	}

	/**
	 * Ends whatever deploy is running, without the app.
	 *
	 * @return void
	 */
	public static function abandon(): void {
		$marker = self::marker();
		if ( null !== $marker ) {
			self::remove_guards( $marker );
		}
	}

	/**
	 * Removes the recovery script, the watchdog and the marker.
	 *
	 * @param array $marker Marker.
	 * @phpstan-param Marker $marker
	 *
	 * @return string[] Files that could not be removed.
	 */
	private static function remove_guards( array $marker ): array {
		$left = array();
		foreach ( array( $marker['script'], WPMU_PLUGIN_DIR . '/' . self::WATCHDOG, self::root() . '/deploy.php' ) as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				wp_delete_file( $file );
				clearstatcache( true, $file );
				if ( is_file( $file ) ) {
					$left[] = $file;
				}
			}
		}

		return $left;
	}

	/**
	 * Deletes backups of finished runs. Called by the app and by cron.
	 *
	 * @param int      $days Age in days from which a backup goes.
	 * @param string[] $keep Run ids to keep.
	 *
	 * @return string[] Run ids deleted.
	 */
	public static function prune( int $days = self::KEEP_DAYS, array $keep = array() ): array {
		$marker  = self::marker();
		$deleted = array();
		$names   = is_dir( self::root() ) ? (array) scandir( self::root() ) : array();

		foreach ( $names as $name ) {
			$name = (string) $name;
			$dir  = self::root() . '/' . $name;
			if ( ! is_dir( $dir ) || 1 !== preg_match( '/' . UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN . '/D', $name ) ) {
				continue;
			}
			// A clone session deletes its own folder.
			if ( in_array( $name, $keep, true ) || ( null !== $marker && $name === $marker['run'] ) || 0 === strpos( $name, 'export-' ) ) {
				continue;
			}

			$state   = UpdateSentry_Recovery::read( $dir . '/state.php' );
			$created = (int) ( $state['created'] ?? filemtime( $dir ) );
			if ( time() - $created >= $days * DAY_IN_SECONDS ) {
				( new UpdateSentry_Companion_Backup_Store( $name ) )->delete();
				$deleted[] = $name;
			}
		}

		return $deleted;
	}

	/**
	 * Cron: deletes old backups, and comes back while there are any left.
	 *
	 * @return void
	 */
	public static function prune_by_cron(): void {
		self::prune();
		$left = glob( self::root() . '/*/state.php' );
		if ( is_array( $left ) && array() !== $left ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::PRUNE_HOOK );
		}
	}

	/**
	 * Notes that an update is about to move an installed folder, before it does.
	 *
	 * @param string $type   `plugin` or `theme`.
	 * @param string $target Plugin file or theme stylesheet.
	 * @param string $live   Installed folder.
	 * @param string $old    Where it goes.
	 * @param string $from   Installed version.
	 * @param string $to     New version.
	 *
	 * @return bool False when the state file can't be written: the update must not go on then.
	 */
	public function record_move( string $type, string $target, string $live, string $old, string $from, string $to ): bool {
		$state = $this->state();
		if ( null === $state ) { // Not a deploy, the app's clone.
			return true;
		}

		$state['moves'][] = array(
			'type'   => $type,
			'target' => $target,
			'live'   => $live,
			'old'    => $old,
			'from'   => $from,
			'to'     => $to,
			'at'     => time(),
			'back'   => '',
		);

		return $this->save( $state );
	}

	/**
	 * Notes that WordPress itself is about to be replaced.
	 *
	 * @param string $to New version.
	 *
	 * @return bool False when there is no saved copy of WordPress, or the state file can't be written.
	 */
	public function record_core( string $to ): bool {
		$state = $this->state();
		if ( null === $state ) {
			return true;
		}
		if ( null === $state['core'] || ! $state['core']['copied'] ) {
			return false;
		}

		$state['core']['to'] = $to;
		$state['core']['at'] = time();

		return $this->save( $state );
	}

	/**
	 * Tells whether the watchdog put an update or the developer's files of this run back.
	 *
	 * @return string Plugin file, theme stylesheet or first file, empty when it did nothing.
	 */
	public function undone_by_watchdog(): string {
		$state = $this->state();
		$code  = $state['code'] ?? null;
		if ( null !== $code && 'watchdog' === $code['back'] ) {
			return $code['files'][0]['name'] ?? 'code';
		}
		foreach ( null === $state ? array() : $state['moves'] as $move ) {
			if ( 'watchdog' === $move['back'] ) {
				return $move['target'];
			}
		}

		return '';
	}
}
