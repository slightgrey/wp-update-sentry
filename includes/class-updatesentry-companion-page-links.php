<?php
/**
 * Changes the addresses in a page's text when it moves to another site.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Addresses of one site and what they become on the other: in plain text, in JSON (`http:\/\/`), in JSON inside JSON,
 * and encoded for use in a link. New files that got another name are followed as well.
 */
class UpdateSentry_Companion_Page_Links {

	/**
	 * What to replace.
	 *
	 * @var array<string, string>
	 */
	private array $pairs = array();

	/**
	 * Files that got another name: path below the uploads folder without its extension => new one.
	 *
	 * @var array<string, string>
	 */
	private array $files = array();

	/**
	 * Host of the site the pages come from, without its port.
	 *
	 * @var string
	 */
	private string $host;

	/**
	 * The same host with its port.
	 *
	 * @var string
	 */
	private string $authority;

	/**
	 * Sets up the addresses.
	 *
	 * @param array<string, string> $bases Addresses of the old site => of the new one, the longest first. The first
	 *                                     one's host is the old site's.
	 * @param array<string, string> $files Files of the old site => of the new one, below the uploads folder.
	 */
	public function __construct( array $bases, array $files = array() ) {
		$first           = (string) key( $bases );
		$this->host      = (string) wp_parse_url( $first, PHP_URL_HOST );
		$this->authority = (string) preg_replace( '#^https?://([^/]+).*$#i', '$1', $first );

		foreach ( $bases as $from => $to ) {
			$from = untrailingslashit( $from );
			$to   = untrailingslashit( $to );
			if ( '' === $from || '' === $to || $from === $to ) {
				continue;
			}
			$bare_from = (string) preg_replace( '#^https?://#i', '', $from );
			$bare_to   = (string) preg_replace( '#^https?://#i', '', $to );
			foreach ( array(
				'http://' . $bare_from  => $to,
				'https://' . $bare_from => $to,
				'//' . $bare_from       => '//' . $bare_to,
				$bare_from              => $bare_to,
			) as $old => $new ) {
				foreach ( self::encodings() as $encode ) {
					// An address comes before what it starts with, so the first one stays.
					$this->pairs += array( $encode( $old ) => $encode( $new ) );
				}
			}
		}

		foreach ( $files as $from => $to ) {
			if ( self::stem( $from ) !== self::stem( $to ) ) {
				$this->files[ self::stem( $from ) ] = self::stem( $to );
			}
		}
	}

	/**
	 * Returns the host and port of the site the pages come from.
	 *
	 * @return string Host.
	 */
	public function host(): string {
		return $this->authority;
	}

	/**
	 * Lists the ways addresses are written.
	 *
	 * @return array<int, callable(string): string> Encoders.
	 */
	private static function encodings(): array {
		return array(
			static function ( string $s ): string {
				return $s;
			},
			static function ( string $s ): string {
				return str_replace( '/', '\\/', $s );
			},
			static function ( string $s ): string {
				return str_replace( '/', '\\\\\\/', $s );
			},
			static function ( string $s ): string {
				return rawurlencode( $s );
			},
			static function ( string $s ): string {
				return (string) preg_replace_callback(
					'/%[0-9A-F]{2}/',
					static function ( array $m ): string {
						return strtolower( $m[0] );
					},
					rawurlencode( $s )
				);
			},
		);
	}

	/**
	 * Returns a file's path without what WordPress adds to names of images, and without its extension.
	 *
	 * @param string $file Path.
	 *
	 * @return string Path.
	 */
	private static function stem( string $file ): string {
		return (string) preg_replace( '/(?:-scaled|-rotated)?\.[A-Za-z0-9]+$/D', '', $file );
	}

	/**
	 * Changes the addresses in a text.
	 *
	 * @param string $text Text.
	 *
	 * @return string Text for the new site.
	 */
	public function apply( string $text ): string {
		if ( array() !== $this->files ) {
			foreach ( self::encodings() as $encode ) {
				$map = array();
				foreach ( $this->files as $from => $to ) {
					$map[ $encode( '/' . $from ) ] = $encode( '/' . $to );
				}
				$names = array_map(
					static function ( $name ): string {
						return preg_quote( (string) $name, '~' );
					},
					array_keys( $map )
				);
				// One pass for all: a new name can be another file's old one.
				$done = preg_replace_callback(
					'~(' . implode( '|', $names ) . ')(?=(?:-\d+x\d+|-scaled|-rotated)?\.[A-Za-z0-9]{2,5}(?![A-Za-z0-9]))~',
					static function ( array $m ) use ( $map ): string {
						return $map[ $m[1] ];
					},
					$text
				);
				$text = $done ?? $text;
			}
		}

		return array() === $this->pairs ? $text : strtr( $text, $this->pairs );
	}

	/**
	 * Tells whether a text still has an address of the old site.
	 *
	 * @param string $text Text.
	 *
	 * @return bool True when it does.
	 */
	public function is_left( string $text ): bool {
		return '' !== $this->host && array() !== $this->pairs && false !== stripos( $text, $this->host );
	}
}
