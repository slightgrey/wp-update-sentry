<?php
/**
 * Core plugin class: loads dependencies and wires components to WordPress hooks.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Plugin core.
 */
class UpdateSentry_Companion {

	/**
	 * Option that stores the installed plugin version.
	 */
	public const OPTION_VERSION = 'updatesentry_companion_version';

	/**
	 * Plugin slug, also the text domain.
	 */
	public const SLUG = 'updatesentry-companion';

	/**
	 * REST namespace of every companion route.
	 */
	public const REST_NAMESPACE = 'updatesentry/v1';

	/**
	 * Hook registry.
	 *
	 * @var UpdateSentry_Companion_Loader
	 */
	protected UpdateSentry_Companion_Loader $loader;

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	protected string $version;

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	protected UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	protected UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Clone session store.
	 *
	 * @var UpdateSentry_Companion_Clone_Session
	 */
	protected UpdateSentry_Companion_Clone_Session $sessions;

	/**
	 * Login to wp-admin from the app.
	 *
	 * @var UpdateSentry_Companion_Live_Login
	 */
	protected UpdateSentry_Companion_Live_Login $login;

	/**
	 * Preview links of drafts.
	 *
	 * @var UpdateSentry_Companion_Previews
	 */
	protected UpdateSentry_Companion_Previews $previews;

	/**
	 * Loads dependencies and queues the plugin's hooks.
	 */
	public function __construct() {
		$this->version = UPDATESENTRY_COMPANION_VERSION;
		$this->load_dependencies();
		$this->loader   = new UpdateSentry_Companion_Loader();
		$this->audit    = new UpdateSentry_Companion_Audit_Log();
		$this->pairing  = new UpdateSentry_Companion_Pairing( $this->audit );
		$this->sessions = new UpdateSentry_Companion_Clone_Session( $this->audit );
		$this->login    = new UpdateSentry_Companion_Live_Login( $this->pairing, $this->audit );
		$this->previews = new UpdateSentry_Companion_Previews( $this->audit );
		$this->set_locale();
		$this->define_schema_hooks();
		$this->define_session_hooks();
		$this->define_deploy_hooks();
		$this->define_access_hooks();
		$this->define_update_hooks();
		$this->define_rest_hooks();
		$this->define_admin_hooks();
	}

	/**
	 * Registers all queued hooks with WordPress.
	 *
	 * @return void
	 */
	public function run(): void {
		$this->loader->run();
	}

	/**
	 * Returns the hook registry.
	 *
	 * @return UpdateSentry_Companion_Loader The loader.
	 */
	public function get_loader(): UpdateSentry_Companion_Loader {
		return $this->loader;
	}

	/**
	 * Returns the plugin version.
	 *
	 * @return string The version.
	 */
	public function get_version(): string {
		return $this->version;
	}

	/**
	 * Requires the class files the core needs.
	 *
	 * @return void
	 */
	private function load_dependencies(): void {
		$dir = UPDATESENTRY_COMPANION_DIR;

		require_once $dir . 'includes/class-updatesentry-companion-loader.php';
		require_once $dir . 'includes/class-updatesentry-companion-i18n.php';
		require_once $dir . 'includes/class-updatesentry-companion-schema.php';
		require_once $dir . 'includes/class-updatesentry-companion-audit-log.php';
		require_once $dir . 'includes/class-updatesentry-companion-pairing.php';
		require_once $dir . 'includes/class-updatesentry-companion-auth.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-guard.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-pair-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-ping-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-time-budget.php';
		require_once $dir . 'includes/class-updatesentry-companion-site-status.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-status-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-clone-session.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-session-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-export-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-updates.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-updates-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-path-rules.php';
		require_once $dir . 'includes/class-updatesentry-companion-hash-cache.php';
		require_once $dir . 'includes/class-updatesentry-companion-manifest.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-manifest-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-stream-response.php';
		require_once $dir . 'includes/class-updatesentry-companion-db-catalog.php';
		require_once $dir . 'includes/class-updatesentry-companion-db-export.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-export-db-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-file-export.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-export-files-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-backup-store.php';
		require_once $dir . 'includes/recovery/class-updatesentry-recovery.php';
		require_once $dir . 'includes/class-updatesentry-companion-deploy.php';
		require_once $dir . 'includes/class-updatesentry-companion-installer.php';
		require_once $dir . 'includes/class-updatesentry-companion-backup.php';
		require_once $dir . 'includes/class-updatesentry-companion-package-prepare.php';
		require_once $dir . 'includes/class-updatesentry-companion-checkout-pause.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-deploy-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-update-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-code-changes.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-files-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-pages.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-thrive.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-links.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-menus.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-references.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-parts.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-source.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-package.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-writer.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-files.php';
		require_once $dir . 'includes/class-updatesentry-companion-page-changes.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-pages-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-live-login.php';
		require_once $dir . 'includes/class-updatesentry-companion-previews.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-access-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-fixes.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-fix-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-package-export.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-export-package-controller.php';
		require_once $dir . 'includes/class-updatesentry-companion-self-update.php';
		require_once $dir . 'includes/class-updatesentry-companion-rest-app-controller.php';
		require_once $dir . 'admin/class-updatesentry-companion-admin.php';
		require_once $dir . 'admin/class-updatesentry-companion-settings-view.php';
	}

