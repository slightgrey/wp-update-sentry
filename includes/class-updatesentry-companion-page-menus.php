<?php
/**
 * Reads the menus that pages and templates use, and makes those that a site doesn't have.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * A menu widget refers to its menu by the menu's address (slug). One that the live site doesn't have comes with the
 * page or template that uses it. A menu that is there is never changed.
 *
 * @phpstan-type MenuItem array{id: int, parent: int, title: string, description: string, attr: string, type: string, object: string, object_id: int, term: string, url: string, target: string, classes: string, xfn: string}
 * @phpstan-type Menu array{slug: string, name: string, items: list<MenuItem>}
 */
class UpdateSentry_Companion_Page_Menus {

	/**
	 * Most items of a menu that is sent.
	 */
	private const MAX_ITEMS = 1000;

	/**
	 * Finds a menu.
	 *
	 * @param string $slug Address.
	 *
	 * @return WP_Term|null Menu, or null when this site doesn't have it.
	 */
	public static function find( string $slug ): ?WP_Term {
		$term = '' === $slug ? false : get_term_by( 'slug', $slug, 'nav_menu' );

		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * Reads a menu as it is stored.
	 *
	 * @param WP_Term $term Menu.
	 *
	 * @return array Menu.
	 * @phpstan-return Menu
	 */
	public static function read( WP_Term $term ): array {
		$items = array();
		foreach ( self::posts( $term ) as $id => $post ) {
			$meta = static function ( string $name ) use ( $post ): string {
				return $post['meta'][ '_menu_item_' . $name ][0] ?? '';
			};

			$classes = $meta( 'classes' );
			$classes = ! is_serialized( $classes ) ? $classes : @unserialize( $classes, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No classes; a damaged value counts as none.
			$item    = array(
				'id'          => $id,
				'parent'      => (int) $meta( 'menu_item_parent' ),
				'title'       => $post['post']['post_title'],
				'description' => $post['post']['post_content'],
				'attr'        => $post['post']['post_excerpt'],
				'type'        => $meta( 'type' ),
				'object'      => $meta( 'object' ),
				'object_id'   => (int) $meta( 'object_id' ),
				'term'        => '',
				'url'         => $meta( 'url' ),
				'target'      => $meta( 'target' ),
				'classes'     => trim( implode( ' ', array_filter( (array) $classes, 'is_string' ) ) ),
				'xfn'         => $meta( 'xfn' ),
			);
			if ( 'taxonomy' === $item['type'] ) {
				$object       = get_term( $item['object_id'], $item['object'] );
				$item['term'] = $object instanceof WP_Term ? $object->slug : '';
			}
			$items[] = $item;
		}

		return array(
			'slug'  => $term->slug,
			'name'  => $term->name,
			'items' => $items,
		);
	}

	/**
	 * Reads the items of a menu from the database.
	 *
	 * @param WP_Term $term Menu.
	 *
	 * @return array Items by number, in their order.
	 * @phpstan-return array<int, array{id: int, post: array<string, string>, meta: array<string, list<string>>}>
	 */
	private static function posts( WP_Term $term ): array {
		$ids   = get_objects_in_term( $term->term_id, 'nav_menu' );
		$items = array_filter(
			UpdateSentry_Companion_Pages::load( is_array( $ids ) ? array_map( 'intval', $ids ) : array() ),
			static function ( array $item ): bool {
				// Drafts are items that somebody added but didn't save.
				return 'nav_menu_item' === $item['post']['post_type'] && 'publish' === $item['post']['post_status'];
			}
		);
		uasort(
			$items,
			static function ( array $a, array $b ): int {
				return array( (int) $a['post']['menu_order'], $a['id'] ) <=> array( (int) $b['post']['menu_order'], $b['id'] );
			}
		);

		return $items;
	}

	/**
	 * Lists what other plugins added to the items of a menu. It isn't sent.
	 *
	 * @param WP_Term $term Menu.
	 *
	 * @return string[] Names of fields.
	 * @phpstan-return list<string>
	 */
	public static function extra( WP_Term $term ): array {
		$names = array();
		foreach ( self::posts( $term ) as $item ) {
			foreach ( $item['meta'] as $key => $values ) {
				if ( 0 !== strpos( (string) $key, '_menu_item_' ) && '' !== implode( '', $values ) ) {
					$names[ (string) $key ] = true;
				}
			}
		}

		return array_map( 'strval', array_keys( $names ) );
	}

	/**
	 * Returns a menu as people see it, to show and to compare it.
	 *
	 * @param array $menu Menu of this site.
	 * @phpstan-param Menu $menu
	 *
	 * @return string[] Names of the items in their order, with a dash for each level.
	 * @phpstan-return list<string>
	 */
	public static function outline( array $menu ): array {
		$parents = array_column( $menu['items'], 'parent', 'id' );
		$out     = array();
		foreach ( $menu['items'] as $item ) {
			$title = $item['title'];
			if ( '' === $title && 'post_type' === $item['type'] ) {
				$post  = get_post( $item['object_id'] );
				$title = null === $post ? '' : $post->post_title;
			} elseif ( '' === $title && 'taxonomy' === $item['type'] ) {
				$object = get_term( $item['object_id'], $item['object'] );
				$title  = $object instanceof WP_Term ? $object->name : '';
			} elseif ( '' === $title && 'post_type_archive' === $item['type'] ) {
				$type  = get_post_type_object( $item['object'] );
				$title = null === $type ? '' : (string) $type->labels->archives;
			}
			$depth  = 0;
			$parent = $item['parent'];
			while ( $depth < 10 && isset( $parents[ $parent ] ) ) {
				++$depth;
				$parent = $parents[ $parent ];
			}
			$out[] = str_repeat( '– ', $depth ) . wp_strip_all_tags( $title );
		}

		return $out;
	}

	/**
	 * Returns a hash of a menu, to notice later edits.
	 *
	 * @param WP_Term $term Menu.
	 *
	 * @return string SHA-1.
	 */
	public static function hash( WP_Term $term ): string {
		return sha1( (string) wp_json_encode( array( self::read( $term ), self::extra( $term ) ) ) );
	}

	/**
	 * Reads the menus of a package.
	 *
	 * @param array<int|string, mixed> $raw Menus as they came.
	 *
	 * @return array|null Menus, or null when one isn't complete.
	 * @phpstan-return list<Menu>|null
	 */
	public static function from_package( array $raw ): ?array {
		$menus = array();
		foreach ( $raw as $menu ) {
			if ( ! is_array( $menu ) || '' === (string) ( $menu['slug'] ?? '' ) || '' === (string) ( $menu['name'] ?? '' ) || ! is_array( $menu['items'] ?? null ) || count( $menu['items'] ) > self::MAX_ITEMS ) {
				return null;
			}
			$items = array();
			foreach ( $menu['items'] as $item ) {
				$items[] = array(
					'id'          => (int) ( $item['id'] ?? 0 ),
					'parent'      => (int) ( $item['parent'] ?? 0 ),
					'title'       => (string) ( $item['title'] ?? '' ),
					'description' => (string) ( $item['description'] ?? '' ),
					'attr'        => (string) ( $item['attr'] ?? '' ),
					'type'        => (string) ( $item['type'] ?? '' ),
					'object'      => (string) ( $item['object'] ?? '' ),
					'object_id'   => (int) ( $item['object_id'] ?? 0 ),
					'term'        => (string) ( $item['term'] ?? '' ),
					'url'         => (string) ( $item['url'] ?? '' ),
					'target'      => (string) ( $item['target'] ?? '' ),
					'classes'     => (string) ( $item['classes'] ?? '' ),
					'xfn'         => (string) ( $item['xfn'] ?? '' ),
				);
			}
			$menus[] = array(
				'slug'  => (string) $menu['slug'],
				'name'  => (string) $menu['name'],
				'items' => $items,
			);
		}

		return $menus;
	}

	/**
	 * Makes a menu. What an earlier try left of it goes first.
	 *
	 * @param array $menu Menu with the numbers and addresses of this site.
	 * @phpstan-param Menu $menu
	 *
	 * @return array{0: WP_Term, 1: string[]} The menu, and what is different than it should be.
	 * @phpstan-return array{0: WP_Term, 1: list<string>}
	 *
	 * @throws \RuntimeException If it can't be made.
	 */
	public static function create( array $menu ): array {
		kses_remove_filters(); // The titles were allowed where they were written.
		$term = self::find( $menu['slug'] );
		if ( null === $term ) {
			$new = wp_insert_term( wp_slash( $menu['name'] ), 'nav_menu', array( 'slug' => $menu['slug'] ) );
			if ( is_wp_error( $new ) ) {
				throw new \RuntimeException( esc_html( $new->get_error_message() ) );
			}
			$term = get_term( $new['term_id'], 'nav_menu' );
			if ( ! $term instanceof WP_Term || $term->slug !== $menu['slug'] ) {
				wp_delete_term( $new['term_id'], 'nav_menu' );
				throw new \RuntimeException( esc_html__( 'WordPress gives the menu another name.', 'updatesentry-companion' ) );
			}
		}
		$left = get_objects_in_term( $term->term_id, 'nav_menu' );
		foreach ( is_array( $left ) ? $left : array() as $id ) {
			wp_delete_post( (int) $id, true );
		}

		$notes   = array();
		$made    = array(); // Number of the item there => here.
		$parents = array_column( $menu['items'], 'parent', 'id' );
		$place   = 0;
		foreach ( $menu['items'] as $item ) {
			$object = self::object_id( $item );
			if ( null === $object ) {
				/* translators: %s: name of a menu item. */
				$notes[] = sprintf( __( 'The item “%s” was left out of the menu: what it links to isn’t on this site.', 'updatesentry-companion' ), '' !== $item['title'] ? $item['title'] : ( '' !== $item['term'] ? $item['term'] : $item['object'] . ' ' . $item['object_id'] ) );
				continue;
			}
			$id = wp_update_nav_menu_item(
				$term->term_id,
				0,
				wp_slash(
					array(
						'menu-item-object-id'   => $object,
						'menu-item-object'      => $item['object'],
						'menu-item-position'    => ++$place,
						'menu-item-type'        => $item['type'],
						'menu-item-title'       => $item['title'],
						'menu-item-url'         => $item['url'],
						'menu-item-description' => $item['description'],
						'menu-item-attr-title'  => $item['attr'],
						'menu-item-target'      => $item['target'],
						'menu-item-classes'     => $item['classes'],
						'menu-item-xfn'         => $item['xfn'],
						'menu-item-status'      => 'publish',
					)
				)
			);
			if ( is_wp_error( $id ) ) {
				throw new \RuntimeException( esc_html( $id->get_error_message() ) );
			}
			$made[ $item['id'] ] = $id;
		}
		foreach ( $made as $there => $here ) { // An item can stand before the one it belongs to.
			$parent = $parents[ $there ];
			for ( $i = 0; $i < 10 && $parent > 0 && ! isset( $made[ $parent ] ); $i++ ) { // That one was left out.
				$parent = $parents[ $parent ] ?? 0;
			}
			if ( isset( $made[ $parent ] ) ) {
				update_post_meta( $here, '_menu_item_menu_item_parent', (string) $made[ $parent ] );
			}
		}

		return array( $term, $notes );
	}

	/**
	 * Looks for what an item links to.
	 *
	 * @param array $item Item.
	 * @phpstan-param MenuItem $item
	 *
	 * @return int|null Its number here, 0 when it has none. Null when this site doesn't have it.
	 */
	private static function object_id( array $item ): ?int {
		if ( 'post_type' === $item['type'] ) {
			return get_post_type( $item['object_id'] ) === $item['object'] ? $item['object_id'] : null;
		}
		if ( 'taxonomy' === $item['type'] ) {
			$term = '' !== $item['term'] && taxonomy_exists( $item['object'] ) ? get_term_by( 'slug', $item['term'], $item['object'] ) : false;

			return $term instanceof WP_Term ? $term->term_id : null;
		}

		return 'post_type_archive' !== $item['type'] || post_type_exists( $item['object'] ) ? 0 : null;
	}

	/**
	 * Deletes a menu that a deploy made.
	 *
	 * @param int    $id   Menu.
	 * @param string $hash Hash it had after the deploy; empty when it wasn't finished.
	 *
	 * @return array{0: string, 1: string[]} Result and notes.
	 * @phpstan-return array{0: string, 1: list<string>}
	 *
	 * @throws \RuntimeException If it can't be deleted.
	 */
	public static function remove( int $id, string $hash ): array {
		$term = get_term( $id, 'nav_menu' );
		if ( ! $term instanceof WP_Term ) {
			return array( 'already', array() );
		}
		if ( '' !== $hash && self::hash( $term ) !== $hash ) {
			return array( 'kept', array( __( 'It was edited after the deploy.', 'updatesentry-companion' ) ) );
		}
		if ( in_array( $id, array_map( 'intval', get_nav_menu_locations() ), true ) ) {
			return array( 'kept', array( __( 'The theme shows it by now.', 'updatesentry-companion' ) ) );
		}
		if ( true !== wp_delete_nav_menu( $id ) ) {
			throw new \RuntimeException( esc_html__( 'It could not be deleted.', 'updatesentry-companion' ) );
		}

		return array( 'removed', array() );
	}
}
