<?php
/**
 * Renders the Settings → UpdateSentry page (styles: admin/css/updatesentry-companion-admin.css).
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Settings page view. Every value is escaped where it is printed; icons are static SVG.
 *
 * @phpstan-import-type Activity from UpdateSentry_Companion_Audit_Log
 * @phpstan-import-type PairingCode from UpdateSentry_Companion_Pairing
 * @phpstan-import-type PairedApp from UpdateSentry_Companion_Pairing
 */
class UpdateSentry_Companion_Settings_View {

	/**
	 * Inline Lucide icon paths (24×24 viewBox).
	 */
	private const ICONS = array(
		'plug'    => '<path d="M12 22v-5"/><path d="M9 8V2"/><path d="M15 8V2"/><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"/>',
		'shield'  => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
		'history' => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
		'key'     => '<path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/>',
		'unlink'  => '<path d="m18.84 12.25 1.72-1.71h-.02a5.004 5.004 0 0 0-.12-7.07 5.006 5.006 0 0 0-6.95 0l-1.72 1.71"/><path d="m5.17 11.75-1.71 1.71a5.004 5.004 0 0 0 .12 7.07 5.006 5.006 0 0 0 6.95 0l1.71-1.71"/><path d="M8 2v3"/><path d="M2 8h3"/><path d="M16 19v3"/><path d="M19 16h3"/>',
		'copy'    => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
		'refresh' => '<path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/>',
		'lock'    => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
		'alert'   => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
		'check'   => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
		'x'       => '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/>',
		'info'    => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
	);

	/**
	 * Badge style per audit event; unlisted events are muted.
	 */
	private const EVENT_TONES = array(
		'paired'              => 'success',
		'pairing_failed'      => 'warning',
		'secret_rotated'      => 'warning',
		'rest_block_bypassed' => 'warning',
		'unpaired'            => 'error',
		'export_db'           => 'info',
		'export_files'        => 'info',
		'export_package'      => 'info',
		'update_installed'    => 'info',
		'code_installed'      => 'info',
		'fix_run'             => 'info',
	);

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
	 * Clone session store.
	 *
	 * @var UpdateSentry_Companion_Clone_Session
	 */
	private UpdateSentry_Companion_Clone_Session $sessions;

	/**
	 * Sets up the view.
	 *
	 * @param UpdateSentry_Companion_Pairing       $pairing  Pairing store.
	 * @param UpdateSentry_Companion_Audit_Log     $audit    Audit log.
	 * @param UpdateSentry_Companion_Clone_Session $sessions Clone session store.
	 */
	public function __construct( UpdateSentry_Companion_Pairing $pairing, UpdateSentry_Companion_Audit_Log $audit, UpdateSentry_Companion_Clone_Session $sessions ) {
		$this->pairing  = $pairing;
		$this->audit    = $audit;
		$this->sessions = $sessions;
	}

	/**
	 * Renders the whole page.
	 *
	 * @param string $notice   Notice key from the last action, or empty.
	 * @param int    $page     Audit log page number.
	 * @param int    $per_page Audit entries per page.
	 *
	 * @return void
	 */
	public function render( string $notice, int $page, int $per_page ): void {
		$app = $this->pairing->get_paired_app();

		echo '<div class="wrap us-wrap">';
		$this->render_header( null !== $app );
		echo '<hr class="wp-header-end">';
		$this->render_notice( $notice );

		if ( null !== $app ) {
			$this->render_rest_override_alert();
			echo '<div class="us-grid">';
			$this->render_connection_card( $app );
			$this->render_login_card();
			$this->render_security_card();
			echo '</div>';
		} else {
			echo '<div class="us-grid">';
			if ( ! UpdateSentry_Companion_Pairing::user_may_pair() ) {
				$this->render_no_rights_card();
			} elseif ( $this->pairing->https_ok() ) {
				$this->render_pairing_card( $this->pairing->ensure_code() );
			} else {
				$this->render_https_card();
			}
			$this->render_permissions_card();
			echo '</div>';
		}

		$this->render_audit_card( $page, $per_page );
		echo '</div>';
	}

