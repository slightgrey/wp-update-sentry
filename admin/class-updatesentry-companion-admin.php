<?php
/**
 * Admin side: settings page under Settings → UpdateSentry and its form actions.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Admin controller.
 */
class UpdateSentry_Companion_Admin {

	/**
	 * Settings page slug.
	 */
	public const PAGE = 'updatesentry-companion';

	/**
	 * Form action: create a new pairing code.
	 */
	public const ACTION_GENERATE = 'updatesentry_companion_generate_code';

	/**
	 * Form action: revoke the secret and create a new pairing code.
	 */
	public const ACTION_ROTATE = 'updatesentry_companion_rotate_secret';

	/**
	 * Form action: disconnect the app.
	 */
	public const ACTION_UNPAIR = 'updatesentry_companion_unpair';

	/**
	 * Form action: close the open clone session.
	 */
	public const ACTION_CLOSE_SESSION = 'updatesentry_companion_close_session';

	/**
	 * Form action: choose as whom the app logs in, or turn that off.
	 */
	public const ACTION_LOGIN = 'updatesentry_companion_login_user';

	/**
	 * Form action: end all preview links.
	 */
	public const ACTION_END_PREVIEWS = 'updatesentry_companion_end_previews';

	/**
	 * Audit entries per page.
	 */
	private const PER_PAGE = 20;

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Clone session store.
	 *
	 * @var UpdateSentry_Companion_Clone_Session
	 */
	private UpdateSentry_Companion_Clone_Session $sessions;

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
	 * Page renderer.
	 *
	 * @var UpdateSentry_Companion_Settings_View
	 */
	private UpdateSentry_Companion_Settings_View $view;

	/**
	 * Plugin version, used to bust asset caches.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Hook suffix of the settings page, set once the page is registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Sets up the controller.
	 *
	 * @param UpdateSentry_Companion_Pairing       $pairing  Pairing store.
	 * @param UpdateSentry_Companion_Clone_Session $sessions Clone session store.
	 * @param UpdateSentry_Companion_Live_Login    $login    Login from the app.
	 * @param UpdateSentry_Companion_Previews      $previews Preview links.
	 * @param UpdateSentry_Companion_Settings_View $view     Page renderer.
	 * @param string                               $version  Plugin version.
	 */
	public function __construct( UpdateSentry_Companion_Pairing $pairing, UpdateSentry_Companion_Clone_Session $sessions, UpdateSentry_Companion_Live_Login $login, UpdateSentry_Companion_Previews $previews, UpdateSentry_Companion_Settings_View $view, string $version ) {
		$this->pairing  = $pairing;
		$this->sessions = $sessions;
		$this->login    = $login;
		$this->previews = $previews;
		$this->view     = $view;
		$this->version  = $version;
	}

	/**
	 * Returns the settings page URL.
	 *
	 * @param array<string, string|int> $args Extra query arguments.
	 *
	 * @return string URL.
	 */
	public static function page_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Adds the settings page under Settings.
	 *
	 * @return void
	 */
	public function register_page(): void {
		$suffix = add_options_page(
			__( 'WP Update Sentry', 'updatesentry-companion' ),
			__( 'UpdateSentry', 'updatesentry-companion' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);

		$this->hook_suffix = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Adds a "Settings" link to the plugin's row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing action links.
	 *
	 * @return array<int|string, string> Links with the settings link first.
	 */
	public function add_action_link( array $links ): array {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::page_url() ),
			esc_html__( 'Settings', 'updatesentry-companion' )
		);

		array_unshift( $links, $settings );

		return $links;
	}

