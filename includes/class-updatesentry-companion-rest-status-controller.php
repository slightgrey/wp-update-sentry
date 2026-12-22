<?php
/**
 * REST route `GET /updatesentry/v1/status`.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Status endpoint: versions, server, database, paths, plugins, themes and deploy blockers.
 */
class UpdateSentry_Companion_REST_Status_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);
	}

	/**
	 * Returns the site status.
	 *
	 * @return WP_REST_Response Response.
	 */
	public function get_status(): WP_REST_Response {
		$status = new UpdateSentry_Companion_Site_Status();

		return self::add_host_cookies( $this->no_store( $status->collect( new UpdateSentry_Companion_Time_Budget() ) ) );
	}

	/**
	 * Adds the host's cookies (host_cookies()) to an answer to the app, as the header
	 * `X-US-Host-Cookies`. In a header, not the body: the app keeps bodies, and these must not be kept.
	 *
	 * @param WP_REST_Response $response Answer to a signed request.
	 *
	 * @return WP_REST_Response The same answer.
	 */
	public static function add_host_cookies( WP_REST_Response $response ): WP_REST_Response {
		$pairs = array();
		foreach ( self::host_cookies() as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		if ( array() !== $pairs ) {
			$response->header( 'X-US-Host-Cookies', implode( '; ', $pairs ) );
		}

		return $response;
	}

	/**
	 * Returns the cookies the app has to send for the host to let its requests write files.
	 *
	 * WP Engine gives write access to the files only to requests with its `wpe-auth` cookie, which
	 * its own plugin sets for logged-in editors. Without it, PHP can't create PHP files, so no
	 * update can be installed.
	 *
	 * @return array<string, string> Cookie names and values, all made of cookie-safe characters.
	 */
	public static function host_cookies(): array {
		$cookies = array();
		if ( defined( 'WPE_APIKEY' ) && is_string( WPE_APIKEY ) && '' !== WPE_APIKEY ) {
			$cookies['wpe-auth'] = hash( 'sha256', 'wpe_auth_salty_dog|' . WPE_APIKEY );
		}

		/**
		 * Filters the cookies the app sends to this site, for hosts that only let requests with
		 * a cookie of theirs write files.
		 *
		 * @param array<string, string> $cookies Cookie names and values.
		 */
		return self::safe_cookies( apply_filters( 'updatesentry_companion_host_cookies', $cookies ) );
	}

	/**
	 * Keeps the cookies whose name and value can go into a Cookie header as they are.
	 *
	 * @param mixed $cookies What the filter returned.
	 *
	 * @return array<string, string> Cookie names and values.
	 */
	private static function safe_cookies( $cookies ): array {
		if ( ! is_array( $cookies ) ) {
			return array();
		}

		$safe = array();
		foreach ( $cookies as $name => $value ) {
			if ( is_string( $name ) && is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,64}$/D', $name ) && 1 === preg_match( '/^[A-Za-z0-9!#$%&\'()*+.\/:<=>?@\[\]^_`{|}~-]{1,512}$/D', $value ) ) {
				$safe[ $name ] = $value;
			}
		}

		return $safe;
	}
}
