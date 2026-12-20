<?php
/**
 * Runs when the plugin is deactivated.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Deactivation routine.
 *
 * Pairing, audit log and settings are kept on deactivation so the site stays
 * paired if the plugin is switched back on; uninstall.php removes them.
 */
class UpdateSentry_Companion_Deactivator {

	/**
	 * Fires the plugin's deactivation hook so later components can release their resources.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		/**
		 * Fires when the companion plugin is deactivated.
		 */
		do_action( 'updatesentry_companion_deactivate' );
	}
}
