<?php
/**
 * SHA-1 cache for manifest files, keyed by path and valid while size and mtime are unchanged.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Hash cache stored in `{prefix}updatesentry_hashes`.
 */
class UpdateSentry_Companion_Hash_Cache {

	/**
	 * Table name without the WordPress prefix.
	 */
	public const TABLE = 'updatesentry_hashes';

	/**
	 * Rows not seen by a manifest for this long are deleted.
	 */
	private const RETENTION = 30 * DAY_IN_SECONDS;

	/**
	 * Transient that limits pruning to once a day.
	 */
	private const PRUNE_TRANSIENT = 'updatesentry_companion_hashes_pruned';

	/**
	 * Returns the full table name for the current site.
	 *
	 * @return string Table name including the WordPress prefix.
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Builds the cache key of a file.
	 *
	 * @param string $root Root name.
	 * @param string $rel  Path relative to the root.
	 *
	 * @return string 40-character key.
	 */
	public static function key( string $root, string $rel ): string {
		return sha1( $root . ':' . $rel );
	}

	/**
	 * Looks up cached hashes and marks the found rows as seen.
	 *
	 * @param string[] $keys Cache keys.
	 *
	 * @return array<string, array{size: int, mtime: int, sha1: string}> Rows by key.
	 */
	public function lookup( array $keys ): array {
		global $wpdb;

		if ( array() === $keys ) {
			return array();
		}

		$table        = self::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Custom table; placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT path_key, size, mtime, sha1 FROM {$table} WHERE path_key IN ({$placeholders})", $keys ), ARRAY_A );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET seen_at = %d WHERE path_key IN ({$placeholders})", array_merge( array( time() ), $keys ) ) );
		// phpcs:enable

		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (string) $row['path_key'] ] = array(
				'size'  => (int) $row['size'],
				'mtime' => (int) $row['mtime'],
				'sha1'  => (string) $row['sha1'],
			);
		}

		return $found;
	}

	/**
	 * Stores freshly computed hashes.
	 *
	 * @param array<string, array{size: int, mtime: int, sha1: string}> $rows Rows by key.
	 *
	 * @return void
	 */
	public function store( array $rows ): void {
		global $wpdb;

		if ( array() === $rows ) {
			return;
		}

		$table  = self::table_name();
		$values = array();
		$params = array();
		$now    = time();

		foreach ( $rows as $key => $row ) {
			$values[] = '(%s, %d, %d, %s, %d)';
			array_push( $params, $key, $row['size'], $row['mtime'], $row['sha1'], $now );
		}

		$sql = "INSERT INTO {$table} (path_key, size, mtime, sha1, seen_at) VALUES " . implode( ',', $values )
			. ' ON DUPLICATE KEY UPDATE size = VALUES(size), mtime = VALUES(mtime), sha1 = VALUES(sha1), seen_at = VALUES(seen_at)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; every value is a placeholder.
		$wpdb->query( $wpdb->prepare( $sql, $params ) );

		$this->maybe_prune();
	}

	/**
	 * Deletes rows for files not seen for a month, at most once a day.
	 *
	 * @return void
	 */
	private function maybe_prune(): void {
		global $wpdb;

		if ( false !== get_transient( self::PRUNE_TRANSIENT ) ) {
			return;
		}

		set_transient( self::PRUNE_TRANSIENT, 1, DAY_IN_SECONDS );
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; name comes from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE seen_at < %d", time() - self::RETENTION ) );
	}
}
