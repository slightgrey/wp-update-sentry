<?php
/**
 * Writes a page into the database, exactly.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Fields are written straight into the database and read back: WordPress, Elementor and others drop code such as
 * `<script>` without a word when they think that the user may not save it. WordPress's own function runs after that, so
 * that other plugins notice the change.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 */
class UpdateSentry_Companion_Page_Writer {

	/**
	 * Taxonomy with the kinds of Elementor's templates.
	 */
	public const TEMPLATE_KINDS = 'elementor_library_type';

	/**
	 * Fields that Elementor and Spectra fill again when they are gone.
	 */
	private const CACHES = array(
		'_elementor_css',
		'_elementor_page_assets',
		'_elementor_element_cache',
		'_elementor_inline_svg',
		'_elementor_global_class_usage_indexed',
		'_elementor_global_class_usage_indexed_preview',
		'_elementor_used_global_class',
		'_elementor_used_global_class_preview',
		'_uag_page_assets',
		'_uag_css_file_name',
		'_uag_js_file_name',
		'_uagb_toc_options',
	);

	/**
	 * Writes a page over the one that has the number.
	 *
	 * @param int   $id   Number here.
	 * @param array $page Page with the numbers and addresses of this site, and the status it gets.
	 * @phpstan-param Page $page
	 *
	 * @return string[] What is different than it should be.
	 * @phpstan-return list<string>
	 *
	 * @throws \RuntimeException If it can't be written.
	 */
	public static function write( int $id, array $page ): array {
		global $wpdb;

		kses_remove_filters(); // The text was allowed where it was written.
		UpdateSentry_Companion_Page_Thrive::hold_back();
		$notes = array();
		$post  = $page['post'];
		if ( '' !== $post['post_name'] ) {
			$name = wp_unique_post_slug( $post['post_name'], $id, 'publish', $post['post_type'], (int) $post['post_parent'] );
			if ( $name !== $post['post_name'] && ! in_array( $post['post_type'], UpdateSentry_Companion_Pages::TYPES, true ) ) {
				$post['post_name'] = $name; // Nobody opens a template by its address.
			} elseif ( $name !== $post['post_name'] ) {
				/* translators: 1: address, 2: address. */
				$notes[]           = sprintf( __( 'The address %1$s is taken here, so it is %2$s now.', 'updatesentry-companion' ), $post['post_name'], $name );
				$post['post_name'] = $name;
			}
		}
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( 'utf8' === $wpdb->get_col_charset( $wpdb->posts, $field ) ) { // Old tables can't hold emojis.
				$post[ $field ] = wp_encode_emoji( $post[ $field ] );
			}
		}

