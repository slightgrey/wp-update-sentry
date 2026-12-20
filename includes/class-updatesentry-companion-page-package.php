<?php
/**
 * Reads a package of pages that the app sent.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Package of a deploy of pages: JSON with the pages as `/pages/read` gave them, and the numbers known so far.
 *
 * - `home` and `uploads` are the addresses of the site the pages come from, `since` the highest number both sites
 *   have in common.
 * - `media` and `posts` are files and pages of earlier deploys that have another number here.
 * - `files` are the new files that `/pages/media` has to have put here before.
 * - `menus` are those the site lacked when the app checked. One that is here by now stays as it is.
 * - A page with `publish` goes live even when the other new ones become drafts.
 * - A page with `live` 0 is new here. The others must still have their `fingerprint`.
 *
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 * @phpstan-import-type Menu from UpdateSentry_Companion_Page_Menus
 * @phpstan-type PagePair array{clone: int, live: int}
 * @phpstan-type FilePair array{clone: int, live: int, file: string, live_file: string}
 * @phpstan-type PackedPage array{id: int, live: int, fingerprint: string, keep_status: bool, publish: bool, author: string, post: array<string, string>, meta: array<string, list<string>>, terms: array<string, list<string>>}
 * @phpstan-type Package array{home: string, uploads: string, since: int, publish: bool, keep_ids: bool, media: list<FilePair>, posts: list<PagePair>, files: list<int>, menus: list<Menu>, pages: list<PackedPage>}
 */
class UpdateSentry_Companion_Page_Package {

	/**
	 * Most pages of one deploy.
	 */
	public const MAX_PAGES = 200;

	/**
	 * Reads the package.
	 *
	 * @param string $file   File.
	 * @param string $sha256 SHA-256 it must have.
	 *
	 * @return array|WP_Error Package, or what is wrong with it.
	 * @phpstan-return Package|WP_Error
	 */
	public static function read( string $file, string $sha256 ) {
		if ( ! is_file( $file ) ) {
			return new WP_Error( 'updatesentry_no_package', __( 'The package is not on the site.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}
		$raw   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$data  = hash_equals( $sha256, hash( 'sha256', $raw ) ) ? json_decode( $raw, true ) : null;
		$pages = is_array( $data ) && 1 === ( $data['v'] ?? null ) && isset( $data['home'], $data['uploads'], $data['since'] ) && is_array( $data['pages'] ?? null ) ? self::pages( $data['pages'] ) : null;
		$menus = UpdateSentry_Companion_Page_Menus::from_package( is_array( $data ) ? (array) ( $data['menus'] ?? array() ) : array() );
		if ( null === $menus || null === $pages || array() === $pages || count( $pages ) > self::MAX_PAGES ) {
			return new WP_Error( 'updatesentry_bad_package', __( 'The package is damaged.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		return array(
			'home'     => (string) $data['home'],
			'uploads'  => (string) $data['uploads'],
			'since'    => (int) $data['since'],
			'publish'  => ! empty( $data['publish'] ),
			'keep_ids' => ! empty( $data['keep_ids'] ),
			'media'    => array_map(
				static function ( array $pair ): array {
					return array(
						'clone'     => (int) ( $pair['clone'] ?? 0 ),
						'live'      => (int) ( $pair['live'] ?? 0 ),
						'file'      => (string) ( $pair['file'] ?? '' ),
						'live_file' => (string) ( $pair['live_file'] ?? '' ),
					);
				},
				array_values( (array) ( $data['media'] ?? array() ) )
			),
			'posts'    => array_map(
				static function ( array $pair ): array {
					return array(
						'clone' => (int) ( $pair['clone'] ?? 0 ),
						'live'  => (int) ( $pair['live'] ?? 0 ),
					);
				},
				array_values( (array) ( $data['posts'] ?? array() ) )
			),
			'files'    => array_map( 'intval', array_values( (array) ( $data['files'] ?? array() ) ) ),
			'menus'    => $menus,
			'pages'    => $pages,
		);
	}

	/**
	 * Reads the pages of a package.
	 *
	 * @param array<int|string, mixed> $raw Pages as they came.
	 *
	 * @return array|null Pages, or null when one isn't complete or can't be deployed.
	 * @phpstan-return list<PackedPage>|null
	 */
	private static function pages( array $raw ): ?array {
		$pages = array();
		foreach ( $raw as $page ) {
			if ( ! isset( $page['id'], $page['live'], $page['fingerprint'], $page['post'] ) || ! is_array( $page['post'] )
				|| array() !== array_diff( UpdateSentry_Companion_Pages::FIELDS, array_keys( $page['post'] ) ) ) {
				return null;
			}

			$post = array();
			foreach ( UpdateSentry_Companion_Pages::FIELDS as $name ) {
				$post[ $name ] = (string) $page['post'][ $name ];
			}
			$meta = array();
			foreach ( (array) ( $page['meta'] ?? array() ) as $field ) {
				$key = (string) ( $field[0] ?? '' );
				if ( '' !== $key && ! UpdateSentry_Companion_Pages::is_own_field( $key ) ) {
					$meta[ $key ] = array_map( 'strval', array_values( (array) ( $field[1] ?? array() ) ) );
				}
			}
			if ( ! UpdateSentry_Companion_Pages::is_deployable( $post['post_type'], $meta[ UpdateSentry_Companion_Pages::KIND ][0] ?? '' ) ) {
				return null;
			}
			$terms = array();
			foreach ( (array) ( $page['terms'] ?? array() ) as $taxonomy => $slugs ) {
				$terms[ (string) $taxonomy ] = array_map( 'strval', array_values( (array) $slugs ) );
			}

			$pages[] = array(
				'id'          => (int) $page['id'],
				'live'        => (int) $page['live'],
				'fingerprint' => (string) $page['fingerprint'],
				'keep_status' => (bool) ( $page['keep_status'] ?? false ),
				'publish'     => (bool) ( $page['publish'] ?? false ),
				'author'      => (string) ( $page['author'] ?? '' ),
				'post'        => $post,
				'meta'        => $meta,
				'terms'       => $terms,
			);
		}

		return $pages;
	}

	/**
	 * Returns a page of a package in the form the other classes use.
	 *
	 * @param array $packed Page of a package.
	 * @phpstan-param PackedPage $packed
	 *
	 * @return array Page.
	 * @phpstan-return Page
	 */
	public static function page( array $packed ): array {
		return array(
			'id'       => $packed['id'],
			'post'     => $packed['post'],
			'meta'     => $packed['meta'],
			'terms'    => $packed['terms'],
			'modified' => 0,
			'by'       => '',
			'author'   => $packed['author'],
		);
	}
}
