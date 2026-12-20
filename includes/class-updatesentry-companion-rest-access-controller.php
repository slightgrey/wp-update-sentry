<?php
/**
 * REST routes: POST /login/link, /previews/make and /previews/end.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Makes links for the browser: one that logs the app's user in, and those that show drafts to people without a login. The
 * two share nothing but this file: a preview link never logs anyone in.
 */
class UpdateSentry_Companion_REST_Access_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Login from the app.
	 *
	 * @var UpdateSentry_Companion_Live_Login
	 */
	private UpdateSentry_Companion_Live_Login $login;

	/**
	 * Preview links.
	 *
	 * @var UpdateSentry_Companion_Previews
	 */
	private UpdateSentry_Companion_Previews $previews;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth       $auth     Request verifier.
	 * @param UpdateSentry_Companion_Live_Login $login    Login from the app.
	 * @param UpdateSentry_Companion_Previews   $previews Preview links.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Live_Login $login, UpdateSentry_Companion_Previews $previews ) {
		parent::__construct( $auth );
		$this->login    = $login;
		$this->previews = $previews;
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$run_id = array(
			'description' => __( 'Run id of the deploy.', 'updatesentry-companion' ),
			'type'        => 'string',
			'pattern'     => UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN,
			'required'    => true,
		);
		$ids    = array(
			'description' => __( 'Numbers of pages.', 'updatesentry-companion' ),
			'type'        => 'array',
			'items'       => array( 'type' => 'integer' ),
			'minItems'    => 1,
			'maxItems'    => UpdateSentry_Companion_Page_Package::MAX_PAGES,
			'required'    => true,
		);

		$this->add_route( '/login/link', 'make_login', array() );
		$this->add_route(
			'/previews/make',
			'make_previews',
			array(
				'run_id' => $run_id,
				'ids'    => $ids,
			)
		);
		$this->add_route( '/previews/end', 'end_previews', array( 'run_id' => $run_id ) );
	}

	/**
	 * Registers one route.
	 *
	 * @param string                              $route  Route.
	 * @param string                              $method Method of this class that answers.
	 * @param array<string, array<string, mixed>> $args   Parameters.
	 *
	 * @return void
	 */
	private function add_route( string $route, string $method, array $args ): void {
		register_rest_route(
			$this->namespace,
			$route,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, $method ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Makes a link that logs in once.
	 *
	 * @return WP_REST_Response|WP_Error `url` and `expires`.
	 */
	public function make_login() {
		$link = $this->login->link();

		return is_wp_error( $link ) ? $link : $this->no_store( $link );
	}

	/**
	 * Makes the preview links of a deploy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error `secret`, `param`, `expires` and `pages`.
	 */
	public function make_previews( WP_REST_Request $request ) {
		$made = $this->previews->make( (string) $request->get_param( 'run_id' ), array_map( 'intval', (array) $request->get_param( 'ids' ) ) );

		return is_wp_error( $made ) ? $made : $this->no_store( $made );
	}

	/**
	 * Ends the preview links of a deploy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response `ended`, also when there were none.
	 */
	public function end_previews( WP_REST_Request $request ): WP_REST_Response {
		$this->previews->end( (string) $request->get_param( 'run_id' ) );

		return $this->no_store( array( 'ended' => true ) );
	}
}
