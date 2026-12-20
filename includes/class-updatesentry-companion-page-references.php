<?php
/**
 * Finds and changes the numbers by which a page refers to images, pages and templates.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * WordPress refers to things by number. What existed when the app copied the site has the same number in the clone and
 * on the live site. What was made in the clone since gets another one on the live site, and that is what this class is
 * about: it knows where Elementor, the block editor and WordPress keep such numbers.
 *
 * In the clone it finds them (`convert()` without numbers to change, then `found()`); on the live site it changes them.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 * @phpstan-import-type Menu from UpdateSentry_Companion_Page_Menus
 * @phpstan-type Found array{media: list<int>, posts: array<int, string>, places: array<int, list<string>>, widgets: list<string>, elements: list<string>, blocks: list<string>, classes: list<string>, variables: list<string>, globals: list<string>, menus: list<string>, with: list<int>}
 */
class UpdateSentry_Companion_Page_References {

	/**
	 * Fields that hold the number of an image.
	 */
	private const IMAGE_FIELDS = '/^(?:_thumbnail_id|_yoast_wpseo_(?:opengraph|twitter)-image-id|rank_math_(?:facebook|twitter)_image_id)$/';

	/**
	 * Settings of blocks and widgets that hold the number of an image or another file.
	 */
	private const IMAGE_KEYS = '/^(?:mediaid|imageid|attachmentid|backgroundid|backgroundimageid|posterid|image_id|attachment_id)$/i';

	/**
	 * Settings that hold the number of a page or of something saved to use in several pages, and what it is.
	 */
	private const POST_KEYS = array(
		'template_id'  => 'template',
		'templateID'   => 'template',
		'popup'        => 'template',
		'popup_id'     => 'template',
		'component_id' => 'template',
		'ref'          => 'template',
		'l_id'         => 'template',
		'lightbox_id'  => 'template',
		'post_id'      => 'link',
		'page_id'      => 'link',
	);

	/**
	 * Fields that hold the number of a template.
	 */
	private const TEMPLATE_FIELDS = array( '_tve_header', '_tve_footer' );

	/**
	 * How texts of Thrive Architect name popups, symbols and the settings of forms, and how all name a page in styles.
	 */
	private const NAMED = array(
		'l_id'           => '/((?:&quot;|\\\\*")l_id(?:&quot;|\\\\*"):\s*(?:&quot;|\\\\*")?)(\d+)/',
		'lightbox_'      => '/(\btve_thrive_lightbox_)(\d+)/',
		'thrv_symbol_'   => '/(\bthrv_symbol_)(\d+)/',
		'post_symbol__'  => '/(__CONFIG_post_symbol__\{[^\d}]*)(\d+)/',
		'thrive_symbol ' => '/(\bthrive_symbol id=\\\\*[\'"])(\d+)/',
		'settings-id'    => '/(\bdata-settings-id=\\\\*["\'])(\d+)/',
		'__FILE_SETUP__' => '/(__FILE_SETUP__)(\d+)(?=__FILE_SETUP__)/',
		'page-id-'       => '/(?<![\w-])(page-id-)(\d+)/',
		'postid-'        => '/(?<![\w-])(postid-)(\d+)/',
	);

	/**
	 * Settings that probably hold a number of something, by their name.
	 */
	private const ID_KEYS = '/(?:^|[_-])(?:ids?|posts?|pages?|images?|gallery|attachments?|templates?|media)$|(?:Id|ID|Ids|IDs)$/';

	/**
	 * A block's opening comment, as WordPress's own parser reads it.
	 */
	private const BLOCK = '/(<!--\s+wp:)((?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)(\s+)({(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?})(\s+\/?-->)/s';

	/**
	 * Highest number both sites have in common.
	 *
	 * @var int
	 */
	private int $since;

	/**
	 * Numbers of files: old => new.
	 *
	 * @var array<int, int>
	 */
	private array $media;

	/**
	 * Numbers of pages and other posts: old => new.
	 *
	 * @var array<int, int>
	 */
	private array $posts;

	/**
	 * Addresses to change, if any.
	 *
	 * @var UpdateSentry_Companion_Page_Links|null
	 */
	private ?UpdateSentry_Companion_Page_Links $links;

