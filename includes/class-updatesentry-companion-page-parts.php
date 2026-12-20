<?php
/**
 * Tells which of the things a page uses a site has.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * A page only works where its builder, widgets, blocks, shared classes and colors, template and files are. The app asks
 * the clone first, then the live site: what both lack isn't the deploy's problem.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 * @phpstan-type Template array{type: string, name: string}
 * @phpstan-type Parts array{widgets: list<string>, elements: list<string>, blocks: list<string>, classes: list<string>, variables: list<string>, globals: list<string>, menus: list<string>, templates: list<Template>, terms: array<string, list<string>>, uploads: list<string>, files: list<string>, landing: list<string>}
 */
class UpdateSentry_Companion_Page_Parts {

	/**
	 * Parts that are lists of names.
	 */
	public const LISTS = array( 'widgets', 'elements', 'blocks', 'classes', 'variables', 'globals', 'menus', 'uploads', 'files', 'landing' );

	/**
	 * Builders by what defines their version.
	 */
	private const BUILDERS = array(
		'elementor'     => 'ELEMENTOR_VERSION',
		'elementor-pro' => 'ELEMENTOR_PRO_VERSION',
		'thrive'        => 'TVE_VERSION',
		'divi'          => 'ET_BUILDER_VERSION',
		'wpbakery'      => 'WPB_VC_VERSION',
		'bricks'        => 'BRICKS_VERSION',
		'beaver'        => 'FL_BUILDER_VERSION',
		'oxygen'        => 'CT_VERSION',
		'breakdance'    => '__BREAKDANCE_VERSION',
	);

	/**
	 * Fields that say which builder made a page, with the value they have then. Empty: any.
	 */
	private const MARKS = array(
		'_elementor_edit_mode'   => array( 'elementor', 'builder' ),
		'tve_updated_post'       => array( 'thrive', '' ),
		'_et_pb_use_builder'     => array( 'divi', 'on' ),
		'_wpb_vc_js_status'      => array( 'wpbakery', 'true' ),
		'_bricks_page_content_2' => array( 'bricks', '' ),
		'_fl_builder_enabled'    => array( 'beaver', '1' ),
		'ct_builder_shortcodes'  => array( 'oxygen', '' ),
		'_ct_builder_json'       => array( 'oxygen', '' ),
		'_breakdance_data'       => array( 'breakdance', '' ),
	);

	/**
	 * Lists the builders that are active on this site.
	 *
	 * @return array<string, string> Builder => version.
	 */
	public static function builders(): array {
		$out = array();
		foreach ( self::BUILDERS as $name => $constant ) {
			if ( defined( $constant ) ) {
				$out[ $name ] = (string) constant( $constant );
			}
		}

		return $out;
	}

	/**
	 * Tells what a page was made with.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return string Builder, `blocks` for the block editor, `classic` for plain text.
	 */
	public static function builder_of( array $page ): string {
		if ( UpdateSentry_Companion_Page_Thrive::made( $page ) ) {
			return 'thrive';
		}
		foreach ( self::MARKS as $key => list( $name, $want ) ) {
			$value = $page['meta'][ $key ][0] ?? '';
			if ( '' !== $value && ( '' === $want || $want === $value ) ) {
				return $name;
			}
		}

		return has_blocks( $page['post']['post_content'] ) ? 'blocks' : 'classic';
	}

	/**
	 * Returns the parts of a list that this site doesn't have.
	 *
	 * @param array $parts Parts.
	 * @phpstan-param Parts $parts
	 *
	 * @return array Those missing.
	 * @phpstan-return Parts
	 */
	public static function missing( array $parts ): array {
		$has = array(
			'widgets'   => array( self::class, 'has_widget' ),
			'elements'  => array( self::class, 'has_element' ),
			'blocks'    => array( self::class, 'has_block' ),
			'classes'   => array( self::class, 'has_class' ),
			'variables' => array( self::class, 'has_variable' ),
			'globals'   => array( self::class, 'has_global' ),
			'menus'     => array( self::class, 'has_menu' ),
			'uploads'   => array( self::class, 'has_upload' ),
			'files'     => array( self::class, 'may_have_file' ),
			'landing'   => array( UpdateSentry_Companion_Page_Thrive::class, 'has_landing_page' ),
		);
		foreach ( self::LISTS as $kind ) {
			$parts[ $kind ] = array_values(
				array_filter(
					$parts[ $kind ],
					static function ( string $name ) use ( $has, $kind ): bool {
						try {
							return ! call_user_func( $has[ $kind ], $name );
						} catch ( \Throwable $e ) { // A plugin that changed: better ask than be wrong.
							return true;
						}
					}
				)
			);
		}

		$parts['templates'] = array_values(
			array_filter(
				$parts['templates'],
				static function ( array $template ): bool {
					return ! self::has_template( $template['type'], $template['name'] );
				}
			)
		);
		foreach ( $parts['terms'] as $taxonomy => $slugs ) {
			$parts['terms'][ $taxonomy ] = array_values(
				array_filter(
					$slugs,
					static function ( string $slug ) use ( $taxonomy ): bool {
						if ( UpdateSentry_Companion_Page_Writer::TEMPLATE_KINDS === $taxonomy ) {
							return ! taxonomy_exists( $taxonomy ); // The names in it are made when a template needs them.
						}

						return ! taxonomy_exists( $taxonomy ) || false === get_term_by( 'slug', $slug, $taxonomy );
					}
				)
			);
			if ( array() === $parts['terms'][ $taxonomy ] ) {
				unset( $parts['terms'][ $taxonomy ] );
			}
		}

		return $parts;
	}

