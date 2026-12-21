<?php
/**
 * Reads pages and posts with everything that belongs to them.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pages of this site, read straight from the database: filters of plugins must not change what is copied or compared.
 *
 * The same code reads the live site and the app's clone. A fingerprint only has a meaning next to an earlier one of
 * the same site: addresses differ between the two.
 *
 * @phpstan-type Page array{id: int, post: array<string, string>, meta: array<string, list<string>>, terms: array<string, list<string>>, modified: int, by: string, author: string}
 * @phpstan-type Info array{id: int, type: string, title: string, slug: string, status: string, parent: int, modified: int, by: string, fingerprint: string, kind: string, conditions: list<string>}
 */
class UpdateSentry_Companion_Pages {

	/**
	 * Version of the fingerprints. Two with different versions can't be compared.
	 */
	public const VERSION = 2;

	/**
	 * Fields that count since version 2 no more: Spectra's caches. A site without any has the same fingerprints in
	 * version 1.
	 */
	private const SINCE_2 = array( '_uag_page_assets', '_uag_css_file_name', '_uag_js_file_name', '_uag_migration_processed', '_uagb_previous_block_counts', '_uagb_last_spectra_edit', '_uagb_toc_options' );

	/**
	 * Post types that are deployed.
	 */
	public const TYPES = array( 'page', 'post' );

	/**
	 * Post type of Elementor's templates: headers, footers, popups, sections and the like.
	 */
	public const TEMPLATE = 'elementor_library';

	/**
	 * Field that says what kind of template it is.
	 */
	public const KIND = '_elementor_template_type';

	/**
	 * Field that says where Elementor Pro shows a template, such as `include/singular/page/12`.
	 */
	public const CONDITIONS = '_elementor_conditions';

	/**
	 * Columns that make up a page. Not its dates: saving without a change moves them.
	 */
	public const FIELDS = array( 'post_type', 'post_title', 'post_name', 'post_content', 'post_excerpt', 'post_status', 'post_parent', 'menu_order', 'comment_status', 'ping_status', 'post_password' );

	/**
	 * Fields that belong to one site, or change when somebody only looks at the page: locks, caches and counters.
	 * Spectra fills its caches when a page is first shown (SINCE_2).
	 */
	private const OWN_FIELDS = '/^(?:_edit_lock|_edit_last|_wp_old_slug|_wp_old_date|_wp_trash_meta_.*|_wp_desired_post_slug|_encloseme|_pingme|_oembed_.*|_updatesentry_.*'
		. '|_elementor_(?:css|page_assets|element_cache|inline_svg|controls_usage|data_last_editor|migrations_state.*|global_class_usage_indexed.*|used_global_class.*|markdown_cache|oembed_cache)'
		. '|_uag_(?:page_assets|css_file_name|js_file_name|migration_processed)|_uagb_(?:previous_block_counts|last_spectra_edit|toc_options)'
		. '|(?:.*_)?post_views?(?:_count)?|_?views(?:_count)?)$/i';

	/**
	 * Taxonomies that tie translations of one site together by number.
	 */
	private const OWN_TAXONOMIES = array( 'post_translations' );

	/**
	 * Pages read from the database at once.
	 */
	private const BATCH = 20;

	/**
	 * Tells whether a field stays on its site.
	 *
	 * @param string $key Field name.
	 *
	 * @return bool True when it is neither sent nor compared.
	 */
	public static function is_own_field( string $key ): bool {
		return 1 === preg_match( self::OWN_FIELDS, $key ) || UpdateSentry_Companion_Page_Thrive::is_own_field( $key );
	}

	/**
	 * Tells whether a post can be deployed. The kit with the site's colors and fonts can't: it isn't a page, and every
	 * page depends on it.
	 *
	 * @param string $type Post type.
	 * @param string $kind Kind of template, empty for a page.
	 *
	 * @return bool True when it can.
	 */
	public static function is_deployable( string $type, string $kind ): bool {
		return self::TEMPLATE === $type ? ! in_array( $kind, array( '', 'kit', 'code_snippet' ), true )
			: in_array( $type, self::TYPES, true ) || UpdateSentry_Companion_Page_Thrive::has_type( $type );
	}

