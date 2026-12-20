<?php
/**
 * Runs when the plugin is activated.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Activation routine.
 */
class UpdateSentry_Companion_Activator {

	/**
	 * Creates the plugin tables and records the installed plugin version.
	 *
	 * @return void
	 */
	public static function activate(): void {
		UpdateSentry_Companion_Schema::install();
		update_option( UpdateSentry_Companion::OPTION_VERSION, UPDATESENTRY_COMPANION_VERSION, false );
	}
}
