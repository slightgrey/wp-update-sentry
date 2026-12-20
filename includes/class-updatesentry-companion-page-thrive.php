<?php
/**
 * Knows how Thrive Architect stores pages.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Thrive Architect keeps a page in its fields. Popups (lightboxes), headers, footers and symbols are posts of their own,
 * and so are the settings of a form, of its file upload and of a block that is only shown on conditions. The page names
 * those three by number or key: they are parts of it, and the app brings them along without asking.
 *
 * Checked with Thrive Architect 11.5.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 */
class UpdateSentry_Companion_Page_Thrive {

	/**
	 * Post types that people see and use in several pages.
	 */
	private const TEMPLATES = array( 'tcb_lightbox', 'tcb_symbol' );

	/**
	 * Post types that are parts of a page, and what they are.
	 */
	private const PARTS = array(
		'_tcb_form_settings' => 'form',
		'_tcb_file_upload'   => 'upload',
		'tve_cond_display'   => 'conditional',
	);

	/**
	 * Taxonomy that tells headers and footers from other symbols.
	 */
	private const KINDS = 'tcb_symbols_tax';

	/**
	 * Field with the key of a conditional block.
	 */
	private const GROUP_KEY = 'key';

	/**
	 * Pictures for Thrive's own lists, and a note about a file that it makes when somebody looks at the page.
	 */
	private const OWN_FIELDS = '/^(?:_tcb_template_thumb|_tve_css_file_checked_.*)$/';

	/**
	 * Options with styles for the whole site, by how a page names them.
	 */
	private const STYLES = array(
		'color'      => 'thrv_global_colours',
		'gradient'   => 'thrv_global_gradients',
		'button'     => 'tve_global_button_styles',
		'section'    => 'tve_global_section_styles',
		'contentbox' => 'tve_global_contentbox_styles',
		'link'       => 'tve_global_link_styles',
		'text'       => 'tve_global_text_styles',
	);

	/**
	 * Lists the post types that belong to Thrive Architect.
	 *
	 * @return string[] Post types.
	 * @phpstan-return list<string>
	 */
	public static function types(): array {
		return array_merge( self::TEMPLATES, array_keys( self::PARTS ) );
	}

	/**
	 * Tells whether a post type is Thrive Architect's.
	 *
	 * @param string $type Post type.
	 *
	 * @return bool True when it is.
	 */
	public static function has_type( string $type ): bool {
		return in_array( $type, self::types(), true );
	}

	/**
	 * Tells whether a post type is a part of a page, which nobody opens.
	 *
	 * @param string $type Post type.
	 *
	 * @return bool True when it is.
	 */
	public static function is_part( string $type ): bool {
		return isset( self::PARTS[ $type ] );
	}

	/**
	 * Tells whether Thrive Architect is active here.
	 *
	 * @return bool True when it is. It never registers all of its post types.
	 */
	public static function is_active(): bool {
		return post_type_exists( 'tcb_lightbox' );
	}

	/**
	 * Tells whether a field of Thrive's stays on its site.
	 *
	 * @param string $key Field.
	 *
	 * @return bool True when it is neither sent nor compared.
	 */
	public static function is_own_field( string $key ): bool {
		return 1 === preg_match( self::OWN_FIELDS, $key );
	}

	/**
	 * Tells whether Thrive Architect shows a page.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return bool True when it does. A page can still have the content of another builder.
	 */
	public static function made( array $page ): bool {
		return self::has_type( $page['post']['post_type'] )
			|| ! in_array( $page['meta']['tve_landing_page'][0] ?? '', array( '', '0' ), true )
			|| '1' === ( $page['meta']['tcb_editor_enabled'][0] ?? '' );
	}

	/**
	 * Returns what kind of template or part something is.
	 *
	 * @param array $page Template or part.
	 * @phpstan-param Page $page
	 *
	 * @return string Kind, such as `popup`, `header` or `form`.
	 */
	public static function kind( array $page ): string {
		$type = $page['post']['post_type'];
		if ( 'tcb_symbol' === $type ) {
			$kinds = $page['terms'][ self::KINDS ] ?? array();

			return in_array( 'headers', $kinds, true ) ? 'header' : ( in_array( 'footers', $kinds, true ) ? 'footer' : 'symbol' );
		}

		return self::PARTS[ $type ] ?? 'popup';
	}

	/**
	 * Names a part after the page it belongs to: Thrive calls them all the same.
	 *
	 * @param string $type   Post type.
	 * @param string $title  Title.
	 * @param int    $owner  Page it belongs to.
	 *
	 * @return string Title.
	 */
	public static function title( string $type, string $title, int $owner ): string {
		return self::is_part( $type ) && $owner > 0 ? (string) get_post_field( 'post_title', $owner, 'raw' ) : $title;
	}

	/**
	 * Keeps only forms that belong to something the app knows: those of Thrive Leads have their own place there.
	 *
	 * @param string $type   Post type.
	 * @param int    $owner  What it belongs to.
	 *
	 * @return bool Whether to list it.
	 */
	public static function is_listed( string $type, int $owner ): bool {
		if ( ! self::is_part( $type ) || 0 === $owner ) {
			return true;
		}
		$used_in = (string) get_post_type( $owner );

		return in_array( $used_in, UpdateSentry_Companion_Pages::TYPES, true ) || self::has_type( $used_in );
	}