	/**
	 * Lists the pages with their fingerprints, as far as the time allows.
	 *
	 * @param int                                $after     Number of the last page of the answer before.
	 * @param bool                               $templates Whether to list Elementor's templates too.
	 * @param bool                               $thrive    Whether to list Thrive Architect's popups, symbols and forms too.
	 * @param UpdateSentry_Companion_Time_Budget $budget    Time budget.
	 *
	 * @return array{pages: array<int, array>, next: int} Pages by number, and where to go on (0: that was all).
	 * @phpstan-return array{pages: list<Info>, next: int}
	 */
	public static function overview( int $after, bool $templates, bool $thrive, UpdateSentry_Companion_Time_Budget $budget ): array {
		global $wpdb;

		$out   = array();
		$names = array_merge( self::TYPES, $templates ? array( self::TEMPLATE ) : array(), $thrive ? UpdateSentry_Companion_Page_Thrive::types() : array() );
		$types = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		do {
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As they are stored, now.
				$wpdb->prepare(
					"SELECT ID FROM $wpdb->posts WHERE ID > %d AND post_type IN ($types) AND post_status NOT IN ('auto-draft', 'trash', 'inherit') ORDER BY ID LIMIT " . self::BATCH, // phpcs:ignore WordPress.DB.PreparedSQL -- Placeholders.
					array_merge( array( $after ), $names )
				)
			);
			foreach ( self::load( array_map( 'intval', $ids ) ) as $page ) {
				$after = $page['id'];
				$info  = self::info( $page );
				if ( self::is_deployable( $info['type'], $info['kind'] ) && UpdateSentry_Companion_Page_Thrive::is_listed( $info['type'], $info['parent'] ) ) {
					$out[] = $info;
				}
			}
			if ( count( $ids ) < self::BATCH ) {
				return array(
					'pages' => $out,
					'next'  => 0,
				);
			}
		} while ( ! $budget->exhausted( 2.0 ) );

