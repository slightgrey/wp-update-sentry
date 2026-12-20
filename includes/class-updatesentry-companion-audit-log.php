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
 * @phpstan-type Activity array{created_at: string, event: string, session_id: string, ip: string, user_id: int, details: list<array<string, mixed>>}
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
	 * Steps in between, which are kept but not shown.
	 */
	private const HIDDEN = array( 'code_generated', 'app_changed', 'session_opened', 'session_renewed', 'session_closed', 'session_expired', 'deploy_started', 'deploy_ended', 'previews_ended' );

	/**
	 * Events that come in numbers.
	 */
	private const MANY = array( 'update_installed', 'code_installed', 'pages_installed', 'fix_run', 'pairing_failed', 'login_used', 'login_refused', 'rest_block_bypassed' );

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
	 * Returns one page of activities, newest first. Everything one clone session or one deploy did of a kind is one
	 * activity, however many requests it took.
	 *
	 * @param int $page     Page number, starting at 1.
	 * @param int $per_page Activities per page.
	 *
	 * @return array<int, Activity> Activities.
	 */
	public function activities( int $page, int $per_page ): array {
		global $wpdb;

		$table = self::table_name();
		$kind  = self::kind_sql();
		$hide  = self::hidden_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Custom table; the parts are constants of this class.
		$kinds = $wpdb->get_col(
			$wpdb->prepare( "SELECT {$kind} AS kind FROM {$table} WHERE event NOT IN ({$hide}) GROUP BY kind ORDER BY MAX(id) DESC LIMIT %d OFFSET %d", $per_page, max( 0, ( $page - 1 ) * $per_page ) )
		);
		if ( array() === $kinds ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT {$kind} AS kind, id, created_at, event, session_id, ip, user_id, detail FROM {$table} WHERE event NOT IN ({$hide}) AND {$kind} IN (" . implode( ',', array_fill( 0, count( $kinds ), '%s' ) ) . ') ORDER BY id DESC', $kinds ),
			ARRAY_A
		);
		// phpcs:enable

		$found = array();
		foreach ( (array) $rows as $row ) {
			$entry = $this->normalize_row( $row );
			$key   = (string) $row['kind'];
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ]            = $entry;
				$found[ $key ]['event']   = 'export_tables' === $entry['event'] ? 'export_db' : $entry['event'];
				$found[ $key ]['details'] = array();
				unset( $found[ $key ]['detail'], $found[ $key ]['id'] );
			}
			if ( 'export_tables' !== $entry['event'] ) {
				$found[ $key ]['details'][] = $entry['detail'];
			}
		}

		return array_values( $found );
	}

	/**
	 * Returns the number of activities.
	 *
	 * @return int Count.
	 */
	public function count(): int {
		global $wpdb;

		$table = self::table_name();
		$kind  = self::kind_sql();
		$hide  = self::hidden_sql();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Custom table; the parts are constants of this class, no user input.
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT {$kind}) FROM {$table} WHERE event NOT IN ({$hide})" );
	}

	/**
	 * Returns the SQL that gives entries of the same activity the same value. Entries that belong to no session or deploy,
	 * but come in numbers, are put together by the hour.
	 *
	 * @return string SQL expression.
	 */
	private static function kind_sql(): string {
		$many = "'" . implode( "','", self::MANY ) . "'";

		return "CONCAT(CASE event WHEN 'export_tables' THEN 'export_db' ELSE event END, ' ', CASE WHEN session_id <> '' THEN session_id WHEN event IN ({$many}) THEN LEFT(created_at, 13) ELSE id END)";
	}

	/**
	 * Returns the events that aren't shown, as an SQL list.
	 *
	 * @return string SQL list.
	 */
	private static function hidden_sql(): string {
		return "'" . implode( "','", self::HIDDEN ) . "'";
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
