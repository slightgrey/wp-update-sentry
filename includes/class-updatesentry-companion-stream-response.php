<?php
/**
 * REST response whose body is written by a callback instead of JSON-encoded.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Streamed response, used for NDJSON database chunks and multipart file chunks.
 *
 * WordPress sends the status and headers as usual; `serve()`, hooked to
 * `rest_pre_serve_request`, then runs the writer instead of printing JSON.
 */
class UpdateSentry_Companion_Stream_Response extends WP_REST_Response {

	/**
	 * Writes the body with echo.
	 *
	 * @var callable
	 */
	private $writer;

	/**
	 * Sets up the response.
	 *
	 * @param callable $writer       Writes the body.
	 * @param string   $content_type Content-Type header.
	 */
	public function __construct( callable $writer, string $content_type ) {
		parent::__construct( null, 200 );
		$this->writer = $writer;
		$this->header( 'Content-Type', $content_type );
		$this->header( 'Cache-Control', 'no-store' );
		$this->header( 'X-Accel-Buffering', 'no' );
	}

	/**
	 * Filter callback for `rest_pre_serve_request`: writes streamed bodies.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Response.
	 *
	 * @return bool True when this response was written here.
	 */
	public static function serve( bool $served, WP_HTTP_Response $result ): bool {
		if ( $served || ! $result instanceof self ) {
			return $served;
		}

		self::drop_output_buffers();
		( $result->writer )();

		return true;
	}

	/**
	 * Discards output buffers opened by other code (page caches, minifiers), so a large body
	 * is neither held in memory nor rewritten. Nothing has been printed yet at this point.
	 * zlib output compression is kept: it is transparent to the body.
	 *
	 * @return void
	 */
	private static function drop_output_buffers(): void {
		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( 'zlib output compression' === ( $status['name'] ?? '' ) || 0 === ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				return;
			}

			ob_end_clean();
		}
	}
}
