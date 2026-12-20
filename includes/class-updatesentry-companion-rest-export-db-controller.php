<?php
/**
 * REST route `GET /updatesentry/v1/export/db`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Database export endpoint (clone session required).
 *
 * - Without `table`: JSON list of tables and views, plus triggers, routines and events
 *   that the export does not copy.
 * - With `table`: one NDJSON chunk (see UpdateSentry_Companion_DB_Export).
 *
 * @phpstan-import-type TableInfo from UpdateSentry_Companion_DB_Catalog
 */
class UpdateSentry_Companion_REST_Export_DB_Controller extends UpdateSentry_Companion_REST_Export_Controller {

	/**
	 * Largest chunk in bytes.
	 */
	private const MAX_BYTES = 33554432;

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/export/db',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'authorize_export' ),
				'args'                => array(
					'table'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'cursor'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'limit'       => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100000,
						'default' => 5000,
					),
					'max_bytes'   => array(
						'type'    => 'integer',
						'minimum' => 1024,
						'maximum' => self::MAX_BYTES,
						'default' => 8388608,
					),
					'max_seconds' => array(
						'type'    => 'number',
						'minimum' => 0,
					),
				),
			)
		);
	}

	/**
	 * Returns the table list or streams a table chunk.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function export( WP_REST_Request $request ) {
		$catalog = new UpdateSentry_Companion_DB_Catalog();
		$table   = (string) $request->get_param( 'table' );

		if ( '' === $table ) {
			return $this->table_list( $request, $catalog );
		}

		if ( ! $catalog->has_table( $table ) ) {
			return new WP_Error( 'updatesentry_unknown_table', __( 'No such table in this site\'s database.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		$raw    = (string) $request->get_param( 'cursor' );
		$cursor = '' === $raw ? null : UpdateSentry_Companion_DB_Export::decode_cursor( $raw );

		if ( '' !== $raw && null === $cursor ) {
			return new WP_Error( 'updatesentry_bad_request', __( 'Malformed cursor.', 'updatesentry-companion' ), array( 'status' => 400 ) );
		}

		$info = $catalog->table_info( $table );

		if ( null !== $cursor && ! self::cursor_fits( $info, $cursor ) ) {
			return new WP_Error( 'updatesentry_bad_request', __( 'The cursor does not match this table\'s paging key.', 'updatesentry-companion' ), array( 'status' => 400 ) );
		}

		return $this->stream_table( $request, $info, $cursor );
	}

	/**
	 * Tells whether a cursor was made for this table's paging key.
	 *
	 * @param array $info   Table info.
	 * @param array $cursor Decoded cursor.
	 * @phpstan-param TableInfo $info
	 * @phpstan-param array{k?: array<int, mixed>, o?: int} $cursor
	 *
	 * @return bool True when usable.
	 */
	private static function cursor_fits( array $info, array $cursor ): bool {
		if ( 'none' === $info['key']['type'] ) {
			return isset( $cursor['o'] );
		}

		return isset( $cursor['k'] ) && count( $cursor['k'] ) === count( $info['key']['columns'] );
	}

	/**
	 * Returns the tables and the objects the export skips, and logs the listing.
	 *
	 * @param WP_REST_Request                   $request Request.
	 * @param UpdateSentry_Companion_DB_Catalog $catalog Catalog.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Response.
	 */
	private function table_list( WP_REST_Request $request, UpdateSentry_Companion_DB_Catalog $catalog ): WP_REST_Response {
		$tables  = $catalog->tables();
		$skipped = $catalog->unsupported_objects();

		$warnings = array();
		foreach ( $skipped as $type => $objects ) {
			if ( array() !== $objects ) {
				$warnings[] = sprintf( '%d %s not exported (v1): %s', count( $objects ), $type, implode( ', ', array_column( $objects, 'name' ) ) );
			}
		}

		$this->sessions->record_export( $this->session( $request ), 'export_tables', array( 'tables' => count( $tables ) ) );

		return $this->no_store(
			array_merge(
				array(
					'tables'   => $tables,
					'warnings' => $warnings,
				),
				$skipped
			)
		);
	}

	/**
	 * Streams one chunk of a table and logs it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param array           $info    Table info.
	 * @param array|null      $cursor  Decoded cursor.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-param TableInfo $info
	 * @phpstan-param array{k?: array<int, mixed>, o?: int}|null $cursor
	 *
	 * @return UpdateSentry_Companion_Stream_Response Response.
	 */
	private function stream_table( WP_REST_Request $request, array $info, ?array $cursor ): UpdateSentry_Companion_Stream_Response {
		$session   = $this->session( $request );
		$sessions  = $this->sessions;
		$limit     = (int) $request->get_param( 'limit' );
		$max_bytes = (int) $request->get_param( 'max_bytes' );
		$max       = $request->get_param( 'max_seconds' );
		$budget    = new UpdateSentry_Companion_Time_Budget( null === $max ? null : (float) $max );

		$writer = static function () use ( $info, $cursor, $limit, $max_bytes, $budget, $session, $sessions ): void {
			$export  = new UpdateSentry_Companion_DB_Export();
			$summary = $export->stream( $info, $cursor, $limit, $max_bytes, $budget, array( self::class, 'emit_line' ) );

			$sessions->record_export(
				$session,
				'export_db',
				array(
					'table' => $info['name'],
					'rows'  => $summary['rows'],
					'bytes' => $summary['bytes'],
					'done'  => $summary['done'],
				)
			);
		};

		return new UpdateSentry_Companion_Stream_Response( $writer, 'application/x-ndjson; charset=utf-8' );
	}

	/**
	 * Writes one NDJSON line.
	 *
	 * @param mixed $data Line data.
	 *
	 * @return int Bytes written.
	 */
	public static function emit_line( $data ): int {
		$line = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Row values are already UTF-8 safe (see encode_value); this keeps one line per row.

		if ( false === $line ) {
			$line = '{"type":"error","message":"json_encode failed"}';
		}

		echo $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NDJSON response body, not HTML.

		return strlen( $line ) + 1;
	}
}
