<?php
/**
 * Logs the app's user in to wp-admin with a link that works once.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Off until an administrator turns it on and chooses as whom the app logs in. The app asks for a link with a signed
 * request; the site keeps only its hash.
 */
class UpdateSentry_Companion_Live_Login {

	/**
	 * Option holding the chosen user's number. Missing: it is off.
	 */
	public const OPTION_USER = 'updatesentry_companion_login_user';

	/**
	 * Option that says that a login from the app skips the second step of two-factor plugins. Missing: it doesn't.
	 */
	public const OPTION_SKIP_2FA = 'updatesentry_companion_login_skip_2fa';

	/**
	 * Option holding the open link: `hash` and `expires`.
	 */
	public const OPTION_LINK = 'updatesentry_companion_login_link';

	/**
	 * Action of admin-post.php that takes the link. Pages below wp-admin aren't cached, and plugins that hide the login
	 * page leave this one alone.
	 */
	public const ACTION = 'updatesentry_companion_login';

	/**
	 * Lifetime of a link in seconds.
	 */
	public const TTL = 60;

	/**
	 * Refused links that are logged in an hour at most: anyone can try one.
	 */
	private const MAX_REFUSED = 20;

	/**
	 * Transient that counts them.
	 */
	private const REFUSED_TRANSIENT = 'updatesentry_companion_login_refused';

