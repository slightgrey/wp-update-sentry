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

		if ( ! wp_mkdir_p( $this->dir() . '/packages' ) ) {
			return false;
		}

		$files = array(
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $root . '/' . $name ) ) {
				file_put_contents( $root . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem may need credentials; this only writes the plugin's own folder.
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
}