	/**
	 * Returns Elementor itself.
	 *
	 * @return object|null Its main object, or null without it.
	 */
	public static function elementor(): ?object {
		$class = '\Elementor\Plugin';

		return class_exists( $class ) && isset( $class::$instance ) ? $class::$instance : null;
	}

	/**
	 * Tells whether Elementor knows a widget.
	 *
	 * @param string $name Widget.
	 *
	 * @return bool True when it does.
	 */
	private static function has_widget( string $name ): bool {
		$elementor = self::elementor();

		return null !== $elementor && null !== $elementor->widgets_manager->get_widget_types( $name );
	}

	/**
	 * Tells whether Elementor knows a kind of element, such as `container`.
	 *
	 * @param string $name Element.
	 *
	 * @return bool True when it does.
	 */
	private static function has_element( string $name ): bool {
		$elementor = self::elementor();

		return null !== $elementor && null !== $elementor->elements_manager->get_element_types( $name );
	}

	/**
	 * Tells whether a block is registered.
	 *
	 * @param string $name Block.
	 *
	 * @return bool True when it is. Some plugins only register theirs in the browser.
	 */
	private static function has_block( string $name ): bool {
		return WP_Block_Type_Registry::get_instance()->is_registered( $name );
	}

	/**
	 * Tells whether Elementor has a global class.
	 *
	 * @param string $id Class.
	 *
	 * @return bool True when it has.
	 */
	private static function has_class( string $id ): bool {
		return isset( self::classes( array( $id ) )[ $id ] );
	}

	/**
	 * Reads global classes of Elementor.
	 *
	 * @param string[] $ids Classes.
	 *
	 * @return array<string, array<string, mixed>> Those that exist.
	 */
	private static function classes( array $ids ): array {
		$class = '\Elementor\Modules\GlobalClasses\Global_Classes_Repository';
		if ( null === self::elementor() || ! class_exists( $class ) || ! is_callable( array( $class, 'make' ) ) ) {
			return array();
		}
		$repository = $class::make();
		if ( is_callable( array( $repository, 'get_by_ids' ) ) ) {
			return $repository->get_by_ids( $ids );
		}

		// Before 4.1 all classes were in one field.
		return array_intersect_key( $repository->all()->get_items()->all(), array_flip( $ids ) );
	}

	/**
	 * Returns the names people gave to global classes of Elementor.
	 *
	 * @param string[] $ids Classes.
	 *
	 * @return array<string, string> Class => name.
	 */
	public static function class_names( array $ids ): array {
		try {
			return array_map(
				static function ( array $item ): string {
					return (string) ( $item['label'] ?? '' );
				},
				array() === $ids ? array() : self::classes( $ids )
			);
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Tells whether Elementor has a variable.
	 *
	 * @param string $id Variable.
	 *
	 * @return bool True when it has.
	 */
	private static function has_variable( string $id ): bool {
		$elementor = self::elementor();
		if ( null === $elementor ) {
			return false;
		}
		$saved = $elementor->kits_manager->get_active_kit()->get_json_meta( '_elementor_global_variables' );
		$item  = $saved['data'][ $id ] ?? null;

		return is_array( $item ) && empty( $item['deleted'] );
	}

	/**
	 * Tells whether Elementor has a global color or font, or Thrive Architect a style for the whole site.
	 *
	 * @param string $name For example `colors?id=primary` or `thrive-color?id=3`.
	 *
	 * @return bool True when it has.
	 */
	private static function has_global( string $name ): bool {
		if ( 0 === strpos( $name, 'thrive-' ) ) {
			return null !== UpdateSentry_Companion_Page_Thrive::style( $name );
		}
		$elementor = self::elementor();
		if ( null === $elementor ) {
			return false;
		}
		list( $kind, $id ) = explode( '?id=', $name, 2 );

		$kit = $elementor->kits_manager->get_active_kit();
		foreach ( array( 'system_', 'custom_' ) as $group ) {
			if ( in_array( $id, array_column( (array) $kit->get_settings( $group . $kind ), '_id' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tells whether a menu exists.
	 *
	 * @param string $slug Its address.
	 *
	 * @return bool True when it does.
	 */
	private static function has_menu( string $slug ): bool {
		return null !== UpdateSentry_Companion_Page_Menus::find( $slug );
	}

	/**
	 * Tells whether the theme or a plugin has a page template.
	 *
	 * @param string $type Post type.
	 * @param string $name Template.
	 *
	 * @return bool True when it has.
	 */
	private static function has_template( string $type, string $name ): bool {
		if ( '' === $name || 'default' === $name ) {
			return true;
		}
		$templates = wp_get_theme()->get_page_templates( null, $type );

		return isset( $templates[ $name ] );
	}

	/**
	 * Tells whether a file is in the uploads folder.
	 *
	 * @param string $file Path below it.
	 *
	 * @return bool True when it is.
	 */
	private static function has_upload( string $file ): bool {
		return 0 === validate_file( $file ) && is_file( wp_upload_dir( null, false )['basedir'] . '/' . $file );
	}

	/**
	 * Tells whether files of a kind may be uploaded here.
	 *
	 * @param string $name File name.
	 *
	 * @return bool True when they may.
	 */
	public static function may_have_file( string $name ): bool {
		return 0 === preg_match( '/\.(?:ph(?:p\d?|ar|t|tml|ps)|cgi|pl|py|asp|aspx|jsp|sh|htaccess|user\.ini)(?:\.|$)/i', $name ) && false !== wp_check_filetype( $name )['type'];
	}
}
