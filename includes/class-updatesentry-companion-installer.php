<?php
/**
 * Installs one update from a pinned package with WordPress's own upgraders.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Update installer.
 *
 * The package is always a zip already in the run's folder, checked against its
 * SHA-256: never what the update transient offers at that moment. The plugin or
 * theme folder it replaces is renamed into the run's folder instead of deleted,
 * and renamed back when the installation fails.
 *
 * @phpstan-type InstallResult array{ok: bool, type: string, target: string, from_version: string, to_version: string, active_before: bool, active_after: bool, messages: string[], errors: string[], backup: string}
 */
class UpdateSentry_Companion_Installer {

	/**
	 * Files of the run.
	 *
	 * @var UpdateSentry_Companion_Backup_Store
	 */
	private UpdateSentry_Companion_Backup_Store $store;

	/**
	 * Deploy to note in what is replaced.
	 *
	 * @var UpdateSentry_Companion_Deploy
	 */
	private UpdateSentry_Companion_Deploy $deploy;

	/**
	 * Update type being installed: `plugin` or `theme`.
	 *
	 * @var string
	 */
	private string $type = '';

	/**
	 * Plugin file or theme stylesheet being updated.
	 *
	 * @var string
	 */
	private string $target = '';

	/**
	 * Version the package must hold.
	 *
	 * @var string
	 */
	private string $version = '';

	/**
	 * Package path.
	 *
	 * @var string
	 */
	private string $package = '';

	/**
	 * Where the old folder is while (and after) it is replaced, empty before.
	 *
	 * @var string
	 */
	private string $backup = '';

	/**
	 * Folder this class created next to the unpacked package, empty for none.
	 *
	 * @var string
	 */
	private string $temp = '';

	/**
	 * Whether the installation ended, well or not. False in the shutdown handler means PHP died.
	 *
	 * @var bool
	 */
	private bool $finished = false;

	/**
	 * Sets up the installer.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy of the run; without a backup in the app's clone.
	 */
	public function __construct( UpdateSentry_Companion_Deploy $deploy ) {
		$this->deploy = $deploy;
		$this->store  = $deploy->store();
	}

	/**
	 * Installs an update.
	 *
	 * @param string $type    `plugin`, `theme` or `core`.
	 * @param string $target  Plugin file or theme stylesheet; ignored for core.
	 * @param string $version Version the package holds.
	 * @param string $sha256  SHA-256 of the package, lowercase hex.
	 * @param string $locale  Locale of a core package.
	 *
	 * @return array|WP_Error Outcome, or why it couldn't start.
	 * @phpstan-return InstallResult|WP_Error
	 */
	public function install( string $type, string $target, string $version, string $sha256, string $locale ) {
		self::load_admin_includes();

		$error = $this->check( $type, $target, $sha256 );
		if ( null !== $error ) {
			return $error;
		}

		$this->type    = $type;
		$this->target  = $target;
		$this->version = $version;
		$this->package = $this->store->package_path( $sha256 );

		self::prepare_request();
		register_shutdown_function( array( $this, 'on_shutdown' ) );

		$result = 'core' === $type ? $this->install_core( $locale ) : $this->install_extension();

		$this->finished = true;

		return $result;
	}

	/**
	 * Runs WordPress's database upgrade when the files need a newer one.
	 *
	 * @return array{ok: bool, from_version: string, to_version: string, upgraded: bool} Database versions.
	 */
	public static function upgrade_core_db(): array {
		global $wp_db_version;

		$from     = (string) get_option( 'db_version' );
		$upgraded = (string) $wp_db_version !== $from;

		if ( $upgraded ) {
			self::prepare_request();
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			ob_start();
			wp_upgrade();
			ob_end_clean();
			wp_cache_delete( 'alloptions', 'options' );
		}

		$to = (string) get_option( 'db_version' );

		return array(
			'ok'           => (string) $wp_db_version === $to,
			'from_version' => $from,
			'to_version'   => $to,
			'upgraded'     => $upgraded,
		);
	}

	/**
	 * Undoes a half-done update when PHP dies during it: puts the old folder back
	 * and ends maintenance mode.
	 *
	 * @return void
	 */
	public function on_shutdown(): void {
		if ( $this->finished ) {
			return;
		}

		if ( '' !== $this->backup ) {
			$this->put_back();
		}

		self::end_maintenance();
	}

