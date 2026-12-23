<?php
/**
 * Collects the site facts returned by `GET /status`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Site status collector. Everything the app needs to build a matching clone and to
 * decide whether the site can be deployed to.
 */
class UpdateSentry_Companion_Site_Status {

	/**
	 * Transient caching the wp-content size.
	 */
	private const SIZE_TRANSIENT = 'updatesentry_companion_content_size';

	/**
	 * Longest time spent measuring wp-content, in seconds.
	 */
	private const SIZE_BUDGET = 8.0;

	/**
	 * The php.ini values reported to the app.
	 */
	private const INI_KEYS = array(
		'memory_limit',
		'max_execution_time',
		'max_input_time',
		'max_input_vars',
		'upload_max_filesize',
		'post_max_size',
		'display_errors',
		'error_reporting',
		'allow_url_fopen',
		'opcache.enable',
		'disable_functions',
		'open_basedir',
		'date.timezone',
	);

	/**
	 * Builds the full status.
	 *
	 * @param UpdateSentry_Companion_Time_Budget $budget Request time budget.
	 *
	 * @return array<string, mixed> Status.
	 */
	public function collect( UpdateSentry_Companion_Time_Budget $budget ): array {
		self::load_admin_includes();

		$filesystem = $this->filesystem();

		return array(
			'companion'    => $this->companion( $budget ),
			'wordpress'    => $this->wordpress(),
			'php'          => $this->php(),
			'server'       => $this->server(),
			'database'     => $this->database(),
			'filesystem'   => $filesystem,
			'paths'        => $this->paths(),
			'plugins'      => $this->plugins(),
			'mu_plugins'   => array_keys( get_mu_plugins() ),
			'dropins'      => array_keys( get_dropins() ),
			'themes'       => $this->themes(),
			'content_size' => $this->content_size( $budget ),
			'deploy'       => $this->deploy_blockers( $filesystem ),
		);
	}

	/**
	 * Loads the wp-admin files that define get_plugins(), get_filesystem_method() and get_home_path().
	 *
	 * @return void
	 */
	private static function load_admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	/**
	 * Describes the companion plugin itself.
	 *
	 * @param UpdateSentry_Companion_Time_Budget $budget Request time budget.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function companion( UpdateSentry_Companion_Time_Budget $budget ): array {
		return array(
			'version'       => UPDATESENTRY_COMPANION_VERSION,
			'rest_url'      => get_rest_url( null, UpdateSentry_Companion::REST_NAMESPACE . '/' ),
			'time_budget'   => $budget->seconds(),
			'server_time'   => time(),
			// Set when a security plugin's login requirement for the REST API had to be lifted for the app.
			'rest_override' => UpdateSentry_Companion_REST_Guard::last_override(),
		);
	}

	/**
	 * Describes the WordPress install.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function wordpress(): array {
		global $wpdb, $wp_version;

		return array(
			'version'             => (string) $wp_version,
			'home'                => (string) get_option( 'home' ),
			'siteurl'             => (string) get_option( 'siteurl' ),
			'in_subdirectory'     => untrailingslashit( (string) get_option( 'home' ) ) !== untrailingslashit( (string) get_option( 'siteurl' ) ),
			'multisite'           => is_multisite(),
			'locale'              => get_locale(),
			'timezone'            => wp_timezone_string(),
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'environment_type'    => wp_get_environment_type(),
			'table_prefix'        => $wpdb->base_prefix,
			'db_charset'          => $wpdb->charset,
			'db_collate'          => $wpdb->collate,
			'object_cache'        => wp_using_ext_object_cache(),
			'constants'           => $this->wordpress_constants(),
		);
	}

	/**
	 * Reports the wp-config constants that change update and debug behaviour.
	 *
	 * @return array<string, mixed> Constant name => value, or null when not defined.
	 */
	private function wordpress_constants(): array {
		$names  = array( 'DISALLOW_FILE_MODS', 'DISALLOW_FILE_EDIT', 'AUTOMATIC_UPDATER_DISABLED', 'WP_AUTO_UPDATE_CORE', 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'FS_METHOD', 'WP_CACHE', 'FORCE_SSL_ADMIN', 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT' );
		$values = array();

		foreach ( $names as $name ) {
			$values[ $name ] = defined( $name ) ? constant( $name ) : null;
		}

		return $values;
	}

	/**
	 * Describes PHP.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function php(): array {
		$extensions = array_map( 'strtolower', get_loaded_extensions() );
		sort( $extensions );

		$ini = array();
		foreach ( self::INI_KEYS as $key ) {
			$value       = ini_get( $key );
			$ini[ $key ] = false === $value ? null : $value;
		}

		return array(
			'version'    => PHP_VERSION,
			'sapi'       => PHP_SAPI,
			'os'         => PHP_OS_FAMILY,
			'extensions' => $extensions,
			'ini'        => $ini,
		);
	}

	/**
	 * Describes the web server.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function server(): array {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';

		return array(
			'software'  => $software,
			'type'      => self::server_type( $software ),
			'disk_free' => self::disk_free( ABSPATH ),
		);
	}

	/**
	 * Classifies a SERVER_SOFTWARE string.
	 *
	 * @param string $software SERVER_SOFTWARE value.
	 *
	 * @return string One of nginx, litespeed, apache, iis, other.
	 */
	private static function server_type( string $software ): string {
		$lower = strtolower( $software );

		foreach ( array( 'nginx', 'litespeed', 'apache', 'iis' ) as $type ) {
			if ( false !== strpos( $lower, $type ) ) {
				return $type;
			}
		}

		return 'other';
	}

	/**
	 * Returns free disk space, or null when the host does not allow asking.
	 *
	 * @param string $path Path on the disk.
	 *
	 * @return int|null Bytes free.
	 */
	private static function disk_free( string $path ): ?int {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}

		$free = @disk_free_space( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir hosts warn; null is reported instead.

		return false === $free ? null : (int) $free;
	}

	/**
	 * Describes the database server and the site's tables.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function database(): array {
		global $wpdb;

		$info   = (string) $wpdb->db_server_info();
		$tables = $this->tables();

		return array(
			'type'        => false !== stripos( $info, 'mariadb' ) ? 'mariadb' : 'mysql',
			'version'     => self::db_version( $info, (string) $wpdb->db_version() ),
			'server_info' => $info,
			'tables'      => $tables,
			'total_bytes' => array_sum( array_column( $tables, 'bytes' ) ),
		);
	}

	/**
	 * Extracts the real server version.
	 *
	 * MariaDB reports `5.5.5-10.6.20-MariaDB…` (a replication-compatibility prefix), and
	 * wpdb::db_version() then returns 5.5.5; the real version follows the prefix.
	 *
	 * @param string $server_info Server info string.
	 * @param string $fallback    Version from wpdb::db_version().
	 *
	 * @return string Version, e.g. `10.6.20` or `8.4.3`.
	 */
	private static function db_version( string $server_info, string $fallback ): string {
		if ( 1 === preg_match( '/^(?:5\.5\.5-)?(\d+\.\d+(?:\.\d+)?)/', $server_info, $matches ) ) {
			return $matches[1];
		}

		return $fallback;
	}

	/**
	 * Lists the tables (and views) that belong to this install, by table prefix.
	 *
	 * @return array<int, array<string, mixed>> Tables.
	 */
	private function tables(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live information_schema lookup; must not be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_ROWS AS row_estimate, DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, TABLE_COLLATION AS collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',
				$wpdb->esc_like( $wpdb->base_prefix ) . '%'
			),
			ARRAY_A
		);

