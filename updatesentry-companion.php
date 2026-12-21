<?php
/**
 * WP Update Sentry
 *
 * Connects this site to the WP Update Sentry desktop app, which tests updates
 * on a local clone before they are deployed to the live site.
 *
 * @package UpdateSentry_Companion
 *
 * @wordpress-plugin
 * Plugin Name:       WP Update Sentry
 * Plugin URI:        https://wpupdatesentry.app
 * Description:       Connects this site to the WP Update Sentry desktop app, which tests plugin, theme and core updates on a local clone before they go live.
 * Version:           0.8.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            slightgrey
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       updatesentry-companion
 * Domain Path:       /languages
 * Update URI:        https://github.com/slightgrey/wp-update-sentry
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'UPDATESENTRY_COMPANION_VERSION', '0.8.3' );
define( 'UPDATESENTRY_COMPANION_FILE', __FILE__ );
define( 'UPDATESENTRY_COMPANION_DIR', plugin_dir_path( __FILE__ ) );

require_once UPDATESENTRY_COMPANION_DIR . 'includes/class-updatesentry-companion-activator.php';
require_once UPDATESENTRY_COMPANION_DIR . 'includes/class-updatesentry-companion-deactivator.php';
require_once UPDATESENTRY_COMPANION_DIR . 'includes/class-updatesentry-companion.php';

register_activation_hook( __FILE__, array( 'UpdateSentry_Companion_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'UpdateSentry_Companion_Deactivator', 'deactivate' ) );

/**
 * Builds the plugin and registers all of its hooks.
 *
 * @return void
 */
function updatesentry_companion_run(): void {
	$plugin = new UpdateSentry_Companion();
	$plugin->run();
}

updatesentry_companion_run();
