<?php
/**
 * REST route `GET /updatesentry/v1/manifest`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Manifest endpoint: paged file list with size, mtime and sha1.
 */
class UpdateSentry_Companion_REST_Manifest_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Largest page.
	 */
	private const MAX_LIMIT = 10000;

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/manifest',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_manifest' ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => $this->args(),
			)
		);
	}

	/**
	 * Describes the query arguments.
	 *
	 * @return array<string, array<string, mixed>> Args.
	 */
	private function args(): array {
		return array(
			'root'             => array(
				'type'    => 'string',
				'enum'    => array( 'abspath', 'content' ),
				'default' => 'abspath',
			),
			'cursor'           => array(
				'type'    => 'string',
				'default' => '',
			),
			'limit'            => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => self::MAX_LIMIT,
				'default' => 2000,
			),
			'default_excludes' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'exclude'          => array(
				'description' => __( 'Extra exclude globs, comma separated.', 'updatesentry-companion' ),
				'type'        => 'string',
				'default'     => '',
			),
			'max_seconds'      => array(
				'type'    => 'number',
				'minimum' => 0,
			),
		);
	}

	/**
	 * Returns one manifest page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Response.
	 */
	public function get_manifest( WP_REST_Request $request ) {
		$root_name = (string) $request->get_param( 'root' );
		$root      = UpdateSentry_Companion_Path_Rules::root_path( $root_name );
		$cursor    = (string) $request->get_param( 'cursor' );
		$rel       = '' === $cursor ? '' : UpdateSentry_Companion_Manifest::decode_cursor( $cursor );

		if ( null === $root || null === $rel ) {
			return new WP_Error( 'updatesentry_bad_request', __( 'Unknown root or malformed cursor.', 'updatesentry-companion' ), array( 'status' => 400 ) );
		}

		$rules    = new UpdateSentry_Companion_Path_Rules( $root, (bool) $request->get_param( 'default_excludes' ), self::split_list( (string) $request->get_param( 'exclude' ) ) );
		$manifest = new UpdateSentry_Companion_Manifest( $root_name, $rules, new UpdateSentry_Companion_Hash_Cache() );
		$max      = $request->get_param( 'max_seconds' );
		$page     = $manifest->page( $rel, (int) $request->get_param( 'limit' ), new UpdateSentry_Companion_Time_Budget( null === $max ? null : (float) $max ) );

		return $this->no_store(
			array_merge(
				array(
					'root'      => $root_name,
					'root_path' => $root,
					'excludes'  => $rules->exclude_patterns(),
				),
				$page
			)
		);
	}

	/**
	 * Splits a comma-separated list.
	 *
	 * @param string $value Comma-separated list.
	 *
	 * @return string[] Non-empty items.
	 */
	private static function split_list( string $value ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( string $item ): bool => '' !== $item ) );
	}
}
