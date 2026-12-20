<?php
/**
 * Describes the site's database objects for the export: tables, views, keys, columns, triggers, routines.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Database catalog, limited to objects whose name starts with the site's table prefix.
 *
 * @phpstan-type TableInfo array{name: string, kind: string, create: string, columns: array<int, array{name: string, type: string, nullable: bool, generated: bool}>, export_columns: array<int, string>, key: array{type: string, columns: array<int, string>}, row_estimate: int, avg_row_length: int}
 */
class UpdateSentry_Companion_DB_Catalog {

	/**
	 * Lists the tables and views that belong to this install.
	 *
	 * @return array<int, array{name: string, kind: string, engine: string|null, row_estimate: int, bytes: int}> Tables.
	 */
	public function tables(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live catalog lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_ROWS AS row_estimate, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',
				$wpdb->esc_like( $wpdb->base_prefix ) . '%'
			),
			ARRAY_A
		);

		$tables = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$tables[] = array(
				'name'         => (string) $row['name'],
				'kind'         => 'VIEW' === $row['type'] ? 'view' : 'table',
				'engine'       => null === $row['engine'] ? null : (string) $row['engine'],
				'row_estimate' => (int) $row['row_estimate'],
				'bytes'        => (int) $row['bytes'],
			);
		}

		return $tables;
	}

	/**
	 * Tells whether a name is one of this install's tables or views.
	 *
	 * @param string $name Table name.
	 *
	 * @return bool True when it exists and carries the site's prefix.
	 */
	public function has_table( string $name ): bool {
		return in_array( $name, array_column( $this->tables(), 'name' ), true );
	}

	/**
	 * Lists triggers, stored routines and events, which the export does not copy (v1).
	 *
	 * @return array{triggers: array<int, array<string, string>>, routines: array<int, array<string, string>>, events: array<int, array<string, string>>} Objects.
	 */
	public function unsupported_objects(): array {
		return array(
			'triggers' => $this->schema_rows( 'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS `table`, ACTION_TIMING AS timing, EVENT_MANIPULATION AS event FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()' ),
			'routines' => $this->schema_rows( 'SELECT ROUTINE_NAME AS name, ROUTINE_TYPE AS type FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()' ),
			'events'   => $this->schema_rows( 'SELECT EVENT_NAME AS name, STATUS AS status FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()' ),
		);
	}

	/**
	 * Describes one table or view: CREATE statement, columns, paging key and size hints.
	 *
	 * @param string $table Table name (must exist).
	 *
	 * @return array Table info.
	 * @phpstan-return TableInfo
	 */
	public function table_info( string $table ): array {
		$kind    = $this->kind( $table );
		$columns = $this->columns( $table );
		$export  = array_column( array_filter( $columns, static fn( $c ) => ! $c['generated'] ), 'name' );

		return array(
			'name'           => $table,
			'kind'           => $kind,
			'create'         => $this->create_statement( $table, $kind ),
			'columns'        => $columns,
			'export_columns' => $export,
			'key'            => 'view' === $kind ? array(
				'type'    => 'none',
				'columns' => array(),
			) : $this->paging_key( $table, $columns ),
			'row_estimate'   => (int) $this->table_stat( $table, 'TABLE_ROWS' ),
			'avg_row_length' => (int) $this->table_stat( $table, 'AVG_ROW_LENGTH' ),
		);
	}

	/**
	 * Quotes an identifier with backticks.
	 *
	 * @param string $name Identifier.
	 *
	 * @return string Quoted identifier.
	 */
	public static function quote( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Runs an information_schema query, returning no rows when the user lacks the privilege.
	 *
	 * @param string $sql Query without user input.
	 *
	 * @return array<int, array<string, string>> Rows.
	 */
	private function schema_rows( string $sql ): array {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Constant query.
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? array_map( static fn( $r ) => array_map( 'strval', $r ), $rows ) : array();
	}

	/**
	 * Returns whether a name is a table or a view.
	 *
	 * @param string $table Table name.
	 *
	 * @return string `table` or `view`.
	 */
	private function kind( string $table ): string {
		return 'VIEW' === $this->table_stat( $table, 'TABLE_TYPE' ) ? 'view' : 'table';
	}

	/**
	 * Reads one information_schema.TABLES column for a table.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name (constant).
	 *
	 * @return string|null Value.
	 */
	private function table_stat( string $table, string $column ): ?string {
		global $wpdb;

		$sql = "SELECT {$column} FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Column name is a constant from this class.
		$value = $wpdb->get_var( $wpdb->prepare( $sql, $table ) );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Returns the CREATE TABLE or CREATE VIEW statement.
	 *
	 * @param string $table Table name.
	 * @param string $kind  `table` or `view`.
	 *
	 * @return string Statement.
	 */
	private function create_statement( string $table, string $kind ): string {
		global $wpdb;

		$sql = ( 'view' === $kind ? 'SHOW CREATE VIEW ' : 'SHOW CREATE TABLE ' ) . self::quote( $table );
		$row = $wpdb->get_row( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted; table validated by the caller.

		return is_array( $row ) ? (string) $row[1] : '';
	}

	/**
	 * Lists a table's columns.
	 *
	 * @param string $table Table name.
	 *
	 * @return array<int, array{name: string, type: string, nullable: bool, generated: bool}> Columns in table order.
	 */
	private function columns( string $table ): array {
		global $wpdb;

		$rows    = $wpdb->get_results( 'SHOW FULL COLUMNS FROM ' . self::quote( $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted; table validated by the caller.
		$columns = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$columns[] = array(
				'name'      => (string) $row['Field'],
				'type'      => (string) $row['Type'],
				'nullable'  => 'YES' === $row['Null'],
				'generated' => 1 === preg_match( '/(VIRTUAL|STORED) GENERATED|PERSISTENT/i', (string) $row['Extra'] ),
			);
		}

		return $columns;
	}

	/**
	 * Chooses the key used to page through a table: the primary key, else a unique key
	 * on NOT NULL columns, else none (offset paging).
	 *
	 * @param string                                                                         $table   Table name.
	 * @param array<int, array{name: string, type: string, nullable: bool, generated: bool}> $columns Columns.
	 *
	 * @return array{type: string, columns: array<int, string>} Key.
	 */
	private function paging_key( string $table, array $columns ): array {
		$indexes = $this->unique_indexes( $table );
		$usable  = array_column( array_filter( $columns, static fn( $c ) => ! $c['nullable'] && ! $c['generated'] ), 'name' );

		if ( isset( $indexes['PRIMARY'] ) && array() === array_diff( $indexes['PRIMARY'], $usable ) ) {
			return array(
				'type'    => 'primary',
				'columns' => $indexes['PRIMARY'],
			);
		}

		foreach ( $indexes as $name => $index_columns ) {
			if ( 'PRIMARY' !== $name && array() === array_diff( $index_columns, $usable ) ) {
				return array(
					'type'    => 'unique',
					'columns' => $index_columns,
				);
			}
		}

		return array(
			'type'    => 'none',
			'columns' => array(),
		);
	}

	/**
	 * Lists a table's unique indexes (full-column only; prefix indexes cannot order rows).
	 *
	 * @param string $table Table name.
	 *
	 * @return array<string, array<int, string>> Index name => columns in index order.
	 */
	private function unique_indexes( string $table ): array {
		global $wpdb;

		$rows    = $wpdb->get_results( 'SHOW INDEX FROM ' . self::quote( $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted; table validated by the caller.
		$indexes = array();
		$partial = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( '0' !== (string) $row['Non_unique'] ) {
				continue;
			}

			$name = (string) $row['Key_name'];
			if ( null !== $row['Sub_part'] ) {
				$partial[ $name ] = true;
			}
			$indexes[ $name ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}

		$result = array();
		foreach ( $indexes as $name => $index_columns ) {
			if ( ! isset( $partial[ $name ] ) ) {
				ksort( $index_columns );
				$result[ $name ] = array_values( $index_columns );
			}
		}

		return $result;
	}
}