	/**
	 * Returns the label for an audit event code.
	 *
	 * @param string $event Event code.
	 *
	 * @return string Label, or the code itself when unknown.
	 */
	public static function event_label( string $event ): string {
		$labels = array(
			'paired'              => __( 'App connected', 'updatesentry-companion' ),
			'plugin_updated'      => __( 'This plugin updated', 'updatesentry-companion' ),
			'pairing_failed'      => __( 'Pairing code didn\'t match', 'updatesentry-companion' ),
			'secret_rotated'      => __( 'Connection reset', 'updatesentry-companion' ),
			'unpaired'            => __( 'App disconnected', 'updatesentry-companion' ),
			'export_db'           => __( 'Database exported', 'updatesentry-companion' ),
			'export_files'        => __( 'Files exported', 'updatesentry-companion' ),
			'export_package'      => __( 'Update packages exported', 'updatesentry-companion' ),
			'deploy_rolled_back'  => __( 'Changes undone', 'updatesentry-companion' ),
			'update_installed'    => __( 'Updates installed', 'updatesentry-companion' ),
			'code_installed'      => __( 'Your code changes published', 'updatesentry-companion' ),
			'pages_installed'     => __( 'Pages sent to this site', 'updatesentry-companion' ),
			'login_enabled'       => __( 'One-click login turned on', 'updatesentry-companion' ),
			'login_disabled'      => __( 'One-click login turned off', 'updatesentry-companion' ),
			'login_2fa_skipped'   => __( 'One-click login skips two-factor', 'updatesentry-companion' ),
			'login_2fa_asked'     => __( 'One-click login asks for two-factor', 'updatesentry-companion' ),
			'login_used'          => __( 'One-click login used', 'updatesentry-companion' ),
			'login_refused'       => __( 'Login link didn\'t work', 'updatesentry-companion' ),
			'previews_made'       => __( 'Preview links made', 'updatesentry-companion' ),
			'fix_run'             => __( 'Small fixes applied', 'updatesentry-companion' ),
			'rest_block_bypassed' => __( 'Allowed through your security plugin', 'updatesentry-companion' ),
		);

		return $labels[ $event ] ?? $event;
	}