		return array(
			'pages' => $out,
			'next'  => $after,
		);
	}

	/**
	 * Returns the highest number this site gave to a post of any kind.
	 *
	 * @return int Number.
	 */
	public static function max_id(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT MAX(ID) FROM $wpdb->posts" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As it is now.
	}

	/**
	 * Lists the older versions whose fingerprints are the same as this one's on this site.
	 *
	 * @return int[] Versions.
	 * @phpstan-return list<int>
	 */
	public static function compatible(): array {
		global $wpdb;

		$keys  = implode( ',', array_fill( 0, count( self::SINCE_2 ), '%s' ) );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $wpdb->postmeta WHERE meta_key IN ($keys) LIMIT 1", self::SINCE_2 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- As it is now; placeholders.

		return null === $found ? array( 1 ) : array();
	}

	/**
	 * Returns what the app shows and compares.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return array Short form.
	 * @phpstan-return Info
	 */
	public static function info( array $page ): array {
		$type = $page['post']['post_type'];
		$kind = self::TEMPLATE === $type ? $page['meta'][ self::KIND ][0] ?? '' : '';

		return array(
			'id'          => $page['id'],
			'type'        => $type,
			'title'       => UpdateSentry_Companion_Page_Thrive::title( $type, $page['post']['post_title'], (int) $page['post']['post_parent'] ),
			'slug'        => $page['post']['post_name'],
			'status'      => $page['post']['post_status'],
			'parent'      => (int) $page['post']['post_parent'],
			'modified'    => $page['modified'],
			'by'          => $page['by'],
			'fingerprint' => self::fingerprint( $page ),
			'kind'        => UpdateSentry_Companion_Page_Thrive::has_type( $type ) ? UpdateSentry_Companion_Page_Thrive::kind( $page ) : $kind,
			'conditions'  => self::conditions( $page ),
		);
	}

	/**
	 * Returns where Elementor Pro shows a template.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return string[] Conditions, such as `include/general`.
	 * @phpstan-return list<string>
	 */
	private static function conditions( array $page ): array {
		$raw = self::TEMPLATE === $page['post']['post_type'] ? $page['meta'][ self::CONDITIONS ][0] ?? '' : '';
		$all = is_serialized( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No classes; a damaged value counts as none.

		return array_values( array_filter( (array) $all, 'is_string' ) );
	}

	/**
	 * Returns a hash of everything in a page that somebody can change, except its status: publishing a draft isn't an
	 * edit, and the app compares the status itself. The trash counts.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return string SHA-1, lowercase hex.
	 */
	public static function fingerprint( array $page ): string {
		if ( 'trash' !== $page['post']['post_status'] ) {
			$page['post']['post_status'] = '';
		}

		return sha1( serialize( array( $page['post'], $page['meta'], $page['terms'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed. JSON would fail for text that isn't UTF-8.
	}

	/**
	 * Reads pages.
	 *
	 * @param int[] $ids Numbers.
	 *
	 * @return array<int, array> Pages by number, in the order of the numbers; those that don't exist are missing.
	 * @phpstan-return array<int, Page>
	 */
	public static function load( array $ids ): array {
		global $wpdb;

		$out = array();
		foreach ( array_chunk( $ids, self::BATCH ) as $part ) {
			$in = implode( ',', array_map( 'intval', $part ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- As they are stored, now; numbers only.
			$posts = $wpdb->get_results( "SELECT * FROM $wpdb->posts WHERE ID IN ($in) ORDER BY ID", ARRAY_A );
			$metas = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM $wpdb->postmeta WHERE post_id IN ($in) ORDER BY meta_id", ARRAY_A );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

			$fields = array();
			$last   = array();
			foreach ( (array) $metas as $meta ) {
				$id  = (int) $meta['post_id'];
				$key = (string) $meta['meta_key'];
				if ( '_edit_last' === $key ) {
					$last[ $id ] = (int) $meta['meta_value'];
				}
				if ( ! self::is_own_field( $key ) ) {
					$fields[ $id ][ $key ][] = (string) $meta['meta_value'];
				}
			}

			foreach ( (array) $posts as $post ) {
				$id   = (int) $post['ID'];
				$meta = $fields[ $id ] ?? array();
				if ( self::TEMPLATE === $post['post_type'] ) { // Pictures for Elementor's own list, made when somebody opens that.
					unset( $meta['_elementor_screenshot'], $meta['_elementor_screenshot_failed'] );
				}
				ksort( $meta, SORT_STRING );
				$columns = array();
				foreach ( self::FIELDS as $name ) {
					$columns[ $name ] = (string) $post[ $name ];
				}
				$out[ $id ] = array(
					'id'       => $id,
					'post'     => $columns,
					'meta'     => $meta,
					'terms'    => self::terms( $id, (string) $post['post_type'] ),
					'modified' => (int) strtotime( get_gmt_from_date( (string) $post['post_modified'] ) . ' UTC' ),
					'by'       => self::user( $last[ $id ] ?? (int) $post['post_author'], 'display_name' ),
					'author'   => self::user( (int) $post['post_author'], 'user_login' ),
				);
			}
		}

		return $out;
	}

	/**
	 * Reads one page.
	 *
	 * @param int $id Number.
	 *
	 * @return array|null Page, or null when it doesn't exist.
	 * @phpstan-return Page|null
	 */
	public static function one( int $id ): ?array {
		return self::load( array( $id ) )[ $id ] ?? null;
	}

	/**
	 * Lists the taxonomies of a post type, such as categories and tags.
	 *
	 * @param string $type Post type.
	 *
	 * @return string[] Taxonomies.
	 */
	public static function taxonomies( string $type ): array {
		return array_diff( get_object_taxonomies( $type ), self::OWN_TAXONOMIES );
	}

	/**
	 * Returns a user's name.
	 *
	 * @param int    $id    User.
	 * @param string $field Column.
	 *
	 * @return string Name, empty when the user is gone.
	 */
	private static function user( int $id, string $field ): string {
		$user = get_userdata( $id );

		return false === $user ? '' : (string) $user->$field;
	}

	/**
	 * Reads a page's categories, tags and the like.
	 *
	 * @param int    $id   Page.
	 * @param string $type Its post type.
	 *
	 * @return array<string, string[]> Taxonomy => addresses (slugs).
	 * @phpstan-return array<string, list<string>>
	 */
	private static function terms( int $id, string $type ): array {
		$out = array();
		foreach ( self::taxonomies( $type ) as $taxonomy ) {
			$terms = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'slugs' ) );
			if ( is_array( $terms ) && array() !== $terms ) {
				$slugs = array_map( 'strval', $terms );
				sort( $slugs, SORT_STRING );
				$out[ (string) $taxonomy ] = $slugs;
			}
		}
		ksort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * Tells whether a page can be sent as JSON.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return string Name of the first field with text that isn't UTF-8; empty when there is none.
	 */
	public static function not_text( array $page ): string {
		foreach ( $page['post'] as $name => $value ) {
			if ( ! self::is_text( $value ) ) {
				return $name;
			}
		}
		foreach ( $page['meta'] as $key => $values ) {
			foreach ( $values as $value ) {
				if ( ! self::is_text( $value ) ) {
					return (string) $key;
				}
			}
		}

		return '';
	}

	/**
	 * Tells whether a value is valid UTF-8.
	 *
	 * @param string $value Value.
	 *
	 * @return bool True when it is.
	 */
	public static function is_text( string $value ): bool {
		return 1 === preg_match( '//u', $value );
	}
}
