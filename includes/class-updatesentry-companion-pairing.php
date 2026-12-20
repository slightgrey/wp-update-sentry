<?php
/**
 * Pairing state: the one-time pairing code, the shared secret and the paired app's details.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pairing store.
 *
 * The secret is stored as-is because HMAC verification needs the raw value.
 *
 * @phpstan-type PairingCode array{code: string, expires_at: int, attempts: int}
 * @phpstan-type PairedApp array{name: string, version: string, machine: string, paired_at: int, last_seen_at: int, last_ip: string}
 */
class UpdateSentry_Companion_Pairing {

	/**
	 * Option holding the pending pairing code.
	 */
	public const OPTION_CODE = 'updatesentry_companion_pairing_code';

	/**
	 * Option holding the shared HMAC secret, sealed with the site's keys.
	 */
	public const OPTION_SECRET = 'updatesentry_companion_secret';

	/**
	 * Option holding the paired app's details.
	 */
	public const OPTION_APP = 'updatesentry_companion_paired_app';

	/**
	 * What a sealed secret starts with. One without it is plain: from before 0.8.1, or put there by the app in a clone.
	 */
	private const SEALED = 'v1:';

	/**
	 * Lifetime of a pairing code in seconds (15 minutes).
	 */
	public const CODE_TTL = 900;

	/**
	 * Failed attempts after which a code stops working.
	 */
	public const MAX_ATTEMPTS = 5;

	/**
	 * Random bytes in a pairing code: 160 bits, 32 base32 characters.
	 */
	private const CODE_BYTES = 20;

	/**
	 * Crockford base32 alphabet (no I, L, O, U).
	 */
	private const BASE32_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the store.
	 *
	 * @param UpdateSentry_Companion_Audit_Log $audit Audit log for pairing changes.
	 */
	public function __construct( UpdateSentry_Companion_Audit_Log $audit ) {
		$this->audit = $audit;
	}

	/**
	 * Tells whether an app is paired, i.e. a shared secret exists.
	 *
	 * @return bool True when paired.
	 */
	public function is_paired(): bool {
		return '' !== $this->get_secret();
	}

	/**
	 * Tells whether the current user may connect an app, or choose as whom it logs in.
	 *
	 * The app can install code and read the whole database, so this takes more than `manage_options`, which sites also give
	 * to people who may only change settings. The capabilities come from the user's roles, because DISALLOW_FILE_MODS takes
	 * `install_plugins` from everyone.
	 *
	 * @return bool True for administrators; in a network, for network administrators.
	 */
	public static function user_may_pair(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( is_multisite() ) {
			return is_super_admin();
		}
		$caps = wp_get_current_user()->allcaps;

		return ! empty( $caps['install_plugins'] ) && ! empty( $caps['edit_users'] );
	}

	/**
	 * Returns the shared secret.
	 *
	 * @return string Secret, or an empty string when not paired. Also when the site's keys in `wp-config.php` were changed:
	 *                a sealed secret can't be opened then, and the app has to pair again.
	 */
	public function get_secret(): string {
		$secret = get_option( self::OPTION_SECRET, '' );
		if ( ! is_string( $secret ) ) {
			return '';
		}

		return 0 === strpos( $secret, self::SEALED ) ? self::unseal( $secret ) : $secret;
	}

	/**
	 * Seals a secret that is still stored plain. In a clone it stays as it is, because the app reads it there; a clone has
	 * no paired app.
	 *
	 * @return void
	 */
	public function seal_stored(): void {
		$secret = get_option( self::OPTION_SECRET, '' );
		if ( is_string( $secret ) && '' !== $secret && 0 !== strpos( $secret, self::SEALED ) && is_array( get_option( self::OPTION_APP ) ) ) {
			update_option( self::OPTION_SECRET, self::seal( $secret ), false );
		}
	}