	/**
	 * Host and port of the site the pages come from.
	 *
	 * @var string
	 */
	private string $host;

	/**
	 * Post types of the new numbers met so far; empty for a number nothing has.
	 *
	 * @var array<int, string>
	 */
	private array $types = array();

	/**
	 * What was found.
	 *
	 * @var array
	 * @phpstan-var Found
	 */
	private array $found;

	/**
	 * Sets up the numbers.
	 *
	 * @param int                                    $since Highest number both sites have in common.
	 * @param array<int, int>                        $media Numbers of files: old => new.
	 * @param array<int, int>                        $posts Numbers of pages and other posts: old => new.
	 * @param UpdateSentry_Companion_Page_Links|null $links Addresses to change.
	 */
	public function __construct( int $since, array $media = array(), array $posts = array(), ?UpdateSentry_Companion_Page_Links $links = null ) {
		$this->since = $since;
		$this->media = $media;
		$this->posts = $posts;
		$this->links = $links;
		$this->host  = null === $links ? (string) preg_replace( '#^https?://([^/]+).*$#i', '$1', home_url() ) : $links->host();
		$this->reset();
	}

	/**
	 * Forgets what was found, for the next page.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->found = array(
			'media'     => array(),
			'posts'     => array(),
			'places'    => array(),
			'widgets'   => array(),
			'elements'  => array(),
			'blocks'    => array(),
			'classes'   => array(),
			'variables' => array(),
			'globals'   => array(),
			'menus'     => array(),
			'with'      => array(),
		);
	}

	/**
	 * Returns what the pages since the last reset refer to: new files, new posts with what they are used as, and the
	 * places with a new number that this class doesn't know, by number. `with` are parts of the page, new or not.
	 *
	 * @return array Findings.
	 * @phpstan-return Found
	 */
	public function found(): array {
		$found = $this->found;
		foreach ( $found['places'] as $id => $places ) {
			$found['places'][ $id ] = array_values( array_unique( $places ) );
		}
		foreach ( array( 'media', 'widgets', 'elements', 'blocks', 'classes', 'variables', 'globals', 'menus', 'with' ) as $kind ) {
			$found[ $kind ] = array_values( array_unique( $found[ $kind ] ) );
		}

		return $found;
	}

	/**
	 * Reads a page and changes its numbers and addresses.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return array Page for this site.
	 * @phpstan-return Page
	 */
	public function convert( array $page ): array {
		$parent = (int) $page['post']['post_parent'];
		if ( $parent > 0 ) {
			$page['post']['post_parent'] = (string) $this->post_number( $parent, 'parent' );
		}
		foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
			$page['post'][ $field ] = $this->text( $page['post'][ $field ], '' );
		}
		foreach ( $page['meta'] as $key => $values ) {
			foreach ( $values as $i => $value ) {
				$page['meta'][ $key ][ $i ] = $this->field( (string) $key, $value );
			}
		}

