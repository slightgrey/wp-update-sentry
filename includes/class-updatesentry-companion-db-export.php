<?php
/**
 * Streams one chunk of a table as NDJSON.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Table exporter.
 *
 * Output lines:
 * - first call only: `{"type":"table", ...table info}` (or `"type":"view"`);
 * - one JSON array per row, values in `export_columns` order: `null`, a string, or
 *   `{"b64":"..."}` for bytes that are not valid UTF-8;
 * - last: `{"type":"end","rows":n,"bytes":n,"next_cursor":"..."|null,"done":bool,"warnings":[...]}`.
 *
 * A chunk without its `end` line was cut off; the app retries it with the same cursor.
 *
 * @phpstan-import-type TableInfo from UpdateSentry_Companion_DB_Catalog
 * @phpstan-type Cursor array{k?: array<int, mixed>, o?: int}
 */
class UpdateSentry_Companion_DB_Export {

	/**
	 * Target size of one database round trip, to bound memory on 128 MB hosts.
	 */
	private const BATCH_BYTES = 2097152;

	/**
	 * Most rows per round trip.
	 */
	private const BATCH_ROWS = 1000;

	/**
	 * Seconds kept free to finish the response.
	 */
	private const RESERVE = 1.0;

	/**
	 * Writes one chunk.
	 *
	 * @param array                              $info      Table info.
	 * @param array|null                         $cursor    Decoded cursor, or null for the first chunk.
	 * @param int                                $limit     Most rows in this chunk.
	 * @param int                                $max_bytes Stop once this many bytes were written.
	 * @param UpdateSentry_Companion_Time_Budget $budget    Time budget.
	 * @param callable                           $emit      Writes one line (array) and returns its byte count.
	 * @phpstan-param TableInfo $info
	 * @phpstan-param Cursor|null $cursor
	 * @phpstan-param callable(mixed): int $emit
	 *
	 * @return array{rows: int, bytes: int, done: bool} Summary.
	 */
	public function stream( array $info, ?array $cursor, int $limit, int $max_bytes, UpdateSentry_Companion_Time_Budget $budget, callable $emit ): array {
		$bytes = null === $cursor ? $emit( array_merge( array( 'type' => $info['kind'] ), $info ) ) : 0;

		if ( 'view' === $info['kind'] ) {
			return $this->finish( $info, null, 0, $bytes, true, $emit );
		}

		$cursor = $cursor ?? ( 'none' === $info['key']['type'] ? array( 'o' => 0 ) : array() );
		$batch  = self::batch_size( $info );
		$rows   = 0;
		$done   = false;

		while ( ! $done && $this->may_continue( $rows, $limit, $bytes, $max_bytes, $budget ) ) {
			$want    = min( $batch, $limit - $rows );
			$fetched = $this->fetch( $info, $cursor, $want );
			$done    = count( $fetched ) < $want;

			foreach ( $fetched as $i => $row ) {
				if ( ! $this->may_continue( $rows, $limit, $bytes, $max_bytes, $budget ) ) {
					// Rows read but not sent are read again by the next chunk.
					$done = false;
					break;
				}

				$bytes += $emit( array_map( array( self::class, 'encode_value' ), $row ) );
				$cursor = self::advance( $info, $cursor, $row );
				++$rows;
				unset( $fetched[ $i ] );
			}

			flush();
		}

		return $this->finish( $info, $cursor, $rows, $bytes, $done, $emit );
	}

	/**
	 * Tells whether another row fits in this chunk. The first row is always sent, so each chunk makes progress.
	 *
	 * @param int                                $rows      Rows sent.
	 * @param int                                $limit     Row limit.
	 * @param int                                $bytes     Bytes sent.
	 * @param int                                $max_bytes Byte limit.
	 * @param UpdateSentry_Companion_Time_Budget $budget    Time budget.
	 *
	 * @return bool True to continue.
	 */
	private function may_continue( int $rows, int $limit, int $bytes, int $max_bytes, UpdateSentry_Companion_Time_Budget $budget ): bool {
		if ( 0 === $rows ) {
			return true;
		}

		return $rows < $limit && $bytes < $max_bytes && ! $budget->exhausted( self::RESERVE );
	}

