<?php
/**
 * Downloads the package of a pending update the way the dashboard would.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Package export for premium plugins and themes (PRD FR6).
 *
 * Their updaters offer addresses that only work from the licensed site, once, or for a few
 * minutes, and some replace the download altogether with a filter. So this site downloads the
 * package right after a fresh update check, with the filters WordPress runs during an update,
 * and keeps it for the app until the clone session ends.
 */
class UpdateSentry_Companion_Package_Export {

	/**
	 * Files of the clone session.
	 *
	 * @var UpdateSentry_Companion_Backup_Store
	 */
	private UpdateSentry_Companion_Backup_Store $store;

	/**
	 * Sets up the export.
	 *
	 * @param string $session_id Id of the open clone session.
	 */
	public function __construct( string $session_id ) {
		$this->store = new UpdateSentry_Companion_Backup_Store( 'export-' . $session_id );
	}

	/**
	 * Deletes the packages of a clone session that ended.
	 *
	 * @param string $session_id Session id.
	 *
	 * @return void
	 */
	public static function clean_up( string $session_id ): void {
		( new UpdateSentry_Companion_Backup_Store( 'export-' . $session_id ) )->delete();
	}

	/**
	 * Returns the stored package.
	 *
	 * @param string $sha256 SHA-256 of the package.
	 *
	 * @return string|null Path, or null when this session has no such package.
	 */
	public function path( string $sha256 ): ?string {
		$path = $this->store->package_path( $sha256 );

		return is_file( $path ) ? $path : null;
	}

