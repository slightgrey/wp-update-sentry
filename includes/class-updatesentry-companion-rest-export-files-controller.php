<?php
/**
 * REST route `POST /updatesentry/v1/export/files`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * File export endpoint (clone session required): streams the requested files as
 * multipart/mixed (see UpdateSentry_Companion_File_Export).
 *
 * Body: `{"root": "abspath"|"content", "files": ["path", {"path": "...", "offset": n}, {"path_b64": "..."}], "max_bytes": n}`.
 */
class UpdateSentry_Companion_REST_Export_Files_Controller extends UpdateSentry_Companion_REST_Export_Controller {

	/**
	 * Largest chunk in bytes.
	 */
	private const MAX_BYTES = 33554432;

	/**
	 * Most files per request.
	 */
	private const MAX_FILES = 5000;

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/export/files',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'authorize_export' ),
				'args'                => array(
					'root'        => array(
						'type'    => 'string',
						'enum'    => array( 'abspath', 'content' ),
						'default' => 'abspath',
					),
					'files'       => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX_FILES,
						'items'    => array( 'type' => array( 'string', 'object' ) ),
					),
					'max_bytes'   => array(
						'type'    => 'integer',
						'minimum' => 1024,
						'maximum' => self::MAX_BYTES,
						'default' => 16777216,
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
	 * Validates the request and streams the files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return UpdateSentry_Companion_Stream_Response|WP_Error Response.
	 */
	public function export( WP_REST_Request $request ) {
		$root_name = (string) $request->get_param( 'root' );
		$root      = UpdateSentry_Companion_Path_Rules::root_path( $root_name );
		$items     = self::items( (array) $request->get_param( 'files' ) );

		if ( null === $root ) {
			return new WP_Error( 'updatesentry_bad_root', __( 'The root directory cannot be resolved.', 'updatesentry-companion' ), array( 'status' => 500 ) );
		}

		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$session   = $this->session( $request );
		$sessions  = $this->sessions;
		$max_bytes = (int) $request->get_param( 'max_bytes' );
		$max       = $request->get_param( 'max_seconds' );
		$budget    = new UpdateSentry_Companion_Time_Budget( null === $max ? null : (float) $max );
		$boundary  = 'us-' . bin2hex( random_bytes( 16 ) );

		$writer = static function () use ( $root, $root_name, $boundary, $items, $max_bytes, $budget, $session, $sessions ): void {
			$export  = new UpdateSentry_Companion_File_Export( $root, $boundary, array( self::class, 'write' ) );
			$summary = $export->stream( $items, $max_bytes, $budget );

			$sessions->record_export(
				$session,
				'export_files',
				array(
					'root'      => $root_name,
					'files'     => count( $summary['done'] ),
					'partial'   => null !== $summary['partial'],
					'skipped'   => count( $summary['skipped'] ),
					'remaining' => count( $summary['remaining'] ),
					'bytes'     => $summary['bytes'],
				)
			);
		};

		return new UpdateSentry_Companion_Stream_Response( $writer, 'multipart/mixed; boundary=' . $boundary );
	}

	/**
	 * Writes raw output.
	 *
	 * @param string $data Bytes.
	 *
	 * @return int Bytes written.
	 */
	public static function write( string $data ): int {
		echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw file bytes in a multipart body, not HTML.

		return strlen( $data );
	}

	/**
	 * Normalizes the requested files.
	 *
	 * @param array<int, mixed> $files Items: a path, or an object with `path` or `path_b64` and `offset`.
	 *
	 * @return array<int, array{rel: string, offset: int}>|WP_Error Items, or an error for a malformed one.
	 */
	private static function items( array $files ) {
		$items = array();

		foreach ( array_values( $files ) as $i => $file ) {
			$item = self::item( $file );

			if ( null === $item ) {
				return new WP_Error(
					'updatesentry_bad_request',
					/* translators: %d: position of the entry in the files list. */
					sprintf( __( 'files[%d] must be a path or {path|path_b64, offset}.', 'updatesentry-companion' ), $i ),
					array( 'status' => 400 )
				);
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Normalizes one requested file.
	 *
	 * @param mixed $file A path, or an object with `path` or `path_b64` and optional `offset`.
	 *
	 * @return array{rel: string, offset: int}|null Item, or null when malformed.
	 */
	private static function item( $file ): ?array {
		if ( is_string( $file ) ) {
			return array(
				'rel'    => $file,
				'offset' => 0,
			);
		}

		if ( ! is_array( $file ) ) {
			return null;
		}

		$rel    = isset( $file['path_b64'] ) ? base64_decode( (string) $file['path_b64'], true ) : ( $file['path'] ?? null ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe file name.
		$offset = $file['offset'] ?? 0;

		if ( ! is_string( $rel ) || ! is_int( $offset ) || $offset < 0 ) {
			return null;
		}

		return array(
			'rel'    => $rel,
			'offset' => $offset,
		);
	}
}
