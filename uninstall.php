<?php
/**
 * Removes all plugin data when the plugin is deleted from wp-admin.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Returns the names of every option this plugin stored.
 *
 * Transients are included: their option rows start with `_transient_updatesentry_companion_`
 * and `_transient_timeout_updatesentry_companion_`.
 *
 * @return string[] Option names.
 */
function updatesentry_companion_uninstall_option_names(): array {
	global $wpdb;

	$prefixes = array( 'updatesentry_companion_', '_transient_updatesentry_companion_', '_transient_timeout_updatesentry_companion_' );
	$names    = array();

	foreach ( $prefixes as $prefix ) {
		$like  = $wpdb->esc_like( $prefix ) . '%';
		$names = array_merge(
			$names,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off lookup during uninstall; no API lists options by prefix.
			$wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) )
		);
	}

	return $names;
}

/**
 * Drops the plugin's tables.
 *
 * @return void
 */
function updatesentry_companion_uninstall_tables(): void {
	global $wpdb;

	foreach ( array( 'updatesentry_audit', 'updatesentry_nonces', 'updatesentry_hashes' ) as $name ) {
		$table = $wpdb->prefix . $name;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables; names come from $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}

/**
 * Deletes a folder with everything in it. Links are removed, not followed.
 *
 * @param string $dir Folder.
 *
 * @return void
 */
function updatesentry_companion_uninstall_folder( string $dir ): void {
	// phpcs:disable WordPress.WP.AlternativeFunctions -- The plugin's own folder; WP_Filesystem may need credentials.
	foreach ( is_dir( $dir ) && ! is_link( $dir ) ? (array) scandir( $dir ) : array() as $name ) {
		$path = $dir . '/' . $name;
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			updatesentry_companion_uninstall_folder( $path );
		} else {
			unlink( $path );
		}
	}
	if ( is_dir( $dir ) ) {
		rmdir( $dir );
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions
}

/**
 * Deletes every option, transient, table and backup this plugin stored.
 *
 * @return void
 */
function updatesentry_companion_uninstall(): void {
	foreach ( updatesentry_companion_uninstall_option_names() as $name ) {
		delete_option( $name );
	}
	delete_site_transient( 'updatesentry_companion_release' );

	updatesentry_companion_uninstall_tables();
	wp_clear_scheduled_hook( 'updatesentry_companion_prune_backups' );
	updatesentry_companion_uninstall_folder( WP_CONTENT_DIR . '/updatesentry-backups' );
}

updatesentry_companion_uninstall();
