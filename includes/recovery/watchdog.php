<?php
/**
 * Plugin Name: WP Update Sentry Watchdog
 * Description: Puts the old files of a plugin or theme back when an update or new code breaks the site. Exists only during a deploy; removes itself.
 * Version:     1.0.0
 *
 * Written to `mu-plugins` by the companion plugin at the start of a deploy.
 *
 * @package UpdateSentry_Companion
 */

// phpcs:disable WordPress, Universal, Generic, Squiz -- Small and plain on purpose: it runs on every request of a site that may be broken.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

( static function (): void {
	$marker_file = WP_CONTENT_DIR . '/updatesentry-backups/deploy.php';
	$raw         = is_file( $marker_file ) ? (string) @file_get_contents( $marker_file ) : '';
	$marker      = json_decode( (string) substr( $raw, (int) strpos( $raw, "\n" ) ), true );

	// No deploy, or the app never came back to end it.
	if ( ! is_array( $marker ) || time() > (int) ( $marker['expires'] ?? 0 ) ) {
		foreach ( array( $marker['script'] ?? '', $marker_file, __FILE__ ) as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				@unlink( $file );
			}
		}
		return;
	}

	$undo = static function () use ( $marker ): bool {
		static $undone = null;
		if ( null !== $undone ) {
			return $undone;
		}

		$undone = false;
		$error  = error_get_last();
		$fatal  = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_RECOVERABLE_ERROR;
		if ( null === $error || 0 === ( $error['type'] & $fatal ) ) {
			return false;
		}
		// Says more about the page or the server than about the update; the smoke test will see it.
		if ( 0 === strpos( $error['message'], 'Allowed memory size' ) || 0 === strpos( $error['message'], 'Maximum execution time' ) ) {
			return false;
		}

		$code = $marker['dir'] . '/recovery.php';
		if ( ! class_exists( 'UpdateSentry_Recovery', false ) && is_file( $code ) ) {
			require_once $code;
		}
		$recovery = class_exists( 'UpdateSentry_Recovery', false ) ? UpdateSentry_Recovery::open( $marker['dir'] ) : null;
		$undone   = null !== $recovery && $recovery->undo_broken( $error['file'], $error['message'], $error['line'] );

		return $undone;
	};

	// WordPress's own fatal error handler runs before this one and would write to the administrator
	// about a plugin that works again a moment later.
	add_filter(
		'recovery_mode_email',
		static function ( $email ) use ( $undo ) {
			if ( $undo() ) {
				add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );
				$email['to'] = '';
				register_shutdown_function(
					static function (): void {
						delete_option( 'recovery_mode_email_last_sent' );
					}
				);
			}
			return $email;
		},
		PHP_INT_MAX
	);
	register_shutdown_function( $undo );

	// WordPress's automatic updates have to wait.
	add_filter( 'automatic_updater_disabled', '__return_true', PHP_INT_MAX );
} )();