		return $page;
	}

	/**
	 * Reads a menu and changes its numbers and addresses.
	 *
	 * @param array $menu Menu.
	 * @phpstan-param Menu $menu
	 *
	 * @return array Menu for this site.
	 * @phpstan-return Menu
	 */
	public function convert_menu( array $menu ): array {
		foreach ( $menu['items'] as $i => $item ) {
			foreach ( array( 'title', 'description', 'url' ) as $name ) {
				$item[ $name ] = $this->text( $item[ $name ], 'menu' );
			}
			if ( 'post_type' === $item['type'] ) {
				$item['object_id'] = $this->post_number( $item['object_id'], 'menu' );
			}
			$menu['items'][ $i ] = $item;
		}

		return $menu;
	}

	/**
	 * Returns the items of a menu that still have an address of the old site.
	 *
	 * @param array $menu Menu that was converted.
	 * @phpstan-param Menu $menu
	 *
	 * @return string[] Their names.
	 */
	public function left_in_menu( array $menu ): array {
		$left = array();
		foreach ( $menu['items'] as $item ) {
			if ( null !== $this->links && $this->links->is_left( $item['title'] . ' ' . $item['description'] . ' ' . $item['url'] ) ) {
				$left[] = $item['title'];
			}
		}

		return $left;
	}

	/**
	 * Returns the fields of a page that still have an address of the old site.
	 *
	 * @param array $page Page that was converted.
	 * @phpstan-param Page $page
	 *
	 * @return string[] Names.
	 */
	public function left( array $page ): array {
		$left = array();
		if ( null === $this->links ) {
			return $left;
		}
		foreach ( $page['post'] as $name => $value ) {
			if ( $this->links->is_left( $value ) ) {
				$left[] = $name;
			}
		}
		foreach ( $page['meta'] as $key => $values ) {
			foreach ( $values as $value ) {
				if ( $this->links->is_left( $value ) ) {
					$left[] = (string) $key;
				}
			}
		}

		return array_values( array_unique( $left ) );
	}

	/**
	 * Converts a field of a page.
	 *
	 * @param string $key   Name.
	 * @param string $value Value as it is stored.
	 *
	 * @return string Value to store.
	 */
	private function field( string $key, string $value ): string {
		if ( 1 === preg_match( '/^\d+$/D', $value ) ) {
			if ( 1 === preg_match( self::IMAGE_FIELDS, $key ) ) {
				return (string) $this->media_number( (int) $value );
			}
			if ( in_array( $key, self::TEMPLATE_FIELDS, true ) ) {
				return (string) $this->post_number( (int) $value, 'template' );
			}
			$this->note_unknown( (int) $value, $key );

			return $value;
		}

		if ( '_elementor_data' === $key ) {
			$data = json_decode( $value, true );
			if ( is_array( $data ) ) {
				$new = $this->tree( $data, '', true );

				return $new === $data ? $value : (string) wp_json_encode( $new );
			}
		}

		if ( UpdateSentry_Companion_Pages::CONDITIONS === $key && is_serialized( $value ) ) {
			$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No classes; a damaged value is kept.
			if ( is_array( $data ) ) {
				$new = array_map( array( $this, 'condition' ), $data );

				return $new === $data ? $value : serialize( $new ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As WordPress stores it.
			}
		}

		if ( is_serialized( $value ) ) {
			// Other objects would lose their class: their field stays as it is.
			if ( 0 === preg_match( '/(?:^|[;{}])[OCE]:\d+:"(?!stdClass")/', $value ) ) {
				$data = @unserialize( trim( $value ), array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No classes; a damaged value is kept.
				if ( is_array( $data ) ) {
					$this->note_list( $data, $key );
				}
				if ( is_array( $data ) || $data instanceof \stdClass || is_string( $data ) ) {
					$before = serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- To see whether anything changed.
					$after  = serialize( $this->tree( $data, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As WordPress stores it.

					return $before === $after ? $value : $after;
				}
			}

			return $value;
		}

		return $this->text( $value, $key );
	}

	/**
	 * Converts a condition of Elementor Pro: where a template is shown.
	 *
	 * @param mixed $value For example `include/singular/page/12`. Numbers of categories and people stay as they are.
	 *
	 * @return mixed Condition for this site.
	 */
	private function condition( $value ) {
		$parts = is_string( $value ) ? explode( '/', $value ) : array();
		if ( 4 !== count( $parts ) || ! self::is_number( $parts[3] )
			|| ( ! in_array( $parts[2], array( 'child_of', 'any_child_of' ), true ) && ! post_type_exists( $parts[2] ) ) ) {
			return $value;
		}
		$parts[3] = (string) $this->post_number( (int) $parts[3], 'condition' );

		return implode( '/', $parts );
	}

	/**
	 * Converts settings: those of Elementor, of blocks, and of fields.
	 *
	 * @param mixed  $data  Setting, or settings below each other.
	 * @param string $place Widget, block or field they belong to.
	 * @param bool   $texts Whether to convert texts too. Those of blocks are converted with the page's text.
	 *
	 * @return mixed Converted settings.
	 */
	private function tree( $data, string $place, bool $texts ) {
		if ( is_string( $data ) ) {
			return $texts ? $this->text( $data, $place ) : $data;
		}
		$is_object = $data instanceof \stdClass;
		if ( ! $is_object && ! is_array( $data ) ) {
			return $data;
		}
		$list = $is_object ? get_object_vars( $data ) : $data;

		if ( isset( $list['elType'] ) && is_string( $list['elType'] ) ) {
			$place = $list['elType'];
			if ( 'widget' === $place && is_string( $list['widgetType'] ?? null ) ) {
				$place                    = $list['widgetType'];
				$this->found['widgets'][] = $place;
				$menu                     = 'nav-menu' === $place && is_array( $list['settings'] ?? null ) ? $list['settings']['menu'] ?? '' : '';
				if ( is_string( $menu ) && '' !== $menu ) {
					$this->found['menus'][] = $menu;
				}
			} else {
				$this->found['elements'][] = $place;
			}
		}

		$done = array();
		if ( isset( $list['$$type'] ) && is_string( $list['$$type'] ) ) {
			$done = $this->typed( $list );
		} elseif ( isset( $list['id'] ) && array_key_exists( 'url', $list ) && self::is_number( $list['id'] ) ) {
			$done['id'] = self::like( $list['id'], $this->media_number( (int) $list['id'] ) );
		} elseif ( isset( $list['id'], $list['type'] ) && 'component' === $list['type'] && self::is_number( $list['id'] ) ) {
			$done['id'] = self::like( $list['id'], $this->post_number( (int) $list['id'], 'template' ) );
		}

		foreach ( $list as $key => $value ) {
			if ( array_key_exists( $key, $done ) ) {
				$list[ $key ] = $done[ $key ];
			} elseif ( '__globals__' === $key && is_array( $value ) ) {
				$this->note_globals( $value );
			} elseif ( self::is_number( $value ) ) {
				$list[ $key ] = self::like( $value, $this->setting_number( (string) $key, (int) $value, $place ) );
			} elseif ( isset( self::POST_KEYS[ $key ] ) && is_array( $value ) && self::is_number( $value['value'] ?? null ) ) { // Elementor 4.
				$list[ $key ]['value'] = self::like( $value['value'], $this->post_number( (int) $value['value'], self::POST_KEYS[ $key ] ) );
			} elseif ( 'ids' === $key && is_array( $value ) ) {
				$list[ $key ] = array_map(
					function ( $id ) {
						return self::is_number( $id ) ? self::like( $id, $this->media_number( (int) $id ) ) : $id;
					},
					$value
				);
			} else {
				if ( is_array( $value ) && 1 === preg_match( self::ID_KEYS, (string) $key ) ) {
					$this->note_list( $value, '' === $place ? (string) $key : $place . ': ' . $key );
				}
				$list[ $key ] = $this->tree( $value, $place, $texts );
			}
		}

		return $is_object ? (object) $list : $list;
	}

	/**
	 * Converts a value of Elementor 4, which names its type.
	 *
	 * @param array<string, mixed> $value Value with `$$type`.
	 *
	 * @return array<string, mixed> Its changed parts.
	 */
	private function typed( array $value ): array {
		$type  = (string) $value['$$type'];
		$inner = $value['value'] ?? null;
		if ( '-attachment-id' === substr( $type, -14 ) && self::is_number( $inner ) ) {
			return array( 'value' => self::like( $inner, $this->media_number( (int) $inner ) ) );
		}
		if ( 'query' === $type && is_array( $inner ) && self::is_number( $inner['id']['value'] ?? null ) ) {
			$inner['id']['value'] = self::like( $inner['id']['value'], $this->post_number( (int) $inner['id']['value'], 'link' ) );

			return array( 'value' => $inner );
		}
		if ( 'classes' === $type && is_array( $inner ) ) {
			foreach ( $inner as $class ) {
				if ( is_string( $class ) && 0 === strpos( $class, 'g-' ) ) {
					$this->found['classes'][] = $class;
				}
			}
		} elseif ( is_string( $inner ) && 0 === strpos( $inner, 'e-gv-' ) ) {
			$this->found['variables'][] = $inner;
		}

		return array();
	}

	/**
	 * Converts a number in the settings of a block or widget.
	 *
	 * @param string $key   Name of the setting.
	 * @param int    $id    Number.
	 * @param string $place Widget, block or field.
	 *
	 * @return int Number for this site.
	 */
	private function setting_number( string $key, int $id, string $place ): int {
		if ( $id <= $this->since ) {
			return $id;
		}
		if ( isset( self::POST_KEYS[ $key ] ) ) {
			return $this->post_number( $id, self::POST_KEYS[ $key ] );
		}
		// The setting `id` of a block is an image's, a page's for a link in a menu, or the plugin's own.
		if ( 1 === preg_match( self::IMAGE_KEYS, $key ) || ( 'id' === $key && ( isset( $this->media[ $id ] ) || 'attachment' === $this->type( $id ) ) ) ) {
			return $this->media_number( $id );
		}
		if ( 'id' === $key && ( isset( $this->posts[ $id ] ) || '' !== $this->type( $id ) ) ) {
			return $this->post_number( $id, 'link' );
		}
		// Sizes and colors are numbers too.
		if ( 1 === preg_match( self::ID_KEYS, $key ) ) {
			$this->note_unknown( $id, '' === $place ? $key : $place . ': ' . $key );
		}

		return $id;
	}

	/**
	 * Converts a text: HTML, blocks, shortcodes and Elementor's dynamic tags.
	 *
	 * @param string $text  Text.
	 * @param string $place Widget or field it belongs to; empty for the page's text.
	 *
	 * @return string Text for this site.
	 */
	private function text( string $text, string $place ): string {
		if ( '' === $text ) {
			return $text;
		}

		if ( false !== strpos( $text, '<!-- wp:' ) ) {
			preg_match_all( '/<!--\s+wp:((?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s/', $text, $names );
			foreach ( $names[1] as $name ) {
				$this->found['blocks'][] = false === strpos( $name, '/' ) ? 'core/' . $name : $name;
			}
			$text = $this->replace(
				self::BLOCK,
				function ( array $m ): string {
					$settings = json_decode( $m[4] );
					if ( ! $settings instanceof \stdClass ) {
						return $m[0];
					}
					$before = wp_json_encode( $settings );
					$after  = $this->tree( $settings, $m[2], false );

					return wp_json_encode( $after ) === $before ? $m[0] : $m[1] . $m[2] . $m[3] . self::block_json( $after ) . $m[5];
				},
				$text
			);
		}

		$text = $this->replace(
			'/(\bwp-image-|\battachment_(?=\d+["\'\\\\])|\bdata-id=\\\\?["\'])(\d+)/',
			function ( array $m ): string {
				$id = (int) $m[2];
				// Thrive's symbols have their number there too.
				$symbol = 'd' === $m[1][0] && ! isset( $this->media[ $id ] ) && ( isset( $this->posts[ $id ] ) || 'tcb_symbol' === $this->type( $id ) );

				return $m[1] . ( $symbol ? $this->post_number( $id, 'template' ) : $this->media_number( $id ) );
			},
			$text
		);
		$text = $this->named( $text );
		$text = $this->replace(
			'~((?:' . preg_quote( $this->host, '~' ) . '[^\s"\'<>?]*|["\'(]/?)\?(?:[^\s"\'<>]*[&;])?(?:p|page_id|attachment_id)=)(\d+)~i',
			function ( array $m ): string {
				$id = (int) $m[2];

				return $m[1] . ( isset( $this->media[ $id ] ) ? $this->media[ $id ] : $this->post_number( $id, 'link' ) );
			},
			$text
		);
		if ( false !== strpos( $text, '[' ) ) {
			$text = $this->shortcodes( $text, $place );
		}

		return null === $this->links ? $text : $this->links->apply( $text );
	}

	/**
	 * Converts the numbers of popups, symbols, forms and pages in a text, and notes the other things of Thrive Architect.
	 *
	 * @param string $text Text.
	 *
	 * @return string Text.
	 */
	private function named( string $text ): string {
		foreach ( self::NAMED as $sign => $pattern ) {
			if ( false === strpos( $text, $sign ) ) {
				continue;
			}
			$part = in_array( $sign, array( 'settings-id', '__FILE_SETUP__' ), true );
			$role = in_array( $sign, array( 'page-id-', 'postid-' ), true ) ? 'link' : 'template';
			$text = $this->replace(
				$pattern,
				function ( array $m ) use ( $part, $role ): string {
					$id = (int) $m[2];
					if ( $part && $id > 0 ) {
						$this->found['with'][] = $id;
					}

					return $m[1] . $this->post_number( $id, $role );
				},
				$text
			);
		}
		if ( null === $this->links ) { // Only where the page is read. They keep their keys.
			foreach ( UpdateSentry_Companion_Page_Thrive::conditionals( $text ) as $id ) {
				$this->found['with'][] = $id;
				$this->post_number( $id, 'template' );
			}
			$this->found['globals'] = array_merge( $this->found['globals'], UpdateSentry_Companion_Page_Thrive::styles( $text ) );
		}

		return $text;
	}

	/**
	 * Converts the shortcodes in a text.
	 *
	 * @param string $text  Text.
	 * @param string $place Widget or field it belongs to.
	 *
	 * @return string Text.
	 */
	private function shortcodes( string $text, string $place ): string {
		return $this->replace(
			'/\[([A-Za-z][\w-]*)(\s[^\[\]]*)\]/',
			function ( array $m ) use ( $place ): string {
				$settings = $m[2];
				if ( 'elementor-tag' === $m[1] ) {
					$settings = $this->replace(
						'/(\bsettings=\\\\?")([^"\\\\]*)/',
						function ( array $part ): string {
							$data = json_decode( urldecode( $part[2] ), true );
							$new  = is_array( $data ) ? $this->tree( $data, 'elementor-tag', true ) : $data;

							return $new === $data ? $part[0] : $part[1] . rawurlencode( (string) wp_json_encode( $new, JSON_FORCE_OBJECT ) );
						},
						$settings
					);
				} elseif ( 'elementor-template' === $m[1] ) {
					$settings = $this->replace(
						'/(\bid=\\\\?["\']?)(\d+)/',
						function ( array $part ): string {
							return $part[1] . $this->post_number( (int) $part[2], 'template' );
						},
						$settings
					);
				} elseif ( 'gallery' === $m[1] || 'playlist' === $m[1] ) {
					$settings = $this->replace(
						'/(\b(?:ids|include|exclude)=\\\\?["\']?)([\d,\s]+)/',
						function ( array $part ): string {
							return $part[1] . $this->replace(
								'/\d+/',
								function ( array $id ): string {
									return (string) $this->media_number( (int) $id[0] );
								},
								$part[2]
							);
						},
						$settings
					);
				} elseif ( 'caption' !== $m[1] && 'thrive_symbol' !== $m[1] ) {
					preg_match_all( '/\b([\w-]+)=\\\\?["\']?([\d,\s]+)(?=["\'\\\\\s]|$)/', $settings, $all, PREG_SET_ORDER );
					foreach ( $all as $setting ) {
						foreach ( wp_parse_id_list( $setting[2] ) as $id ) {
							$this->note_unknown( $id, ( '' === $place ? '' : $place . ': ' ) . '[' . $m[1] . ' ' . $setting[1] . ']' );
						}
					}
				}

				return '[' . $m[1] . $settings . ']';
			},
			$text
		);
	}

	/**
	 * Replaces what a pattern finds.
	 *
	 * @param string   $pattern  Pattern.
	 * @param callable $callback Makes the replacement.
	 * @param string   $text     Text.
	 *
	 * @return string Text.
	 *
	 * @throws \RuntimeException If the text is too much for the pattern.
	 */
	private function replace( string $pattern, callable $callback, string $text ): string {
		$done = preg_replace_callback( $pattern, $callback, $text );
		if ( null === $done ) {
			throw new \RuntimeException( esc_html__( 'A text of this page is too long to be searched for numbers of images.', 'updatesentry-companion' ) );
		}

		return $done;
	}

	/**
	 * Writes a block's settings as the block editor does.
	 *
	 * @param mixed $settings Settings.
	 *
	 * @return string JSON that can stand in a comment.
	 */
	private static function block_json( $settings ): string {
		return strtr(
			(string) wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			array(
				'\\\\' => '\\u005c',
				'--'   => '\\u002d\\u002d',
				'<'    => '\\u003c',
				'>'    => '\\u003e',
				'&'    => '\\u0026',
				'\\"'  => '\\u0022',
			)
		);
	}

	/**
	 * Returns the number a file has on this site.
	 *
	 * @param int $id Its number.
	 *
	 * @return int Number here.
	 */
	private function media_number( int $id ): int {
		if ( isset( $this->media[ $id ] ) ) {
			return $this->media[ $id ];
		}
		if ( $id > $this->since && 'attachment' === $this->type( $id ) ) {
			$this->found['media'][] = $id;
		}

		return $id;
	}

	/**
	 * Returns the number a page or another post has on this site.
	 *
	 * @param int    $id Its number.
	 * @param string $role What it is used as: parent, template, condition, menu or link.
	 *
	 * @return int Number here.
	 */
	private function post_number( int $id, string $role ): int {
		if ( isset( $this->posts[ $id ] ) ) {
			return $this->posts[ $id ];
		}
		if ( $id > $this->since && ( in_array( $role, array( 'parent', 'condition' ), true ) || '' !== $this->type( $id ) ) ) {
			// A missing parent or template weighs more than a link.
			if ( ! isset( $this->found['posts'][ $id ] ) || 'link' === $this->found['posts'][ $id ] ) {
				$this->found['posts'][ $id ] = $role;
			}
		}

		return $id;
	}

	/**
	 * Notes a number in a place this class doesn't know, if something new has that number.
	 *
	 * @param int    $id    Number.
	 * @param string $place Where it is.
	 *
	 * @return void
	 */
	private function note_unknown( int $id, string $place ): void {
		if ( $id > $this->since && ( isset( $this->media[ $id ] ) || isset( $this->posts[ $id ] ) || '' !== $this->type( $id ) ) ) {
			$this->found['places'][ $id ][] = $place;
		}
	}

	/**
	 * Notes the numbers in a list of them.
	 *
	 * @param array<int|string, mixed> $values List.
	 * @param string                   $place  Where it is.
	 *
	 * @return void
	 */
	private function note_list( array $values, string $place ): void {
		foreach ( $values as $key => $value ) {
			if ( is_int( $key ) && self::is_number( $value ) ) {
				$this->note_unknown( (int) $value, $place );
			}
		}
	}

	/**
	 * Notes the global colors and fonts of Elementor that a widget uses.
	 *
	 * @param array<int|string, mixed> $globals Setting => address, e.g. `globals/colors?id=primary`.
	 *
	 * @return void
	 */
	private function note_globals( array $globals ): void {
		foreach ( $globals as $address ) {
			if ( is_string( $address ) && 1 === preg_match( '#^globals/((?:colors|typography)\?id=.+)$#D', $address, $m ) ) {
				$this->found['globals'][] = $m[1];
			}
		}
	}

	/**
	 * Returns the kind of post a new number belongs to.
	 *
	 * @param int $id Number.
	 *
	 * @return string Post type; empty when nothing has the number, or both sites have it.
	 */
	private function type( int $id ): string {
		if ( $id <= $this->since ) {
			return '';
		}
		if ( ! isset( $this->types[ $id ] ) ) {
			$type               = (string) get_post_type( $id );
			$this->types[ $id ] = in_array( $type, array( 'revision', 'customize_changeset', 'oembed_cache' ), true ) ? '' : $type;
		}

		return $this->types[ $id ];
	}

	/**
	 * Tells whether a value is a whole number above zero.
	 *
	 * @param mixed $value Value.
	 *
	 * @return bool True when it is.
	 */
	private static function is_number( $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && 1 === preg_match( '/^[1-9]\d{0,17}$/D', $value ) );
	}

	/**
	 * Writes a number like another one: some are stored as text.
	 *
	 * @param mixed $old Old value.
	 * @param int   $id  New number.
	 *
	 * @return int|string New value.
	 */
	private static function like( $old, int $id ) {
		return is_string( $old ) ? (string) $id : $id;
	}
}
