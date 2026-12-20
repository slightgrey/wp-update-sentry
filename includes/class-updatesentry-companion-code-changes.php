<?php
/**
 * Installs the developer's own files: single files of themes, plugins and must-use plugins.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Files of one deploy, named `themes/<theme>/…`, `plugins/…` and `mu-plugins/…` wherever the site
 * keeps those folders. They come in a pinned package, as updates do.
 *
 * First `stage()` unpacks the package into the run's folder and reads its PHP with the live site's PHP
 * version. Then `install()` compares the live files with the ones the developer started from, copies
 * them, and swaps all files. It is all or nothing: when one can't be written, the others go back.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 * @phpstan-import-type Code from UpdateSentry_Recovery
 * @phpstan-type Change array{name: string, old: string, new: string}
 * @phpstan-type Info array{sha1: string, writable: bool, refused: string}
 * @phpstan-type SyntaxError array{name: string, line: int, message: string}
 * @phpstan-type Stage array{done: bool, checked: int, total: int, errors: list<SyntaxError>}
 */
class UpdateSentry_Companion_Code_Changes {

	/**
	 * Most files of one deploy.
	 */
	public const MAX_FILES = 20000;

	/**
	 * Folders of libraries that themes and plugins bring along. Those have files for other PHP versions,
	 * which are never loaded.
	 */
	private const BUNDLED = array( 'vendor', 'node_modules' );

	/**
	 * Deploy.
	 *
	 * @var UpdateSentry_Companion_Deploy
	 */
	private UpdateSentry_Companion_Deploy $deploy;

	/**
	 * Backup folder of the run.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Whether the installation ended, one way or the other.
	 *
	 * @var bool
	 */
	private bool $finished = true;

	/**
	 * Sets up the files of a deploy.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 */
	public function __construct( UpdateSentry_Companion_Deploy $deploy ) {
		$this->deploy = $deploy;
		$this->dir    = $deploy->store()->dir();
	}

	/**
	 * Returns where a file belongs on this site.
	 *
	 * @param string $name File name in a deploy.
	 *
	 * @return array{0: string, 1: string} Folder of all themes or plugins, and the path below it. Both empty for a
	 *                                     name that isn't allowed.
	 */
	private static function place( string $name ): array {
		$parts = explode( '/', $name );
		$kind  = (string) array_shift( $parts );
		if ( array() === $parts || strlen( $name ) > 1000 || 1 === preg_match( '/[\x00-\x1f\x7f\\\\:]/', $name ) || array() !== array_intersect( $parts, array( '', '.', '..' ) ) ) {
			return array( '', '' );
		}

		$dirs = array(
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
		);
		if ( 'themes' === $kind && count( $parts ) > 1 ) { // A file next to the themes belongs to none.
			$dirs['themes'] = get_theme_root( $parts[0] );
		}

		return isset( $dirs[ $kind ] ) ? array( untrailingslashit( wp_normalize_path( $dirs[ $kind ] ) ), implode( '/', $parts ) ) : array( '', '' );
	}

	/**
	 * Returns the live path of a file that isn't refused.
	 *
	 * @param string $name File name in a deploy.
	 *
	 * @return string Path.
	 */
	private static function live( string $name ): string {
		return implode( '/', self::place( $name ) );
	}

	/**
	 * Says why a file can't be part of a deploy, whatever is in it.
	 *
	 * @param string $name File name in a deploy.
	 *
	 * @return string `path`, `secret`, `companion`, `link` or `folder`; empty when it can.
	 */
	private static function refusal( string $name ): string {
		list( $base, $rel ) = self::place( $name );
		if ( '' === $base ) {
			return 'path';
		}
		if ( UpdateSentry_Companion_Path_Rules::is_denied( $rel ) ) {
			return 'secret';
		}

		$top = strtolower( explode( '/', $name )[0] . '/' . explode( '/', $rel )[0] );
		if ( 'plugins/' . strtolower( basename( UPDATESENTRY_COMPANION_DIR ) ) === $top || 'mu-plugins/updatesentry-watchdog.php' === $top ) {
			return 'companion';
		}

		// A link would lead out of the folder, or into one that other sites use too.
		$path = $base;
		foreach ( explode( '/', $rel ) as $part ) {
			$path .= '/' . $part;
			if ( is_link( $path ) ) {
				return 'link';
			}
			if ( ! file_exists( $path ) ) {
				break;
			}
		}

		return is_dir( $base . '/' . $rel ) ? 'folder' : '';
	}

