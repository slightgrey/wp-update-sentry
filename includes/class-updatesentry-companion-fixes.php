<?php
/**
 * Known fixes for problems after an update, run through the plugins' own PHP code.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Fix playbook of a live site (PRD FR8). The app tries the same fixes in the clone with WP-CLI,
 * which live hosts usually lack, and asks for the ones that helped here.
 *
 * Every fix can be repeated safely. One that isn't finished when its request ends answers
 * `pending`: the app asks again until it is.
 *
 * @phpstan-type FixResult array{ok: bool, pending: bool, messages: string[]}
 */
class UpdateSentry_Companion_Fixes {

	/**
	 * Fix id => method.
	 */
	private const FIXES = array(
		'elementor_db_update' => 'elementor_db_update',
		'wc_db_update'        => 'wc_db_update',
		'elementor_flush_css' => 'elementor_flush_css',
		'divi_static_css'     => 'divi_static_css',
		'bb_clear'            => 'bb_clear',
		'bricks_regen'        => 'bricks_regen',
		'flush_rewrite'       => 'flush_rewrite',
		'purge_caches'        => 'purge_caches',
	);

	/**
	 * Returns the ids of all fixes.
	 *
	 * @return string[] Ids.
	 */
	public static function ids(): array {
		return array_keys( self::FIXES );
	}

	/**
	 * Runs a fix.
	 *
	 * @param string $id Fix id.
	 *
	 * @return array|WP_Error Outcome, or an error when the fix makes no sense on this site.
	 * @phpstan-return FixResult|WP_Error
	 */
	public function run( string $id ) {
		if ( ! isset( self::FIXES[ $id ] ) ) {
			return new WP_Error( 'updatesentry_bad_request', __( 'Unknown fix.', 'updatesentry-companion' ), array( 'status' => 400 ) );
		}

		UpdateSentry_Companion_Installer::load_admin_includes();
		UpdateSentry_Companion_Installer::prepare_request();

		// Plugins may print notices.
		ob_start();
		try {
			$result = $this->{self::FIXES[ $id ]}();
		} catch ( \Throwable $e ) {
			$result = self::result( false, array( wp_strip_all_tags( $e->getMessage() ) ) );
		} finally {
			ob_end_clean();
		}

		return $result;
	}

