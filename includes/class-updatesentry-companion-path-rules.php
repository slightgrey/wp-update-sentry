<?php
/**
 * File path rules shared by `/manifest` and `/export/files`: roots, default excludes and the deny list.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Path rules.
 *
 * Patterns are globs relative to the root, with `/` separators:
 * - `*` matches within one path segment, `?` one character;
 * - a trailing `/` makes it a directory pattern;
 * - a leading `**` + `/` matches the name at any depth;
 * - a leading `/` anchors the pattern at the root;
 * - otherwise a pattern without `/` matches the name at any depth.
 */
class UpdateSentry_Companion_Path_Rules {

	/**
	 * Default excludes, relative to wp-content (PRD §6.3).
	 */
	private const CONTENT_EXCLUDES = array( 'uploads/', 'cache/', 'updraft/', 'ai1wm-backups/', 'backups*/', 'updatesentry-backups/' );

	/**
	 * Default excludes at any depth.
	 */
	private const ANYWHERE_EXCLUDES = array( '*.log', '**/node_modules/' );

	/**
	 * File names never listed or exported: they hold secrets or database dumps.
	 */
	private const DENIED_NAMES = array( 'wp-config.*', 'wp-config-backup*', '.wp-config.php*', '.env*', '*.sql', '*.sql.*', '.htpasswd' );

	/**
	 * Directory names whose contents are never listed or exported.
	 */
	private const DENIED_DIRS = array( 'updatesentry-backups' );

	/**
	 * Absolute root path, normalized, without trailing slash.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Compiled exclude patterns.
	 *
	 * @var array<int, array{regex: string, dir: bool, anywhere: bool, source: string}>
	 */
	private array $excludes = array();

	/**
	 * Sets up the rules for a root.
	 *
	 * @param string   $root             Absolute root directory.
	 * @param bool     $default_excludes Apply the default excludes.
	 * @param string[] $extra_excludes   Extra patterns from the app.
	 */
	public function __construct( string $root, bool $default_excludes = true, array $extra_excludes = array() ) {
		$this->root = untrailingslashit( wp_normalize_path( $root ) );

		$patterns = $default_excludes ? $this->default_excludes() : array();
		foreach ( array_merge( $patterns, $extra_excludes ) as $pattern ) {
			$this->add_exclude( $pattern );
		}
	}

	/**
	 * Resolves a root name to its real directory.
	 *
	 * @param string $name `abspath` (the WordPress install) or `content` (wp-content).
	 *
	 * @return string|null Real path, normalized, or null for an unknown name.
	 */
	public static function root_path( string $name ): ?string {
		$paths = array(
			'abspath' => ABSPATH,
			'content' => WP_CONTENT_DIR,
		);

		if ( ! isset( $paths[ $name ] ) ) {
			return null;
		}

		$real = realpath( $paths[ $name ] );

		return false === $real ? null : untrailingslashit( wp_normalize_path( $real ) );
	}

	/**
	 * Returns the absolute root.
	 *
	 * @return string Root path.
	 */
	public function root(): string {
		return $this->root;
	}

	/**
	 * Returns the exclude patterns in use.
	 *
	 * @return string[] Patterns.
	 */
	public function exclude_patterns(): array {
		return array_column( $this->excludes, 'source' );
	}

	/**
	 * Tells whether a directory is excluded (its whole subtree is skipped).
	 *
	 * @param string $rel Directory path relative to the root.
	 *
	 * @return bool True when excluded or denied.
	 */
	public function is_excluded_dir( string $rel ): bool {
		if ( in_array( basename( $rel ), self::DENIED_DIRS, true ) ) {
			return true;
		}

		return $this->matches_any( $rel, true );
	}

	/**
	 * Tells whether a file is excluded or denied.
	 *
	 * @param string $rel File path relative to the root.
	 *
	 * @return bool True when it must not be listed.
	 */
	public function is_excluded_file( string $rel ): bool {
		return self::is_denied( $rel ) || $this->matches_any( $rel, false );
	}

