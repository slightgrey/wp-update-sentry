<?php
/**
 * Builds one page of the file manifest: path, size, mtime and sha1 of every file under a root.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Manifest walker.
 *
 * Files are visited depth-first with directory entries sorted bytewise, so the order is
 * stable between calls. The cursor is the last path returned; resuming skips every
 * directory that sorts entirely before it.
 */
class UpdateSentry_Companion_Manifest {

	/**
	 * Files hashed per cache round trip.
	 */
	private const BATCH = 200;

	/**
	 * Files larger than this are listed without a hash (the app compares size + mtime).
	 */
	public const MAX_HASH_BYTES = 256 * 1024 * 1024;

	/**
	 * Seconds kept free to encode and send the response.
	 */
	private const RESERVE = 1.5;

	/**
	 * Root name (`abspath` or `content`).
	 *
	 * @var string
	 */
	private string $root_name;

	/**
	 * Path rules for the root.
	 *
	 * @var UpdateSentry_Companion_Path_Rules
	 */
	private UpdateSentry_Companion_Path_Rules $rules;

	/**
	 * Hash cache.
	 *
	 * @var UpdateSentry_Companion_Hash_Cache
	 */
	private UpdateSentry_Companion_Hash_Cache $cache;

	/**
	 * Counters for the response.
	 *
	 * @var array{hashed: int, cached: int, unhashed: int, symlinks: int, unreadable: int}
	 */
	private array $stats = array(
		'hashed'     => 0,
		'cached'     => 0,
		'unhashed'   => 0,
		'symlinks'   => 0,
		'unreadable' => 0,
	);

	/**
	 * Sets up the walker.
	 *
	 * @param string                            $root_name Root name.
	 * @param UpdateSentry_Companion_Path_Rules $rules     Path rules for that root.
	 * @param UpdateSentry_Companion_Hash_Cache $cache     Hash cache.
	 */
	public function __construct( string $root_name, UpdateSentry_Companion_Path_Rules $rules, UpdateSentry_Companion_Hash_Cache $cache ) {
		$this->root_name = $root_name;
		$this->rules     = $rules;
		$this->cache     = $cache;
	}

	/**
	 * Builds one page.
	 *
	 * @param string                             $cursor Last path of the previous page, or empty to start.
	 * @param int                                $limit  Most entries to return.
	 * @param UpdateSentry_Companion_Time_Budget $budget Request time budget.
	 *
	 * @return array<string, mixed> `entries`, `next_cursor`, `complete`, `stats`.
	 */
	public function page( string $cursor, int $limit, UpdateSentry_Companion_Time_Budget $budget ): array {
		$entries = array();
		$batch   = array();
		$stopped = false;

		foreach ( $this->files( $this->rules->root(), '', $cursor ) as $file ) {
			$batch[] = $file;

			if ( count( $batch ) < self::BATCH && count( $entries ) + count( $batch ) < $limit ) {
				continue;
			}

			$stopped = ! $this->hash_batch( $batch, $entries, $budget ) || count( $entries ) >= $limit;
			$batch   = array();

			if ( $stopped ) {
				break;
			}
		}

		if ( ! $stopped && array() !== $batch ) {
			$stopped = ! $this->hash_batch( $batch, $entries, $budget );
		}

		return $this->result( $entries, $stopped );
	}

	/**
	 * Builds the page result.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries.
	 * @param bool                             $stopped Whether the walk stopped before the end.
	 *
	 * @return array<string, mixed> Page.
	 */
	private function result( array $entries, bool $stopped ): array {
		$last = end( $entries );

		return array(
			'entries'     => array_map( array( $this, 'public_entry' ), $entries ),
			'next_cursor' => $stopped && false !== $last ? self::encode_cursor( (string) $last['rel'] ) : null,
			'complete'    => ! $stopped,
			'stats'       => $this->stats,
		);
	}

