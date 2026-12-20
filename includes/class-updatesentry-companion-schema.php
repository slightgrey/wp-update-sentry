<?php
/**
 * Creates and upgrades the plugin's database tables.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Database schema.
 */
class UpdateSentry_Companion_Schema {

	/**
	 * Option that stores the installed schema version.
	 */
	public const OPTION_DB_VERSION = 'updatesentry_companion_db_version';

	/**
	 * Current schema version. Bump it when a table definition changes.
	 */
	public const DB_VERSION = 3;

	/**
	 * Creates or updates every plugin table and records the schema version.
	 *
	 * @return void
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( self::audit_table_sql() );
		dbDelta( self::nonce_table_sql() );
		dbDelta( self::hash_table_sql() );

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, true );
	}

	/**
	 * Runs `install()` when the stored schema version is older than the code's.
	 *
	 * Plugin updates do not fire the activation hook, so this runs on every load.
	 *
	 * @return void
	 */
	public function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION_DB_VERSION, 0 ) >= self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * Returns the CREATE TABLE statement for the audit log, in dbDelta format.
	 *
	 * @return string SQL statement.
	 */
	private static function audit_table_sql(): string {
		global $wpdb;

		$table   = UpdateSentry_Companion_Audit_Log::table_name();
		$collate = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			event varchar(40) NOT NULL,
			session_id varchar(64) NOT NULL DEFAULT '',
			ip varchar(45) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			detail text NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$collate};";
	}

	/**
	 * Returns the CREATE TABLE statement for used request nonces (stored as sha256 hex).
	 *
	 * @return string SQL statement.
	 */
	private static function nonce_table_sql(): string {
		global $wpdb;

		$table   = UpdateSentry_Companion_Auth::nonce_table();
		$collate = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			nonce char(64) NOT NULL,
			expires_at int(10) unsigned NOT NULL,
			PRIMARY KEY  (nonce),
			KEY expires_at (expires_at)
		) {$collate};";
	}

	/**
	 * Returns the CREATE TABLE statement for the manifest hash cache.
	 *
	 * @return string SQL statement.
	 */
	private static function hash_table_sql(): string {
		global $wpdb;

		$table   = UpdateSentry_Companion_Hash_Cache::table_name();
		$collate = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			path_key char(40) NOT NULL,
			size bigint(20) unsigned NOT NULL,
			mtime bigint(20) NOT NULL,
			sha1 char(40) NOT NULL,
			seen_at int(10) unsigned NOT NULL,
			PRIMARY KEY  (path_key),
			KEY seen_at (seen_at)
		) {$collate};";
	}
}