	/**
	 * Encodes a cursor for the response.
	 *
	 * @param array $cursor Cursor.
	 * @phpstan-param Cursor $cursor
	 *
	 * @return string URL-safe cursor.
	 */
	public static function encode_cursor( array $cursor ): string {
		if ( isset( $cursor['k'] ) ) {
			$cursor['k'] = array_map( array( self::class, 'encode_value' ), $cursor['k'] );
		}

		return rtrim( strtr( base64_encode( (string) wp_json_encode( $cursor ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Opaque cursor.
	}

	/**
	 * Decodes a cursor from the request.
	 *
	 * @param string $encoded Cursor.
	 *
	 * @return array|null Cursor, or null when malformed.
	 * @phpstan-return Cursor|null
	 */
	public static function decode_cursor( string $encoded ): ?array {
		$json   = base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Opaque cursor.
		$cursor = false === $json ? null : json_decode( $json, true );

		if ( is_array( $cursor ) && isset( $cursor['o'] ) && is_int( $cursor['o'] ) && $cursor['o'] >= 0 ) {
			return array( 'o' => $cursor['o'] );
		}

		if ( is_array( $cursor ) && isset( $cursor['k'] ) && is_array( $cursor['k'] ) && array() !== $cursor['k'] ) {
			return array( 'k' => array_map( array( self::class, 'decode_value' ), array_values( $cursor['k'] ) ) );
		}

		return null;
	}

	/**
	 * Encodes a database value for JSON: strings that are not valid UTF-8 become `{"b64": ...}`.
	 *
	 * @param mixed $value Value from the database.
	 *
	 * @return mixed Encoded value.
	 */
	public static function encode_value( $value ) {
		if ( null === $value ) {
			return null;
		}

		$value = (string) $value;

		return 1 === preg_match( '//u', $value ) ? $value : array( 'b64' => base64_encode( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe value.
	}

	/**
	 * Reverses encode_value().
	 *
	 * @param mixed $value Encoded value.
	 *
	 * @return string|null Raw value.
	 */
	private static function decode_value( $value ): ?string {
		if ( is_array( $value ) && isset( $value['b64'] ) ) {
			return (string) base64_decode( (string) $value['b64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe value.
		}

		return null === $value ? null : (string) $value;
	}

	/**
	 * Writes the end line and returns the summary.
	 *
	 * @param array      $info   Table info.
	 * @param array|null $cursor Cursor after the last row.
	 * @param int        $rows   Rows written.
	 * @param int        $bytes  Bytes written so far.
	 * @param bool       $done   Whether the table is complete.
	 * @param callable   $emit   Line writer.
	 * @phpstan-param TableInfo $info
	 * @phpstan-param Cursor|null $cursor
	 * @phpstan-param callable(mixed): int $emit
	 *
	 * @return array{rows: int, bytes: int, done: bool} Summary.
	 */
	private function finish( array $info, ?array $cursor, int $rows, int $bytes, bool $done, callable $emit ): array {
		$warnings = 'none' === $info['key']['type'] && 'table' === $info['kind']
			? array( 'no_unique_key: rows are paged by offset and may shift if the table changes during the export' )
			: array();

		$bytes += $emit(
			array(
				'type'        => 'end',
				'rows'        => $rows,
				'bytes'       => $bytes,
				'next_cursor' => $done || null === $cursor ? null : self::encode_cursor( $cursor ),
				'done'        => $done,
				'warnings'    => $warnings,
			)
		);

		return array(
			'rows'  => $rows,
			'bytes' => $bytes,
			'done'  => $done,
		);
	}

	/**
	 * Picks how many rows to read per round trip from the table's average row length.
	 *
	 * @param array $info Table info.
	 * @phpstan-param TableInfo $info
	 *
	 * @return int Rows.
	 */
	private static function batch_size( array $info ): int {
		$average = max( 1, $info['avg_row_length'] );

		return max( 1, min( self::BATCH_ROWS, intdiv( self::BATCH_BYTES, $average ) ) );
	}

	/**
	 * Reads the next rows after the cursor.
	 *
	 * @param array $info   Table info.
	 * @param array $cursor Cursor.
	 * @param int   $count  Rows to read.
	 * @phpstan-param TableInfo $info
	 * @phpstan-param Cursor $cursor
	 *
	 * @return array<int, array<int, string|null>> Rows in export column order.
	 */
	private function fetch( array $info, array $cursor, int $count ): array {
		global $wpdb;

		$columns = implode( ', ', array_map( array( UpdateSentry_Companion_DB_Catalog::class, 'quote' ), $info['export_columns'] ) );
		$sql     = 'SELECT ' . $columns . ' FROM ' . UpdateSentry_Companion_DB_Catalog::quote( $info['name'] );

		if ( 'none' === $info['key']['type'] ) {
			$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $count, $cursor['o'] ?? 0 );
		} else {
			$sql .= self::after_clause( $info['key']['columns'], $cursor['k'] ?? array() );
			$sql .= ' ORDER BY ' . implode( ', ', array_map( array( UpdateSentry_Companion_DB_Catalog::class, 'quote' ), $info['key']['columns'] ) );
			$sql .= $wpdb->prepare( ' LIMIT %d', $count );
		}

		$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted, values prepared above.
		$wpdb->flush();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Builds the WHERE clause selecting rows after a key value (row-wise, expanded for index use).
	 *
	 * For key (a, b) after (x, y): `WHERE (a > x) OR (a = x AND b > y)`.
	 *
	 * @param array<int, string>      $columns Key columns.
	 * @param array<int, string|null> $values  Key values of the last row, or empty to start.
	 *
	 * @return string Clause with a leading space, or empty.
	 */
	private static function after_clause( array $columns, array $values ): string {
		global $wpdb;

		if ( array() === $values ) {
			return '';
		}

		$branches = array();
		foreach ( $columns as $i => $column ) {
			$parts = array();
			for ( $j = 0; $j < $i; $j++ ) {
				$parts[] = $wpdb->prepare( UpdateSentry_Companion_DB_Catalog::quote( $columns[ $j ] ) . ' = %s', $values[ $j ] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
			}
			$parts[]    = $wpdb->prepare( UpdateSentry_Companion_DB_Catalog::quote( $column ) . ' > %s', $values[ $i ] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifier quoted.
			$branches[] = '(' . implode( ' AND ', $parts ) . ')';
		}

		return ' WHERE ' . implode( ' OR ', $branches );
	}

	/**
	 * Moves the cursor past a row.
	 *
	 * @param array                   $info   Table info.
	 * @param array                   $cursor Cursor.
	 * @param array<int, string|null> $row    Row in export column order.
	 * @phpstan-param TableInfo $info
	 * @phpstan-param Cursor $cursor
	 *
	 * @return array Cursor.
	 * @phpstan-return Cursor
	 */
	private static function advance( array $info, array $cursor, array $row ): array {
		if ( 'none' === $info['key']['type'] ) {
			return array( 'o' => ( $cursor['o'] ?? 0 ) + 1 );
		}

		$positions = array_flip( $info['export_columns'] );
		$values    = array();
		foreach ( $info['key']['columns'] as $column ) {
			$values[] = $row[ $positions[ $column ] ];
		}

		return array( 'k' => $values );
	}
}