	/**
	 * Ends maintenance mode, should it still be on. WordPress leaves it on when an update stops halfway.
	 *
	 * @return void
	 */
	public static function end_maintenance(): void {
		$maintenance = ABSPATH . '.maintenance';
		if ( file_exists( $maintenance ) ) {
			@unlink( $maintenance ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Also called while PHP ends after a fatal error; WP_Filesystem may be unusable.
		}
	}

	/**
	 * Checks the request against the site before anything changes.
	 *
	 * @param string $type   Update type.
	 * @param string $target Plugin file or theme stylesheet.
	 * @param string $sha256 SHA-256 of the package.
	 *
	 * @return WP_Error|null Why the update can't be installed, or null.
	 */
	private function check( string $type, string $target, string $sha256 ): ?WP_Error {
		if ( ! wp_is_file_mod_allowed( 'updatesentry_companion_update' ) ) {
			return new WP_Error( 'updatesentry_file_mods_off', __( 'This site does not allow updates (DISALLOW_FILE_MODS).', 'updatesentry-companion' ), array( 'status' => 403 ) );
		}

		if ( 'plugin' === $type && ! isset( get_plugins()[ $target ] ) ) {
			return new WP_Error( 'updatesentry_not_installed', __( 'This plugin is not installed.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		if ( 'theme' === $type && ( '' === $target || ! isset( wp_get_themes( array( 'errors' => null ) )[ $target ] ) ) ) {
			return new WP_Error( 'updatesentry_not_installed', __( 'This theme is not installed.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		$package = $this->store->package_path( $sha256 );
		if ( ! is_file( $package ) ) {
			return new WP_Error( 'updatesentry_no_package', __( 'The update package is not on the site.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		if ( ! hash_equals( $sha256, (string) hash_file( 'sha256', $package ) ) ) {
			return new WP_Error( 'updatesentry_bad_package', __( 'The update package is damaged: its checksum is wrong.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		ob_start();
		$connected = WP_Filesystem();
		ob_end_clean();
		if ( true !== $connected ) {
			return new WP_Error( 'updatesentry_no_filesystem', __( 'WordPress cannot write its files directly on this server (it asks for FTP details).', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Installs a plugin or theme package with the bulk upgrader, as the dashboard
	 * does: unlike `upgrade()`, it leaves an active plugin active.
	 *
	 * @return array Outcome.
	 * @phpstan-return InstallResult
	 */
	private function install_extension(): array {
		$before    = $this->installed_version();
		$active    = $this->is_active();
		$transient = 'site_transient_update_' . $this->type . 's';
		$skin      = new WP_Ajax_Upgrader_Skin();
		$upgrader  = 'plugin' === $this->type ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );

		add_filter( $transient, array( $this, 'offer' ), PHP_INT_MAX );
		add_filter( 'upgrader_pre_download', array( $this, 'use_package' ), PHP_INT_MAX, 2 );
		add_filter( 'upgrader_package_options', array( $this, 'package_options' ), PHP_INT_MAX );
		add_filter( 'upgrader_source_selection', array( $this, 'replace_old' ), PHP_INT_MAX, 2 );

		$results = $upgrader->bulk_upgrade( array( $this->target ) );

		remove_filter( $transient, array( $this, 'offer' ), PHP_INT_MAX );
		remove_filter( 'upgrader_pre_download', array( $this, 'use_package' ), PHP_INT_MAX );
		remove_filter( 'upgrader_package_options', array( $this, 'package_options' ), PHP_INT_MAX );
		remove_filter( 'upgrader_source_selection', array( $this, 'replace_old' ), PHP_INT_MAX );

		$errors = $this->errors( $skin, is_array( $results ) ? ( $results[ $this->target ] ?? null ) : $results );

		if ( array() !== $errors && '' !== $this->backup ) {
			$this->put_back();
			$this->backup = '';
		}
		$this->remove_temp();
		$this->refresh_cache();

		return array(
			'ok'            => array() === $errors,
			'type'          => $this->type,
			'target'        => $this->target,
			'from_version'  => $before,
			'to_version'    => $this->installed_version(),
			'active_before' => $active,
			'active_after'  => $this->is_active(),
			'messages'      => self::plain( $skin->get_upgrade_messages() ),
			'errors'        => $errors,
			'backup'        => UpdateSentry_Companion_Backup_Store::relative( $this->backup ),
		);
	}

	/**
	 * Installs a WordPress package. The database is upgraded by a second request
	 * (`core_db`), which runs the new code.
	 *
	 * @param string $locale Locale of the package.
	 *
	 * @return array Outcome.
	 * @phpstan-return InstallResult
	 */
	private function install_core( string $locale ): array {
		$before = self::core_version();
		$copy   = wp_tempnam( 'updatesentry-core.zip' );
		$errors = array();
		$skin   = new WP_Ajax_Upgrader_Skin();

		if ( ! $this->deploy->record_core( $this->version ) ) {
			$errors[] = __( 'There is no saved copy of WordPress to go back to.', 'updatesentry-companion' );
		} elseif ( ! copy( $this->package, $copy ) ) { // Core_Upgrader deletes the package it installed.
			$errors[] = __( 'The update package could not be copied to the temporary folder.', 'updatesentry-companion' );
		} else {
			$this->package = $copy;
			add_filter( 'upgrader_pre_download', array( $this, 'use_package' ), PHP_INT_MAX, 2 );
			$result = ( new Core_Upgrader( $skin ) )->upgrade( self::core_offer( $copy, $this->version, $locale ), array( 'pre_check_md5' => false ) );
			remove_filter( 'upgrader_pre_download', array( $this, 'use_package' ), PHP_INT_MAX );
			$errors = $this->errors( $skin, $result );
		}

		if ( file_exists( $copy ) ) {
			wp_delete_file( $copy );
		}

		return array(
			'ok'            => array() === $errors,
			'type'          => 'core',
			'target'        => '',
			'from_version'  => $before,
			'to_version'    => self::core_version(),
			'active_before' => true,
			'active_after'  => true,
			'messages'      => self::plain( $skin->get_upgrade_messages() ),
			'errors'        => $errors,
			'backup'        => '',
		);
	}

	/**
	 * Filter for the update transient: offers only the pinned package.
	 *
	 * @param mixed $transient Stored transient.
	 *
	 * @return object Transient with one update.
	 */
	public function offer( $transient ): object {
		$offer = array(
			$this->type   => $this->target,
			'slug'        => 'plugin' === $this->type ? dirname( $this->target ) : $this->target,
			'new_version' => $this->version,
			'package'     => $this->package,
			'url'         => '',
		);

		$transient           = is_object( $transient ) ? clone $transient : new stdClass();
		$transient->response = array( $this->target => 'plugin' === $this->type ? (object) $offer : $offer );

		return $transient;
	}

	/**
	 * Filter for the download: the pinned package, whatever a licence plugin wants to fetch instead.
	 *
	 * @param mixed $reply   Reply of earlier filters.
	 * @param mixed $package Package asked for.
	 *
	 * @return mixed Package path for the pinned package.
	 */
	public function use_package( $reply, $package ) {
		return $package === $this->package ? $package : $reply;
	}

	/**
	 * Filter for the package options: no copy in `upgrade-temp-backup`, the old folder is kept by `replace_old()`.
	 *
	 * @param array<string, mixed> $options Options.
	 *
	 * @return array<string, mixed> Options.
	 */
	public function package_options( $options ): array {
		unset( $options['hook_extra']['temp_backup'] );

		return $options;
	}

	/**
	 * Filter for the unpacked package, the last step before the old version is removed: checks the
	 * version, gives the folder the name it must have and moves the old folder away.
	 *
	 * @param string|WP_Error $source        Folder with the new files.
	 * @param string          $remote_source Folder the package was unpacked to.
	 *
	 * @return string|WP_Error Folder to install, or why not.
	 */
	public function replace_old( $source, $remote_source ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$found = $this->version_in( $source );
		if ( null === $found ) {
			/* translators: %s: file name. */
			return new WP_Error( 'updatesentry_wrong_package', sprintf( __( 'The package does not contain %s.', 'updatesentry-companion' ), 'plugin' === $this->type ? basename( $this->target ) : 'style.css' ) );
		}
		if ( $found !== $this->version ) {
			/* translators: 1: version in the package, 2: expected version. */
			return new WP_Error( 'updatesentry_wrong_version', sprintf( __( 'The package holds version %1$s, not %2$s.', 'updatesentry-companion' ), $found, $this->version ) );
		}

		$source = $this->name_folder( $source, $remote_source );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$moved = $this->move_away();

		return is_wp_error( $moved ) ? $moved : $source;
	}

	/**
	 * Reads the version of the new files.
	 *
	 * @param string $source Folder with the new files.
	 *
	 * @return string|null Version, or null when the main file is missing.
	 */
	private function version_in( string $source ): ?string {
		$file = trailingslashit( $source ) . ( 'plugin' === $this->type ? basename( $this->target ) : 'style.css' );
		if ( ! is_file( $file ) ) {
			return null;
		}

		$data = get_file_data( $file, array( 'version' => 'Version' ) );

		return (string) $data['version'];
	}

	/**
	 * Renames the unpacked folder to the installed one's name: zips from GitHub and some
	 * vendors have another name, or no folder at all, and would install as a second copy.
	 *
	 * @param string $source        Folder with the new files.
	 * @param string $remote_source Folder the package was unpacked to.
	 *
	 * @return string|WP_Error Folder to install.
	 */
	private function name_folder( string $source, string $remote_source ) {
		$name = $this->folder();
		if ( '' === $name || basename( $source ) === $name ) {
			return $source;
		}

		$error = new WP_Error( 'updatesentry_rename_failed', __( 'The unpacked folder could not be renamed.', 'updatesentry-companion' ) );

		if ( untrailingslashit( $source ) === untrailingslashit( $remote_source ) ) {
			$this->temp = untrailingslashit( $remote_source ) . '-us';
			if ( ! wp_mkdir_p( $this->temp ) ) {
				return $error;
			}
			$to = $this->temp . '/' . $name;
		} else {
			$to = untrailingslashit( $remote_source ) . '/' . $name;
		}

		if ( file_exists( $to ) || ! rename( untrailingslashit( $source ), $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same file system; WP_Filesystem is "direct" here (checked before).
			return $error;
		}

		return trailingslashit( $to );
	}

	/**
	 * Moves the installed folder into the run's folder. A plugin that is a single file is copied:
	 * the upgrader expects to delete it.
	 *
	 * @return true|WP_Error True when the old version is safe.
	 */
	private function move_away() {
		$from   = $this->installed_path();
		$backup = $this->store->old_path( $this->type, basename( $from ) );
		$error  = new WP_Error( 'updatesentry_backup_failed', __( 'The old version could not be moved to the backup folder.', 'updatesentry-companion' ) );

		if ( null === $backup || ! $this->deploy->record_move( $this->type, $this->target, $from, $backup, $this->installed_version(), $this->version ) ) {
			return $error;
		}

		if ( is_file( $from ) ) {
			return copy( $from, $backup ) ? true : $error;
		}

		if ( ! @rename( $from, $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Falls back to a copy, e.g. when wp-content spans file systems.
			if ( ! wp_mkdir_p( $backup ) || true !== copy_dir( $from, $backup ) ) {
				return $error;
			}
		}
		$this->backup = $backup;

		return true;
	}

	/**
	 * Puts the old folder back in place of whatever the failed update left.
	 *
	 * @return void
	 */
	private function put_back(): void {
		global $wp_filesystem;

		$to = $this->installed_path();
		if ( ! is_dir( $this->backup ) ) {
			return;
		}
		if ( file_exists( $to ) && $wp_filesystem instanceof WP_Filesystem_Base ) {
			$wp_filesystem->delete( $to, true );
		}
		if ( ! file_exists( $to ) ) {
			rename( $this->backup, $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Undo of move_away(); must also work while PHP shuts down.
		}
	}

	/**
	 * Deletes the folder name_folder() made.
	 *
	 * @return void
	 */
	private function remove_temp(): void {
		global $wp_filesystem;

		if ( '' !== $this->temp && $wp_filesystem instanceof WP_Filesystem_Base ) {
			$wp_filesystem->delete( $this->temp, true );
		}
	}

	/**
	 * Returns the installed folder's name.
	 *
	 * @return string Name, or an empty string for a plugin that is a single file.
	 */
	private function folder(): string {
		if ( 'theme' === $this->type ) {
			return basename( $this->target );
		}

		return '.' === dirname( $this->target ) ? '' : dirname( $this->target );
	}

	/**
	 * Returns the installed folder, or the file of a single-file plugin.
	 *
	 * @return string Absolute path.
	 */
	private function installed_path(): string {
		if ( 'theme' === $this->type ) {
			return get_theme_root( $this->target ) . '/' . $this->target;
		}

		return WP_PLUGIN_DIR . '/' . ( '' === $this->folder() ? $this->target : $this->folder() );
	}

	/**
	 * Reads the installed version from disk.
	 *
	 * @return string Version, empty when the main file is missing.
	 */
	private function installed_version(): string {
		$file = 'theme' === $this->type ? $this->installed_path() . '/style.css' : WP_PLUGIN_DIR . '/' . $this->target;
		if ( ! is_file( $file ) ) {
			return '';
		}

		$data = get_file_data( $file, array( 'version' => 'Version' ) );

		return (string) $data['version'];
	}

	/**
	 * Tells whether the plugin or theme is in use.
	 *
	 * @return bool True when active (a theme also as the active theme's parent).
	 */
	private function is_active(): bool {
		if ( 'theme' === $this->type ) {
			return in_array( $this->target, array( get_option( 'stylesheet' ), get_option( 'template' ) ), true );
		}

		return is_plugin_active( $this->target );
	}

	/**
	 * Forgets cached plugin and theme headers.
	 *
	 * @return void
	 */
	private function refresh_cache(): void {
		if ( 'theme' === $this->type ) {
			wp_clean_themes_cache( false );
			return;
		}

		wp_clean_plugins_cache( false );
	}

	/**
	 * Collects the errors of an upgrader run.
	 *
	 * @param WP_Ajax_Upgrader_Skin $skin   Skin of the run.
	 * @param mixed                 $result Result of the run for this update.
	 *
	 * @return string[] Messages, empty when it worked.
	 */
	private function errors( WP_Ajax_Upgrader_Skin $skin, $result ): array {
		$errors = array();
		foreach ( array( $result, $skin->result, $skin->get_errors() ) as $candidate ) {
			if ( ! is_wp_error( $candidate ) ) {
				continue;
			}
			foreach ( $candidate->get_error_codes() as $code ) {
				$data     = $candidate->get_error_data( $code );
				$errors[] = $candidate->get_error_message( $code ) . ( is_string( $data ) && '' !== $data ? ' ' . $data : '' );
			}
		}

		if ( array() === $errors && ( null === $result || false === $result ) ) {
			$errors[] = __( 'WordPress did not install the package and gave no reason.', 'updatesentry-companion' );
		}

		return self::plain( array_values( array_unique( $errors ) ) );
	}

	/**
	 * Builds the offer Core_Upgrader installs: the full package only, so it has nothing to choose from.
	 *
	 * @param string $package Package path.
	 * @param string $version Version of the package.
	 * @param string $locale  Locale of the package.
	 *
	 * @return object Offer as in the `update_core` transient.
	 */
	private static function core_offer( string $package, string $version, string $locale ): object {
		return (object) array(
			'response'        => 'upgrade',
			'download'        => $package,
			'locale'          => $locale,
			'packages'        => (object) array(
				'full'        => $package,
				'no_content'  => false,
				'new_bundled' => false,
				'partial'     => false,
				'rollback'    => false,
			),
			'current'         => $version,
			'version'         => $version,
			'php_version'     => '',
			'mysql_version'   => '',
			'new_bundled'     => '',
			'partial_version' => '',
		);
	}

	/**
	 * Reads WordPress's version from disk: `$wp_version` is still the old one after an update.
	 *
	 * @return string Version.
	 */
	public static function core_version(): string {
		$code = (string) file_get_contents( ABSPATH . WPINC . '/version.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		return 1 === preg_match( '/\$wp_version\s*=\s*[\'"]([^\'"]+)/', $code, $m ) ? $m[1] : '';
	}

	/**
	 * Strips markup from upgrader messages.
	 *
	 * @param array<int|string, mixed> $messages Messages.
	 *
	 * @return string[] Plain text.
	 */
	private static function plain( array $messages ): array {
		$plain = array();
		foreach ( $messages as $message ) {
			$text = trim( html_entity_decode( wp_strip_all_tags( (string) $message ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $text ) {
				$plain[] = $text;
			}
		}

		return $plain;
	}

	/**
	 * Gets the request ready for long work: as much memory and time as the host allows, not stopped by a lost
	 * connection, and an administrator as the current user, since plugins hook into updates expecting one.
	 *
	 * @return void
	 */
	public static function prepare_request(): void {
		ignore_user_abort( true );
		// WordPress only does this in wp-admin, where updates usually run.
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Unpacking may take longer than the default; hosts may forbid the call.
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		if ( isset( $admins[0] ) ) {
			wp_set_current_user( (int) $admins[0] );
		}
	}

	/**
	 * Loads the upgraders.
	 *
	 * @return void
	 */
	public static function load_admin_includes(): void {
		foreach ( array( 'file', 'misc', 'plugin', 'theme', 'update', 'class-wp-upgrader' ) as $name ) {
			require_once ABSPATH . 'wp-admin/includes/' . $name . '.php';
		}
	}
}
