<?php
/**
 * REST route `POST /updatesentry/v1/pair`: exchanges a pairing code for the shared secret.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pairing endpoint.
 *
 * This is the only route that is not HMAC-signed: the one-time pairing code is the credential.
 */
class UpdateSentry_Companion_REST_Pair_Controller extends WP_REST_Controller {

	/**
	 * Longest accepted app detail value.
	 */
	private const MAX_DETAIL_LENGTH = 100;

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Pairing $pairing Pairing store.
	 */
	public function __construct( UpdateSentry_Companion_Pairing $pairing ) {
		$this->namespace = UpdateSentry_Companion::REST_NAMESPACE;
		$this->rest_base = 'pair';
		$this->pairing   = $pairing;
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Refuses pairing unless the request arrived over HTTPS.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return true|WP_Error True when allowed, otherwise an error.
	 */
	public function create_item_permissions_check( $request ) {
		if ( $this->pairing->request_is_secure() ) {
			return true;
		}

		return new WP_Error(
			'updatesentry_https_required',
			__( 'Pairing needs HTTPS, because the shared secret is sent back in the response. Use the site\'s https:// address.', 'updatesentry-companion' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Exchanges the code for a secret and returns it with the site's REST address.
	 *
	 * @param WP_REST_Request $request Request with `code` and optional `app` details.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Response (201) or error.
	 */
	public function create_item( $request ) {
		$secret = $this->pairing->exchange_code( (string) $request->get_param( 'code' ), self::app_details( $request ) );

		if ( is_wp_error( $secret ) ) {
			return $secret;
		}

		$response = new WP_REST_Response( $this->payload( $secret ), 201 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Describes the request and response fields.
	 *
	 * @return array<string, mixed> JSON schema.
	 */
	public function get_item_schema() {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'updatesentry-pairing',
			'type'       => 'object',
			'properties' => array_merge( $this->request_properties(), $this->response_properties() ),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Returns the schema of the fields the app sends.
	 *
	 * @return array<string, mixed> Schema properties.
	 */
	private function request_properties(): array {
		return array(
			'code' => array(
				'description' => __( 'Pairing code shown in Settings → UpdateSentry.', 'updatesentry-companion' ),
				'type'        => 'string',
				'required'    => true,
				'minLength'   => 1,
				'maxLength'   => 64,
				'context'     => array(),
			),
			'app'  => array( 'context' => array() ) + self::app_schema(),
		);
	}

	/**
	 * Returns the schema of the app's details.
	 *
	 * @return array<string, mixed> Schema.
	 */
	public static function app_schema(): array {
		$detail = array(
			'type'      => 'string',
			'maxLength' => self::MAX_DETAIL_LENGTH,
		);

		return array(
			'description' => __( 'The app: name, version and computer name, shown in wp-admin.', 'updatesentry-companion' ),
			'type'        => 'object',
			'properties'  => array(
				'name'    => $detail,
				'version' => $detail,
				'machine' => $detail,
			),
		);
	}

	/**
	 * Returns the schema of the fields sent back to the app.
	 *
	 * @return array<string, mixed> Schema properties.
	 */
	private function response_properties(): array {
		$read_only = array(
			'context'  => array( 'view' ),
			'readonly' => true,
		);

		return array(
			'secret'         => array_merge( $read_only, array( 'type' => 'string' ) ),
			'site_url'       => array_merge( $read_only, array( 'type' => 'string' ) ),
			'rest_url'       => array_merge( $read_only, array( 'type' => 'string' ) ),
			'plugin_version' => array_merge( $read_only, array( 'type' => 'string' ) ),
			'paired_at'      => array_merge( $read_only, array( 'type' => 'integer' ) ),
		);
	}

	/**
	 * Reads and cleans the app details from the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, string> Details: `name`, `version`, `machine`.
	 */
	public static function app_details( WP_REST_Request $request ): array {
		$app = $request->get_param( 'app' );
		$app = is_array( $app ) ? $app : array();

		return array(
			'name'    => self::clean_detail( $app['name'] ?? '' ),
			'version' => self::clean_detail( $app['version'] ?? '' ),
			'machine' => self::clean_detail( $app['machine'] ?? '' ),
		);
	}

	/**
	 * Builds the success response body.
	 *
	 * `rest_url` is the base the app must use for every later call; on sites with
	 * plain permalinks it is the `?rest_route=` form.
	 *
	 * @param string $secret New shared secret.
	 *
	 * @return array<string, string|int> Response body.
	 */
	private function payload( string $secret ): array {
		return array(
			'secret'         => $secret,
			'site_url'       => home_url( '/' ),
			'rest_url'       => get_rest_url( null, $this->namespace . '/' ),
			'plugin_version' => UPDATESENTRY_COMPANION_VERSION,
			'paired_at'      => time(),
		);
	}

	/**
	 * Turns an app detail into a short plain-text string.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string Cleaned value.
	 */
	private static function clean_detail( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return mb_substr( sanitize_text_field( (string) $value ), 0, self::MAX_DETAIL_LENGTH );
	}
}
