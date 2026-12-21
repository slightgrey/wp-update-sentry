<?php
/**
 * REST routes: POST /pages/list, /pages/read, /pages/check, /pages/media, /pages/install and /pages/plugin.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Takes single pages from the app's clone to the live site. The app asks both with the same routes: it lists pages on
 * both sides, reads them in the clone, and checks and saves them on the live site. The deploy around that is the one
 * of updates: `/backup` with `pages` starts it, `/update/prepare` brings the files, `/rollback` takes the pages back,
 * `/cleanup` ends it.
 *
 * @phpstan-import-type Parts from UpdateSentry_Companion_Page_Parts
 */
class UpdateSentry_Companion_REST_Pages_Controller extends UpdateSentry_Companion_REST_Controller {

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Auth      $auth  Request verifier.
	 * @param UpdateSentry_Companion_Audit_Log $audit Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Auth $auth, UpdateSentry_Companion_Audit_Log $audit ) {
		parent::__construct( $auth );
		$this->audit = $audit;
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$number = array(
			'type'     => 'integer',
			'minimum'  => 0,
			'required' => true,
		);
		$ids    = array(
			'description' => __( 'Numbers of pages.', 'updatesentry-companion' ),
			'type'        => 'array',
			'items'       => array( 'type' => 'integer' ),
			'maxItems'    => UpdateSentry_Companion_Page_Package::MAX_PAGES,
			'required'    => true,
		);
		$run_id = array(
			'description' => __( 'Run id of the deploy.', 'updatesentry-companion' ),
			'type'        => 'string',
			'pattern'     => UpdateSentry_Companion_Backup_Store::RUN_ID_PATTERN,
			'required'    => true,
		);
		$sha256 = array(
			'description' => __( 'SHA-256 of the file that was sent before.', 'updatesentry-companion' ),
			'type'        => 'string',
			'pattern'     => UpdateSentry_Companion_Backup_Store::SHA256_PATTERN,
			'required'    => true,
		);
		$text   = array(
			'type'    => 'string',
			'default' => '',
		);

		$routes = array(
			'list'    => array(
				'after'     => array(
					'description' => __( 'Number of the last page of the answer before.', 'updatesentry-companion' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'default'     => 0,
				),
				'templates' => array(
					'description' => __( 'Whether to list Elementor’s templates too.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
				'thrive'    => array(
					'description' => __( 'Whether to list Thrive Architect’s popups, symbols and forms too.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
			),
			'read'    => array(
				'ids'   => $ids,
				'since' => array( 'description' => __( 'Highest number both sites have in common.', 'updatesentry-companion' ) ) + $number,
			),
			'check'   => array(
				'ids'       => $ids,
				'media'     => array(
					'description' => __( 'Numbers of files of earlier deploys.', 'updatesentry-companion' ),
					'type'        => 'array',
					'items'       => array( 'type' => 'integer' ),
					'maxItems'    => 5000,
					'default'     => array(),
				),
				'parts'     => array(
					'description' => __( 'What the pages use.', 'updatesentry-companion' ),
					'type'        => 'object',
					'default'     => array(),
				),
				'addresses' => array(
					'description' => __( 'Addresses (slugs) of new pages.', 'updatesentry-companion' ),
					'type'        => 'array',
					'maxItems'    => UpdateSentry_Companion_Page_Package::MAX_PAGES,
					'default'     => array(),
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'     => $number,
							'type'   => array(
								'type'     => 'string',
								'enum'     => UpdateSentry_Companion_Pages::TYPES,
								'required' => true,
							),
							'slug'   => array(
								'type'     => 'string',
								'required' => true,
							),
							'parent' => $number,
						),
					),
				),
			),
			'media'   => array(
				'run_id'      => $run_id,
				'id'          => array( 'description' => __( 'Number of the file in the clone.', 'updatesentry-companion' ) ) + $number,
				'sha256'      => $sha256,
				'file'        => array(
					'description' => __( 'Path in the clone, below the uploads folder.', 'updatesentry-companion' ),
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 1000,
					'required'    => true,
				),
				'title'       => $text,
				'caption'     => $text,
				'description' => $text,
				'alt'         => $text,
				'keep_id'     => array(
					'description' => __( 'Whether to use the same number, if it is free.', 'updatesentry-companion' ),
					'type'        => 'boolean',
					'default'     => false,
				),
			),
			'install' => array(
				'run_id' => $run_id,
				'sha256' => $sha256,
			),
			'plugin'  => array(),
		);
		foreach ( $routes as $name => $args ) {
			register_rest_route(
				$this->namespace,
				'/pages/' . $name,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $name . '_pages' ),
					'permission_callback' => array( $this, 'authorize' ),
					'args'                => $args,
				)
			);
		}
	}

	/**
	 * Lists all pages with their fingerprints.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Pages; the app asks again with `next` until that is 0.
	 */
	public function list_pages( WP_REST_Request $request ): WP_REST_Response {
		wp_raise_memory_limit( 'admin' );
		$templates = (bool) $request->get_param( 'templates' );

		return $this->no_store(
			self::site() + array( 'templates' => $templates ) + UpdateSentry_Companion_Pages::overview( (int) $request->get_param( 'after' ), $templates, (bool) $request->get_param( 'thrive' ), new UpdateSentry_Companion_Time_Budget() )
		);
	}

	/**
	 * Returns this plugin's own files: a clone that was made before an update of the plugin gets them from here, so it
	 * doesn't have to be copied again.
	 *
	 * @return WP_REST_Response `version`, and `files` by their path in the plugin's folder, as Base64.
	 */
	public function plugin_pages(): WP_REST_Response {
		$files = array();
		foreach ( array( '*.php', 'readme.txt', 'includes/*', 'includes/*/*', 'admin/*', 'admin/*/*', 'languages/*' ) as $pattern ) {
			$found = glob( UPDATESENTRY_COMPANION_DIR . $pattern );
			foreach ( false === $found ? array() : $found as $file ) {
				if ( is_file( $file ) ) {
					$files[ substr( $file, strlen( UPDATESENTRY_COMPANION_DIR ) ) ] = base64_encode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Local files, as JSON.
				}
			}
		}

		return $this->no_store(
			array(
				'version' => UPDATESENTRY_COMPANION_VERSION,
				'files'   => $files,
			)
		);
	}

	/**
	 * Returns what the app has to know about this site.
	 *
	 * @return array<string, mixed> `version` of the fingerprints, `compatible`: older versions with the same fingerprints
	 *                              here, `max_id`, `home`, `uploads` and `builders`; `thrive`: this version knows how
	 *                              Thrive Architect stores pages.
	 */
	private static function site(): array {
		return array(
			'version'    => UpdateSentry_Companion_Pages::VERSION,
			'compatible' => UpdateSentry_Companion_Pages::compatible(),
			'max_id'     => UpdateSentry_Companion_Pages::max_id(),
			'home'       => home_url(),
			'uploads'    => wp_upload_dir( null, false )['baseurl'],
			'builders'   => (object) UpdateSentry_Companion_Page_Parts::builders(),
			'thrive'     => true,
		);
	}

	/**
	 * Reads pages with everything that is needed to make them somewhere else.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Pages.
	 */
	public function read_pages( WP_REST_Request $request ): WP_REST_Response {
		UpdateSentry_Companion_Installer::load_admin_includes();
		UpdateSentry_Companion_Installer::prepare_request();
		$source = new UpdateSentry_Companion_Page_Source( (int) $request->get_param( 'since' ) );

		ob_start(); // Plugins may print notices when their widgets load.
		$pages = $source->read( self::numbers( $request, 'ids' ) );
		ob_end_clean();

		return $this->no_store( self::site() + array( 'pages' => $pages ) );
	}

	/**
	 * Compares what pages need with this site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response `pages` as they are here, `media` that is still here, `missing` parts, `menus` as people see them, and addresses
	 *                          that are `taken`, with the one a page would get.
	 */
	public function check_pages( WP_REST_Request $request ): WP_REST_Response {
		UpdateSentry_Companion_Installer::load_admin_includes();
		UpdateSentry_Companion_Installer::prepare_request();
		require_once ABSPATH . 'wp-admin/includes/post.php';

		ob_start();
		$pages = array();
		foreach ( UpdateSentry_Companion_Pages::load( self::numbers( $request, 'ids' ) ) as $page ) {
			if ( 'trash' !== $page['post']['post_status'] ) {
				$editor  = self::edited_by( $page['id'] );
				$pages[] = UpdateSentry_Companion_Pages::info( $page ) + array( 'editing' => $editor );
			}
		}
		$parts   = self::parts( (array) $request->get_param( 'parts' ) );
		$missing = UpdateSentry_Companion_Page_Parts::missing( $parts );
		$menus   = array();
		foreach ( $parts['menus'] as $slug ) {
			$term = UpdateSentry_Companion_Page_Menus::find( $slug );
			if ( null !== $term ) {
				$menus[ $slug ] = UpdateSentry_Companion_Page_Menus::outline( UpdateSentry_Companion_Page_Menus::read( $term ) );
			}
		}
		$media = array_values(
			array_filter(
				self::numbers( $request, 'media' ),
				static function ( int $id ): bool {
					return 'attachment' === get_post_type( $id );
				}
			)
		);
		$taken = array();
		foreach ( (array) $request->get_param( 'addresses' ) as $page ) {
			$slug = wp_unique_post_slug( (string) $page['slug'], 0, 'publish', (string) $page['type'], (int) $page['parent'] );
			if ( '' !== $page['slug'] && $slug !== $page['slug'] ) {
				$taken[] = array(
					'id'   => (int) $page['id'],
					'slug' => $slug,
				);
			}
		}
		ob_end_clean();

		$missing['terms'] = (object) $missing['terms'];

		return $this->no_store(
			self::site() + array(
				'pages'   => $pages,
				'media'   => $media,
				'missing' => $missing,
				'taken'   => $taken,
				'menus'   => (object) $menus,
			)
		);
	}

	/**
	 * Tells who has a page open in an editor now.
	 *
	 * @param int $id Page.
	 *
	 * @return string Name, empty for nobody.
	 */
	private static function edited_by( int $id ): string {
		$lock = explode( ':', (string) get_post_meta( $id, '_edit_lock', true ) );
		if ( (int) $lock[0] < time() - 150 ) { // As long as WordPress itself respects it.
			return '';
		}
		$user = get_userdata( (int) ( $lock[1] ?? 0 ) );

		return false === $user ? '' : $user->display_name;
	}

	/**
	 * Returns a list of numbers of a request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return int[] Numbers.
	 * @phpstan-return list<int>
	 */
	private static function numbers( WP_REST_Request $request, string $name ): array {
		return array_map( 'intval', array_values( (array) $request->get_param( $name ) ) );
	}

	/**
	 * Reads the parts of a request.
	 *
	 * @param array<string, mixed> $raw Parts as they came.
	 *
	 * @return array Parts, complete.
	 * @phpstan-return Parts
	 */
	private static function parts( array $raw ): array {
		$names = static function ( $values ): array {
			return array_map( 'strval', array_values( array_filter( (array) $values, 'is_scalar' ) ) );
		};

		$templates = array();
		foreach ( (array) ( $raw['templates'] ?? array() ) as $template ) {
			if ( is_array( $template ) ) {
				$templates[] = array(
					'type' => (string) ( $template['type'] ?? '' ),
					'name' => (string) ( $template['name'] ?? '' ),
				);
			}
		}
		$terms = array();
		foreach ( (array) ( $raw['terms'] ?? array() ) as $taxonomy => $slugs ) {
			$terms[ (string) $taxonomy ] = $names( $slugs );
		}

		return array(
			'widgets'   => $names( $raw['widgets'] ?? array() ),
			'elements'  => $names( $raw['elements'] ?? array() ),
			'blocks'    => $names( $raw['blocks'] ?? array() ),
			'classes'   => $names( $raw['classes'] ?? array() ),
			'variables' => $names( $raw['variables'] ?? array() ),
			'globals'   => $names( $raw['globals'] ?? array() ),
			'menus'     => $names( $raw['menus'] ?? array() ),
			'templates' => $templates,
			'terms'     => $terms,
			'uploads'   => $names( $raw['uploads'] ?? array() ),
			'files'     => $names( $raw['files'] ?? array() ),
			'landing'   => $names( $raw['landing'] ?? array() ),
		);
	}

	/**
	 * Puts one file into the media library.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The file with its number here.
	 */
	public function media_pages( WP_REST_Request $request ) {
		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$lock   = self::begin( $deploy );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		$texts = array();
		foreach ( array( 'title', 'caption', 'description', 'alt' ) as $name ) {
			$texts[ $name ] = (string) $request->get_param( $name );
		}
		ob_start();
		$file = ( new UpdateSentry_Companion_Page_Files( $deploy ) )->add( (int) $request->get_param( 'id' ), (string) $request->get_param( 'sha256' ), (string) $request->get_param( 'file' ), $texts, (bool) $request->get_param( 'keep_id' ) );
		ob_end_clean();

		return is_wp_error( $file ) ? $file : $this->no_store( $file );
	}

	/**
	 * Saves the pages of a package. A page that couldn't be saved is an answer (`ok` false with `error`), not an HTTP
	 * error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error Progress; the app repeats the request until `done`.
	 */
	public function install_pages( WP_REST_Request $request ) {
		$deploy = new UpdateSentry_Companion_Deploy( (string) $request->get_param( 'run_id' ) );
		$lock   = self::begin( $deploy );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		ob_start();
		$result = ( new UpdateSentry_Companion_Page_Changes( $deploy ) )->install( (string) $request->get_param( 'sha256' ), new UpdateSentry_Companion_Time_Budget() );
		ob_end_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['done'] ) {
			$this->audit->log(
				'pages_installed',
				array(
					'pages' => count( $result['pages'] ),
					'first' => $result['pages'][0]['title'] ?? '',
					'ok'    => $result['ok'],
				),
				(string) $request->get_param( 'run_id' )
			);
		}

		return $this->no_store( $result );
	}

	/**
	 * Gets the request ready for a step of the running deploy, alone.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 *
	 * @return resource|WP_Error Lock to keep, or why the step isn't possible.
	 */
	private static function begin( UpdateSentry_Companion_Deploy $deploy ) {
		$state = $deploy->state();
		if ( null === $state || ! isset( $state['pages'] ) ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}
		$error = UpdateSentry_Companion_REST_Update_Controller::not_possible( $deploy );
		if ( null !== $error ) {
			return $error;
		}
		UpdateSentry_Companion_Installer::load_admin_includes();
		UpdateSentry_Companion_Installer::prepare_request();

		return UpdateSentry_Recovery::lock( UpdateSentry_Companion_Deploy::root(), 5.0 ) ?? UpdateSentry_Companion_REST_Deploy_Controller::busy();
	}
}
