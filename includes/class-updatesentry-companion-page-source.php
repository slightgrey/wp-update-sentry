<?php
/**
 * Reads pages to send them to another site, with what they need there.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Used in the app's clone, where the pages were made.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 * @phpstan-import-type Parts from UpdateSentry_Companion_Page_Parts
 */
class UpdateSentry_Companion_Page_Source {

	/**
	 * Most files named that are in the uploads folder, but not in the media library.
	 */
	private const MAX_UPLOADS = 200;

	/**
	 * Highest number both sites have in common.
	 *
	 * @var int
	 */
	private int $since;

	/**
	 * New files of the media library: path without size and extension => number.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $new_files = null;

	/**
	 * Sets up the source.
	 *
	 * @param int $since Highest number both sites have in common: what is above it was made here.
	 */
	public function __construct( int $since ) {
		$this->since = $since;
	}

	/**
	 * Reads pages.
	 *
	 * @param int[] $ids Numbers.
	 *
	 * @return array<int, array<string, mixed>> Pages, with `uses`: what they need where they go.
	 */
	public function read( array $ids ): array {
		$references = new UpdateSentry_Companion_Page_References( $this->since );
		$out        = array();
		foreach ( UpdateSentry_Companion_Pages::load( $ids ) as $page ) {
			$info  = UpdateSentry_Companion_Pages::info( $page );
			$entry = $info + array(
				'author' => $page['author'],
				'link'   => (string) get_permalink( $page['id'] ),
				'error'  => '',
			);

			$page['meta'] = UpdateSentry_Companion_Page_Thrive::without_files( $page['meta'] );

			$bad = UpdateSentry_Companion_Pages::not_text( $page );
			if ( '' !== $bad ) {
				/* translators: %s: name of a field. */
				$entry['error'] = sprintf( __( 'The field %s has text that isn’t valid UTF-8.', 'updatesentry-companion' ), $bad );
				$out[]          = $entry;
				continue;
			}

			$references->reset();
			try {
				$references->convert( $page );
			} catch ( \RuntimeException $e ) {
				$entry['error'] = $e->getMessage();
				$out[]          = $entry;
				continue;
			}
			if ( UpdateSentry_Companion_Page_Thrive::is_part( $entry['type'] ) ) {
				$entry['link'] = ''; // Nobody opens it.
			}

			$meta = array();
			foreach ( $page['meta'] as $key => $values ) {
				$meta[] = array( (string) $key, $values );
			}
			$builder = UpdateSentry_Companion_Page_Parts::builder_of( $page );

			$entry['post']    = $page['post'];
			$entry['meta']    = $meta;
			$entry['terms']   = (object) $page['terms'];
			$entry['builder'] = $builder;
			$entry['uses']    = $this->uses( $page, $references->found() );

			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * Lists what a page needs where it goes.
	 *
	 * @param array                $page  Page.
	 * @param array<string, mixed> $found What it refers to.
	 * @phpstan-param Page $page
	 *
	 * @return array<string, mixed> New files, new posts, unknown places with new numbers, and parts this site has.
	 */
	private function uses( array $page, array $found ): array {
		$posts  = array();
		$places = array();
		foreach ( $found['posts'] as $id => $as ) {
			$posts[] = self::name( (int) $id ) + array( 'as' => $as );
		}
		foreach ( $found['places'] as $id => $where ) {
			$places[] = self::name( (int) $id ) + array( 'places' => $where );
		}

		list( $by_address, $uploads ) = $this->uploads( $page );

		$parts = array(
			'widgets'   => $found['widgets'],
			'elements'  => $found['elements'],
			'blocks'    => $found['blocks'],
			'classes'   => $found['classes'],
			'variables' => $found['variables'],
			'globals'   => $found['globals'],
			'menus'     => $found['menus'],
			'templates' => array(
				array(
					'type' => $page['post']['post_type'],
					'name' => $page['meta']['_wp_page_template'][0] ?? '',
				),
			),
			'landing'   => UpdateSentry_Companion_Page_Thrive::made( $page ) ? array_filter( $page['meta']['tve_landing_page'] ?? array() ) : array(),
			'terms'     => $page['terms'],
			'uploads'   => $uploads,
			'files'     => array(),
		);
		// What this site doesn't have either isn't missing there.
		$missing = UpdateSentry_Companion_Page_Parts::missing( $parts );
		foreach ( array( 'widgets', 'elements', 'blocks', 'classes', 'variables', 'globals', 'menus', 'landing' ) as $kind ) {
			$parts[ $kind ] = array_values( array_diff( $parts[ $kind ], $missing[ $kind ] ) );
		}
		if ( array() !== $missing['templates'] ) {
			$parts['templates'] = array();
		}
		$parts['terms'] = (object) $parts['terms'];

		return array(
			'media'       => array_map( array( self::class, 'file' ), array_values( array_unique( array_merge( $found['media'], $by_address ) ) ) ),
			'posts'       => $posts,
			'places'      => $places,
			'parts'       => $parts,
			'menus'       => array_values( array_filter( array_map( array( $this, 'menu' ), $parts['menus'] ) ) ),
			'class_names' => (object) ( UpdateSentry_Companion_Page_Parts::class_names( $parts['classes'] )
				+ array_filter( array_map( array( UpdateSentry_Companion_Page_Thrive::class, 'style' ), array_combine( $parts['globals'], $parts['globals'] ) ) ) ),
			'with'        => $found['with'],
		);
	}

	/**
	 * Reads a menu that a page uses.
	 *
	 * @param string $slug Its address.
	 *
	 * @return array<string, mixed> Menu, with the new `posts` its items link to, the `outline` people see, and names of
	 *                              `extra` fields that aren't sent.
	 */
	private function menu( string $slug ): array {
		$term = UpdateSentry_Companion_Page_Menus::find( $slug );
		if ( null === $term ) { // It was here a moment ago.
			return array();
		}
		$menu       = UpdateSentry_Companion_Page_Menus::read( $term );
		$references = new UpdateSentry_Companion_Page_References( $this->since );
		$references->convert_menu( $menu );
		$posts = array();
		foreach ( $references->found()['posts'] as $id => $as ) {
			$posts[] = self::name( (int) $id ) + array( 'as' => $as );
		}

		return $menu + array(
			'posts'   => $posts,
			'outline' => UpdateSentry_Companion_Page_Menus::outline( $menu ),
			'extra'   => UpdateSentry_Companion_Page_Menus::extra( $term ),
		);
	}

	/**
	 * Names a post.
	 *
	 * @param int $id Number.
	 *
	 * @return array{id: int, type: string, title: string} Its name.
	 */
	private static function name( int $id ): array {
		$post = get_post( $id );

		return array(
			'id'    => $id,
			'type'  => null === $post ? '' : $post->post_type,
			'title' => null === $post ? '' : UpdateSentry_Companion_Page_Thrive::title( $post->post_type, $post->post_title, (int) $post->post_parent ),
		);
	}

	/**
	 * Describes a file of the media library.
	 *
	 * @param int $id Number.
	 *
	 * @return array<string, mixed> What is needed to make it again: `send` is the file to copy, below the uploads folder.
	 */
	private static function file( int $id ): array {
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$send = $file;
		$meta = wp_get_attachment_metadata( $id, true );
		$full = is_array( $meta ) ? (string) ( $meta['original_image'] ?? '' ) : '';
		// WordPress makes a smaller copy of a large photo. It does so again there. A copy somebody edited is no such copy.
		if ( '' !== $full && 1 === preg_match( '/^' . preg_quote( pathinfo( $full, PATHINFO_FILENAME ), '/' ) . '(?:-scaled|-rotated)?\.[A-Za-z0-9]+$/D', basename( $file ) ) ) {
			$send = ltrim( dirname( $file ) . '/' . $full, './' );
		}
		$path = wp_upload_dir( null, false )['basedir'] . '/' . $send;
		$post = get_post( $id );

		return array(
			'id'          => $id,
			'file'        => $file,
			'send'        => $send,
			'size'        => is_file( $path ) ? (int) filesize( $path ) : -1,
			'title'       => null === $post ? '' : $post->post_title,
			'caption'     => null === $post ? '' : $post->post_excerpt,
			'description' => null === $post ? '' : $post->post_content,
			'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * Looks for files in the uploads folder that a page uses by their address only.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return array{0: int[], 1: string[]} New files of the media library, and other files that were made here.
	 * @phpstan-return array{0: list<int>, 1: list<string>}
	 */
	private function uploads( array $page ): array {
		$dir   = wp_upload_dir( null, false );
		$base  = (string) preg_replace( '#^https?://#i', '', $dir['baseurl'] );
		$texts = array( $page['post']['post_content'], $page['post']['post_excerpt'] );
		foreach ( $page['meta'] as $values ) {
			$texts = array_merge( $texts, $values );
		}

		$files = array();
		foreach ( $texts as $text ) {
			$text = str_replace( '\\/', '/', $text );
			if ( false !== strpos( $text, $base ) && preg_match_all( '~' . preg_quote( $base, '~' ) . '/([^\s"\'<>()\\\\?#&,;]+\.[A-Za-z0-9]{2,5})~', $text, $m ) > 0 ) {
				foreach ( $m[1] as $file ) {
					$files[ rawurldecode( $file ) ] = true;
				}
			}
		}

		$ids   = array();
		$other = array();
		foreach ( array_keys( $files ) as $file ) {
			$file = (string) $file;
			$id   = $this->new_file( $file );
			if ( $id > 0 ) {
				$ids[] = $id;
			} elseif ( count( $other ) < self::MAX_UPLOADS && 0 === validate_file( $file ) && is_file( $dir['basedir'] . '/' . $file ) ) {
				// The clone only has files that were made in it; those of the live site it fetches when they are needed.
				$other[] = $file;
			}
		}

		return array( $ids, $other );
	}

	/**
	 * Finds the new file of the media library that a path belongs to.
	 *
	 * @param string $file Path below the uploads folder, maybe of one of its sizes.
	 *
	 * @return int Number, 0 for none.
	 */
	private function new_file( string $file ): int {
		global $wpdb;

		if ( null === $this->new_files ) {
			$this->new_files = array();
			$rows            = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND post_id > %d", $this->since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function to list them.
			foreach ( (array) $rows as $row ) {
				$this->new_files[ self::stem( (string) $row->meta_value ) ] = (int) $row->post_id;
			}
		}
		$stem = self::stem( $file );

		return $this->new_files[ $stem ] ?? $this->new_files[ (string) preg_replace( '/-\d+x\d+$/D', '', $stem ) ] ?? 0;
	}

	/**
	 * Returns a file's path without what WordPress adds to the names of images, and without its extension.
	 *
	 * @param string $file Path.
	 *
	 * @return string Path.
	 */
	private static function stem( string $file ): string {
		return (string) preg_replace( '/(?:-scaled|-rotated)?\.[A-Za-z0-9]+$/D', '', $file );
	}
}
