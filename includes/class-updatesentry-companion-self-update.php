<?php
/**
 * Offers new versions of this plugin in wp-admin, from its releases on GitHub.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Self-update. WordPress asks for it because of the plugin's `Update URI` header, when it looks for
 * plugin updates anyway. The newest release has a small update.json, which needs no access key and
 * doesn't count towards the limits of GitHub's API.
 *
 * @phpstan-import-type InstallResult from UpdateSentry_Companion_Installer
 * @phpstan-type Release array{version: string, requires: string, tested: string, requires_php: string, released: string, package: string, changelog: list<array{version: string, changes: list<string>}>}
 */
class UpdateSentry_Companion_Self_Update {

	/**
	 * Repository; the same as in the plugin's `Update URI` header.
	 */
	public const REPOSITORY = 'https://github.com/slightgrey/wp-update-sentry';

	/**
	 * Site transient with the newest release that was read.
	 */
	public const TRANSIENT = 'updatesentry_companion_release';

	/**
	 * Answers WordPress's check for a new version.
	 *
	 * @param array|false $update      Update found by others.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin file.
	 * @phpstan-param array<string, mixed>|false $update
	 * @phpstan-param array<string, mixed> $plugin_data
	 *
	 * @return array|false Newest release, or what came in when it isn't known.
	 * @phpstan-return array<string, mixed>|false
	 */
	public function find( $update, $plugin_data, $plugin_file ) {
		if ( ! self::is_this( $plugin_file ) ) {
			return $update; // Other plugins on GitHub come here too.
		}
		$release = $this->fetch() ?? $this->known();
		if ( null === $release ) {
			return $update;
		}

		return array(
			'slug'         => UpdateSentry_Companion::SLUG,
			'version'      => $release['version'],
			'url'          => self::REPOSITORY,
			'package'      => $release['package'],
			'requires'     => $release['requires'],
			'tested'       => $release['tested'],
			'requires_php' => $release['requires_php'],
		);
	}

	/**
	 * Fills the "View details" window.
	 *
	 * @param mixed  $result What others answered.
	 * @param string $action Question.
	 * @param object $args   Its arguments.
	 *
	 * @return mixed Details of this plugin, or what came in.
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || UpdateSentry_Companion::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = $this->known() ?? $this->fetch();
		if ( null === $release ) {
			return new WP_Error( 'updatesentry_no_release', __( 'GitHub can\'t be reached now. Try again later.', 'updatesentry-companion' ) );
		}

		$changelog = '';
		foreach ( $release['changelog'] as $entry ) {
			$changelog .= '<h4>' . esc_html( $entry['version'] ) . '</h4><ul>';
			foreach ( $entry['changes'] as $change ) {
				$changelog .= '<li>' . esc_html( $change ) . '</li>';
			}
			$changelog .= '</ul>';
		}

		return (object) array(
			'name'          => 'WP Update Sentry',
			'slug'          => UpdateSentry_Companion::SLUG,
			'version'       => $release['version'],
			'author'        => 'slightgrey',
			'homepage'      => self::REPOSITORY,
			'requires'      => $release['requires'],
			'tested'        => $release['tested'],
			'requires_php'  => $release['requires_php'],
			'last_updated'  => $release['released'],
			'download_link' => $release['package'],
			'external'      => true,
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Connects this site to the WP Update Sentry desktop app, which tests plugin, theme and core updates on a local clone before they go live.', 'updatesentry-companion' ) . '</p>',
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Keeps WordPress from updating this plugin on its own while a deploy runs.
	 *
	 * @param mixed  $update Whether it updates by itself.
	 * @param object $item   Update.
	 *
	 * @return mixed False while a deploy runs, else what came in.
	 */
	public function hold_auto_update( $update, $item ) {
		return self::is_this( $item->plugin ?? '' ) && self::deploy_runs() ? false : $update;
	}

	/**
	 * Stops any other update of this plugin while a deploy runs, before a file is touched.
	 *
	 * @param mixed $response Answer so far.
	 * @param array $extra    What is being installed.
	 * @phpstan-param array<string, mixed> $extra
	 *
	 * @return mixed Error while a deploy runs, else what came in.
	 */
	public function hold_update( $response, $extra ) {
		if ( is_wp_error( $response ) || ! self::is_this( $extra['plugin'] ?? '' ) || ! self::deploy_runs() ) {
			return $response;
		}

		return self::deploy_error();
	}

	/**
	 * Builds the error for an update during a deploy.
	 *
	 * @return WP_Error Error.
	 */
	private static function deploy_error(): WP_Error {
		return new WP_Error( 'updatesentry_deploy_running', __( 'The WP Update Sentry app is deploying to this site right now. Update the plugin when it has finished.', 'updatesentry-companion' ), array( 'status' => 409 ) );
	}

