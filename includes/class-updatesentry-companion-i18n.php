<?php
/**
 * Loads the plugin's translations.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Translation loader.
 */
class UpdateSentry_Companion_I18n {

	/**
	 * Loads the `updatesentry-companion` text domain from the plugin's languages folder.
	 *
	 * @return void
	 */
	public function load_plugin_textdomain(): void {
		load_plugin_textdomain(
			'updatesentry-companion',
			false,
			dirname( plugin_basename( UPDATESENTRY_COMPANION_FILE ) ) . '/languages/'
		);
	}
}
