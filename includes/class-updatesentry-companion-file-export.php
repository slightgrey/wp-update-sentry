<?php
/**
 * Streams requested files as one multipart/mixed chunk.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * File exporter.
 *
 * Body: one `application/octet-stream` part per file (or file slice), with headers
 * `X-US-Path` (rawurlencoded, `/` kept), `X-US-Offset`, `X-US-Length` (planned bytes),
 * `X-US-Size` and `X-US-Mtime`; then one `application/json` status part:
 *
 * - `done`: files whose last byte is in this chunk (`sha1` when the whole file is);
 * - `partial`: `{path, next_offset}` for a file cut by the byte limit or the time budget;
 * - `remaining`: requested files not started;
 * - `skipped`: `{path, reason}` for files refused or changed while read (discard their part);
 * - `bytes`: file bytes sent; `complete`: nothing left to ask for.
 *
 * The status part is authoritative: a part shorter than `X-US-Length` was cut and is listed
 * in `partial` or `skipped`. A body without a status part was cut off: retry the request.
 *
 * @phpstan-type Item array{rel: string, offset: int}
 * @phpstan-type Summary array{done: array<int, array<string, mixed>>, partial: array<string, mixed>|null, remaining: array<int, array<string, string>>, skipped: array<int, array<string, string>>, bytes: int, complete: bool}
 */
class UpdateSentry_Companion_File_Export {

	/**
	 * Read block size.
	 */
	private const BLOCK = 1048576;

	/**
	 * Seconds kept free to write the status part.
	 */
	private const RESERVE = 1.0;

	/**
	 * Real path of the root, `/` separators, no trailing slash.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Multipart boundary.
	 *
	 * @var string
	 */
	private string $boundary;

	/**
	 * Writes output; returns the bytes written.
	 *
	 * @var callable(string): int
	 */
	private $write;

	/**
	 * Sets up the exporter.
	 *
	 * @param string   $root     Real root path.
	 * @param string   $boundary Multipart boundary.
	 * @param callable $write    Output writer.
	 * @phpstan-param callable(string): int $write
	 */
	public function __construct( string $root, string $boundary, callable $write ) {
		$this->root     = $root;
		$this->boundary = $boundary;
		$this->write    = $write;
	}

	/**
	 * Writes the chunk.
	 *
	 * @param array                              $items     Requested files, in order.
	 * @param int                                $max_bytes Stop once this many file bytes were sent.
	 * @param UpdateSentry_Companion_Time_Budget $budget    Time budget.
	 * @phpstan-param array<int, Item> $items
	 *
	 * @return array Summary (also sent as the status part).
	 * @phpstan-return Summary
	 */
	public function stream( array $items, int $max_bytes, UpdateSentry_Companion_Time_Budget $budget ): array {
		$summary = array(
			'done'      => array(),
			'partial'   => null,
			'remaining' => array(),
			'skipped'   => array(),
			'bytes'     => 0,
			'complete'  => false,
		);
		$started = false;

		foreach ( $items as $i => $item ) {
			if ( $started && ( $summary['bytes'] >= $max_bytes || $budget->exhausted( self::RESERVE ) ) ) {
				$summary['remaining'] = array_map( array( self::class, 'name' ), array_column( array_slice( $items, $i ), 'rel' ) );
				break;
			}

			$file = $this->resolve( $item['rel'] );
			if ( is_string( $file ) || $item['offset'] > $file['size'] ) {
				$summary['skipped'][] = self::name( $item['rel'] ) + array( 'reason' => is_string( $file ) ? $file : 'bad_offset' );
				continue;
			}

			$started = true;
			$cut     = $this->send_file( $item, $file, $max_bytes, $budget, $summary );

			if ( $cut ) {
				$summary['remaining'] = array_map( array( self::class, 'name' ), array_column( array_slice( $items, $i + 1 ), 'rel' ) );
				break;
			}
		}

		$summary['complete'] = null === $summary['partial'] && array() === $summary['remaining'];
		$this->write_status( $summary );

		return $summary;
	}

	/**
	 * Checks a requested path and returns the file's facts, or why it is refused.
	 *
	 * @param string $rel Path relative to the root.
	 *
	 * @return array{abs: string, size: int, mtime: int}|string File, or a reason.
	 */
	public function resolve( string $rel ) {
		if ( ! self::is_canonical( $rel ) ) {
			return 'bad_path';
		}

		if ( UpdateSentry_Companion_Path_Rules::is_denied( $rel ) ) {
			return 'denied';
		}

		$abs = $this->root . '/' . $rel;
		if ( is_link( $abs ) ) {
			return 'symlink';
		}

		$real = realpath( $abs );
		if ( false === $real ) {
			return 'not_found';
		}

		$real = wp_normalize_path( $real );
		if ( 0 !== strpos( $real, $this->root . '/' ) ) {
			return 'outside_root';
		}

		if ( UpdateSentry_Companion_Path_Rules::is_denied( substr( $real, strlen( $this->root ) + 1 ) ) ) {
			return 'denied';
		}

		return $this->stat( $real );
	}

	/**
	 * Returns a file's size and mtime, or why it cannot be read.
	 *
	 * @param string $real Real path.
	 *
	 * @return array{abs: string, size: int, mtime: int}|string File, or a reason.
	 */
	private function stat( string $real ) {
		if ( ! is_file( $real ) ) {
			return 'not_a_file';
		}

		if ( ! is_readable( $real ) ) {
			return 'unreadable';
		}

		$stat = stat( $real );
		if ( false === $stat ) {
			return 'unreadable';
		}

		return array(
			'abs'   => $real,
			'size'  => (int) $stat['size'],
			'mtime' => (int) $stat['mtime'],
		);
	}