	/**
	 * Looks at files on the live site.
	 *
	 * @param string[] $names File names.
	 *
	 * @return array<string, array> For each its SHA-1 (empty when it isn't there), whether it can be written or
	 *                              made, and why it is refused.
	 * @phpstan-return array<string, Info>
	 */
	public static function check( array $names ): array {
		clearstatcache( true );
		$out = array();
		foreach ( $names as $name ) {
			$refused = self::refusal( $name );
			$info    = array(
				'sha1'     => '',
				'writable' => false,
				'refused'  => $refused,
			);
			if ( '' === $refused ) {
				$info['sha1']     = self::sha1( self::live( $name ) );
				$info['writable'] = self::can_write( self::live( $name ) );
			}
			$out[ $name ] = $info;
		}

		return $out;
	}

	/**
	 * Returns a file's SHA-1.
	 *
	 * @param string $path File.
	 *
	 * @return string Lowercase hex; empty when it isn't there. A file that can't be read gets no hash any file has.
	 */
	private static function sha1( string $path ): string {
		if ( ! is_file( $path ) ) {
			return '';
		}

		return is_readable( $path ) ? (string) sha1_file( $path ) : 'unreadable';
	}

	/**
	 * Tells whether a file can be written, or made with its folders.
	 *
	 * @param string $path File.
	 *
	 * @return bool True when it can.
	 */
	private static function can_write( string $path ): bool {
		if ( is_file( $path ) && wp_is_writable( $path ) ) {
			return true;
		}
		do {
			$path = dirname( $path );
		} while ( ! file_exists( $path ) && dirname( $path ) !== $path );

		return is_dir( $path ) && wp_is_writable( $path );
	}

	/**
	 * Unpacks the package and reads its PHP files, as far as the time allows. Nothing on the live site changes.
	 *
	 * @param string                             $sha256 SHA-256 of the package.
	 * @param UpdateSentry_Companion_Time_Budget $budget Time budget.
	 *
	 * @return array|WP_Error Progress with the syntax errors found, or why it failed.
	 * @phpstan-return Stage|WP_Error
	 */
	public function stage( string $sha256, UpdateSentry_Companion_Time_Budget $budget ) {
		$file  = $this->dir . '/code/stage.php';
		$stage = UpdateSentry_Recovery::read( $file );
		if ( ! isset( $stage['sha256'], $stage['php'], $stage['at'], $stage['errors'] ) || $sha256 !== $stage['sha256'] ) {
			$error = $this->unpack( $sha256 );
			if ( null !== $error ) {
				return $error;
			}
			$stage = array(
				'sha256' => $sha256,
				'php'    => self::php_files( $this->dir . '/code/new' ),
				'at'     => 0,
				'errors' => array(),
			);
		}

		$total = count( $stage['php'] );
		$first = true;
		while ( $stage['at'] < $total && ( $first || ! $budget->exhausted( 2.0 ) ) ) {
			$first = false;
			$name  = (string) $stage['php'][ $stage['at'] ];
			$error = self::syntax_error( $name, $this->dir . '/code/new/' . $name );
			if ( null !== $error ) {
				$stage['errors'][] = $error;
			}
			++$stage['at'];
		}
		if ( ! UpdateSentry_Recovery::write( $file, $stage ) ) {
			return self::write_error();
		}

		return array(
			'done'    => $stage['at'] >= $total,
			'checked' => (int) $stage['at'],
			'total'   => $total,
			'errors'  => $stage['errors'],
		);
	}