	/**
	 * Returns an inline SVG icon (static markup).
	 *
	 * @param string $name Icon name from ICONS.
	 * @param int    $size Width and height in pixels.
	 *
	 * @return string SVG markup.
	 */
	private static function icon( string $name, int $size = 16 ): string {
		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">%2$s</svg>',
			$size,
			self::ICONS[ $name ] ?? ''
		);
	}

	/**
	 * Prints the page header: logo, title, subtitle and pairing badge.
	 *
	 * @param bool $paired Whether an app is paired.
	 *
	 * @return void
	 */
	private function render_header( bool $paired ): void {
		?>
		<div class="us-header">
			<div>
				<h1 class="us-title"><span class="us-logo"><?php echo self::icon( 'shield', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?></span><?php esc_html_e( 'WP Update Sentry', 'updatesentry-companion' ); ?></h1>
				<p class="us-subtitle"><?php esc_html_e( 'Lets the WP Update Sentry desktop app test plugin, theme and core updates on a local copy of this site before they go live.', 'updatesentry-companion' ); ?></p>
			</div>
			<?php if ( $paired ) : ?>
				<span class="us-badge us-badge--success"><?php esc_html_e( 'Connected', 'updatesentry-companion' ); ?></span>
			<?php else : ?>
				<span class="us-badge us-badge--muted"><?php esc_html_e( 'Not connected', 'updatesentry-companion' ); ?></span>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Prints the result message of the last action.
	 *
	 * @param string $notice Notice key.
	 *
	 * @return void
	 */
	private function render_notice( string $notice ): void {
		$messages = array(
			'code_generated' => __( 'A new pairing code was created. The previous code no longer works.', 'updatesentry-companion' ),
			'secret_rotated' => __( 'The connection was reset. Enter the new pairing code in the app to connect again.', 'updatesentry-companion' ),
			'unpaired'       => __( 'The app was disconnected. It can no longer reach this site.', 'updatesentry-companion' ),
			'session_closed' => __( 'Copying was stopped. You can start it again from the app.', 'updatesentry-companion' ),
			'login_on'       => __( 'One-click login is on.', 'updatesentry-companion' ),
			'login_off'      => __( 'One-click login is off.', 'updatesentry-companion' ),
			'previews_ended' => __( 'The preview links no longer open anything.', 'updatesentry-companion' ),
			'not_allowed'    => __( 'That action is not available right now.', 'updatesentry-companion' ),
		);

		if ( isset( $messages[ $notice ] ) ) {
			$this->render_alert( 'not_allowed' === $notice ? 'warning' : 'success', $messages[ $notice ] );
		}
	}

	/**
	 * Prints an alert box.
	 *
	 * @param string $type    `success`, `warning`, `error` or `info`.
	 * @param string $message Message (plain text).
	 * @param string $title   Optional bold first line.
	 *
	 * @return void
	 */
	private function render_alert( string $type, string $message, string $title = '' ): void {
		$icons = array(
			'success' => 'check',
			'warning' => 'alert',
			'error'   => 'x',
			'info'    => 'info',
		);
		?>
		<div class="us-alert us-alert--<?php echo esc_attr( $type ); ?>" role="status">
			<?php echo self::icon( $icons[ $type ] ?? 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?>
			<div>
				<?php if ( '' !== $title ) : ?>
					<p><strong><?php echo esc_html( $title ); ?></strong></p>
				<?php endif; ?>
				<p><?php echo esc_html( $message ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Tells the admin when another plugin's REST login requirement had to be lifted for the app.
	 *
	 * @return void
	 */
	private function render_rest_override_alert(): void {
		$override = UpdateSentry_Companion_REST_Guard::last_override();

		if ( null === $override ) {
			return;
		}

		$this->render_alert(
			'info',
			sprintf(
				/* translators: %s: error code returned by the other plugin, e.g. rest_not_logged_in. */
				__( 'A security plugin on this site blocks outside requests (%s). Only your connected app is let through; everything else stays blocked.', 'updatesentry-companion' ),
				$override['code']
			),
			__( 'Your security plugin stays active', 'updatesentry-companion' )
		);
	}

	/**
	 * Prints the card shown before pairing: steps, site address and pairing code.
	 *
	 * @param array|null $code Active code, or null if none could be created.
	 * @phpstan-param PairingCode|null $code
	 *
	 * @return void
	 */
	private function render_pairing_card( ?array $code ): void {
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'plug' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Pair with the app', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'Connect this site to WP Update Sentry on your computer. The code works once.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<ol class="us-steps">
					<li><?php esc_html_e( 'In the app, choose Add site.', 'updatesentry-companion' ); ?></li>
					<li><?php esc_html_e( 'Enter this site\'s address.', 'updatesentry-companion' ); ?></li>
					<li><?php esc_html_e( 'Paste the pairing code.', 'updatesentry-companion' ); ?></li>
				</ol>

				<?php $this->render_copy_field( 'updatesentry-address', __( 'Site address', 'updatesentry-companion' ), home_url( '/' ), false ); ?>

				<?php if ( null !== $code ) : ?>
					<?php $this->render_copy_field( 'updatesentry-code', __( 'Pairing code', 'updatesentry-companion' ), UpdateSentry_Companion_Pairing::format_code( $code['code'] ), true ); ?>
					<p class="us-help">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: time until the code expires, e.g. "14 mins"; 2: number of wrong tries allowed. */
								__( 'This code works once, for the next %1$s. It\'s only for connecting the app: the app then stays connected until you disconnect it. After %2$d wrong tries, you\'ll need a new code.', 'updatesentry-companion' ),
								human_time_diff( time(), $code['expires_at'] ),
								UpdateSentry_Companion_Pairing::MAX_ATTEMPTS
							)
						);
						?>
					</p>
				<?php endif; ?>
			</div>
			<div class="us-card__footer">
				<?php $this->render_action_form( UpdateSentry_Companion_Admin::ACTION_GENERATE, __( 'New code', 'updatesentry-companion' ), '', 'outline', 'refresh' ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints what pairing gives the app, shown next to the pairing card.
	 *
	 * @return void
	 */
	private function render_permissions_card(): void {
		$items = array(
			__( 'Reads versions, settings and available updates. Never changes anything on its own.', 'updatesentry-companion' ),
			__( 'Copies the site only while you make or refresh a clone. You can see and stop it here.', 'updatesentry-companion' ),
			__( 'Never receives wp-config.php, .env files, SQL dumps or backups.', 'updatesentry-companion' ),
			__( 'Every request is checked, so only your app can use the connection.', 'updatesentry-companion' ),
			__( 'Everything the app does is listed under Recent activity below.', 'updatesentry-companion' ),
		);
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'What pairing allows', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'The app tests updates on a copy of this site on your computer, then applies the ones that passed.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<ul class="us-checklist">
					<?php foreach ( $items as $item ) : ?>
						<li><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><span><?php echo esc_html( $item ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="us-card__footer">
				<span class="us-help"><?php esc_html_e( 'You can disconnect the app at any time on this page.', 'updatesentry-companion' ); ?></span>
			</div>
		</div>
		<?php
	}
	/**
	 * Prints a read-only field with a copy button.
	 *
	 * @param string $id    Field id.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param bool   $large Whether to show it as the large pairing code.
	 *
	 * @return void
	 */
	private function render_copy_field( string $id, string $label, string $value, bool $large ): void {
		?>
		<div class="us-field">
			<label class="us-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<div class="us-copy">
				<input type="text" id="<?php echo esc_attr( $id ); ?>" class="us-input us-mono<?php echo $large ? ' us-code' : ''; ?>" value="<?php echo esc_attr( $value ); ?>" readonly>
				<button type="button" class="us-btn us-btn--outline" data-updatesentry-copy="<?php echo esc_attr( $id ); ?>" data-copied-label="<?php esc_attr_e( 'Copied', 'updatesentry-companion' ); ?>">
					<?php echo self::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><span><?php esc_html_e( 'Copy', 'updatesentry-companion' ); ?></span>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints why this user gets no pairing code.
	 *
	 * @return void
	 */
	private function render_no_rights_card(): void {
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'An administrator has to pair', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php echo esc_html( self::rights_text() ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Says who may give the app access.
	 *
	 * @return string Text.
	 */
	private static function rights_text(): string {
		return is_multisite()
			? __( 'Only network administrators can connect the app or set up one-click login.', 'updatesentry-companion' )
			: __( 'Only administrators who may install plugins and edit users can connect the app or set up one-click login.', 'updatesentry-companion' );
	}

	/**
	 * Prints why pairing is blocked on a site without HTTPS.
	 *
	 * @return void
	 */
	private function render_https_card(): void {
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'HTTPS needed to pair', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'Connecting the app only works over an encrypted connection, to keep your site safe.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<?php
				$this->render_alert(
					'warning',
					sprintf(
						/* translators: %s: the site address, starting with http://. */
						__( 'This site\'s address is %s. Switch the site to HTTPS, then come back to this page for the pairing code.', 'updatesentry-companion' ),
						home_url( '/' )
					)
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the paired app's card with rotate and unpair.
	 *
	 * @param array $app Paired app.
	 * @phpstan-param PairedApp $app
	 *
	 * @return void
	 */
	private function render_connection_card( array $app ): void {
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'plug' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Connection', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'This site is connected to your WP Update Sentry app.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<dl class="us-rows">
					<?php
					$this->render_row( __( 'App', 'updatesentry-companion' ), trim( $app['name'] . ' ' . $app['version'] ) );
					$this->render_row( __( 'Device', 'updatesentry-companion' ), $app['machine'] );
					$this->render_time_row( __( 'Connected', 'updatesentry-companion' ), $app['paired_at'] );
					$this->render_time_row( __( 'Last request', 'updatesentry-companion' ), $app['last_seen_at'], $app['last_ip'] );
					?>
				</dl>
			</div>
			<div class="us-card__footer">
				<?php
				if ( UpdateSentry_Companion_Pairing::user_may_pair() ) {
					$this->render_action_form(
						UpdateSentry_Companion_Admin::ACTION_ROTATE,
						__( 'Reset connection', 'updatesentry-companion' ),
						__( 'Reset the connection? You get a new pairing code, and the app works with this site again once you enter it there.', 'updatesentry-companion' ),
						'outline',
						'key'
					);
				}
				$this->render_action_form(
					UpdateSentry_Companion_Admin::ACTION_UNPAIR,
					__( 'Disconnect', 'updatesentry-companion' ),
					__( 'Disconnect the app from this site? To use it here again, connect it with a new pairing code.', 'updatesentry-companion' ),
					'danger',
					'unlink'
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the card for logging in from the app, and for preview links while there are some.
	 *
	 * @return void
	 */
	private function render_login_card(): void {
		$chosen   = UpdateSentry_Companion_Live_Login::chosen();
		$users    = get_users(
			array(
				'capability' => 'manage_options',
				'orderby'    => 'display_name',
				'number'     => 200,
			)
		);
		$previews = UpdateSentry_Companion_Previews::active();
		$drafts   = array_sum( array_map( 'count', array_column( $previews, 'ids' ) ) );
		$may_set  = UpdateSentry_Companion_Pairing::user_may_pair();
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'key' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'One-click login', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'Open wp-admin from your WP Update Sentry app without typing your password. Off until you choose a user.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<form id="updatesentry-login" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( UpdateSentry_Companion_Admin::ACTION_LOGIN ); ?>">
					<?php wp_nonce_field( UpdateSentry_Companion_Admin::ACTION_LOGIN ); ?>
					<div class="us-field">
						<label class="us-label" for="updatesentry-login-user"><?php esc_html_e( 'Log in as', 'updatesentry-companion' ); ?></label>
						<select id="updatesentry-login-user" name="us_login_user" class="us-input" <?php disabled( ! $may_set ); ?>>
							<option value="0"><?php esc_html_e( 'Nobody (off)', 'updatesentry-companion' ); ?></option>
							<?php foreach ( $users as $user ) : ?>
								<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $chosen, $user->ID ); ?>><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="us-field">
						<label class="us-check">
							<input type="checkbox" name="us_login_skip_2fa" value="1" aria-describedby="updatesentry-login-2fa" <?php checked( UpdateSentry_Companion_Live_Login::skips_two_factor() ); ?> <?php disabled( ! $may_set ); ?>>
							<?php esc_html_e( 'Skip two-factor', 'updatesentry-companion' ); ?>
						</label>
						<p class="us-help" id="updatesentry-login-2fa"><?php esc_html_e( 'One-click logins don\'t ask for a 2FA code (for example from Solid Security or Two Factor). Logins with a password still do.', 'updatesentry-companion' ); ?></p>
					</div>
				</form>
				<?php
				if ( $chosen > 0 && null === UpdateSentry_Companion_Live_Login::user() ) {
					$this->render_alert( 'warning', __( 'The chosen user is gone or no administrator any more. Choose another one to use one-click login.', 'updatesentry-companion' ) );
				}
				?>
				<p class="us-help"><?php esc_html_e( 'Only your connected app can use this. Each login link works once and expires after one minute. Every login is listed under Recent activity.', 'updatesentry-companion' ); ?></p>
				<?php if ( $drafts > 0 ) : ?>
					<dl class="us-rows">
						<?php
						$this->render_row(
							__( 'Preview links', 'updatesentry-companion' ),
							sprintf(
								/* translators: 1: number of drafts; 2: date. */
								_n( '%1$d draft, until %2$s', '%1$d drafts, until %2$s', $drafts, 'updatesentry-companion' ),
								$drafts,
								$this->format_timestamp( max( array_column( $previews, 'expires' ) ) )
							)
						);
						?>
					</dl>
				<?php endif; ?>
			</div>
			<div class="us-card__footer">
				<?php if ( $may_set ) : ?>
					<button type="submit" form="updatesentry-login" class="us-btn us-btn--outline"><?php esc_html_e( 'Save', 'updatesentry-companion' ); ?></button>
				<?php else : ?>
					<span class="us-help"><?php echo esc_html( self::rights_text() ); ?></span>
				<?php endif; ?>
				<?php
				if ( $drafts > 0 ) {
					$this->render_action_form( UpdateSentry_Companion_Admin::ACTION_END_PREVIEWS, __( 'End preview links', 'updatesentry-companion' ), __( 'End all preview links? People who have them can no longer see the drafts.', 'updatesentry-companion' ), 'danger', 'x' );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints the security card: how requests are protected, and whether the app can copy the site now.
	 *
	 * @return void
	 */
	private function render_security_card(): void {
		$override = UpdateSentry_Companion_REST_Guard::last_override();
		$session  = $this->sessions->active();
		?>
		<div class="us-card">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Security', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc"><?php esc_html_e( 'Your connection is private and protected. The site can only be copied while you\'re making or refreshing a clone.', 'updatesentry-companion' ); ?></p>
			</div>
			<div class="us-card__content">
				<dl class="us-rows">
					<div class="us-row">
						<dt><?php esc_html_e( 'App requests', 'updatesentry-companion' ); ?></dt>
						<dd>
							<span class="us-badge us-badge--success"><?php esc_html_e( 'Verified', 'updatesentry-companion' ); ?></span>
							<small><?php esc_html_e( 'every request is checked', 'updatesentry-companion' ); ?></small>
						</dd>
					</div>
					<div class="us-row">
						<dt><?php esc_html_e( 'Connection', 'updatesentry-companion' ); ?></dt>
						<dd>
							<?php if ( wp_is_using_https() ) : ?>
								<span class="us-badge us-badge--success"><?php esc_html_e( 'Encrypted', 'updatesentry-companion' ); ?></span>
							<?php else : ?>
								<span class="us-badge us-badge--warning"><?php esc_html_e( 'Not encrypted', 'updatesentry-companion' ); ?></span>
								<small><?php esc_html_e( 'allowed by a development filter', 'updatesentry-companion' ); ?></small>
							<?php endif; ?>
						</dd>
					</div>
					<div class="us-row">
						<dt><?php esc_html_e( 'Site access', 'updatesentry-companion' ); ?></dt>
						<dd>
							<?php if ( null === $override ) : ?>
								<span class="us-badge us-badge--muted"><?php esc_html_e( 'Working normally', 'updatesentry-companion' ); ?></span>
							<?php else : ?>
								<span class="us-badge us-badge--success"><?php esc_html_e( 'Working', 'updatesentry-companion' ); ?></span>
								<small><?php esc_html_e( 'allowed through your security plugin', 'updatesentry-companion' ); ?></small>
							<?php endif; ?>
						</dd>
					</div>
					<div class="us-row">
						<dt><?php esc_html_e( 'Copying', 'updatesentry-companion' ); ?></dt>
						<dd>
							<?php if ( null === $session ) : ?>
								<span class="us-badge us-badge--muted"><?php esc_html_e( 'Not running', 'updatesentry-companion' ); ?></span>
							<?php else : ?>
								<span class="us-badge us-badge--success"><?php esc_html_e( 'Allowed now', 'updatesentry-companion' ); ?></span>
								<small>
									<?php
									/* translators: 1: time until the session expires, e.g. "1 hour"; 2: size of the data, e.g. "20 MB". */
									echo esc_html( sprintf( __( 'ends in %1$s · %2$s copied', 'updatesentry-companion' ), human_time_diff( time(), $session['expires_at'] ), (string) size_format( $session['bytes'] ) ) );
									?>
								</small>
							<?php endif; ?>
						</dd>
					</div>
				</dl>
			</div>
			<?php if ( null !== $session ) : ?>
				<div class="us-card__footer">
					<?php
					$this->render_action_form(
						UpdateSentry_Companion_Admin::ACTION_CLOSE_SESSION,
						__( 'Stop copying', 'updatesentry-companion' ),
						__( 'Stop copying the site? A clone that is being made in the app will stop.', 'updatesentry-companion' ),
						'danger',
						'x'
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Prints one label/value row.
	 *
	 * @param string $label Label.
	 * @param string $value Value; empty is shown as a dash.
	 *
	 * @return void
	 */
	private function render_row( string $label, string $value ): void {
		printf(
			'<div class="us-row"><dt>%s</dt><dd>%s</dd></div>',
			esc_html( $label ),
			esc_html( '' === $value ? '—' : $value )
		);
	}

	/**
	 * Prints a row with a relative time and the exact date below it.
	 *
	 * @param string $label     Label.
	 * @param int    $timestamp Unix timestamp; 0 means never.
	 * @param string $extra     Optional text after the date, e.g. an IP address.
	 *
	 * @return void
	 */
	private function render_time_row( string $label, int $timestamp, string $extra = '' ): void {
		if ( $timestamp <= 0 ) {
			$this->render_row( $label, __( 'Never', 'updatesentry-companion' ) );
			return;
		}

		$detail = $this->format_timestamp( $timestamp ) . ( '' === $extra ? '' : ' · ' . $extra );

		printf(
			'<div class="us-row"><dt>%s</dt><dd>%s<small>%s</small></dd></div>',
			esc_html( $label ),
			esc_html( self::ago( $timestamp ) ),
			esc_html( $detail )
		);
	}

	/**
	 * Prints a one-button form posting to admin-post.php with a nonce.
	 *
	 * @param string $action  Form action, also the nonce action.
	 * @param string $label   Button label.
	 * @param string $confirm Confirmation question, or empty for none.
	 * @param string $style   Button style: `outline` or `danger`.
	 * @param string $icon    Icon name.
	 *
	 * @return void
	 */
	private function render_action_form( string $action, string $label, string $confirm, string $style, string $icon ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-updatesentry-confirm="<?php echo esc_attr( $confirm ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="us-btn us-btn--<?php echo esc_attr( $style ); ?>"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Prints the activity log card.
	 *
	 * @param int $page     Page number.
	 * @param int $per_page Entries per page.
	 *
	 * @return void
	 */
	private function render_audit_card( int $page, int $per_page ): void {
		$entries = $this->audit->activities( $page, $per_page );
		?>
		<div class="us-card us-card--log">
			<div class="us-card__header">
				<h2 class="us-card__title"><?php echo self::icon( 'history' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Recent activity', 'updatesentry-companion' ); ?></h2>
				<p class="us-card__desc">
				<?php
				/* translators: %d: number of days. */
				echo esc_html( sprintf( __( 'A simple history of updates and changes. Kept for %d days.', 'updatesentry-companion' ), UpdateSentry_Companion_Audit_Log::RETENTION_DAYS ) );
				?>
				</p>
			</div>
			<div class="us-card__content us-card__content--flush">
				<?php if ( array() === $entries ) : ?>
					<p class="us-empty"><?php esc_html_e( 'No activity yet.', 'updatesentry-companion' ); ?></p>
				<?php else : ?>
					<table class="us-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'When', 'updatesentry-companion' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Event', 'updatesentry-companion' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Details', 'updatesentry-companion' ); ?></th>
								<th scope="col"><?php esc_html_e( 'By', 'updatesentry-companion' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $entries as $entry ) {
								$this->render_audit_row( $entry );
							}
							?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
			<?php $this->render_pagination( $page, $per_page ); ?>
		</div>
		<?php
	}

	/**
	 * Prints one activity.
	 *
	 * @param array $entry Activity.
	 * @phpstan-param Activity $entry
	 *
	 * @return void
	 */
	private function render_audit_row( array $entry ): void {
		$created = strtotime( $entry['created_at'] . ' UTC' );
		$created = false === $created ? 0 : $created;
		$tone    = self::EVENT_TONES[ $entry['event'] ] ?? 'muted';
		?>
		<tr>
			<td class="us-nowrap"><?php echo esc_html( self::ago( $created ) ); ?><small><?php echo esc_html( $this->format_timestamp( $created ) ); ?></small></td>
			<td><span class="us-badge us-badge--<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( self::event_label( $entry['event'] ) ); ?></span></td>
			<td class="us-detail"><?php echo esc_html( $this->summary( $entry ) ); ?></td>
			<td><?php echo esc_html( $this->format_actor( $entry['user_id'], $entry['ip'] ) ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Prints page links in the log card's footer.
	 *
	 * @param int $page     Current page.
	 * @param int $per_page Entries per page.
	 *
	 * @return void
	 */
	private function render_pagination( int $page, int $per_page ): void {
		$total = $this->audit->count();
		$pages = (int) ceil( $total / $per_page );

		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', UpdateSentry_Companion_Admin::page_url() ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);
		?>
		<div class="us-card__footer us-pagination">
			<span class="us-help">
				<?php
				/* translators: %s: number of activities. */
				echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'updatesentry-companion' ), number_format_i18n( $total ) ) );
				?>
			</span>
			<span class="us-pages"><?php echo wp_kses_post( (string) $links ); ?></span>
		</div>
		<?php
	}

	/**
	 * Says in a few words what an activity did.
	 *
	 * @param array $entry Activity.
	 * @phpstan-param Activity $entry
	 *
	 * @return string Plain text, empty when its name says it all.
	 */
	private function summary( array $entry ): string {
		$details = $entry['details'];
		$sum     = static function ( string $key ) use ( $details ): int {
			return (int) array_sum( array_filter( array_column( $details, $key ), 'is_numeric' ) );
		};
		$first   = $details[0] ?? array();
		$parts   = array();

		switch ( $entry['event'] ) {
			case 'export_db':
				$tables = count( array_unique( array_column( $details, 'table' ) ) );
				/* translators: %s: number of database tables. */
				$parts[] = sprintf( _n( '%s table', '%s tables', $tables, 'updatesentry-companion' ), number_format_i18n( $tables ) );
				break;
			case 'export_files':
			case 'code_installed':
				/* translators: %s: number of files. */
				$parts[] = sprintf( _n( '%s file', '%s files', $sum( 'files' ), 'updatesentry-companion' ), number_format_i18n( $sum( 'files' ) ) );
				break;
			case 'export_package':
				/* translators: %s: number of update packages. */
				$parts[] = sprintf( _n( '%s package', '%s packages', count( $details ), 'updatesentry-companion' ), number_format_i18n( count( $details ) ) );
				break;
			case 'pages_installed':
			case 'previews_made':
				/* translators: %s: number of pages. */
				$parts[] = sprintf( _n( '%s page', '%s pages', $sum( 'pages' ), 'updatesentry-companion' ), number_format_i18n( $sum( 'pages' ) ) );
				break;
			case 'update_installed':
				$parts[] = self::update_names( $details );
				break;
			case 'plugin_updated':
				$parts[] = ( $first['from'] ?? '' ) . ' → ' . ( $first['to'] ?? '' );
				break;
			case 'login_enabled':
				$parts[] = (string) ( $first['as'] ?? '' );
				break;
			case 'rest_block_bypassed':
				$parts[] = (string) ( $first['code'] ?? '' );
				break;
			default:
				if ( count( $details ) > 1 ) {
					/* translators: %s: how often it happened. */
					$parts[] = sprintf( _n( '%s time', '%s times', count( $details ), 'updatesentry-companion' ), number_format_i18n( count( $details ) ) );
				}
		}

		if ( $sum( 'bytes' ) > 0 ) {
			$parts[] = (string) size_format( $sum( 'bytes' ) );
		}
		if ( in_array( false, array_column( $details, 'ok' ), true ) ) {
			$parts[] = __( 'not everything worked', 'updatesentry-companion' );
		}
		$session = '' === $entry['session_id'] ? null : $this->sessions->active();
		if ( null !== $session && $session['id'] === $entry['session_id'] ) {
			$parts[] = __( 'still running', 'updatesentry-companion' );
		}

		return implode( ' · ', array_filter( $parts ) );
	}

	/**
	 * Names what was updated: the first three, and how many more.
	 *
	 * @param array<int, array<string, mixed>> $details Details of the updates, newest first.
	 *
	 * @return string Plain text.
	 */
	private static function update_names( array $details ): string {
		$names = array();
		foreach ( array_reverse( $details ) as $detail ) {
			$type = $detail['type'] ?? '';
			if ( 'core_db' === $type ) { // The second half of an update of WordPress.
				continue;
			}
			$target  = (string) ( $detail['target'] ?? '' );
			$name    = 'core' === $type ? 'WordPress' : ( '.' === dirname( $target ) ? basename( $target, '.php' ) : dirname( $target ) );
			$names[] = trim( $name . ' ' . ( $detail['to'] ?? '' ) );
		}
		$text = implode( ', ', array_slice( $names, 0, 3 ) );

		/* translators: 1: names of updates; 2: number of further updates. */
		return count( $names ) > 3 ? sprintf( __( '%1$s and %2$d more', 'updatesentry-companion' ), $text, count( $names ) - 3 ) : $text;
	}

	/**
	 * Describes who caused an entry: the logged-in user, or the app's IP address.
	 *
	 * @param int    $user_id User id, 0 for app requests.
	 * @param string $ip      Remote address.
	 *
	 * @return string Plain text.
	 */
	private function format_actor( int $user_id, string $ip ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( false !== $user ) {
			return $user->display_name;
		}

		/* translators: %s: IP address of the app's request. */
		return '' === $ip ? __( 'App', 'updatesentry-companion' ) : sprintf( __( 'App · %s', 'updatesentry-companion' ), $ip );
	}

	/**
	 * Formats a time relative to now, e.g. "5 mins ago".
	 *
	 * @param int $timestamp Unix timestamp; 0 means never.
	 *
	 * @return string Text.
	 */
	private static function ago( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'updatesentry-companion' );
		}

		if ( time() - $timestamp < 60 ) {
			return __( 'Just now', 'updatesentry-companion' );
		}

		/* translators: %s: time difference, e.g. "5 mins". */
		return sprintf( __( '%s ago', 'updatesentry-companion' ), human_time_diff( $timestamp ) );
	}

	/**
	 * Formats a Unix timestamp in the site's date and time format.
	 *
	 * @param int $timestamp Unix timestamp; 0 means never.
	 *
	 * @return string Formatted date, or "Never".
	 */
	private function format_timestamp( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'updatesentry-companion' );
		}

		$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );

		return (string) wp_date( $format, $timestamp );
	}
}