		return array_map( array( $this, 'table_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Converts an information_schema row into a table entry.
	 *
	 * @param array<string, mixed> $row Row.
	 *
	 * @return array<string, mixed> Table entry.
	 */
	private function table_row( array $row ): array {
		return array(
			'name'         => (string) $row['name'],
			'type'         => 'VIEW' === $row['type'] ? 'view' : 'table',
			'engine'       => null === $row['engine'] ? null : (string) $row['engine'],
			'collation'    => null === $row['collation'] ? null : (string) $row['collation'],
			'row_estimate' => (int) $row['row_estimate'],
			'bytes'        => (int) $row['data_bytes'] + (int) $row['index_bytes'],
		);
	}

	/**
	 * Describes how WordPress can write files.
	 *
	 * @return array<string, mixed> Facts.
	 */
	private function filesystem(): array {
		return array(
			'method'          => get_filesystem_method(),
			'file_mods'       => wp_is_file_mod_allowed( 'updatesentry_status' ),
			'writable'        => array(
				'abspath'    => wp_is_writable( ABSPATH ),
				'wp_content' => wp_is_writable( WP_CONTENT_DIR ),
				'plugins'    => wp_is_writable( WP_PLUGIN_DIR ),
				'themes'     => wp_is_writable( get_theme_root() ),
			),
			'htaccess'        => file_exists( ABSPATH . '.htaccess' ) || file_exists( get_home_path() . '.htaccess' ),
			'web_config'      => file_exists( ABSPATH . 'web.config' ),
			'user_ini'        => file_exists( ABSPATH . '.user.ini' ),
			'wp_config_above' => ! file_exists( ABSPATH . 'wp-config.php' ) && file_exists( dirname( ABSPATH ) . '/wp-config.php' ),
		);
	}

	/**
	 * Lists the resolved paths of the install, for mapping non-standard layouts.
	 *
	 * @return array<string, mixed> Paths with forward slashes.
	 */
	private function paths(): array {
		$uploads = wp_upload_dir( null, false );

		return array(
			'abspath'        => wp_normalize_path( ABSPATH ),
			'home_path'      => wp_normalize_path( get_home_path() ),
			'wp_content_dir' => wp_normalize_path( WP_CONTENT_DIR ),
			'wp_content_url' => content_url(),
			'plugin_dir'     => wp_normalize_path( WP_PLUGIN_DIR ),
			'mu_plugin_dir'  => wp_normalize_path( WPMU_PLUGIN_DIR ),
			'uploads_dir'    => wp_normalize_path( (string) $uploads['basedir'] ),
			'uploads_url'    => (string) $uploads['baseurl'],
			'theme_roots'    => array_values( array_map( 'wp_normalize_path', (array) $GLOBALS['wp_theme_directories'] ) ),
		);
	}

	/**
	 * Lists installed plugins.
	 *
	 * @return array<int, array<string, mixed>> Plugins.
	 */
	private function plugins(): array {
		$plugins = array();

		foreach ( get_plugins() as $file => $data ) {
			$plugins[] = array(
				'file'           => $file,
				'slug'           => self::plugin_slug( $file ),
				'name'           => $data['Name'],
				'version'        => $data['Version'],
				'active'         => is_plugin_active( $file ),
				'network_active' => is_multisite() && is_plugin_active_for_network( $file ),
				'requires_php'   => $data['RequiresPHP'] ?? '',
				'requires_wp'    => $data['RequiresWP'] ?? '',
			);
		}

		return $plugins;
	}

	/**
	 * Derives a plugin slug from its main file (`akismet/akismet.php` → `akismet`, `hello.php` → `hello`).
	 *
	 * @param string $file Plugin file relative to the plugins dir.
	 *
	 * @return string Slug.
	 */
	private static function plugin_slug( string $file ): string {
		$dir = dirname( $file );

		return '.' === $dir ? basename( $file, '.php' ) : $dir;
	}

	/**
	 * Lists installed themes.
	 *
	 * @return array<int, array<string, mixed>> Themes.
	 */
	private function themes(): array {
		$active = get_stylesheet();
		$parent = get_template();
		$themes = array();

		foreach ( wp_get_themes() as $key => $theme ) {
			$stylesheet = (string) $key;
			$themes[]   = array(
				'stylesheet' => $stylesheet,
				'name'       => (string) $theme->get( 'Name' ),
				'version'    => (string) $theme->get( 'Version' ),
				'template'   => $theme->get_template(),
				'active'     => $active === $stylesheet,
				'parent_of'  => $parent === $stylesheet && $active !== $stylesheet ? $active : null,
			);
		}

		return $themes;
	}

	/**
	 * Returns the size of wp-content, cached for an hour; measuring stops when its time runs out.
	 *
	 * @param UpdateSentry_Companion_Time_Budget $budget Request time budget.
	 *
	 * @return array<string, mixed> `bytes`, `files`, `complete`, `measured_at`.
	 */
	private function content_size( UpdateSentry_Companion_Time_Budget $budget ): array {
		$cached = get_transient( self::SIZE_TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$size = self::measure( WP_CONTENT_DIR, min( self::SIZE_BUDGET, max( 0.5, $budget->remaining() - 3 ) ) );

		set_transient( self::SIZE_TRANSIENT, $size, $size['complete'] ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

		return $size;
	}

	/**
	 * Sums file sizes under a directory, without following directory symlinks.
	 *
	 * @param string $dir     Directory.
	 * @param float  $seconds Time limit.
	 *
	 * @return array<string, mixed> `bytes`, `files`, `complete`, `measured_at`.
	 */
	private static function measure( string $dir, float $seconds ): array {
		$deadline = microtime( true ) + $seconds;
		$bytes    = 0;
		$files    = 0;
		$complete = true;

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD
		);

		foreach ( $iterator as $file ) {
			++$files;

			if ( 0 === $files % 500 && microtime( true ) > $deadline ) {
				$complete = false;
				break;
			}

			if ( $file instanceof SplFileInfo && $file->isFile() ) {
				$bytes += (int) $file->getSize();
			}
		}

		return array(
			'bytes'       => $bytes,
			'files'       => $files,
			'complete'    => $complete,
			'measured_at' => time(),
		);
	}

	/**
	 * Lists what stops the app from deploying updates to this site.
	 *
	 * @param array<string, mixed> $filesystem Filesystem facts.
	 *
	 * @return array<string, mixed> `deployable`, the `blockers` codes, and what this version of the plugin can do
	 *                              beside updates: `files` takes the developer's own files, `pages` single pages.
	 */
	private function deploy_blockers( array $filesystem ): array {
		$blockers = array();

		if ( 'direct' !== $filesystem['method'] ) {
			$blockers[] = 'filesystem_method_not_direct';
		}

		if ( ! $filesystem['file_mods'] ) {
			$blockers[] = 'file_mods_disallowed';
		}

		if ( ! $filesystem['writable']['plugins'] || ! $filesystem['writable']['wp_content'] ) {
			$blockers[] = 'content_not_writable';
		}

		return array(
			'deployable' => array() === $blockers,
			'blockers'   => $blockers,
			'abilities'  => array( 'files', 'pages', 'templates', 'previews', 'login', 'app', 'self-update', 'thrive', 'host-cookies' ),
		);
	}
}