	/**
	 * Unpacks the package into the run's folder.
	 *
	 * @param string $sha256 SHA-256 of the package.
	 *
	 * @return WP_Error|null Why it failed.
	 */
	private function unpack( string $sha256 ): ?WP_Error {
		global $wp_filesystem;

		$package = $this->deploy->store()->package_path( $sha256 );
		if ( ! is_file( $package ) ) {
			return new WP_Error( 'updatesentry_no_package', __( 'The package is not on the site.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}
		if ( ! hash_equals( $sha256, (string) hash_file( 'sha256', $package ) ) ) {
			return new WP_Error( 'updatesentry_bad_package', __( 'The package is damaged: its checksum is wrong.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		ob_start();
		$connected = WP_Filesystem();
		ob_end_clean();
		if ( true !== $connected ) {
			return self::write_error();
		}

		$wp_filesystem->delete( $this->dir . '/code/new', true ); // Of a request that died.
		if ( ! wp_mkdir_p( $this->dir . '/code/new' ) ) {
			return self::write_error();
		}
		$result = unzip_file( $package, $this->dir . '/code/new' );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: reason. */
			return new WP_Error( 'updatesentry_bad_package', sprintf( __( 'The package could not be unpacked: %s', 'updatesentry-companion' ), $result->get_error_message() ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Lists the PHP files below a folder, without those of bundled libraries.
	 *
	 * @param string $dir Folder.
	 * @param string $rel Path of the part to list.
	 *
	 * @return string[] Paths relative to the folder.
	 * @phpstan-return list<string>
	 */
	private static function php_files( string $dir, string $rel = '' ): array {
		$files = array();
		foreach ( (array) scandir( $dir . '/' . $rel ) as $name ) {
			$name = (string) $name;
			$path = ltrim( $rel . '/' . $name, '/' );
			if ( is_dir( $dir . '/' . $path ) ) {
				if ( '.' !== $name && '..' !== $name && ! in_array( $name, self::BUNDLED, true ) ) {
					$files = array_merge( $files, self::php_files( $dir, $path ) );
				}
			} elseif ( 'php' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
				$files[] = $path;
			}
		}

		return $files;
	}

	/**
	 * Reads a PHP file without running it.
	 *
	 * @param string $name File name in the deploy.
	 * @param string $path File to read.
	 *
	 * @return array|null What PHP can't read. Null also when the live site's version of the file has an error too:
	 *                    then nothing loads it.
	 * @phpstan-return SyntaxError|null
	 */
	private static function syntax_error( string $name, string $path ): ?array {
		$error = self::parse_error( $path );
		if ( null === $error || '' !== self::refusal( $name ) || null !== self::parse_error( self::live( $name ) ) ) {
			return null;
		}

		return array(
			'name'    => $name,
			'line'    => $error->getLine(),
			'message' => $error->getMessage(),
		);
	}

	/**
	 * Returns the syntax error of a PHP file.
	 *
	 * @param string $path File.
	 *
	 * @return \ParseError|null Error.
	 */
	private static function parse_error( string $path ): ?\ParseError {
		if ( ! function_exists( 'token_get_all' ) || ! is_file( $path ) ) {
			return null;
		}
		try {
			token_get_all( (string) file_get_contents( $path ), TOKEN_PARSE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		} catch ( \ParseError $error ) {
			return $error;
		}

		return null;
	}

	/**
	 * Puts all files in their places and activates plugins.
	 *
	 * @param array    $files    Files; `old` is the SHA-1 on the live site the developer started from (empty: not
	 *                           there), `new` the one in the package (empty: delete it).
	 * @param string[] $activate Plugin files to activate, of plugins in this deploy.
	 * @phpstan-param list<Change> $files
	 *
	 * @return array{ok: bool, errors: string[], activated: string[]}|WP_Error Outcome, or why it couldn't start.
	 */
	public function install( array $files, array $activate ) {
		$state = $this->deploy->state();
		if ( null === $state ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}
		$earlier = $state['code'] ?? null;
		if ( null !== $earlier ) { // The answer to the first request got lost.
			$ok = $earlier['done'] && '' === $earlier['back'];

			return array(
				'ok'        => $ok,
				'errors'    => $ok ? array() : array( __( 'The installation stopped halfway, so the old files were put back.', 'updatesentry-companion' ) ),
				'activated' => $ok ? $earlier['activated'] : array(),
			);
		}

		$error = $this->refuse( $files );
		if ( null !== $error ) {
			return $error;
		}
		foreach ( $activate as $plugin ) {
			if ( ! self::is_in( $plugin, $files ) ) {
				/* translators: %s: plugin file. */
				return new WP_Error( 'updatesentry_bad_request', sprintf( __( '%s is not part of this deploy.', 'updatesentry-companion' ), $plugin ), array( 'status' => 400 ) );
			}
		}

		$code = $this->save_old( $files );
		if ( null === $code ) {
			return self::write_error();
		}
		$state['code'] = $code;
		if ( ! $this->deploy->save( $state ) ) {
			return self::write_error();
		}

		$this->finished = false;
		register_shutdown_function( array( $this, 'on_shutdown' ) );

		$errors = $this->swap( $files );
		if ( array() === $errors ) {
			foreach ( $activate as $plugin ) {
				if ( is_plugin_active( $plugin ) || array() !== $errors ) {
					continue;
				}
				$code['activated'][] = $plugin; // Noted before its code runs.
				$state['code']       = $code;
				$this->deploy->save( $state );
				$errors = self::activate( $plugin );
			}
		}
		if ( array() !== $errors ) {
			$this->undo();

			return array(
				'ok'        => false,
				'errors'    => $errors,
				'activated' => array(),
			);
		}

		$code['done']  = true;
		$state['code'] = $code;
		$this->deploy->save( $state );
		$this->finished = true;

		return array(
			'ok'        => true,
			'errors'    => array(),
			'activated' => $code['activated'],
		);
	}

	/**
	 * Compares the request with the package and the live site before anything changes.
	 *
	 * @param array $files Files.
	 * @phpstan-param list<Change> $files
	 *
	 * @return WP_Error|null Why nothing can be installed.
	 */
	private function refuse( array $files ): ?WP_Error {
		if ( ! wp_is_file_mod_allowed( 'updatesentry_companion_update' ) ) {
			return new WP_Error( 'updatesentry_file_mods_off', __( 'This site does not allow updates (DISALLOW_FILE_MODS).', 'updatesentry-companion' ), array( 'status' => 403 ) );
		}

		clearstatcache( true );
		$changed = array();
		foreach ( $files as $file ) {
			$name = $file['name'];
			if ( '' !== self::refusal( $name ) ) {
				/* translators: %s: file name. */
				return new WP_Error( 'updatesentry_refused', sprintf( __( 'A deploy can not change %s.', 'updatesentry-companion' ), $name ), array( 'status' => 400 ) );
			}
			if ( $file['old'] === $file['new'] || ( '' !== $file['new'] && self::sha1( $this->dir . '/code/new/' . $name ) !== $file['new'] ) ) {
				/* translators: %s: file name. */
				return new WP_Error( 'updatesentry_bad_package', sprintf( __( '%s is not in the package as announced.', 'updatesentry-companion' ), $name ), array( 'status' => 409 ) );
			}
			if ( self::sha1( self::live( $name ) ) !== $file['old'] ) {
				$changed[] = $name;
			}
		}
		if ( array() !== $changed ) {
			return new WP_Error(
				'updatesentry_changed',
				/* translators: %s: file names. */
				sprintf( __( 'These files are different on the live site by now: %s', 'updatesentry-companion' ), implode( ', ', array_slice( $changed, 0, 10 ) ) ),
				array(
					'status' => 409,
					'files'  => $changed,
				)
			);
		}

		return null;
	}

	/**
	 * Tells whether a plugin gets files in this deploy.
	 *
	 * @param string $plugin Plugin file, e.g. `foo/foo.php`.
	 * @param array  $files  Files.
	 * @phpstan-param list<Change> $files
	 *
	 * @return bool True when it does.
	 */
	private static function is_in( string $plugin, array $files ): bool {
		$top = 'plugins/' . explode( '/', $plugin )[0];
		foreach ( $files as $file ) {
			if ( $file['name'] === $top || 0 === strpos( $file['name'], $top . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Copies the files that are going to be replaced or deleted.
	 *
	 * @param array $files Files.
	 * @phpstan-param list<Change> $files
	 *
	 * @return array|null What the recovery needs to put them back, or null when one can't be copied.
	 * @phpstan-return Code|null
	 */
	private function save_old( array $files ): ?array {
		$saved  = array();
		$dirs   = array();
		$groups = array();
		if ( ! wp_mkdir_p( $this->dir . '/code/old' ) ) {
			return null;
		}
		foreach ( $files as $i => $file ) {
			list( $base, $rel ) = self::place( $file['name'] );

			$live = $base . '/' . $rel;
			$copy = '';
			if ( '' !== $file['old'] ) {
				$copy = 'code/old/' . $i;
				if ( ! copy( $live, $this->dir . '/' . $copy ) || self::sha1( $this->dir . '/' . $copy ) !== $file['old'] ) {
					return null;
				}
			}
			$dir = dirname( $live );
			while ( ! isset( $dirs[ $dir ] ) && ! file_exists( $dir ) ) {
				$dirs[ $dir ] = strlen( $dir );
				$dir          = dirname( $dir );
			}
			$groups[ $base . '/' . explode( '/', $rel )[0] ] = true;

			$saved[] = array(
				'name' => $file['name'],
				'live' => $live,
				'copy' => $copy,
			);
		}
		asort( $dirs ); // Parents first.

		return array(
			'files'     => $saved,
			'dirs'      => array_map( 'strval', array_keys( $dirs ) ),
			'groups'    => array_map( 'strval', array_keys( $groups ) ),
			'activated' => array(),
			'at'        => time(),
			'done'      => false,
			'back'      => '',
		);
	}

	/**
	 * Puts the new files in place: new ones first, since the changed ones may load them, deleted ones last.
	 *
	 * @param array $files Files.
	 * @phpstan-param list<Change> $files
	 *
	 * @return string[] What didn't work.
	 */
	private function swap( array $files ): array {
		// A page in the meantime would get some old and some new files.
		if ( count( $files ) > 1 ) {
			file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- As WordPress's own updates do.
		}

		$errors = array();
		foreach ( array( 'new', 'changed', 'deleted' ) as $turn ) {
			foreach ( $files as $file ) {
				$kind = '' === $file['old'] ? 'new' : ( '' === $file['new'] ? 'deleted' : 'changed' );
				if ( $kind !== $turn || array() !== $errors ) {
					continue;
				}
				$live = self::live( $file['name'] );
				if ( 'deleted' === $kind ) {
					wp_delete_file( $live );
					clearstatcache( true, $live );
					$ok = ! file_exists( $live );
				} else {
					$ok = self::put( $this->dir . '/code/new/' . $file['name'], $live ) && self::sha1( $live ) === $file['new'];
				}
				if ( ! $ok ) {
					/* translators: %s: file name. */
					$errors[] = sprintf( __( '%s could not be written.', 'updatesentry-companion' ), $file['name'] );
				}
			}
		}

		UpdateSentry_Recovery::forget_code();
		UpdateSentry_Companion_Installer::end_maintenance();
		wp_clean_plugins_cache( false );
		wp_clean_themes_cache( false );

		return $errors;
	}

	/**
	 * Copies a file into place in one step.
	 *
	 * @param string $from File.
	 * @param string $live Where it goes.
	 *
	 * @return bool False when it can't be written.
	 */
	private static function put( string $from, string $live ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem can't replace a file in one step; a failure is an answer here.
		if ( ! wp_mkdir_p( dirname( $live ) ) ) {
			return false;
		}
		$mode = is_file( $live ) ? fileperms( $live ) : false;
		if ( false === $mode ) {
			$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : ( (int) fileperms( ABSPATH . 'index.php' ) | 0644 );
		}

		$temp = $live . '.' . bin2hex( random_bytes( 8 ) ) . '.us-new';
		if ( @copy( $from, $temp ) ) {
			@chmod( $temp, $mode & 0777 );
			if ( @rename( $temp, $live ) ) {
				clearstatcache( true, $live );
				return true;
			}
			@unlink( $temp );
		}

		return @copy( $from, $live ); // Some hosts only allow writing the file itself.
		// phpcs:enable
	}

	/**
	 * Activates a plugin.
	 *
	 * @param string $plugin Plugin file.
	 *
	 * @return string[] What didn't work.
	 */
	private static function activate( string $plugin ): array {
		ob_start();
		$result = activate_plugin( $plugin );
		ob_end_clean();
		if ( ! is_wp_error( $result ) || 'unexpected_output' === $result->get_error_code() ) {
			return array();
		}

		/* translators: 1: plugin file, 2: reason. */
		return array( sprintf( __( '%1$s could not be activated: %2$s', 'updatesentry-companion' ), $plugin, wp_strip_all_tags( $result->get_error_message() ) ) );
	}

	/**
	 * Puts the old files back.
	 *
	 * @return void
	 */
	private function undo(): void {
		$this->finished = true;
		self::deactivate( $this->deploy );
		$recovery = $this->deploy->recovery();
		if ( null !== $recovery ) {
			$recovery->rollback_code( 'install' );
			$recovery->remove_maintenance();
		}
	}

	/**
	 * Deactivates the plugins a deploy activated, before their files go.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 *
	 * @return void
	 */
	public static function deactivate( UpdateSentry_Companion_Deploy $deploy ): void {
		$state = $deploy->state();
		$code  = $state['code'] ?? null;
		if ( null !== $code && array() !== $code['activated'] ) { // Also when the watchdog put the files back.
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			deactivate_plugins( $code['activated'], true );
		}
	}

	/**
	 * Undoes a half-done installation when PHP dies during it, for example in a plugin's activation.
	 *
	 * @return void
	 */
	public function on_shutdown(): void {
		if ( ! $this->finished ) {
			$this->undo();
		}
	}

	/**
	 * Says that the run's folder can't be written.
	 *
	 * @return WP_Error Error.
	 */
	private static function write_error(): WP_Error {
		return new WP_Error( 'updatesentry_no_filesystem', __( 'The site cannot write to wp-content.', 'updatesentry-companion' ), array( 'status' => 409 ) );
	}
}