	/**
	 * Tells whether a path is on the deny list (secrets, dumps, backups), whatever the excludes.
	 *
	 * @param string $rel Path relative to a root, `/` separators.
	 *
	 * @return bool True when denied.
	 */
	public static function is_denied( string $rel ): bool {
		$segments = explode( '/', $rel );
		$name     = (string) end( $segments );

		foreach ( self::DENIED_NAMES as $pattern ) {
			if ( 1 === preg_match( self::glob_regex( strtolower( $pattern ) ), strtolower( $name ) ) ) {
				return true;
			}
		}

		return array() !== array_intersect( self::DENIED_DIRS, array_slice( $segments, 0, -1 ) );
	}

	/**
	 * Builds the default exclude patterns for this root.
	 *
	 * Content patterns are prefixed with wp-content's path relative to the root, and the
	 * real uploads directory is excluded too when it lives elsewhere.
	 *
	 * @return string[] Patterns.
	 */
	private function default_excludes(): array {
		$content  = $this->relative( (string) self::root_path( 'content' ) );
		$patterns = self::ANYWHERE_EXCLUDES;

		if ( null !== $content ) {
			foreach ( self::CONTENT_EXCLUDES as $pattern ) {
				$patterns[] = '/' . ( '' === $content ? '' : $content . '/' ) . $pattern;
			}
		}

		$uploads = $this->relative( wp_normalize_path( (string) wp_upload_dir( null, false )['basedir'] ) );
		if ( null !== $uploads && '' !== $uploads ) {
			$patterns[] = '/' . $uploads . '/';
		}

		return array_values( array_unique( $patterns ) );
	}

	/**
	 * Returns a path relative to the root.
	 *
	 * @param string $path Absolute path.
	 *
	 * @return string|null Relative path (empty for the root itself), or null when outside the root.
	 */
	private function relative( string $path ): ?string {
		$path = untrailingslashit( $path );

		if ( $path === $this->root ) {
			return '';
		}

		return 0 === strpos( $path, $this->root . '/' ) ? substr( $path, strlen( $this->root ) + 1 ) : null;
	}

	/**
	 * Compiles and stores one exclude pattern.
	 *
	 * @param string $pattern Glob pattern.
	 *
	 * @return void
	 */
	private function add_exclude( string $pattern ): void {
		$source   = trim( str_replace( '\\', '/', $pattern ) );
		$is_dir   = '/' === substr( $source, -1 );
		$anchored = 0 === strpos( $source, '/' );
		$glob     = trim( $source, '/' );
		$anywhere = ! $anchored && ( 0 === strpos( $glob, '**/' ) || false === strpos( $glob, '/' ) );

		if ( '' === $glob ) {
			return;
		}

		$this->excludes[] = array(
			'regex'    => self::glob_regex( 0 === strpos( $glob, '**/' ) ? substr( $glob, 3 ) : $glob ),
			'dir'      => $is_dir,
			'anywhere' => $anywhere,
			'source'   => $source,
		);
	}

	/**
	 * Tests a path against the exclude patterns of one kind.
	 *
	 * @param string $rel    Path relative to the root.
	 * @param bool   $is_dir Whether the path is a directory.
	 *
	 * @return bool True when a pattern matches.
	 */
	private function matches_any( string $rel, bool $is_dir ): bool {
		foreach ( $this->excludes as $exclude ) {
			if ( $exclude['dir'] !== $is_dir ) {
				continue;
			}

			$subject = $exclude['anywhere'] ? basename( $rel ) : $rel;

			if ( 1 === preg_match( $exclude['regex'], $subject ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Converts a glob into an anchored regex (`*` and `?` stay within one segment).
	 *
	 * @param string $glob Glob.
	 *
	 * @return string Regex.
	 */
	private static function glob_regex( string $glob ): string {
		$regex = strtr(
			preg_quote( $glob, '#' ),
			array(
				'\*' => '[^/]*',
				'\?' => '[^/]',
			)
		);

		return '#^' . $regex . '$#';
	}
}