	/**
	 * Tells whether a relative path is in the canonical form the manifest produces.
	 *
	 * @param string $rel Path.
	 *
	 * @return bool True when it has no empty, `.` or `..` segments, no NUL, no backslash and is not absolute.
	 */
	public static function is_canonical( string $rel ): bool {
		if ( '' === $rel || false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' ) || 1 === preg_match( '#^[A-Za-z]:#', $rel ) ) {
			return false;
		}

		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Names a file in the status part: `path`, or `path_b64` when the name is not UTF-8.
	 *
	 * @param string $rel Path.
	 *
	 * @return array<string, string> Name.
	 */
	public static function name( string $rel ): array {
		return 1 === preg_match( '//u', $rel ) ? array( 'path' => $rel ) : array( 'path_b64' => base64_encode( $rel ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe file name.
	}

	/**
	 * Sends one file (or the slice that fits) as a part and records the outcome.
	 *
	 * @param array                              $item      Requested file.
	 * @param array                              $file      Resolved file.
	 * @param int                                $max_bytes Byte limit for the chunk.
	 * @param UpdateSentry_Companion_Time_Budget $budget    Time budget.
	 * @param array                              $summary   Summary (updated).
	 * @phpstan-param Item $item
	 * @phpstan-param array{abs: string, size: int, mtime: int} $file
	 * @phpstan-param Summary $summary
	 *
	 * @return bool True when the chunk ends here (file cut by a limit).
	 */
	private function send_file( array $item, array $file, int $max_bytes, UpdateSentry_Companion_Time_Budget $budget, array &$summary ): bool {
		$offset = $item['offset'];
		$length = min( $file['size'] - $offset, max( 1, $max_bytes - $summary['bytes'] ) );

		$handle = fopen( $file['abs'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read; WP_Filesystem cannot stream.
		if ( false === $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
			$summary['skipped'][] = self::name( $item['rel'] ) + array( 'reason' => 'unreadable' );
			return false;
		}

		$this->write_part_head( $item['rel'], $offset, $length, $file );
		list( $sent, $hash, $short ) = $this->copy( $handle, $length, $budget );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
		( $this->write )( "\r\n" );

		$summary['bytes'] += $sent;

		if ( $short ) {
			$summary['skipped'][] = self::name( $item['rel'] ) + array( 'reason' => 'changed_during_read' );
			return false;
		}

		if ( $offset + $sent < $file['size'] ) {
			$summary['partial'] = self::name( $item['rel'] ) + array( 'next_offset' => $offset + $sent );
			return true;
		}

		$summary['done'][] = self::name( $item['rel'] ) + array(
			'size' => $file['size'],
			'sha1' => 0 === $offset ? $hash : null,
		);

		return false;
	}

	/**
	 * Copies up to `$length` bytes from a file to the output in blocks, within the budget.
	 *
	 * @param resource                           $handle File handle.
	 * @param int                                $length Bytes planned.
	 * @param UpdateSentry_Companion_Time_Budget $budget Time budget.
	 *
	 * @return array{0: int, 1: string, 2: bool} Bytes sent, sha1 of them, whether the file ended early.
	 */
	private function copy( $handle, int $length, UpdateSentry_Companion_Time_Budget $budget ): array {
		$hash = hash_init( 'sha1' );
		$sent = 0;

		while ( $sent < $length ) {
			if ( $sent > 0 && $budget->exhausted( self::RESERVE ) ) {
				break;
			}

			$block = fread( $handle, min( self::BLOCK, $length - $sent ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming read.
			if ( false === $block || '' === $block ) {
				return array( $sent, hash_final( $hash ), true );
			}

			hash_update( $hash, $block );
			$sent += ( $this->write )( $block );
			unset( $block );
			flush();
		}

		return array( $sent, hash_final( $hash ), false );
	}

	/**
	 * Writes a file part's boundary and headers.
	 *
	 * @param string $rel    Path.
	 * @param int    $offset First byte.
	 * @param int    $length Planned bytes.
	 * @param array  $file   Resolved file.
	 * @phpstan-param array{abs: string, size: int, mtime: int} $file
	 *
	 * @return void
	 */
	private function write_part_head( string $rel, int $offset, int $length, array $file ): void {
		$path = str_replace( '%2F', '/', rawurlencode( $rel ) );

		( $this->write )(
			'--' . $this->boundary . "\r\n"
			. "Content-Type: application/octet-stream\r\n"
			. 'X-US-Path: ' . $path . "\r\n"
			. 'X-US-Offset: ' . $offset . "\r\n"
			. 'X-US-Length: ' . $length . "\r\n"
			. 'X-US-Size: ' . $file['size'] . "\r\n"
			. 'X-US-Mtime: ' . $file['mtime'] . "\r\n\r\n"
		);
	}

	/**
	 * Writes the status part and the closing boundary.
	 *
	 * @param array $summary Summary.
	 * @phpstan-param Summary $summary
	 *
	 * @return void
	 */
	private function write_status( array $summary ): void {
		( $this->write )(
			'--' . $this->boundary . "\r\n"
			. "Content-Type: application/json\r\n\r\n"
			. wp_json_encode( array( 'type' => 'status' ) + $summary ) . "\r\n"
			. '--' . $this->boundary . "--\r\n"
		);
	}
}