	/**
	 * Finds the conditional blocks in a text.
	 *
	 * @param string $text Text.
	 *
	 * @return int[] Their numbers.
	 * @phpstan-return list<int>
	 */
	public static function conditionals( string $text ): array {
		global $wpdb;

		if ( false === strpos( $text, '[tve_conditional_display' ) || 0 === preg_match_all( '/\[tve_conditional_display\s[^\]]*?group=\\\\*["\']?([\w.-]+)/', $text, $m ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_unique( $m[1] ) as $key ) {
			$id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As it is now.
				$wpdb->prepare(
					"SELECT p.ID FROM $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID WHERE p.post_type = 'tve_cond_display' AND p.post_status = 'publish' AND m.meta_key = %s AND m.meta_value = %s ORDER BY p.post_date DESC, p.ID DESC LIMIT 1",
					self::GROUP_KEY,
					$key
				)
			);
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Finds the styles for the whole site that a text uses.
	 *
	 * @param string $text Text.
	 *
	 * @return string[] For example `thrive-color?id=3`.
	 * @phpstan-return list<string>
	 */
	public static function styles( string $text ): array {
		if ( false === strpos( $text, 'tcb-' ) ) {
			return array();
		}
		preg_match_all( '/--tcb-(color|gradient)-(\d+)\b|\btcb-global-(button|section|contentbox|link|text)-([\w-]+)/', $text, $all, PREG_SET_ORDER );
		$out = array();
		foreach ( $all as $m ) {
			$out[ 'thrive-' . ( '' !== $m[1] ? $m[1] . '?id=' . $m[2] : ( $m[3] ?? '' ) . '?id=' . ( $m[4] ?? '' ) ) ] = true;
		}

		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Returns a style for the whole site.
	 *
	 * @param string $name For example `thrive-color?id=3`.
	 *
	 * @return string|null Its name, or null when this site doesn't have it.
	 */
	public static function style( string $name ): ?string {
		if ( 1 !== preg_match( '/^thrive-(\w+)\?id=(.+)$/D', $name, $m ) || ! isset( self::STYLES[ $m[1] ] ) ) {
			return null;
		}
		$all = get_option( self::STYLES[ $m[1] ], array() );
		foreach ( is_array( $all ) ? $all : array() as $key => $style ) {
			// Colors and gradients have their number inside, the others are listed by it.
			$id = in_array( $m[1], array( 'color', 'gradient' ), true ) ? $style['id'] ?? '' : $key;
			if ( (string) $id === $m[2] ) {
				return (string) ( $style['name'] ?? '' );
			}
		}

		return null;
	}

	/**
	 * Returns the fields of a page without files in the uploads folder: the styles are in the page then. Thrive reads
	 * them from there whenever the file is missing.
	 *
	 * @param array<string, string[]> $meta Fields.
	 * @phpstan-param array<string, list<string>> $meta
	 *
	 * @return array<string, string[]> Fields.
	 * @phpstan-return array<string, list<string>>
	 */
	public static function without_files( array $meta ): array {
		$dir = wp_upload_dir( null, false )['basedir'] . '/thrive/';
		foreach ( array_keys( $meta ) as $key ) {
			$name = $meta[ $key ][0] ?? '';
			if ( 1 !== preg_match( '/^_tve_(base\w*)_css_file$/D', (string) $key, $m ) || '' === $name || 0 !== validate_file( $name ) || ! is_file( $dir . $name ) ) {
				continue;
			}
			$css = (string) file_get_contents( $dir . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			if ( UpdateSentry_Companion_Pages::is_text( $css ) ) {
				$meta[ "_tve_{$m[1]}_inline_css" ] = array( $css );
				unset( $meta[ $key ] );
			}
		}

		return $meta;
	}

	/**
	 * Tells whether this site has downloaded a landing page template.
	 *
	 * @param string $name Template.
	 *
	 * @return bool True when it has.
	 */
	public static function has_landing_page( string $name ): bool {
		$all = get_option( 'thrive_tcb_download_lp', array() );

		return is_array( $all ) && isset( $all[ $name ] );
	}

	/**
	 * Keeps Thrive from noting that a page has no fonts of its own when somebody looks at it for the first time: the
	 * page would seem to be edited. Thrive reads a missing note the same way.
	 *
	 * @param mixed  $done  Null unless something else saved the field.
	 * @param int    $id    Page.
	 * @param string $key   Field.
	 * @param mixed  $value Value to add.
	 *
	 * @return mixed True to skip it.
	 */
	public static function skip_empty_fonts( $done, $id, $key, $value ) {
		return null === $done && array() === $value && 0 === strpos( (string) $key, 'thrive_tcb_post_fonts' ) ? true : $done;
	}

	/**
	 * Keeps Thrive from changing pages on its own while they are saved or go to the trash, which would look as if
	 * somebody had edited them after the deploy: it saves a page's popup again under another title, and notes whether
	 * the page has blocks. That note comes with the page. Thrive still copies its fields into the page's revision.
	 *
	 * @return void
	 */
	public static function hold_back(): void {
		remove_action( 'post_updated', array( 'TCB\Lightspeed\Gutenberg', 'update_post' ) );
		$name = 'tve_save_post_callback';
		if ( ! function_exists( $name ) || false === has_action( 'save_post', $name ) ) {
			return;
		}
		remove_action( 'save_post', $name );
		add_action(
			'save_post',
			static function ( $id ): void {
				if ( false !== wp_is_post_revision( $id ) ) {
					tve_save_post_callback( $id );
				}
			}
		);
	}
}
