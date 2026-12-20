<?php
/**
 * Audit log of pairing changes, clone sessions and exports, shown in wp-admin.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Audit log stored in its own table (`{prefix}updatesentry_audit`).
 *
 * @phpstan-type AuditEntry array{id: int, created_at: string, event: string, session_id: string, ip: string, user_id: int, detail: array<string, mixed>}
 */
class UpdateSentry_Companion_Audit_Log {

	/**
	 * Table name without the WordPress prefix.
	 */
	public const TABLE = 'updatesentry_audit';

	/**
	 * Entries older than this are deleted.
	 */
	public const RETENTION_DAYS = 180;

	/**
	 * Transient that limits pruning to once a day.
	 */
	private const PRUNE_TRANSIENT = 'updatesentry_companion_audit_pruned';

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
	 * Writes one entry.
	 *
	 * @param string               $event      Event code, e.g. `paired` or `export_db`.
	 * @param array<string, mixed> $detail     Extra data shown in the log (no secrets).
	 * @param string               $session_id Clone session the event belongs to, if any.
	 *
	 * @return void
	 */
	public function log( string $event, array $detail = array(), string $session_id = '' ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; insert has no cache to invalidate.
		$wpdb->insert(
			self::table_name(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'event'      => $event,
				'session_id' => $session_id,
				'ip'         => self::client_ip(),
				'user_id'    => get_current_user_id(),
				'detail'     => (string) wp_json_encode( $detail ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		$this->maybe_prune();
	}

	/**
	 * Returns one page of entries, newest first.
	 *
	 * @param int $page     Page number, starting at 1.
	 * @param int $per_page Entries per page.
	 *
	 * @return array<int, AuditEntry> Entries.
	 */
	public function recent( int $page, int $per_page ): array {
		global $wpdb;

		$table  = self::table_name();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; name comes from $wpdb->prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, created_at, event, session_id, ip, user_id, detail FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( $this, 'normalize_row' ), $rows );
	}

	/**
	 * Returns the number of entries.
	 *
	 * @return int Entry count.
	 */
	public function count(): int {
		global $wpdb;

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; name comes from $wpdb->prefix, no user input.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Converts a database row into a typed entry.
	 *
	 * @param array<string, mixed> $row Row from the audit table.
	 *
	 * @return AuditEntry Entry.
	 */
	private function normalize_row( array $row ): array {
		$detail = json_decode( (string) ( $row['detail'] ?? '' ), true );

		return array(
			'id'         => (int) ( $row['id'] ?? 0 ),
			'created_at' => (string) ( $row['created_at'] ?? '' ),
			'event'      => (string) ( $row['event'] ?? '' ),
			'session_id' => (string) ( $row['session_id'] ?? '' ),
			'ip'         => (string) ( $row['ip'] ?? '' ),
			'user_id'    => (int) ( $row['user_id'] ?? 0 ),
			'detail'     => is_array( $detail ) ? $detail : array(),
		);
	}

	/**
	 * Deletes entries older than the retention period, at most once a day.
	 *
	 * @return void
	 */
	private function maybe_prune(): void {
		global $wpdb;

		if ( false !== get_transient( self::PRUNE_TRANSIENT ) ) {
			return;
		}

		set_transient( self::PRUNE_TRANSIENT, 1, DAY_IN_SECONDS );

		$table  = self::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table; name comes from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Returns the request's remote address, or an empty string if it is not a valid IP.
	 *
	 * Forwarded-for headers are ignored on purpose: they are set by the client.
	 *
	 * @return string IP address.
	 */
	public static function client_ip(): string {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return false === filter_var( $raw, FILTER_VALIDATE_IP ) ? '' : $raw;
	}
}
