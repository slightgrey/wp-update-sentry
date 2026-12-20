<?php
/**
 * REST routes: POST and GET /export/package.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Hands the app the package of a premium update. POST makes the site download it and answers with
 * its SHA-256 and size; GET streams it in pieces, so a lost connection costs one piece and never
 * a second use of the vendor's address.
 */
class UpdateSentry_Companion_REST_Export_Package_Controller extends UpdateSentry_Companion_REST_Export_Controller {

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/export/package',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'fetch' ),
					'permission_callback' => array( $this, 'authorize_export' ),
					'args'                => array(
						'type'    => array(
							'type'     => 'string',
							'enum'     => array( 'plugin', 'theme' ),
							'required' => true,
						),
						'target'  => array(
							'description' => __( 'Plugin file or theme stylesheet.', 'updatesentry-companion' ),
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 255,
						),
						'version' => array(
							'description' => __( 'Version that must be offered.', 'updatesentry-companion' ),
							'type'        => 'string',
							'required'    => true,
							'minLength'   => 1,
							'maxLength'   => 64,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'stream' ),
					'permission_callback' => array( $this, 'authorize_export' ),
					'args'                => array(
						'sha256'    => array(
							'type'     => 'string',
							'pattern'  => UpdateSentry_Companion_Backup_Store::SHA256_PATTERN,
							'required' => true,
						),
						'offset'    => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						'max_bytes' => array(
							'type'    => 'integer',
							'minimum' => 1024,
							'maximum' => 33554432,
							'default' => 8388608,
						),
					),
				),
			)
		);
	}

	/**
	 * Downloads a package from its vendor.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Its SHA-256 and size.
	 */
	public function fetch( WP_REST_Request $request ) {
		$session = $this->session( $request );
		$type    = (string) $request->get_param( 'type' );
		$target  = (string) $request->get_param( 'target' );
		$version = (string) $request->get_param( 'version' );
		$result  = ( new UpdateSentry_Companion_Package_Export( $session['id'] ) )->fetch( $type, $target, $version );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->sessions->record_export(
			$session,
			'export_package',
			array(
				'type'    => $type,
				'target'  => $target,
				'version' => $version,
				'bytes'   => $result['size'],
			)
		);

		return $this->no_store( $result );
	}

	/**
	 * Streams a piece of a downloaded package.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return UpdateSentry_Companion_Stream_Response|WP_Error Raw bytes.
	 */
	public function stream( WP_REST_Request $request ) {
		$session = $this->session( $request );
		$path    = ( new UpdateSentry_Companion_Package_Export( $session['id'] ) )->path( (string) $request->get_param( 'sha256' ) );

		if ( null === $path ) {
			return new WP_Error( 'updatesentry_no_package', __( 'This clone session has no such package.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		$offset = (int) $request->get_param( 'offset' );
		$length = (int) $request->get_param( 'max_bytes' );

		return new UpdateSentry_Companion_Stream_Response(
			static function () use ( $path, $offset, $length ): void {
				// phpcs:disable WordPress.WP.AlternativeFunctions -- A piece of a local file; WP_Filesystem only reads whole ones.
				$file = fopen( $path, 'rb' );
				if ( false === $file ) {
					return;
				}
				if ( 0 === fseek( $file, $offset ) ) {
					while ( $length > 0 && ! feof( $file ) ) {
						$data = fread( $file, min( 65536, $length ) );
						if ( false === $data || '' === $data ) {
							break;
						}
						echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw bytes of a zip.
						$length -= strlen( $data );
					}
				}
				fclose( $file );
				// phpcs:enable WordPress.WP.AlternativeFunctions
			},
			'application/octet-stream'
		);
	}
}