	/**
	 * Updates Elementor's data, as `wp elementor update db` does, and Elementor Pro's.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function elementor_db_update() {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return self::not_applicable( 'Elementor' );
		}

		$messages = array();
		$pending  = false;
		foreach ( array(
			'Elementor'     => '\Elementor\Core\Upgrade\Manager',
			'Elementor Pro' => '\ElementorPro\Core\Upgrade\Manager',
		) as $name => $manager ) {
			$steps = self::update_elementor_data( $manager );
			if ( null === $steps ) { // Not installed.
				continue;
			}

			if ( -1 === $steps ) {
				$pending = true;
				/* translators: %s: plugin name. */
				$messages[] = sprintf( __( '%s: its own background update is running.', 'updatesentry-companion' ), $name );
			} elseif ( 0 === $steps ) {
				/* translators: %s: plugin name. */
				$messages[] = sprintf( __( '%s: the data is up to date.', 'updatesentry-companion' ), $name );
			} else {
				/* translators: 1: plugin name, 2: number of steps. */
				$messages[] = sprintf( __( '%1$s: data updated in %2$d steps.', 'updatesentry-companion' ), $name, $steps );
			}
		}

		return self::result( true, $messages, $pending );
	}

	/**
	 * Runs the data updates of Elementor or Elementor Pro.
	 *
	 * @param string $manager_class Class of its upgrade manager.
	 *
	 * @return int|null Steps run, 0 for nothing to do, -1 when its background update is running, null when it isn't installed.
	 */
	private static function update_elementor_data( string $manager_class ): ?int {
		if ( ! class_exists( $manager_class ) ) {
			return null;
		}

		$manager = new $manager_class();
		$updater = $manager->get_task_runner();
		if ( ! $manager->should_upgrade() ) {
			return 0;
		}
		if ( $updater->is_process_locked() ) {
			return -1;
		}

		$callbacks = $manager->get_upgrade_callbacks();
		if ( array() !== $callbacks ) {
			$updater->handle_immediately( $callbacks );
		}
		$manager->on_runner_complete( array() !== $callbacks );

		return count( $callbacks );
	}

	/**
	 * Starts WooCommerce's database update and moves it forward. WooCommerce splits it into
	 * background actions, since a big store can need minutes.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function wc_db_update() {
		if ( ! class_exists( 'WC_Install' ) || ! function_exists( 'WC' ) ) {
			return self::not_applicable( 'WooCommerce' );
		}

		$before = (string) get_option( 'woocommerce_db_version' );
		if ( ! WC_Install::needs_db_update() ) {
			/* translators: %s: version. */
			return self::result( true, array( sprintf( __( 'The database is up to date (version %s).', 'updatesentry-companion' ), $before ) ) );
		}

		$queue     = WC()->queue();
		$scheduled = $queue->get_next( 'woocommerce_run_update_callback' ) || $queue->get_next( 'woocommerce_update_db_to_current_version' );
		if ( ! $scheduled ) {
			WC_Install::run_manual_database_update();
		}

		// Sites with a disabled or late WP-Cron would wait long for the background actions.
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			ActionScheduler_QueueRunner::instance()->run( 'UpdateSentry' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'woocommerce_db_version', 'options' );
		}

		$after = (string) get_option( 'woocommerce_db_version' );
		if ( WC_Install::needs_db_update() ) {
			/* translators: %s: version. */
			return self::result( true, array( sprintf( __( 'WooCommerce is updating its database in the background (from version %s).', 'updatesentry-companion' ), $before ) ), true );
		}

		/* translators: 1: old version, 2: new version. */
		return self::result( true, array( sprintf( __( 'Database updated from version %1$s to %2$s.', 'updatesentry-companion' ), $before, $after ) ) );
	}

	/**
	 * Deletes the CSS Elementor generated; the next visit of a page makes it again.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function elementor_flush_css() {
		$class = '\Elementor\Plugin';
		if ( ! class_exists( $class ) || ! isset( $class::$instance->files_manager ) ) {
			return self::not_applicable( 'Elementor' );
		}

		$class::$instance->files_manager->clear_cache();

		return self::result( true, array( __( 'Elementor’s CSS files were deleted; they are made again on the next visit.', 'updatesentry-companion' ) ) );
	}

	/**
	 * Clears Divi's static CSS files.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function divi_static_css() {
		$class = 'ET_Core_PageResource';
		if ( ! class_exists( $class ) || ! is_callable( array( $class, 'remove_static_resources' ) ) ) {
			return self::not_applicable( 'Divi' );
		}

		$class::remove_static_resources( 'all', 'all' );

		return self::result( true, array( __( 'Divi’s static CSS files were cleared.', 'updatesentry-companion' ) ) );
	}

	/**
	 * Clears Beaver Builder's CSS and JavaScript files, and its theme's.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function bb_clear() {
		$model = 'FLBuilderModel';
		if ( ! class_exists( $model ) || ! is_callable( array( $model, 'delete_asset_cache_for_all_posts' ) ) ) {
			return self::not_applicable( 'Beaver Builder' );
		}

		$messages = array( __( 'Beaver Builder’s CSS and JavaScript files were deleted.', 'updatesentry-companion' ) );
		$model::delete_asset_cache_for_all_posts();
		if ( is_callable( array( 'FLCustomizer', 'clear_all_css_cache' ) ) ) {
			call_user_func( array( 'FLCustomizer', 'clear_all_css_cache' ) );
			$messages[] = __( 'The Beaver Builder theme’s CSS was cleared.', 'updatesentry-companion' );
		}
		do_action( 'fl_builder_cache_cleared' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Beaver Builder's own action, as after its "Clear Cache" button.

		return self::result( true, $messages );
	}

	/**
	 * Bricks documents no PHP function for this, only a button and a WP-CLI command. It also makes
	 * its CSS files again by itself after an update of the theme.
	 *
	 * @return array|WP_Error Outcome.
	 * @phpstan-return FixResult|WP_Error
	 */
	private function bricks_regen() {
		if ( ! defined( 'BRICKS_VERSION' ) ) {
			return self::not_applicable( 'Bricks' );
		}

		return self::result( false, array( __( 'Bricks can only do this in wp-admin: Bricks → Settings → Performance → Regenerate CSS files.', 'updatesentry-companion' ) ) );
	}

	/**
	 * Rebuilds the permalink rules, without touching .htaccess.
	 *
	 * @return array Outcome.
	 * @phpstan-return FixResult
	 */
	private function flush_rewrite(): array {
		flush_rewrite_rules( false );

		return self::result( true, array( __( 'The permalink rules were rebuilt.', 'updatesentry-companion' ) ) );
	}

	/**
	 * Empties the object cache and the caches of every known cache plugin.
	 *
	 * @return array Outcome.
	 * @phpstan-return FixResult
	 */
	private function purge_caches(): array {
		$messages = array();
		$ok       = true;

		foreach ( self::caches() as $name => $purge ) {
			try {
				if ( $purge() ) {
					/* translators: %s: cache plugin. */
					$messages[] = sprintf( __( '%s: emptied.', 'updatesentry-companion' ), $name );
				}
			} catch ( \Throwable $e ) {
				$ok         = false;
				$messages[] = $name . ': ' . wp_strip_all_tags( $e->getMessage() );
			}
		}

		// Last: the plugins above may have stored something while they worked.
		wp_cache_flush();
		$messages[] = __( 'Object cache: emptied.', 'updatesentry-companion' );

		return self::result( $ok, $messages );
	}

	/**
	 * Lists the known cache plugins with what empties them. Each returns false when it isn't there.
	 *
	 * @return array<string, callable(): bool> Plugin name => purge.
	 */
	private static function caches(): array {
		$call   = static function ( string $callback, ...$args ): callable {
			return static function () use ( $callback, $args ): bool {
				if ( ! is_callable( $callback ) ) {
					return false;
				}
				call_user_func_array( $callback, $args );

				return true;
			};
		};
		$action = static function ( string $hook, ...$args ): callable {
			return static function () use ( $hook, $args ): bool {
				if ( ! has_action( $hook ) ) {
					return false;
				}
				do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The cache plugins' own actions.

				return true;
			};
		};

		return array(
			// Minified files first: the page caches hold links to them.
			'Autoptimize'          => $call( 'autoptimizeCache::clearall' ),
			'WP Rocket'            => static function (): bool {
				if ( ! function_exists( 'rocket_clean_domain' ) ) {
					return false;
				}
				if ( function_exists( 'rocket_clean_minify' ) ) {
					rocket_clean_minify();
				}
				rocket_clean_domain();

				return true;
			},
			'LiteSpeed Cache'      => $action( 'litespeed_purge_all' ),
			'W3 Total Cache'       => $call( 'w3tc_flush_all' ),
			'WP Super Cache'       => $call( 'wp_cache_clear_cache' ),
			'WP Fastest Cache'     => $call( 'wpfc_clear_all_cache', true ),
			'SiteGround Optimizer' => $call( 'sg_cachepress_purge_everything' ),
			'WP-Optimize'          => static function (): bool {
				if ( ! function_exists( 'WP_Optimize' ) || ! is_callable( array( WP_Optimize(), 'get_page_cache' ) ) ) {
					return false;
				}
				WP_Optimize()->get_page_cache()->purge();

				return true;
			},
			'Cache Enabler'        => $action( 'cache_enabler_clear_complete_cache' ),
			'Breeze'               => $action( 'breeze_clear_all_cache' ),
			'Hummingbird'          => $action( 'wphb_clear_page_cache' ),
		);
	}

	/**
	 * Builds an outcome.
	 *
	 * @param bool     $ok       Whether it worked so far.
	 * @param string[] $messages What was done.
	 * @param bool     $pending  Whether it goes on in the background.
	 *
	 * @return array Outcome.
	 * @phpstan-return FixResult
	 */
	private static function result( bool $ok, array $messages, bool $pending = false ): array {
		return array(
			'ok'       => $ok,
			'pending'  => $pending,
			'messages' => $messages,
		);
	}

	/**
	 * Builds the answer for a fix of a plugin that isn't there.
	 *
	 * @param string $name Plugin or theme.
	 *
	 * @return WP_Error Error.
	 */
	private static function not_applicable( string $name ): WP_Error {
		/* translators: %s: plugin or theme name. */
		return new WP_Error( 'updatesentry_not_applicable', sprintf( __( '%s is not active on this site.', 'updatesentry-companion' ), $name ), array( 'status' => 409 ) );
	}
}