	/**
	 * Loads the page's CSS and JS, only on the settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$base = plugin_dir_url( UPDATESENTRY_COMPANION_FILE ) . 'admin/';
		$css  = 'css/updatesentry-companion-admin.css';
		$js   = 'js/updatesentry-companion-admin.js';

		wp_enqueue_style( 'updatesentry-companion-admin', $base . $css, array(), $this->asset_version( $css ) );
		wp_enqueue_script( 'updatesentry-companion-admin', $base . $js, array(), $this->asset_version( $js ), true );
	}

	/**
	 * Builds an asset version that changes whenever the file changes, so browsers never keep a stale copy.
	 *
	 * @param string $relative Path below the admin folder.
	 *
	 * @return string Plugin version plus the file's modification time.
	 */
	private function asset_version( string $relative ): string {
		$mtime = @filemtime( __DIR__ . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file just falls back to the plugin version.

		return false === $mtime ? $this->version : $this->version . '.' . $mtime;
	}

	/**
	 * Shows a "not paired yet" notice on the Plugins screen.
	 *
	 * @return void
	 */
	public function show_unpaired_notice(): void {
		$screen = get_current_screen();

		if ( null === $screen || 'plugins' !== $screen->id ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) || $this->pairing->is_paired() ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'WP Update Sentry is not paired with the app yet.', 'updatesentry-companion' ),
			esc_url( self::page_url() ),
			esc_html__( 'Get the pairing code', 'updatesentry-companion' )
		);
	}

	/**
	 * Renders the settings page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->view->render( $this->current_notice(), $this->current_page_number(), self::PER_PAGE );
	}

	/**
	 * Handles "Generate new code".
	 *
	 * @return void
	 */
	public function handle_generate_code(): void {
		$this->guard_action( self::ACTION_GENERATE, true );

		if ( $this->pairing->is_paired() || ! $this->pairing->https_ok() ) {
			$this->redirect_with_notice( 'not_allowed' );
		}

		$this->pairing->generate_code();
		$this->redirect_with_notice( 'code_generated' );
	}

	/**
	 * Handles "Rotate secret".
	 *
	 * @return void
	 */
	public function handle_rotate_secret(): void {
		$this->guard_action( self::ACTION_ROTATE, true );

		if ( ! $this->pairing->is_paired() ) {
			$this->redirect_with_notice( 'not_allowed' );
		}

		$this->pairing->rotate_secret();
		$this->redirect_with_notice( 'secret_rotated' );
	}

	/**
	 * Handles "Unpair".
	 *
	 * @return void
	 */
	public function handle_unpair(): void {
		$this->guard_action( self::ACTION_UNPAIR );

		$this->pairing->unpair();
		$this->redirect_with_notice( 'unpaired' );
	}

	/**
	 * Handles "Close session".
	 *
	 * @return void
	 */
	public function handle_close_session(): void {
		$this->guard_action( self::ACTION_CLOSE_SESSION );

		$this->sessions->close_any( 'closed_in_admin' );
		$this->redirect_with_notice( 'session_closed' );
	}

	/**
	 * Handles the choice of the user the app logs in as.
	 *
	 * @return void
	 */
	public function handle_login_user(): void {
		$this->guard_action( self::ACTION_LOGIN, true );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by guard_action().
		$user = isset( $_POST['us_login_user'] ) && is_string( $_POST['us_login_user'] ) ? absint( wp_unslash( $_POST['us_login_user'] ) ) : 0;
		if ( ! $this->pairing->is_paired() || ! $this->login->choose( $user ) ) {
			$this->redirect_with_notice( 'not_allowed' );
		}
		$this->login->skip_two_factor( isset( $_POST['us_login_skip_2fa'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by guard_action().

		$this->redirect_with_notice( $user > 0 ? 'login_on' : 'login_off' );
	}

	/**
	 * Handles "End preview links".
	 *
	 * @return void
	 */
	public function handle_end_previews(): void {
		$this->guard_action( self::ACTION_END_PREVIEWS );

		$this->previews->end();
		$this->redirect_with_notice( 'previews_ended' );
	}

	/**
	 * Stops the request unless the user may manage options and the nonce for the action is valid.
	 *
	 * @param string $action   Form action, also the nonce action.
	 * @param bool   $may_pair Whether the action gives an app access, which takes an administrator.
	 *
	 * @return void
	 */
	private function guard_action( string $action, bool $may_pair = false ): void {
		if ( ! current_user_can( 'manage_options' ) || ( $may_pair && ! UpdateSentry_Companion_Pairing::user_may_pair() ) ) {
			wp_die( esc_html__( 'You are not allowed to change the UpdateSentry pairing.', 'updatesentry-companion' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( $action );
	}

	/**
	 * Redirects back to the settings page with a notice key and ends the request.
	 *
	 * @param string $notice Notice key understood by the view.
	 *
	 * @return void
	 */
	private function redirect_with_notice( string $notice ): void {
		wp_safe_redirect( self::page_url( array( 'us_notice' => $notice ) ) );
		exit;
	}

	/**
	 * Returns the notice key from the query string.
	 *
	 * @return string Notice key, or an empty string.
	 */
	private function current_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; the view maps known keys to fixed messages.
		return isset( $_GET['us_notice'] ) ? sanitize_key( wp_unslash( $_GET['us_notice'] ) ) : '';
	}

	/**
	 * Returns the audit log page number from the query string.
	 *
	 * @return int Page number, at least 1.
	 */
	private function current_page_number(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$page = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;

		return max( 1, $page );
	}
}