	/**
	 * Updates this plugin to the newest release, as the app asks. The old version is put back when that fails.
	 *
	 * @return array|WP_Error Outcome, or why it couldn't start.
	 * @phpstan-return InstallResult|WP_Error
	 */
	public function install() {
		if ( self::deploy_runs() ) {
			return self::deploy_error();
		}
		$release = $this->fetch();
		if ( null === $release ) {
			return new WP_Error( 'updatesentry_no_release', __( 'The site can\'t reach GitHub, where the new versions are. Try again later.', 'updatesentry-companion' ), array( 'status' => 502 ) );
		}
		if ( version_compare( $release['version'], UPDATESENTRY_COMPANION_VERSION, '<=' ) ) {
			return new WP_Error( 'updatesentry_up_to_date', __( 'The plugin is up to date already.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}
		if ( ! is_wp_version_compatible( $release['requires'] ) || ! is_php_version_compatible( $release['requires_php'] ) ) {
			return new WP_Error(
				'updatesentry_not_compatible',
				/* translators: 1: plugin version, 2: WordPress version, 3: PHP version. */
				sprintf( __( 'Version %1$s needs WordPress %2$s and PHP %3$s or newer.', 'updatesentry-companion' ), $release['version'], $release['requires'], $release['requires_php'] ),
				array( 'status' => 409 )
			);
		}

		UpdateSentry_Companion_Installer::load_admin_includes();
		$zip = download_url( $release['package'], 60 );
		if ( is_wp_error( $zip ) ) {
			/* translators: %s: reason. */
			return new WP_Error( 'updatesentry_no_download', sprintf( __( 'The new version could not be downloaded from GitHub: %s', 'updatesentry-companion' ), $zip->get_error_message() ), array( 'status' => 502 ) );
		}
		$result = $this->install_zip( $zip, $release['version'] );
		if ( file_exists( $zip ) ) {
			wp_delete_file( $zip );
		}

		return $result;
	}

	/**
	 * Installs a downloaded release.
	 *
	 * @param string $zip     File.
	 * @param string $version Version it must hold.
	 *
	 * @return array|WP_Error Outcome, or why it couldn't start.
	 * @phpstan-return InstallResult|WP_Error
	 */
	private function install_zip( string $zip, string $version ) {
		$deploy = new UpdateSentry_Companion_Deploy( 'self-update-' . time() . '-' . bin2hex( random_bytes( 8 ) ) );
		$store  = $deploy->store();
		$sha256 = (string) hash_file( 'sha256', $zip );
		$lock   = $store->ensure() ? UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 ) : null;
		if ( null === $lock || ! copy( $zip, $store->package_path( $sha256 ) ) ) {
			$store->delete();
			return null === $lock
				? UpdateSentry_Companion_REST_Deploy_Controller::busy()
				: new WP_Error( 'updatesentry_not_saved', __( 'The new version could not be saved on the site. Is its disk full?', 'updatesentry-companion' ), array( 'status' => 500 ) );
		}
		if ( self::deploy_runs() ) { // One may have started during the download.
			$store->delete();
			return self::deploy_error();
		}

		$result = ( new UpdateSentry_Companion_Installer( $deploy ) )->install( 'plugin', plugin_basename( UPDATESENTRY_COMPANION_FILE ), $version, $sha256, '' );
		UpdateSentry_Companion_Installer::end_maintenance();
		$moved = glob( $store->dir() . '/old/plugin/*' );
		if ( is_wp_error( $result ) || $result['ok'] || array() === $moved ) {
			$store->delete(); // Else the old version couldn't be put back, and this is the only copy.
		}

		return $result;
	}

	/**
	 * Tells whether a file is this plugin's.
	 *
	 * @param mixed $file Plugin file.
	 *
	 * @return bool True when it is.
	 */
	public static function is_this( $file ): bool {
		return plugin_basename( UPDATESENTRY_COMPANION_FILE ) === $file;
	}

	/**
	 * Tells whether a deploy of the app runs.
	 *
	 * @return bool True when one does.
	 */
	private static function deploy_runs(): bool {
		$marker = UpdateSentry_Companion_Deploy::marker();

		return null !== $marker && time() <= $marker['expires'];
	}

	/**
	 * Returns the release that was read last.
	 *
	 * @return array|null Release, or null when there is none.
	 * @phpstan-return Release|null
	 */
	private function known(): ?array {
		$known = get_site_transient( self::TRANSIENT );

		return is_array( $known ) ? self::parse( $known ) : null;
	}

	/**
	 * Reads the newest release from GitHub.
	 *
	 * @return array|null Release, or null when GitHub can't be reached or answers something else.
	 * @phpstan-return Release|null
	 */
	private function fetch(): ?array {
		$response = wp_safe_remote_get(
			self::REPOSITORY . '/releases/latest/download/update.json',
			array(
				'timeout'             => 5,
				'limit_response_size' => 256 * KB_IN_BYTES,
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data    = json_decode( wp_remote_retrieve_body( $response ), true );
		$release = is_array( $data ) ? self::parse( $data ) : null;
		if ( null !== $release ) {
			set_site_transient( self::TRANSIENT, $release, WEEK_IN_SECONDS );
		}

		return $release;
	}

	/**
	 * Checks what update.json says. The address of the zip isn't taken from it, so it always is one of this repository.
	 *
	 * @param array $data Decoded file.
	 * @phpstan-param array<mixed> $data
	 *
	 * @return array|null Release, or null when it isn't one.
	 * @phpstan-return Release|null
	 */
	public static function parse( array $data ): ?array {
		$text    = static function ( string $key ) use ( $data ): string {
			return is_string( $data[ $key ] ?? null ) ? sanitize_text_field( $data[ $key ] ) : '';
		};
		$version = $text( 'version' );
		if ( 1 !== preg_match( '/^\d+\.\d+\.\d+$/D', $version ) ) {
			return null;
		}

		$changelog = array();
		foreach ( is_array( $data['changelog'] ?? null ) ? $data['changelog'] : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['version'] ?? null ) && is_array( $entry['changes'] ?? null ) ) {
				$changelog[] = array(
					'version' => $entry['version'],
					'changes' => array_values( array_filter( $entry['changes'], 'is_string' ) ),
				);
			}
		}

		return array(
			'version'      => $version,
			'requires'     => $text( 'requires' ),
			'tested'       => $text( 'tested' ),
			'requires_php' => $text( 'requires_php' ),
			'released'     => $text( 'released' ),
			'package'      => self::REPOSITORY . "/releases/download/v$version/" . UpdateSentry_Companion::SLUG . "-$version.zip",
			'changelog'    => $changelog,
		);
	}
}