	/**
	 * Queues the schema upgrade check, which creates missing tables after a plugin update.
	 *
	 * @return void
	 */
	private function define_schema_hooks(): void {
		$schema = new UpdateSentry_Companion_Schema();
		$this->loader->add_action( 'plugins_loaded', $schema, 'maybe_upgrade' );
	}

	/**
	 * Closes the clone session when the app is unpaired or the plugin deactivated.
	 *
	 * @return void
	 */
	private function define_session_hooks(): void {
		$this->loader->add_action( 'updatesentry_companion_unpaired', $this->sessions, 'close_on_unpair' );
		$this->loader->add_action( 'updatesentry_companion_deactivate', $this->sessions, 'close_on_deactivate' );
	}

	/**
	 * Ends a running deploy when the app is unpaired or the plugin deactivated, deletes old backups,
	 * and closes the checkout when a deploy asks for it.
	 *
	 * @return void
	 */
	private function define_deploy_hooks(): void {
		add_action( 'updatesentry_companion_unpaired', array( UpdateSentry_Companion_Deploy::class, 'abandon' ), 10, 0 );
		add_action( 'updatesentry_companion_deactivate', array( UpdateSentry_Companion_Deploy::class, 'abandon' ), 10, 0 );
		add_filter( 'add_post_metadata', array( UpdateSentry_Companion_Page_Thrive::class, 'skip_empty_fonts' ), 10, 4 );
		add_action( UpdateSentry_Companion_Deploy::PRUNE_HOOK, array( UpdateSentry_Companion_Deploy::class, 'prune_by_cron' ) );
		$this->loader->add_action( 'plugins_loaded', new UpdateSentry_Companion_Checkout_Pause(), 'init' );
	}

