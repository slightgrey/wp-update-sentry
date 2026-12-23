<?php
/**
 * Collects available core, plugin, theme and translation updates.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Update collector. Reads WordPress' update transients after forcing a fresh check,
 * so premium plugins that inject their updates when the transient is saved are included.
 */
class UpdateSentry_Companion_Updates {

	/**
	 * Returns every available update.
	 *
	 * @param bool $refresh Force a fresh check against wordpress.org and premium update servers.
	 *
	 * @return array<string, mixed> `core`, `plugins`, `themes`, `translations` and when each was checked.
	 */
	public function collect( bool $refresh ): array {
		self::load_admin_includes();

		if ( $refresh ) {
			$this->refresh();
		}

		$plugins = get_site_transient( 'update_plugins' );
		$themes  = get_site_transient( 'update_themes' );

		return array(
			'refreshed'    => $refresh,
			'last_checked' => array(
				'plugins' => self::last_checked( $plugins ),
				'themes'  => self::last_checked( $themes ),
			),
			'core'         => $this->core(),
			'plugins'      => $this->plugins( $plugins ),
			'themes'       => $this->themes( $themes ),
			'translations' => $this->translations( $plugins, $themes ),
		);
	}

	/**
	 * Loads the wp-admin files that define the update functions.
	 *
	 * @return void
	 */
	private static function load_admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	/**
	 * Forces WordPress to check for updates now instead of using the 12-hour cache.
	 *
	 * @return void
	 */
	private function refresh(): void {
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );

		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
	}

	/**
	 * Returns when a transient was last refreshed.
	 *
	 * @param mixed $transient Update transient.
	 *
	 * @return int|null Unix time, or null when never.
	 */
	private static function last_checked( $transient ): ?int {
		return is_object( $transient ) && isset( $transient->last_checked ) ? (int) $transient->last_checked : null;
	}

	/**
	 * Lists core update offers newer than the installed version.
	 *
	 * @return array<string, mixed> `current` and the `offers`.
	 */
	private function core(): array {
		global $wp_version;

		$offers = array();
		foreach ( (array) get_core_updates() as $offer ) {
			if ( ! is_object( $offer ) || 'upgrade' !== ( $offer->response ?? '' ) ) {
				continue;
			}

			$offers[] = array(
				'version'       => (string) $offer->version,
				'locale'        => (string) ( $offer->locale ?? '' ),
				'package'       => (string) ( $offer->download ?? '' ),
				'packages'      => isset( $offer->packages ) ? (array) $offer->packages : array(),
				'php_version'   => (string) ( $offer->php_version ?? '' ),
				'mysql_version' => (string) ( $offer->mysql_version ?? '' ),
			);
		}

		return array(
			'current' => (string) $wp_version,
			'offers'  => $offers,
		);
	}

	/**
	 * Lists plugin updates for installed plugins.
	 *
	 * @param mixed $transient The `update_plugins` transient.
	 *
	 * @return array<int, array<string, mixed>> Updates.
	 */
	private function plugins( $transient ): array {
		$installed = get_plugins();
		$response  = is_object( $transient ) && isset( $transient->response ) ? (array) $transient->response : array();
		$updates   = array();

		foreach ( $response as $file => $update ) {
			if ( ! isset( $installed[ $file ] ) ) {
				continue;
			}
			if ( UpdateSentry_Companion_Self_Update::is_this( $file ) ) {
				continue; // The app works through this plugin, so wp-admin updates it.
			}

			$update    = (object) $update;
			$updates[] = array(
				'file'            => (string) $file,
				'slug'            => (string) ( $update->slug ?? dirname( (string) $file ) ),
				'name'            => (string) $installed[ $file ]['Name'],
				'current_version' => (string) $installed[ $file ]['Version'],
				'new_version'     => (string) ( $update->new_version ?? '' ),
				'package'         => (string) ( $update->package ?? '' ),
				'url'             => (string) ( $update->url ?? '' ),
				'tested'          => (string) ( $update->tested ?? '' ),
				'requires_wp'     => (string) ( $update->requires ?? '' ),
				'requires_php'    => (string) ( $update->requires_php ?? '' ),
				'source'          => self::plugin_source( $update ),
				'active'          => is_plugin_active( (string) $file ),
			);
		}

		return $updates;
	}

	/**
	 * Tells whether an update comes from wordpress.org or a premium/third-party updater.
	 *
	 * @param object $update Update entry.
	 *
	 * @return string `wordpress.org` or `third-party`.
	 */
	private static function plugin_source( object $update ): string {
		$package = (string) ( $update->package ?? '' );
		$id      = (string) ( $update->id ?? '' );

		if ( 0 === strpos( $id, 'w.org/' ) || 0 === strpos( $package, 'https://downloads.wordpress.org/' ) ) {
			return 'wordpress.org';
		}

		return 'third-party';
	}

	/**
	 * Lists theme updates for installed themes.
	 *
	 * @param mixed $transient The `update_themes` transient.
	 *
	 * @return array<int, array<string, mixed>> Updates.
	 */
	private function themes( $transient ): array {
		$response = is_object( $transient ) && isset( $transient->response ) ? (array) $transient->response : array();
		$updates  = array();

		foreach ( $response as $key => $update ) {
			$stylesheet = (string) $key;
			$theme      = wp_get_theme( $stylesheet );

			if ( ! $theme->exists() ) {
				continue;
			}

			$update    = (array) $update;
			$updates[] = array(
				'stylesheet'      => $stylesheet,
				'name'            => (string) $theme->get( 'Name' ),
				'current_version' => (string) $theme->get( 'Version' ),
				'new_version'     => (string) ( $update['new_version'] ?? '' ),
				'package'         => (string) ( $update['package'] ?? '' ),
				'url'             => (string) ( $update['url'] ?? '' ),
				'requires_wp'     => (string) ( $update['requires'] ?? '' ),
				'requires_php'    => (string) ( $update['requires_php'] ?? '' ),
				'active'          => get_stylesheet() === $stylesheet || get_template() === $stylesheet,
			);
		}

		return $updates;
	}

	/**
	 * Lists pending translation updates from both transients.
	 *
	 * @param mixed $plugins The `update_plugins` transient.
	 * @param mixed $themes  The `update_themes` transient.
	 *
	 * @return array<int, array<string, string>> Translations: `type`, `slug`, `language`, `version`, `package`.
	 */
	private function translations( $plugins, $themes ): array {
		$items = array();

		foreach ( array( $plugins, $themes ) as $transient ) {
			$list = is_object( $transient ) && isset( $transient->translations ) ? (array) $transient->translations : array();

			foreach ( $list as $translation ) {
				$translation = (array) $translation;
				$items[]     = array(
					'type'     => (string) ( $translation['type'] ?? '' ),
					'slug'     => (string) ( $translation['slug'] ?? '' ),
					'language' => (string) ( $translation['language'] ?? '' ),
					'version'  => (string) ( $translation['version'] ?? '' ),
					'package'  => (string) ( $translation['package'] ?? '' ),
				);
			}
		}

		return $items;
	}
}