	/**
	 * Encrypts a secret with the site's keys, which are in `wp-config.php`: who only gets hold of the database, through
	 * another plugin's hole or an old backup, can't sign requests with it.
	 *
	 * @param string $secret Secret.
	 *
	 * @return string Sealed secret.
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	private static function seal( string $secret ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return self::SEALED . base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, self::site_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary data in an option.
	}

	/**
	 * Opens a sealed secret.
	 *
	 * @param string $sealed Sealed secret.
	 *
	 * @return string Secret, or an empty string when the site's keys are others by now.
	 */
	private static function unseal( string $sealed ): string {
		$data = (string) base64_decode( substr( $sealed, strlen( self::SEALED ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary data in an option.
		if ( strlen( $data ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$secret = sodium_crypto_secretbox_open( substr( $data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::site_key() );

		return false === $secret ? '' : $secret;
	}

	/**
	 * Returns the key that seals the secret.
	 *
	 * @return string 32 bytes.
	 */
	private static function site_key(): string {
		return hash_hmac( 'sha256', 'updatesentry-companion-secret', wp_salt( 'auth' ), true );
	}

	/**
	 * Records the time and address of the app's latest authenticated request.
	 *
	 * @param int $min_interval Skip the write when the last update is more recent than this many seconds.
	 *
	 * @return void
	 */
	public function touch_last_seen( int $min_interval ): void {
		$app = get_option( self::OPTION_APP );

		if ( ! is_array( $app ) || time() - (int) ( $app['last_seen_at'] ?? 0 ) < $min_interval ) {
			return;
		}

		$app['last_seen_at'] = time();
		$app['last_ip']      = UpdateSentry_Companion_Audit_Log::client_ip();

		update_option( self::OPTION_APP, $app, false );
	}

	/**
	 * Tells whether pairing is allowed on this site.
	 *
	 * Pairing sends the secret back in the response, so it needs HTTPS.
	 *
	 * @return bool True when the site uses HTTPS or a developer allowed plain HTTP.
	 */
	public function https_ok(): bool {
		return $this->insecure_allowed() || wp_is_using_https();
	}

	/**
	 * Tells whether the current request may pair: it arrived over HTTPS, or plain HTTP is allowed.
	 *
	 * Checks the request itself, not the configured site URL, because the secret
	 * travels back over this connection.
	 *
	 * @return bool True when the request may pair.
	 */
	public function request_is_secure(): bool {
		return $this->insecure_allowed() || is_ssl();
	}

	/**
	 * Exchanges a pairing code for a new shared secret.
	 *
	 * The code is claimed by deleting its option: when two requests race with the
	 * same code, only the one whose delete removed the row gets a secret.
	 *
	 * @param string                $submitted Code as entered in the app.
	 * @param array<string, string> $app       App details: `name`, `version`, `machine`.
	 *
	 * @return string|WP_Error The new secret, or why pairing failed.
	 */
	public function exchange_code( string $submitted, array $app ) {
		if ( $this->is_paired() ) {
			return new WP_Error( 'updatesentry_already_paired', __( 'This site is already connected to an app. Click Disconnect or Reset connection in Settings → UpdateSentry first.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		$code = $this->get_active_code();

		if ( null === $code ) {
			return self::no_code_error();
		}

		if ( ! hash_equals( $code['code'], self::normalize_code( $submitted ) ) ) {
			return $this->reject_attempt( $code );
		}

		if ( ! delete_option( self::OPTION_CODE ) ) {
			return self::no_code_error();
		}

		if ( '' !== (string) get_option( self::OPTION_SECRET, '' ) ) { // Of an app that lost its access with the site's old keys.
			/** This action is documented in includes/class-updatesentry-companion-pairing.php */
			do_action( 'updatesentry_companion_unpaired' );
		}

		return $this->store_pairing( $app );
	}

	/**
	 * Normalizes an entered code: uppercase, separators removed, look-alike letters mapped (O→0, I/L→1).
	 *
	 * @param string $code Code as entered.
	 *
	 * @return string Normalized code.
	 */
	public static function normalize_code( string $code ): string {
		$code = strtr(
			strtoupper( $code ),
			array(
				'O' => '0',
				'I' => '1',
				'L' => '1',
			)
		);

		return (string) preg_replace( '/[^0-9A-Z]/', '', $code );
	}

	/**
	 * Returns the paired app's details.
	 *
	 * @return PairedApp|null Details, or null when not paired.
	 */
	public function get_paired_app(): ?array {
		if ( ! $this->is_paired() ) {
			return null;
		}

		$stored = get_option( self::OPTION_APP, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'name'         => (string) ( $stored['name'] ?? '' ),
			'version'      => (string) ( $stored['version'] ?? '' ),
			'machine'      => (string) ( $stored['machine'] ?? '' ),
			'paired_at'    => (int) ( $stored['paired_at'] ?? 0 ),
			'last_seen_at' => (int) ( $stored['last_seen_at'] ?? 0 ),
			'last_ip'      => (string) ( $stored['last_ip'] ?? '' ),
		);
	}

	/**
	 * Changes the paired app's details. The log notes a new name, not every new version.
	 *
	 * @param array<string, string> $app App details: `name`, `version`, `machine`.
	 *
	 * @return void
	 */
	public function change_app( array $app ): void {
		$old = $this->get_paired_app();
		if ( null === $old ) {
			return;
		}

		update_option( self::OPTION_APP, array_merge( $old, $app ), false );
		if ( $old['name'] !== $app['name'] || $old['machine'] !== $app['machine'] ) {
			$this->audit->log( 'app_changed', array_filter( $app ) );
		}
	}

	/**
	 * Returns the pending pairing code if it can still be used.
	 *
	 * @return PairingCode|null The code, or null when none, expired or out of attempts.
	 */
	public function get_active_code(): ?array {
		$stored = get_option( self::OPTION_CODE );

		if ( ! is_array( $stored ) || ! isset( $stored['code'], $stored['expires_at'], $stored['attempts'] ) ) {
			return null;
		}

		$code = array(
			'code'       => (string) $stored['code'],
			'expires_at' => (int) $stored['expires_at'],
			'attempts'   => (int) $stored['attempts'],
		);

		if ( $code['expires_at'] <= time() || $code['attempts'] >= self::MAX_ATTEMPTS ) {
			return null;
		}

		return $code;
	}

	/**
	 * Returns the active pairing code, creating one when the site is unpaired and has none.
	 *
	 * @return PairingCode|null The code, or null when paired or HTTPS is missing.
	 */
	public function ensure_code(): ?array {
		if ( $this->is_paired() || ! $this->https_ok() ) {
			return null;
		}

		return $this->get_active_code() ?? $this->generate_code();
	}

	/**
	 * Creates a new pairing code, replacing any previous one.
	 *
	 * @return PairingCode The new code.
	 */
	public function generate_code(): array {
		$code = array(
			'code'       => self::random_code(),
			'expires_at' => time() + self::CODE_TTL,
			'attempts'   => 0,
		);

		update_option( self::OPTION_CODE, $code, false );
		$this->audit->log( 'code_generated' );

		return $code;
	}

	/**
	 * Revokes the secret and creates a new pairing code; the app must pair again with it.
	 *
	 * @return PairingCode The new code.
	 */
	public function rotate_secret(): array {
		$this->forget_pairing();
		$this->audit->log( 'secret_rotated' );

		/** This action is documented in includes/class-updatesentry-companion-pairing.php */
		do_action( 'updatesentry_companion_unpaired' );

		return $this->generate_code();
	}

	/**
	 * Disconnects the app: deletes the secret, the app details and any pending code.
	 *
	 * @return void
	 */
	public function unpair(): void {
		$this->forget_pairing();
		delete_option( self::OPTION_CODE );
		$this->audit->log( 'unpaired' );

		/**
		 * Fires after the paired app lost access (unpaired or secret rotated).
		 */
		do_action( 'updatesentry_companion_unpaired' );
	}

	/**
	 * Formats a code for display: groups of four characters joined by dashes.
	 *
	 * @param string $code Raw code.
	 *
	 * @return string Formatted code.
	 */
	public static function format_code( string $code ): string {
		return implode( '-', str_split( $code, 4 ) );
	}

	/**
	 * Tells whether a developer allowed pairing over plain HTTP.
	 *
	 * @return bool True when allowed.
	 */
	private function insecure_allowed(): bool {
		/**
		 * Allows pairing over plain HTTP. For local development only: the secret travels in clear.
		 *
		 * @param bool $allow Whether to allow pairing without HTTPS. Default false.
		 */
		return (bool) apply_filters( 'updatesentry_companion_allow_insecure_pairing', false );
	}

	/**
	 * Counts a wrong code against the attempt limit and logs it.
	 *
	 * Concurrent wrong guesses can lose an increment; with a 160-bit code that does
	 * not make guessing feasible.
	 *
	 * @param array $code Active code.
	 * @phpstan-param PairingCode $code
	 *
	 * @return WP_Error Error telling the app how many attempts are left.
	 */
	private function reject_attempt( array $code ): WP_Error {
		++$code['attempts'];
		update_option( self::OPTION_CODE, $code, false );

		$left = max( 0, self::MAX_ATTEMPTS - $code['attempts'] );
		$this->audit->log( 'pairing_failed', array( 'attempts_left' => $left ) );

		$message = 0 === $left
			? __( 'Wrong pairing code. The code is now used up; generate a new one in Settings → UpdateSentry.', 'updatesentry-companion' )
			/* translators: %d: number of attempts left. */
			: sprintf( _n( 'Wrong pairing code. %d attempt left.', 'Wrong pairing code. %d attempts left.', $left, 'updatesentry-companion' ), $left );

		return new WP_Error(
			'updatesentry_bad_code',
			$message,
			array(
				'status'        => 403,
				'attempts_left' => $left,
			)
		);
	}

	/**
	 * Stores a new secret and the app's details, and logs the pairing.
	 *
	 * @param array<string, string> $app App details: `name`, `version`, `machine`.
	 *
	 * @return string The new secret (64 hex characters, 256 bits).
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	private function store_pairing( array $app ): string {
		$secret = bin2hex( random_bytes( 32 ) );
		$now    = time();

		update_option( self::OPTION_SECRET, self::seal( $secret ), false );
		update_option(
			self::OPTION_APP,
			array(
				'name'         => $app['name'] ?? '',
				'version'      => $app['version'] ?? '',
				'machine'      => $app['machine'] ?? '',
				'paired_at'    => $now,
				'last_seen_at' => $now,
				'last_ip'      => UpdateSentry_Companion_Audit_Log::client_ip(),
			),
			false
		);

		$this->audit->log( 'paired', array_filter( $app ) );

		/**
		 * Fires after an app paired with this site.
		 */
		do_action( 'updatesentry_companion_paired' );

		return $secret;
	}

	/**
	 * Builds the error returned when no usable pairing code exists.
	 *
	 * @return WP_Error Error.
	 */
	private static function no_code_error(): WP_Error {
		return new WP_Error( 'updatesentry_no_code', __( 'There is no valid pairing code. Generate one in Settings → UpdateSentry and try again.', 'updatesentry-companion' ), array( 'status' => 403 ) );
	}

	/**
	 * Deletes the secret and the paired app's details.
	 *
	 * @return void
	 */
	private function forget_pairing(): void {
		delete_option( self::OPTION_SECRET );
		delete_option( self::OPTION_APP );
	}

	/**
	 * Generates a random pairing code.
	 *
	 * @return string 32 base32 characters.
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	private static function random_code(): string {
		return self::base32_encode( random_bytes( self::CODE_BYTES ) );
	}

	/**
	 * Encodes bytes as Crockford base32 without padding.
	 *
	 * @param string $bytes Raw bytes; a multiple of 5 bytes gives an exact encoding.
	 *
	 * @return string Encoded string.
	 */
	private static function base32_encode( string $bytes ): string {
		$bits = '';
		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}

		$encoded = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$encoded .= self::BASE32_ALPHABET[ (int) bindec( str_pad( $chunk, 5, '0' ) ) ];
		}

		return $encoded;
	}
}
