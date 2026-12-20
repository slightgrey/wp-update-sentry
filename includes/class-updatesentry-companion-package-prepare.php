<?php
/**
 * Puts a tested update package on the site before its update starts.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Package of a deploy, identified by the SHA-256 the app tested. It comes from wordpress.org, or in
 * pieces from the app (premium packages, whose vendors may build another zip for each download).
 * Unfinished packages are kept as `<sha256>.part`, so either way goes on where it stopped.
 */
class UpdateSentry_Companion_Package_Prepare {

	/**
	 * Only host packages are downloaded from.
	 */
	private const HOST = 'downloads.wordpress.org';

	/**
	 * Bytes per download request.
	 */
	private const PART_BYTES = 8388608;

	/**
	 * SHA-256 of the package.
	 *
	 * @var string
	 */
	private string $sha256;

	/**
	 * Where the package goes.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Sets up the package.
	 *
	 * @param UpdateSentry_Companion_Backup_Store $store  Files of the run.
	 * @param string                              $sha256 SHA-256 of the package, lowercase hex.
	 */
	public function __construct( UpdateSentry_Companion_Backup_Store $store, string $sha256 ) {
		$this->sha256 = $sha256;
		$this->path   = $store->package_path( $sha256 );
	}

	/**
	 * Tells whether the package is complete.
	 *
	 * @return bool True when it is there.
	 */
	public function is_ready(): bool {
		return is_file( $this->path );
	}

	/**
	 * Returns how much of the package is there.
	 *
	 * @return int Bytes.
	 */
	public function received(): int {
		$file = $this->is_ready() ? $this->path : $this->path . '.part';
		clearstatcache( true, $file );

		return is_file( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * Tells whether a package may be downloaded from an address.
	 *
	 * @param string $url Address.
	 *
	 * @return bool True for wordpress.org.
	 */
	public static function is_allowed( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && self::HOST === ( $parts['host'] ?? '' ) && ! isset( $parts['port'] ) && ! isset( $parts['user'] );
	}

	/**
	 * Downloads the package as far as the time allows.
	 *
	 * @param string                             $url    Address on wordpress.org.
	 * @param int                                $size   Size of the package.
	 * @param UpdateSentry_Companion_Time_Budget $budget Time budget.
	 *
	 * @return bool|WP_Error True when the package is complete, false to go on, or why it failed.
	 */
	public function download( string $url, int $size, UpdateSentry_Companion_Time_Budget $budget ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		while ( ! $this->is_ready() ) {
			if ( $budget->exhausted( 3.0 ) ) {
				return false;
			}

			$at       = $this->received();
			$temp     = wp_tempnam( 'updatesentry-package' );
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'  => max( 5, (int) $budget->remaining() - 1 ),
					'headers'  => array( 'Range' => 'bytes=' . $at . '-' . ( $at + self::PART_BYTES - 1 ) ),
					'stream'   => true,
					'filename' => $temp,
				)
			);

			$code  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$error = null;
			if ( 206 === $code || 200 === $code ) { // 200: the whole package, from the start.
				$error = $this->append( $temp, 206 === $code ? $at : 0 );
			} else {
				$reason = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $code;
				/* translators: %s: reason. */
				$error = new WP_Error( 'updatesentry_download_failed', sprintf( __( 'wordpress.org did not send the package: %s', 'updatesentry-companion' ), $reason ), array( 'status' => 502 ) );
			}
			wp_delete_file( $temp );
			if ( null !== $error ) {
				return $error;
			}

			$done = $this->complete( $size );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			if ( ! $done && $this->received() <= $at ) {
				return new WP_Error( 'updatesentry_download_failed', __( 'wordpress.org sent an empty answer.', 'updatesentry-companion' ), array( 'status' => 502 ) );
			}
		}

		return true;
	}

	/**
	 * Takes a piece of the package from the app. A piece for another position than the next one is
	 * ignored: the answer tells the app where to go on.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Where they belong.
	 * @param int    $size   Size of the package.
	 *
	 * @return bool|WP_Error True when the package is complete, false to go on, or why it failed.
	 */
	public function receive( string $data, int $offset, int $size ) {
		if ( $this->is_ready() ) {
			return true;
		}
		if ( $offset !== $this->received() || '' === $data ) {
			return false;
		}

		if ( strlen( $data ) !== file_put_contents( $this->path . '.part', $data, 0 === $offset ? 0 : FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The plugin's own folder.
			return self::write_error();
		}

		return $this->complete( $size );
	}

	/**
	 * Adds a downloaded file to the package.
	 *
	 * @param string $file File.
	 * @param int    $at   Position it belongs to.
	 *
	 * @return WP_Error|null Why it failed.
	 */
	private function append( string $file, int $at ): ?WP_Error {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams, to not hold a package in memory.
		$from = fopen( $file, 'rb' );
		$to   = fopen( $this->path . '.part', 'c+b' );
		if ( false === $from || false === $to ) {
			return self::write_error();
		}

		ftruncate( $to, $at );
		fseek( $to, $at );
		$copied = stream_copy_to_stream( $from, $to );
		fclose( $from );
		fclose( $to );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return filesize( $file ) === $copied ? null : self::write_error();
	}

	/**
	 * Checks a package that has its full size and gives it its name.
	 *
	 * @param int $size Size of the package.
	 *
	 * @return bool|WP_Error True when it is complete, false when bytes are missing, or what is wrong with it.
	 */
	private function complete( int $size ) {
		if ( $this->received() < $size ) {
			return false;
		}

		$part = $this->path . '.part';
		if ( ! hash_equals( $this->sha256, (string) hash_file( 'sha256', $part ) ) ) {
			wp_delete_file( $part );
			return new WP_Error( 'updatesentry_bad_package', __( 'The package is not the one that was tested: its checksum is another.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		return rename( $part, $this->path ) ? true : self::write_error(); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder.
	}

	/**
	 * Says that the package could not be written.
	 *
	 * @return WP_Error Error.
	 */
	private static function write_error(): WP_Error {
		return new WP_Error( 'updatesentry_no_filesystem', __( 'The package could not be stored in wp-content. The disk may be full.', 'updatesentry-companion' ), array( 'status' => 507 ) );
	}
}