		self::write_fields( $id, $page['meta'] );
		foreach ( self::CACHES as $key ) {
			delete_post_meta( $id, $key );
		}
		$notes = array_merge( $notes, self::write_terms( $id, $post['post_type'], $page['terms'] ) );
		clean_post_cache( $id );

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'             => $id,
					'post_title'     => $post['post_title'],
					'post_name'      => $post['post_name'],
					'post_content'   => $post['post_content'],
					'post_excerpt'   => $post['post_excerpt'],
					'post_status'    => $post['post_status'],
					'post_parent'    => (int) $post['post_parent'],
					'menu_order'     => (int) $post['menu_order'],
					'comment_status' => 'open' === $post['comment_status'] ? 'open' : 'closed',
					'ping_status'    => 'open' === $post['ping_status'] ? 'open' : 'closed',
					'post_password'  => $post['post_password'],
					// WordPress would stop for a template it doesn't know. The field has the right one already.
					'page_template'  => '',
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}

		self::read_back( $id, $post, $page['meta'] );
		self::clear_styles( $id );

		return $notes;
	}

	/**
	 * Writes the fields of a page that are different. Those it doesn't have any more go.
	 *
	 * @param int                     $id   Page.
	 * @param array<string, string[]> $meta Fields.
	 * @phpstan-param array<string, list<string>> $meta
	 *
	 * @return bool Whether anything had to be written.
	 *
	 * @throws \RuntimeException If the database refuses one.
	 */
	private static function write_fields( int $id, array $meta ): bool {
		global $wpdb;

		$page  = UpdateSentry_Companion_Pages::one( $id );
		$now   = null === $page ? array() : $page['meta'];
		$wrote = false;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- WordPress's functions filter what they save.
		foreach ( array_keys( $now + $meta ) as $key ) {
			if ( ( $now[ $key ] ?? null ) === ( $meta[ $key ] ?? null ) ) {
				continue;
			}
			$wrote = true;
			$wpdb->delete(
				$wpdb->postmeta,
				array(
					'post_id'  => $id,
					'meta_key' => (string) $key,
				)
			);
			foreach ( $meta[ $key ] ?? array() as $value ) {
				$done = $wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $id,
						'meta_key'   => (string) $key,
						'meta_value' => $value,
					)
				);
				if ( false === $done ) {
					/* translators: 1: field, 2: reason. */
					throw new \RuntimeException( esc_html( sprintf( __( 'The database does not take the field %1$s. %2$s', 'updatesentry-companion' ), (string) $key, $wpdb->last_error ) ) );
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		wp_cache_delete( $id, 'post_meta' );

		return $wrote;
	}

	/**
	 * Compares what was saved with what should be, and writes it again when a plugin changed it on the way.
	 *
	 * @param int                     $id   Page.
	 * @param array<string, string>   $post Columns.
	 * @param array<string, string[]> $meta Fields.
	 * @phpstan-param array<string, list<string>> $meta
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If it stays different.
	 */
	private static function read_back( int $id, array $post, array $meta ): void {
		global $wpdb;

		$page = UpdateSentry_Companion_Pages::one( $id );
		if ( null === $page ) {
			throw new \RuntimeException( esc_html__( 'It is gone after it was saved.', 'updatesentry-companion' ) );
		}
		$wrong = array_diff_assoc( $post, $page['post'] );
		if ( array() !== $wrong ) {
			$wpdb->update( $wpdb->posts, $wrong, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress's function filtered it.
		}
		// Other plugins may have added fields of their own now, such as a score. Those stay.
		$again = self::write_fields( $id, $meta + $page['meta'] );
		if ( array() === $wrong && ! $again ) {
			return;
		}
		clean_post_cache( $id );

		$page = UpdateSentry_Companion_Pages::one( $id );
		$bad  = null === $page ? array( 'ID' ) : array_keys( array_diff_assoc( $post, $page['post'] ) );
		foreach ( $meta as $key => $values ) {
			if ( ( $page['meta'][ $key ] ?? null ) !== $values ) {
				$bad[] = (string) $key;
			}
		}
		if ( array() !== $bad ) {
			/* translators: %s: names of fields. */
			throw new \RuntimeException( esc_html( sprintf( __( 'The database keeps something else in: %s', 'updatesentry-companion' ), implode( ', ', array_slice( $bad, 0, 5 ) ) ) ) );
		}
	}

	/**
	 * Assigns the categories and tags this site has.
	 *
	 * @param int                     $id    Page.
	 * @param string                  $type  Post type.
	 * @param array<string, string[]> $terms Taxonomy => addresses (slugs).
	 *
	 * @return string[] What is missing here.
	 * @phpstan-return list<string>
	 */
	private static function write_terms( int $id, string $type, array $terms ): array {
		$notes = array();
		foreach ( UpdateSentry_Companion_Pages::taxonomies( $type ) as $taxonomy ) {
			$ids  = array();
			$lost = array();
			foreach ( $terms[ $taxonomy ] ?? array() as $slug ) {
				$term = get_term_by( 'slug', $slug, $taxonomy );
				if ( false === $term && self::TEMPLATE_KINDS === $taxonomy ) { // Elementor makes it with the first template of a kind.
					$made = wp_insert_term( $slug, $taxonomy, array( 'slug' => $slug ) );
					$term = is_wp_error( $made ) ? false : get_term( $made['term_id'], $taxonomy );
				}
				if ( $term instanceof WP_Term ) {
					$ids[] = $term->term_id;
				} else {
					$lost[] = $slug;
				}
			}
			wp_set_object_terms( $id, $ids, $taxonomy );
			if ( array() !== $lost ) {
				/* translators: 1: kind, such as category, 2: names. */
				$notes[] = sprintf( __( 'Not here, so not assigned (%1$s): %2$s.', 'updatesentry-companion' ), $taxonomy, implode( ', ', $lost ) );
			}
		}

		return $notes;
	}

	/**
	 * Deletes the styles Elementor made for a page; the next visit makes them again.
	 *
	 * @param int $id Page.
	 *
	 * @return void
	 */
	private static function clear_styles( int $id ): void {
		$class = '\Elementor\Core\Files\CSS\Post';
		if ( class_exists( $class ) && is_callable( array( $class, 'create' ) ) ) {
			try {
				$class::create( $id )->delete();
			} catch ( \Throwable $e ) {
				unset( $e ); // The app empties all caches afterwards anyway.
			}
		}
	}

	/**
	 * Lets Elementor Pro make its list of what is shown where again. It normally does when somebody saves in its editor.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If it can't.
	 */
	public static function refresh_conditions(): void {
		$class = '\ElementorPro\Modules\ThemeBuilder\Module';
		if ( ! class_exists( $class ) || ! is_callable( array( $class, 'instance' ) ) ) {
			return;
		}
		try {
			$class::instance()->get_conditions_manager()->get_cache()->regenerate();
		} catch ( \Throwable $e ) {
			/* translators: %s: reason. */
			throw new \RuntimeException( esc_html( sprintf( __( 'Elementor Pro could not make its list of display conditions again: %s', 'updatesentry-companion' ), wp_strip_all_tags( $e->getMessage() ) ) ) );
		}
	}

	/**
	 * Returns the dates of a page.
	 *
	 * @param int $id Page.
	 *
	 * @return array<string, string> Column => date.
	 */
	public static function dates( int $id ): array {
		global $wpdb;

		$dates = $wpdb->get_row( $wpdb->prepare( "SELECT post_date, post_date_gmt, post_modified, post_modified_gmt FROM $wpdb->posts WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As it is now.

		return array_map( 'strval', (array) $dates );
	}

	/**
	 * Gives a page its old dates: WordPress always notes the time of a change itself.
	 *
	 * @param int                   $id    Page.
	 * @param array<string, string> $dates Columns.
	 *
	 * @return void
	 */
	public static function set_dates( int $id, array $dates ): void {
		global $wpdb;

		if ( array() !== $dates ) {
			$wpdb->update( $wpdb->posts, $dates, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function for it.
			clean_post_cache( $id );
		}
	}
}