	/**
	 * Converts an internal entry to the response shape.
	 *
	 * @param array<string, mixed> $entry Internal entry.
	 *
	 * @return array<string, mixed> Entry: `path` (or `path_b64` for non-UTF-8 names), `size`, `mtime`, `sha1`.
	 */
	private function public_entry( array $entry ): array {
		$rel  = (string) $entry['rel'];
		$item = 1 === preg_match( '//u', $rel ) ? array( 'path' => $rel ) : array( 'path_b64' => base64_encode( $rel ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe file name.

		return array_merge(
			$item,
			array(
				'size'  => $entry['size'],
				'mtime' => $entry['mtime'],
				'sha1'  => $entry['sha1'],
			)
		);
	}

	/**
	 * Hashes a batch (using the cache) and appends it to the entries, within the budget.
	 *
	 * @param array<int, array{rel: string, abs: string}> $batch   Files to process, in order.
	 * @param array<int, array<string, mixed>>            $entries Entries so far (appended to).
	 * @param UpdateSentry_Companion_Time_Budget          $budget  Time budget.
	 *
	 * @return bool False when the budget ran out before the whole batch was processed.
	 */
	private function hash_batch( array $batch, array &$entries, UpdateSentry_Companion_Time_Budget $budget ): bool {
		$keys   = array_map( fn( $file ) => UpdateSentry_Companion_Hash_Cache::key( $this->root_name, $file['rel'] ), $batch );
		$cached = $this->cache->lookup( $keys );
		$fresh  = array();

		foreach ( $batch as $index => $file ) {
			$entry = $this->entry( $file, $cached[ $keys[ $index ] ] ?? null, $budget, array() === $entries );

			if ( null === $entry ) {
				$this->cache->store( $fresh );
				return false;
			}

			if ( $entry['fresh'] ) {
				$fresh[ $keys[ $index ] ] = array(
					'size'  => $entry['size'],
					'mtime' => $entry['mtime'],
					'sha1'  => (string) $entry['sha1'],
				);
			}

			$entries[] = $entry;
		}

		$this->cache->store( $fresh );

		return true;
	}

	/**
	 * Builds the entry for one file, hashing it unless the cache is still valid.
	 *
	 * @param array{rel: string, abs: string}                 $file   File.
	 * @param array{size: int, mtime: int, sha1: string}|null $cached Cached row.
	 * @param UpdateSentry_Companion_Time_Budget              $budget Time budget.
	 * @param bool                                            $first  Whether this is the page's first file (always processed, to guarantee progress).
	 *
	 * @return array<string, mixed>|null Entry, or null when the budget is used up.
	 */
	private function entry( array $file, ?array $cached, UpdateSentry_Companion_Time_Budget $budget, bool $first ): ?array {
		// Checked for cached files too: on slow filesystems (network mounts, open_basedir checks) stat alone can use up the budget.
		if ( ! $first && $budget->exhausted( self::RESERVE ) ) {
			return null;
		}

		$stat = @stat( $file['abs'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files are reported, not fatal.

		if ( false === $stat ) {
			++$this->stats['unreadable'];
			return $this->make_entry( $file['rel'], 0, 0, null, false );
		}

		$size  = (int) $stat['size'];
		$mtime = (int) $stat['mtime'];

		if ( null !== $cached && $cached['size'] === $size && $cached['mtime'] === $mtime ) {
			++$this->stats['cached'];
			return $this->make_entry( $file['rel'], $size, $mtime, $cached['sha1'], false );
		}

		if ( $size > self::MAX_HASH_BYTES ) {
			++$this->stats['unhashed'];
			return $this->make_entry( $file['rel'], $size, $mtime, null, false );
		}

		if ( ! $first && $budget->exhausted( self::RESERVE + $size / 100000000 ) ) {
			return null;
		}

		return $this->hash_entry( $file, $size, $mtime );
	}

	/**
	 * Hashes a file and builds its entry.
	 *
	 * @param array{rel: string, abs: string} $file  File.
	 * @param int                             $size  Size in bytes.
	 * @param int                             $mtime Modification time.
	 *
	 * @return array<string, mixed> Entry.
	 */
	private function hash_entry( array $file, int $size, int $mtime ): array {
		$sha1 = @sha1_file( $file['abs'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files are reported, not fatal.

		if ( false === $sha1 ) {
			++$this->stats['unreadable'];
			return $this->make_entry( $file['rel'], $size, $mtime, null, false );
		}

		++$this->stats['hashed'];

		return $this->make_entry( $file['rel'], $size, $mtime, $sha1, true );
	}

	/**
	 * Builds an internal entry.
	 *
	 * @param string      $rel   Path relative to the root.
	 * @param int         $size  Size.
	 * @param int         $mtime Modification time.
	 * @param string|null $sha1  Hash, or null when not hashed.
	 * @param bool        $fresh Whether the hash was just computed (and must be cached).
	 *
	 * @return array<string, mixed> Entry.
	 */
	private function make_entry( string $rel, int $size, int $mtime, ?string $sha1, bool $fresh ): array {
		return array(
			'rel'   => $rel,
			'size'  => $size,
			'mtime' => $mtime,
			'sha1'  => $sha1,
			'fresh' => $fresh,
		);
	}

	/**
	 * Yields the files under a directory in manifest order, after the cursor.
	 *
	 * @param string $abs    Absolute directory path.
	 * @param string $rel    Directory path relative to the root ('' for the root).
	 * @param string $cursor Last path already returned, or ''.
	 *
	 * @return Generator<int, array{rel: string, abs: string}> Files.
	 */
	private function files( string $abs, string $rel, string $cursor ): Generator {
		foreach ( self::sorted_entries( $abs ) as $name ) {
			$child_rel = '' === $rel ? $name : $rel . '/' . $name;
			$child_abs = $abs . '/' . $name;

			if ( is_link( $child_abs ) ) {
				++$this->stats['symlinks'];
				continue;
			}

			if ( is_dir( $child_abs ) ) {
				if ( ! $this->rules->is_excluded_dir( $child_rel ) && self::dir_may_follow( $child_rel, $cursor ) ) {
					yield from $this->files( $child_abs, $child_rel, $cursor );
				}
				continue;
			}

			if ( ( '' === $cursor || self::compare_paths( $child_rel, $cursor ) > 0 ) && ! $this->rules->is_excluded_file( $child_rel ) ) {
				yield array(
					'rel' => $child_rel,
					'abs' => $child_abs,
				);
			}
		}
	}

	/**
	 * Lists a directory's entries sorted bytewise (scandir's own order depends on the locale).
	 *
	 * @param string $abs Absolute directory path.
	 *
	 * @return string[] Entry names.
	 */
	private static function sorted_entries( string $abs ): array {
		$names = @scandir( $abs, SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable directories are skipped.

		if ( false === $names ) {
			return array();
		}

		$names = array_values( array_diff( $names, array( '.', '..' ) ) );
		usort( $names, 'strcmp' );

		return $names;
	}

	/**
	 * Tells whether a directory can contain files after the cursor.
	 *
	 * @param string $dir_rel Directory path relative to the root.
	 * @param string $cursor  Last path already returned, or ''.
	 *
	 * @return bool True when it must be walked.
	 */
	private static function dir_may_follow( string $dir_rel, string $cursor ): bool {
		if ( '' === $cursor || 0 === strpos( $cursor, $dir_rel . '/' ) ) {
			return true;
		}

		return self::compare_paths( $dir_rel, $cursor ) > 0;
	}

	/**
	 * Compares two relative paths in manifest (depth-first, bytewise) order.
	 *
	 * @param string $a First path.
	 * @param string $b Second path.
	 *
	 * @return int Negative, zero or positive.
	 */
	public static function compare_paths( string $a, string $b ): int {
		$left  = explode( '/', $a );
		$right = explode( '/', $b );
		$count = min( count( $left ), count( $right ) );

		for ( $i = 0; $i < $count; $i++ ) {
			$cmp = strcmp( $left[ $i ], $right[ $i ] );
			if ( 0 !== $cmp ) {
				return $cmp;
			}
		}

		return count( $left ) <=> count( $right );
	}

	/**
	 * Encodes a cursor (URL-safe base64 of the path).
	 *
	 * @param string $rel Path.
	 *
	 * @return string Cursor.
	 */
	public static function encode_cursor( string $rel ): string {
		return rtrim( strtr( base64_encode( $rel ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Opaque cursor.
	}

	/**
	 * Decodes a cursor.
	 *
	 * @param string $cursor Cursor.
	 *
	 * @return string|null Path, or null when malformed.
	 */
	public static function decode_cursor( string $cursor ): ?string {
		$rel = base64_decode( strtr( $cursor, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Opaque cursor.

		return false === $rel || '' === $rel ? null : $rel;
	}
}