	/**
	 * Pairing store.
	 *
	 * @var UpdateSentry_Companion_Pairing
	 */
	private UpdateSentry_Companion_Pairing $pairing;

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the login.
	 *
	 * @param UpdateSentry_Companion_Pairing   $pairing Pairing store.
	 * @param UpdateSentry_Companion_Audit_Log $audit   Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Pairing $pairing, UpdateSentry_Companion_Audit_Log $audit ) {
		$this->pairing = $pairing;
		$this->audit   = $audit;
	}

	/**
	 * Returns the number of the chosen user.
	 *
	 * @return int Number, 0 while it is off.
	 */
	public static function chosen(): int {
		return (int) get_option( self::OPTION_USER, 0 );
	}

	/**
	 * Returns the user the app logs in as, if that is still possible.
	 *
	 * @return WP_User|null User, or null when it is off, or the user is gone or no administrator any more.
	 */
	public static function user(): ?WP_User {
		$user = self::chosen() > 0 ? get_userdata( self::chosen() ) : false;

		return false !== $user && user_can( $user, 'manage_options' ) ? $user : null;
	}

	/**
	 * Says whether a login from the app skips the second step of two-factor plugins.
	 *
	 * @return bool True when an administrator allowed that.
	 */
	public static function skips_two_factor(): bool {
		return '1' === get_option( self::OPTION_SKIP_2FA, '' );
	}

	/**
	 * Sets whether a login from the app skips the second step of two-factor plugins. Only while it is on for a user.
	 *
	 * @param bool $skip Skip it.
	 *
	 * @return void
	 */
	public function skip_two_factor( bool $skip ): void {
		$skip = $skip && self::chosen() > 0;
		if ( self::skips_two_factor() === $skip ) {
			return;
		}
		if ( $skip ) {
			update_option( self::OPTION_SKIP_2FA, '1', false );
		} else {
			delete_option( self::OPTION_SKIP_2FA );
		}
		$this->audit->log( $skip ? 'login_2fa_skipped' : 'login_2fa_asked' );
	}

	/**
	 * Turns it on for a user, or off. An open link ends.
	 *
	 * @param int $user_id User, 0 for off.
	 *
	 * @return bool False when that user is no administrator.
	 */
	public function choose( int $user_id ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( $user_id > 0 && ( false === $user || ! user_can( $user, 'manage_options' ) ) ) {
			return false;
		}
		delete_option( self::OPTION_LINK );
		if ( self::chosen() === $user_id ) {
			return true;
		}
		if ( false !== $user ) {
			update_option( self::OPTION_USER, $user_id, false );
			$this->audit->log( 'login_enabled', array( 'as' => $user->user_login ) );
		} else {
			delete_option( self::OPTION_USER );
			delete_option( self::OPTION_SKIP_2FA );
			$this->audit->log( 'login_disabled' );
		}

		return true;
	}

	/**
	 * Turns it off when the app loses its access: whoever pairs next has to be allowed again.
	 *
	 * @return void
	 */
	public function forget(): void {
		$this->choose( 0 );
	}

	/**
	 * Makes a link. It replaces the one before.
	 *
	 * @return array{url: string, expires: int}|WP_Error Link, or why there is none.
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	public function link() {
		if ( 0 === self::chosen() ) {
			return new WP_Error( 'updatesentry_login_off', __( 'One-click login is off. Turn it on in this site\'s Settings → UpdateSentry.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}
		if ( null === self::user() ) {
			return new WP_Error( 'updatesentry_login_user', __( 'The user chosen for one-click login is no administrator any more. Choose another one in this site\'s Settings → UpdateSentry.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}
		if ( ! $this->pairing->https_ok() ) {
			return new WP_Error( 'updatesentry_login_https', __( 'One-click login needs HTTPS.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		$token   = bin2hex( random_bytes( 32 ) );
		$expires = time() + self::TTL;
		update_option(
			self::OPTION_LINK,
			array(
				'hash'    => hash( 'sha256', $token ),
				'expires' => $expires,
			),
			false
		);

		return array(
			'url'     => add_query_arg(
				array(
					'action' => self::ACTION,
					'token'  => $token,
				),
				admin_url( 'admin-post.php' )
			),
			'expires' => $expires,
		);
	}

	/**
	 * Takes a link: logs in and goes to the dashboard. A link that doesn't work says nothing about why.
	 *
	 * @return void
	 */
	public function handle(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The token is the proof; whoever comes here isn't logged in.
		$token = isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';
		$user  = $this->claim( $token );
		if ( null === $user ) {
			$this->log_refused();
			wp_die( esc_html__( 'This login link has expired. Open wp-admin from the app again.', 'updatesentry-companion' ), '', array( 'response' => 403 ) );
		}

		$is_new = get_current_user_id() !== $user->ID;
		wp_set_current_user( $user->ID );
		$this->audit->log( 'login_used' );
		if ( $is_new ) {
			wp_set_auth_cookie( $user->ID, false );
			if ( self::skips_two_factor() ) {
				/**
				 * Fires instead of wp_login, where two-factor plugins interrupt a login. For plugins that log them.
				 *
				 * @param WP_User $user User who was logged in.
				 */
				do_action( 'updatesentry_companion_live_login', $user );
			} else {
				// Plugins that ask for a second step at this point still do.
				do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
			}
		}

		wp_safe_redirect( admin_url() );
		exit;
	}

	/**
	 * Uses a link up. Of two requests with the same one, only the one whose delete removed the option gets the user. A
	 * wrong link leaves the open one as it is.
	 *
	 * @param string $token Token of the link.
	 *
	 * @return WP_User|null User to log in, or null when the link doesn't work.
	 */
	private function claim( string $token ): ?WP_User {
		$link = get_option( self::OPTION_LINK );
		if ( ! is_array( $link ) || ! isset( $link['hash'], $link['expires'] ) || ! hash_equals( (string) $link['hash'], hash( 'sha256', $token ) ) ) {
			return null;
		}
		if ( ! delete_option( self::OPTION_LINK ) || (int) $link['expires'] <= time() ) {
			return null;
		}

		return $this->pairing->is_paired() && $this->pairing->request_is_secure() ? self::user() : null;
	}

	/**
	 * Logs a refused link, unless there were too many.
	 *
	 * @return void
	 */
	private function log_refused(): void {
		$count = (int) get_transient( self::REFUSED_TRANSIENT );
		if ( $count >= self::MAX_REFUSED ) {
			return;
		}
		set_transient( self::REFUSED_TRANSIENT, $count + 1, HOUR_IN_SECONDS );
		$this->audit->log( 'login_refused' );
	}
}
