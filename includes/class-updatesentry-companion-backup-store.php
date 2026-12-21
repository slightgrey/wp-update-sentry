<?php
/**
 * The folder that holds a run's packages and the files its updates replaced.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Paths below `wp-content/updatesentry-backups/<run id>/`:
 *
 * - `packages/<sha256>.zip`: the pinned update packages of the run.
 * - `old/<type>/<folder>`: plugin and theme folders moved away by an update.
 *
 * Packages downloaded for the app are in `export-<session id>/packages/` until the clone session ends.
 */
class UpdateSentry_Companion_Backup_Store {

	/**
	 * Folder name below wp-content. Never exported (see UpdateSentry_Companion_Path_Rules).
	 */
	public const DIR = 'updatesentry-backups';

	/**
	 * What a run id looks like. It becomes a folder name.
	 */
	public const RUN_ID_PATTERN = '^[A-Za-z0-9][A-Za-z0-9_-]{5,63}$';

	/**
	 * What a package's SHA-256 looks like.
	 */
	public const SHA256_PATTERN = '^[0-9a-f]{64}$';

	/**
	 * The last write of this class that failed: path and PHP's reason.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private static ?array $failure = null;

	/**
	 * Run id.
	 *
	 * @var string
	 */
	private string $run_id;

	/**
	 * Sets up the store of one run.
	 *
	 * @param string $run_id Run id matching RUN_ID_PATTERN.
	 *
	 * @throws \InvalidArgumentException If the run id is not usable as a folder name.
	 */
	public function __construct( string $run_id ) {
		if ( 1 !== preg_match( '/' . self::RUN_ID_PATTERN . '/D', $run_id ) ) {
			throw new \InvalidArgumentException( 'Bad run id.' );
		}

		$this->run_id = $run_id;
	}

	/**
	 * Returns the run's folder.
	 *
	 * @return string Absolute path without a trailing slash.
	 */
	public function dir(): string {
		return WP_CONTENT_DIR . '/' . self::DIR . '/' . $this->run_id;
	}

	/**
	 * Returns where a package is expected.
	 *
	 * @param string $sha256 SHA-256 of the zip, lowercase hex.
	 *
	 * @return string Absolute path.
	 */
	public function package_path( string $sha256 ): string {
		return $this->dir() . '/packages/' . $sha256 . '.zip';
	}

	/**
	 * Creates the run's folder and keeps the web server from serving what is in it.
	 *
	 * @return bool False when a folder can't be created.
	 */
	public function ensure(): bool {
		$root = WP_CONTENT_DIR . '/' . self::DIR;

		error_clear_last();
		if ( ! wp_mkdir_p( $this->dir() . '/packages' ) ) {
			$error         = error_get_last();
			self::$failure = array( $this->dir() . '/packages', null !== $error ? $error['message'] : 'the folder could not be created' );
			return false;
		}

		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $root . '/' . $name ) ) {
				error_clear_last();
				if ( false === @file_put_contents( $root . '/' . $name, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem may need credentials; this only writes the plugin's own folder. The reason is kept for write_error().
					$error         = error_get_last();
					self::$failure = array( $root . '/' . $name, null !== $error ? $error['message'] : 'write failed, PHP gave no reason' );
				}
			}
		}

		return true;
	}

	/**
	 * Deletes the run's folder.
	 *
	 * @return void
	 */
	public function delete(): void {
		self::delete_tree( $this->dir() );
	}

	/**
	 * Deletes a folder with everything in it. Links are removed, not followed.
	 *
	 * @param string $dir Folder.
	 *
	 * @return void
	 */
	private static function delete_tree( string $dir ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem may need credentials; this only touches the plugin's own folder.
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $name ) {
			$path = $dir . '/' . $name;
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::delete_tree( $path );
			} else {
				unlink( $path );
			}
		}

		rmdir( $dir );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Returns a free path for a folder or file an update replaces.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $name Folder or file name.
	 *
	 * @return string|null Absolute path that doesn't exist yet, or null when its parent can't be created.
	 */
	public function old_path( string $type, string $name ): ?string {
		$dir = $this->dir() . '/old/' . $type;

		if ( ! $this->ensure() || ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		$path = $dir . '/' . $name;
		$copy = 2;
		while ( file_exists( $path ) ) {
			$path = $dir . '/' . $name . '~' . $copy;
			++$copy;
		}

		return $path;
	}

	/**
	 * Shortens a path below wp-content for a response.
	 *
	 * @param string $path Absolute path.
	 *
	 * @return string Path relative to wp-content.
	 */
	public static function relative( string $path ): string {
		$root = WP_CONTENT_DIR . '/';

		return 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : $path;
	}

	/**
	 * Says that the site cannot write to wp-content, with what failed and PHP's reason, and what a
	 * test with two small files shows: whether any file can be written in the backup folder, or only
	 * some kinds, and whether WordPress's own upgrade folder takes them.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status.
	 *
	 * @return WP_Error Error.
	 */
	public static function write_error( string $code = 'updatesentry_no_filesystem', int $status = 409 ): WP_Error {
		$failure       = UpdateSentry_Recovery::take_write_failure() ?? self::$failure;
		self::$failure = null;

		$message = __( 'The site cannot write to wp-content.', 'updatesentry-companion' );
		if ( null !== $failure ) {
			/* translators: 1: file below wp-content, 2: PHP's error message. */
			$message .= ' ' . sprintf( __( 'Failed: %1$s (%2$s).', 'updatesentry-companion' ), self::relative( $failure[0] ), self::plain( $failure[1] ) );
		}

		$tests = array();
		foreach ( array( WP_CONTENT_DIR . '/' . self::DIR, WP_CONTENT_DIR . '/upgrade' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$results = array();
			foreach ( array( 'txt', 'php' ) as $extension ) {
				$results[] = '.' . $extension . ' ' . self::probe( $dir, $extension );
			}
			$tests[] = self::relative( $dir ) . '/: ' . implode( ', ', $results );
		}
		if ( array() !== $tests ) {
			/* translators: %s: results of the test files, e.g. "updatesentry-backups/: .txt can be written, .php cannot (Permission denied)". */
			$message .= ' ' . sprintf( __( 'Test files: %s.', 'updatesentry-companion' ), implode( '; ', $tests ) );
		}

		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Writes and deletes a small test file.
	 *
	 * @param string $dir       Folder.
	 * @param string $extension File name extension.
	 *
	 * @return string What happened, for the error message.
	 */
	private static function probe( string $dir, string $extension ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- A test of plain PHP file writes, which is what failed.
		$file = $dir . '/updatesentry-test-' . bin2hex( random_bytes( 4 ) ) . '.' . $extension;
		error_clear_last();
		$ok    = false !== @file_put_contents( $file, 'php' === $extension ? "<?php exit;\n" : "test\n" );
		$error = error_get_last();
		if ( $ok ) {
			@unlink( $file );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

		if ( $ok ) {
			return __( 'can be written', 'updatesentry-companion' );
		}

		return null !== $error
			/* translators: %s: PHP's error message. */
			? sprintf( __( 'cannot (%s)', 'updatesentry-companion' ), self::plain( $error['message'] ) )
			: __( 'cannot', 'updatesentry-companion' );
	}

	/**
	 * Shortens a PHP error message: paths below wp-content become relative.
	 *
	 * @param string $message PHP's message.
	 *
	 * @return string Message.
	 */
	private static function plain( string $message ): string {
		return str_replace( WP_CONTENT_DIR . '/', '', $message );
	}
}