	/**
	 * Takes login and preview links, and ends them when the app is unpaired.
	 *
	 * @return void
	 */
	private function define_access_hooks(): void {
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Live_Login::ACTION, $this->login, 'handle' );
		$this->loader->add_action( 'admin_post_nopriv_' . UpdateSentry_Companion_Live_Login::ACTION, $this->login, 'handle' );
		$this->loader->add_action( 'parse_request', $this->previews, 'look' );
		$this->loader->add_action( 'updatesentry_companion_unpaired', $this->login, 'forget' );
		$this->loader->add_action( 'updatesentry_companion_unpaired', $this->previews, 'end_all' );
	}

	/**
	 * Offers new versions of this plugin, but not while a deploy runs.
	 *
	 * @return void
	 */
	private function define_update_hooks(): void {
		$updates = new UpdateSentry_Companion_Self_Update();
		$this->loader->add_filter( 'update_plugins_github.com', $updates, 'find', 10, 3 );
		$this->loader->add_filter( 'plugins_api', $updates, 'details', 10, 3 );
		$this->loader->add_filter( 'auto_update_plugin', $updates, 'hold_auto_update', PHP_INT_MAX, 2 );
		$this->loader->add_filter( 'upgrader_pre_install', $updates, 'hold_update', 10, 2 );
	}

	/**
	 * Queues the REST route registration.
	 *
	 * @return void
	 */
	private function define_rest_hooks(): void {
		$auth        = new UpdateSentry_Companion_Auth( $this->pairing );
		$controllers = array(
			new UpdateSentry_Companion_REST_Pair_Controller( $this->pairing ),
			new UpdateSentry_Companion_REST_Ping_Controller( $auth ),
			new UpdateSentry_Companion_REST_Status_Controller( $auth ),
			new UpdateSentry_Companion_REST_Session_Controller( $auth, $this->sessions ),
			new UpdateSentry_Companion_REST_Updates_Controller( $auth ),
			new UpdateSentry_Companion_REST_Manifest_Controller( $auth ),
			new UpdateSentry_Companion_REST_Export_DB_Controller( $auth, $this->sessions ),
			new UpdateSentry_Companion_REST_Export_Files_Controller( $auth, $this->sessions ),
			new UpdateSentry_Companion_REST_Export_Package_Controller( $auth, $this->sessions ),
			new UpdateSentry_Companion_REST_Deploy_Controller( $auth, $this->audit ),
			new UpdateSentry_Companion_REST_Update_Controller( $auth, $this->audit ),
			new UpdateSentry_Companion_REST_Files_Controller( $auth, $this->audit ),
			new UpdateSentry_Companion_REST_Pages_Controller( $auth, $this->audit ),
			new UpdateSentry_Companion_REST_Fix_Controller( $auth, $this->audit ),
			new UpdateSentry_Companion_REST_Access_Controller( $auth, $this->login, $this->previews ),
			new UpdateSentry_Companion_REST_App_Controller( $auth, $this->pairing, new UpdateSentry_Companion_Self_Update(), $this->audit ),
		);

		foreach ( $controllers as $controller ) {
			$this->loader->add_action( 'rest_api_init', $controller, 'register_routes' );
		}

		$this->loader->add_filter( 'rest_pre_dispatch', $auth, 'remember_raw_query', 0, 3 );
		$this->loader->add_filter( 'rest_post_dispatch', $auth, 'keep_private', PHP_INT_MAX, 3 );
		$this->loader->add_filter( 'rest_authentication_errors', new UpdateSentry_Companion_REST_Guard( $auth, $this->pairing, $this->audit ), 'allow_companion_requests', PHP_INT_MAX );
		add_filter( 'rest_pre_serve_request', array( UpdateSentry_Companion_Stream_Response::class, 'serve' ), 10, 2 );
	}

	/**
	 * Queues the settings page, its assets, notices and form actions (admin requests only).
	 *
	 * @return void
	 */
	private function define_admin_hooks(): void {
		if ( ! is_admin() ) {
			return;
		}

		$view  = new UpdateSentry_Companion_Settings_View( $this->pairing, $this->audit, $this->sessions );
		$admin = new UpdateSentry_Companion_Admin( $this->pairing, $this->sessions, $this->login, $this->previews, $view, $this->version );

		$this->loader->add_action( 'admin_menu', $admin, 'register_page' );
		$this->loader->add_filter( 'plugin_action_links_' . plugin_basename( UPDATESENTRY_COMPANION_FILE ), $admin, 'add_action_link' );
		$this->loader->add_action( 'admin_enqueue_scripts', $admin, 'enqueue_assets' );
		$this->loader->add_action( 'admin_notices', $admin, 'show_unpaired_notice' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_GENERATE, $admin, 'handle_generate_code' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_ROTATE, $admin, 'handle_rotate_secret' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_UNPAIR, $admin, 'handle_unpair' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_CLOSE_SESSION, $admin, 'handle_close_session' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_LOGIN, $admin, 'handle_login_user' );
		$this->loader->add_action( 'admin_post_' . UpdateSentry_Companion_Admin::ACTION_END_PREVIEWS, $admin, 'handle_end_previews' );
	}

	/**
	 * Queues the translation loader on `init`.
	 *
	 * @return void
	 */
	private function set_locale(): void {
		$i18n = new UpdateSentry_Companion_I18n();
		$this->loader->add_action( 'init', $i18n, 'load_plugin_textdomain' );
	}
}