	/**
	 * Downloads the package of an update.
	 *
	 * @param string $type    `plugin` or `theme`.
	 * @param string $target  Plugin file or theme stylesheet.
	 * @param string $version Version the app wants.
	 *
	 * @return array{sha256: string, size: int}|WP_Error The stored package, or why there is none.
	 */
	public function fetch( string $type, string $target, string $version ) {
		UpdateSentry_Companion_Installer::load_admin_includes();

		if ( ! $this->store->ensure() ) {
			return self::error( 'updatesentry_no_filesystem', __( 'The site cannot write to wp-content.', 'updatesentry-companion' ), 409 );
		}

		// The answer to an earlier request may have been lost, and the address may work only once.
		$note = $this->store->dir() . '/packages/' . hash( 'sha256', $type . '|' . $target . '|' . $version ) . '.ref';
		$sha  = is_file( $note ) ? (string) file_get_contents( $note ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( 1 === preg_match( '/' . UpdateSentry_Companion_Backup_Store::SHA256_PATTERN . '/D', $sha ) && null !== $this->path( $sha ) ) {
			return self::info( $sha, (string) $this->path( $sha ) );
		}

		UpdateSentry_Companion_Installer::prepare_request();

		$package = $this->offer( $type, $target, $version );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$file = self::download( $type, $target, $package );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$sha    = (string) hash_file( 'sha256', $file );
		$path   = $this->store->package_path( $sha );
		$copied = copy( $file, $path );
		if ( 0 === strpos( wp_normalize_path( $file ), wp_normalize_path( get_temp_dir() ) ) ) { // Else it is a vendor's own copy.
			wp_delete_file( $file );
		}
		if ( ! $copied ) {
			return self::error( 'updatesentry_no_filesystem', __( 'The package could not be stored in wp-content.', 'updatesentry-companion' ), 409 );
		}
		file_put_contents( $note, $sha ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The plugin's own folder.

		return self::info( $sha, $path );
	}

	/**
	 * Checks for updates again and returns the package address offered now.
	 *
	 * @param string $type    `plugin` or `theme`.
	 * @param string $target  Plugin file or theme stylesheet.
	 * @param string $version Version the app wants.
	 *
	 * @return string|WP_Error Address, or why there is none.
	 */
	private function offer( string $type, string $target, string $version ) {
		$name = 'update_' . $type . 's';
		delete_site_transient( $name );
		if ( 'plugin' === $type ) {
			wp_update_plugins();
		} else {
			wp_update_themes();
		}

		$transient = get_site_transient( $name );
		$offers    = is_object( $transient ) && isset( $transient->response ) ? (array) $transient->response : array();
		$offer     = (array) ( $offers[ $target ] ?? array() );
		$offered   = (string) ( $offer['new_version'] ?? '' );
		$package   = $offer['package'] ?? '';

		if ( '' === $offered ) {
			return self::error( 'updatesentry_no_update', __( 'The site no longer offers this update.', 'updatesentry-companion' ), 404 );
		}

		if ( $offered !== $version ) {
			/* translators: 1: version offered now, 2: version asked for. */
			return self::error( 'updatesentry_other_version', sprintf( __( 'The site now offers version %1$s, not %2$s.', 'updatesentry-companion' ), $offered, $version ), 409 );
		}

		// Some vendors leave the address empty and fill it in during the update.
		return is_string( $package ) ? $package : '';
	}

	/**
	 * Downloads a package through the filters of a regular update.
	 *
	 * @param string $type    `plugin` or `theme`.
	 * @param string $target  Plugin file or theme stylesheet.
	 * @param string $package Address offered for it.
	 *
	 * @return string|WP_Error Path of the zip, or why it failed.
	 */
	private static function download( string $type, string $target, string $package ) {
		// Updaters recognize their own plugin or theme by the upgrader's skin or by `hook_extra`.
		if ( 'plugin' === $type ) {
			$skin              = new Bulk_Plugin_Upgrader_Skin();
			$upgrader          = new Plugin_Upgrader( $skin );
			$skin->plugin_info = get_plugin_data( WP_PLUGIN_DIR . '/' . $target, false, false );
			$destination       = WP_PLUGIN_DIR;
		} else {
			$skin             = new Bulk_Theme_Upgrader_Skin();
			$upgrader         = new Theme_Upgrader( $skin );
			$skin->theme_info = wp_get_theme( $target );
			$destination      = get_theme_root( $target );
		}

		$options = array(
			'package'                     => $package,
			'destination'                 => $destination,
			'clear_destination'           => true,
			'abort_if_destination_exists' => true,
			'clear_working'               => true,
			'is_multi'                    => true,
			'hook_extra'                  => array(
				$type         => $target,
				'temp_backup' => array(
					'slug' => 'plugin' === $type ? dirname( $target ) : $target,
					'src'  => $destination,
					'dir'  => $type . 's',
				),
			),
		);

		ob_start();
		$upgrader->init();
		if ( 'plugin' === $type ) {
			$upgrader->upgrade_strings();
		}
		$upgrader->bulk = true;
		$options        = (array) apply_filters( 'upgrader_package_options', $options ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter: some updaters put the real address in here.
		$file           = $upgrader->download_package( (string) ( $options['package'] ?? '' ), false, (array) ( $options['hook_extra'] ?? array() ) );
		ob_end_clean();

		if ( is_wp_error( $file ) ) {
			$detail = $file->get_error_data();
			$reason = $file->get_error_message() . ( is_string( $detail ) && '' !== $detail ? ' ' . $detail : '' );
			if ( 'no_package' === $file->get_error_code() ) {
				$reason = __( 'Its updater gives no download address. The license may be missing or expired.', 'updatesentry-companion' );
			}

			return self::error( 'updatesentry_download_failed', self::without_urls( $reason ), 502 );
		}

		if ( ! self::is_path( $file ) ) {
			return self::error( 'updatesentry_download_failed', __( 'Its updater installs the update in its own way, without a zip file.', 'updatesentry-companion' ), 502 );
		}

		if ( 'PK' !== (string) file_get_contents( $file, false, null, 0, 2 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			if ( 0 === strpos( wp_normalize_path( $file ), wp_normalize_path( get_temp_dir() ) ) ) {
				wp_delete_file( $file );
			}

			return self::error( 'updatesentry_download_failed', __( 'The vendor sent something that is not a zip file. The license may be missing or expired.', 'updatesentry-companion' ), 502 );
		}

		return $file;
	}

	/**
	 * Tells whether a download is a file. Filters may answer with anything, whatever WordPress documents.
	 *
	 * @param mixed $file Answer of `download_package()`.
	 *
	 * @return bool True for the path of a file.
	 */
	private static function is_path( $file ): bool {
		return is_string( $file ) && is_file( $file );
	}

	/**
	 * Removes addresses from a message: they can hold license keys.
	 *
	 * @param string $text Message.
	 *
	 * @return string Plain text.
	 */
	private static function without_urls( string $text ): string {
		return trim( (string) preg_replace( '!https?://\S+!i', '…', wp_strip_all_tags( $text ) ) );
	}

	/**
	 * Describes a stored package.
	 *
	 * @param string $sha256 SHA-256.
	 * @param string $path   Path.
	 *
	 * @return array{sha256: string, size: int} Package.
	 */
	private static function info( string $sha256, string $path ): array {
		return array(
			'sha256' => $sha256,
			'size'   => (int) filesize( $path ),
		);
	}

	/**
	 * Builds an error answer.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 *
	 * @return WP_Error Error.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
