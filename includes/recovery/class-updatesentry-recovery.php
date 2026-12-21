<?php
/**
 * Undoes a deploy from what its backup folder holds, without WordPress.
 *
 * The same code runs in three places: inside the plugin (`POST /rollback`), in the standalone
 * recovery script (which holds a copy of this file) and in the watchdog (which loads the copy in the
 * backup folder). So: PHP 7.4, no WordPress functions, no dependencies, and no exceptions.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals -- Must work when WordPress can't load.

/**
 * Recovery of one deploy.
 *
 * Files below the backup folder of a run:
 *
 * - `state.php`: what was saved and moved (JSON behind a line that stops PHP).
 * - `files/`: copies of `.htaccess`, `wp-config.php` and other single files.
 * - `core/`: copies of `wp-admin` and `wp-includes`, when WordPress itself is updated.
 * - `tables/<name>.php`: table dumps, one JSON value per line.
 * - `old/<type>/<folder>`: plugin and theme folders moved away by an update.
 * - `code/old/<n>`: single files that the developer's own files replaced.
 * - `pages/<number>.php`: old versions of pages. Only WordPress puts those back.
 * - `failed/…`: what the recovery took off the site.
 *
 * @phpstan-type FileEntry array{name: string, live: string, copy: string}
 * @phpstan-type Move array{type: string, target: string, live: string, old: string, from: string, to: string, at: int, back: string}
 * @phpstan-type Table array{name: string, policy: string, schema_changed: bool, status: string, rows: int, bytes: int, cursor: string, key: string, max_key: string, restore?: array{offset: int, rows: int}}
 * @phpstan-type Core array{from: string, to: string, dirs: string[], files: string[], copied: bool, at: int, back: string}
 * @phpstan-type Code array{files: list<FileEntry>, dirs: list<string>, groups: list<string>, activated: list<string>, at: int, done: bool, back: string}
 * @phpstan-type PageFile array{clone: int, live: int, file: string, live_file: string, tries: int, sizes: bool, ready: bool, back: string}
 * @phpstan-type PageItem array{clone: int, live: int, new: bool, title: string, status: string, link: string, after: string, tries: int, notes: list<string>, back: string}
 * @phpstan-type PageMenu array{slug: string, name: string, live: int, after: string, tries: int, notes: list<string>, back: string}
 * @phpstan-type Pages array{media: list<PageFile>, items: list<PageItem>, menus?: list<PageMenu>, done: bool, error: string}
 * @phpstan-type State array{v: int, run: string, root: string, content: string, created: int, db_prefix: string, db_charset: string, db: array<string, string>|null, recovery: array{file: string, key: string}, files: list<FileEntry>, moves: list<Move>, core: Core|null, code?: Code|null, pages?: Pages, tables: list<Table>, error?: string}
 * @phpstan-type Step array{what: string, name: string, result: string, detail: string}
 */
final class UpdateSentry_Recovery {

	/**
	 * First line of every data file: opened in a browser, it shows nothing.
	 */
	public const GUARD = "<?php exit; ?>\n";

	/**
	 * Bytes of one INSERT statement.
	 */
	private const INSERT_BYTES = 524288;

	/**
	 * Backup folder of the run.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Content of the state file.
	 *
	 * @var array
	 * @phpstan-var State
	 */
	private array $state;

	/**
	 * Database connection, made when needed.
	 *
	 * @var \mysqli|null
	 */
	private ?\mysqli $db = null;

	/**
	 * Sets up the recovery of one run.
	 *
	 * @param string $dir   Backup folder of the run.
	 * @param array  $state Content of its state file.
	 * @phpstan-param State $state
	 */
	private function __construct( string $dir, array $state ) {
		$this->dir   = $dir;
		$this->state = $state;
	}

	/**
	 * Opens the backup folder of a run.
	 *
	 * @param string $dir Backup folder.
	 *
	 * @return self|null Null when there is no usable state file.
	 */
	public static function open( string $dir ): ?self {
		$state = self::read( $dir . '/state.php' );

		return isset( $state['run'], $state['root'], $state['moves'] ) ? new self( $dir, $state ) : null;
	}

	/**
	 * Reads a data file.
	 *
	 * @param string $path File.
	 *
	 * @return array<string, mixed>|null Content, or null when it is missing or damaged.
	 */
	public static function read( string $path ): ?array {
		$raw = is_file( $path ) ? (string) @file_get_contents( $path ) : '';
		$at  = strpos( $raw, "\n" );
		if ( false === $at ) {
			return null;
		}

		$data = json_decode( substr( $raw, $at + 1 ), true );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Writes a data file in one step, so that a reader never sees half of it.
	 *
	 * @param string               $path File.
	 * @param array<string, mixed> $data Content.
	 *
	 * @return bool False when it can't be written.
	 */
	public static function write( string $path, array $data ): bool {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$temp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp.php'; // PHP, so that the guard works here too.
		if ( false === $json ) {
			self::$write_failure = array( $path, 'the data could not be encoded' );
			return false;
		}
		error_clear_last();
		if ( strlen( self::GUARD . $json ) !== @file_put_contents( $temp, self::GUARD . $json ) ) {
			self::failed( $temp, 'write' );
			@unlink( $temp );
			return false;
		}
		error_clear_last();
		if ( @rename( $temp, $path ) ) {
			return true;
		}
		self::failed( $path, 'rename' );
		@unlink( $temp );

		return false;
	}

	/**
	 * The last file write that failed: path and PHP's reason.
	 *
	 * @var array{0: string, 1: string}|null
	 */
	private static ?array $write_failure = null;

	/**
	 * Remembers why a file write failed, from PHP's last error.
	 *
	 * @param string $path File.
	 * @param string $what What was done: `write` or `rename`.
	 *
	 * @return void
	 */
	private static function failed( string $path, string $what ): void {
		$error               = error_get_last();
		self::$write_failure = array( $path, null !== $error ? $error['message'] : $what . ' failed, PHP gave no reason' );
	}

	/**
	 * Returns the last file write that failed, and forgets it.
	 *
	 * @return array{0: string, 1: string}|null Path and PHP's reason, or null when none failed.
	 */
	public static function take_write_failure(): ?array {
		$failure             = self::$write_failure;
		self::$write_failure = null;

		return $failure;
	}

	/**
	 * Takes the deploy lock: nothing is swapped back while an update is being installed. The system
	 * releases it when PHP ends, however it ends.
	 *
	 * @param string $backups Folder `updatesentry-backups`.
	 * @param float  $wait    Seconds to wait for it.
	 *
	 * @return resource|null Lock to keep, or null when it is taken.
	 */
	public static function lock( string $backups, float $wait = 0.0 ) {
		$handle = @fopen( $backups . '/deploy.lock', 'c' );
		if ( false === $handle ) {
			return null;
		}

		$until = microtime( true ) + $wait;
		do {
			if ( flock( $handle, LOCK_EX | LOCK_NB ) ) {
				return $handle;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $until );
		fclose( $handle );

		return null;
	}

	/**
	 * Returns the state, for a status answer. Without the database login and the recovery script's key.
	 *
	 * @return array<string, mixed> State.
	 */
	public function state(): array {
		$state = $this->state;
		unset( $state['db'], $state['recovery'] );
		$state['maintenance'] = is_file( $this->state['root'] . '/.maintenance' );
		$state['moves']       = array_map(
			static function ( array $move ): array {
				$move['backup'] = file_exists( $move['old'] );

				return $move;
			},
			$this->state['moves']
		);

		return $state;
	}

	/**
	 * Puts the developer's files and every plugin and theme folder back, last update first.
	 *
	 * @param string $by Who asks for it; stored with the folder.
	 *
	 * @return array<int, array> What was done.
	 * @phpstan-return list<Step>
	 */
	public function rollback_files( string $by ): array {
		$steps = $this->rollback_code( $by );
		for ( $i = count( $this->state['moves'] ) - 1; $i >= 0; $i-- ) {
			$steps[] = $this->move_back( $i, $by );
		}
		$this->save();
		self::forget_code();

		return $steps;
	}

	/**
	 * Undoes a deploy of the developer's own files, all of them: one without the others may be just as
	 * broken.
	 *
	 * @param string $by Who asks for it; stored with the files.
	 *
	 * @return array<int, array> What was done, one step for each theme and plugin.
	 * @phpstan-return list<Step>
	 */
	public function rollback_code( string $by ): array {
		$code = $this->state['code'] ?? null;
		if ( null === $code ) {
			return array();
		}

		$errors = array();
		foreach ( $code['files'] as $file ) {
			$errors += array( self::code_name( $file['name'] ) => array() );
		}

		if ( '' === $code['back'] ) {
			foreach ( $code['files'] as $file ) {
				if ( '' === $file['copy'] ) {
					continue;
				}
				if ( ! is_dir( dirname( $file['live'] ) ) ) {
					@mkdir( dirname( $file['live'] ), 0755, true );
				}
				$error = $this->restore_file( $this->dir . '/' . $file['copy'], $file['live'] );
				if ( '' !== $error && 'same' !== $error ) {
					$errors[ self::code_name( $file['name'] ) ][] = $error;
				}
			}
			// New files last: the changed ones may need them until then.
			foreach ( $code['files'] as $file ) {
				if ( '' !== $file['copy'] || ! file_exists( $file['live'] ) ) {
					continue;
				}
				$to = $this->free_path( 'failed/code', basename( $file['live'] ) );
				if ( ( '' === $to || ! @rename( $file['live'], $to ) ) && ! @unlink( $file['live'] ) ) {
					$errors[ self::code_name( $file['name'] ) ][] = 'could not remove ' . $file['live'] . self::last_error();
				}
			}
			foreach ( array_reverse( $code['dirs'] ) as $dir ) {
				@rmdir( $dir ); // Stays when something else is in it by now.
			}
		}

		$steps  = array();
		$failed = false;
		foreach ( $errors as $name => $list ) {
			$failed  = $failed || array() !== $list;
			$result  = '' !== $code['back'] ? 'already' : ( array() === $list ? 'restored' : 'failed' );
			$steps[] = self::step( 'files', (string) $name, $result, implode( '; ', array_slice( $list, 0, 5 ) ) );
		}
		if ( ! $failed && '' === $code['back'] ) {
			$code['back']        = $by;
			$this->state['code'] = $code;
			$this->save();
		}
		self::forget_code();

		return $steps;
	}

	/**
	 * Names the theme or plugin a deployed file belongs to, as the steps of updates do.
	 *
	 * @param string $name File name in a deploy, e.g. `themes/shop/functions.php`.
	 *
	 * @return string For example `theme:shop`.
	 */
	private static function code_name( string $name ): string {
		$parts = explode( '/', $name );

		return rtrim( $parts[0], 's' ) . ':' . ( $parts[1] ?? '' );
	}

	/**
	 * Puts one folder back.
	 *
	 * @param int    $i  Position in the state's `moves`.
	 * @param string $by Who asks for it.
	 *
	 * @return array What was done.
	 * @phpstan-return Step
	 */
	private function move_back( int $i, string $by ): array {
		$move = $this->state['moves'][ $i ];
		$name = $move['type'] . ':' . $move['target'];

		if ( ! file_exists( $move['old'] ) ) {
			return self::step( 'files', $name, 'already', '' );
		}

		$error = $this->swap( $move['old'], $move['live'], $move['type'] );
		if ( '' !== $error ) {
			return self::step( 'files', $name, 'failed', $error );
		}
		$this->state['moves'][ $i ]['back'] = $by;

		return self::step( 'files', $name, 'restored', $move['from'] );
	}

	/**
	 * Puts a saved file or folder in the place of the live one, which moves to `failed/`.
	 *
	 * @param string $saved Saved file or folder.
	 * @param string $live  Where it belongs.
	 * @param string $kind  Folder below `failed/`.
	 *
	 * @return string Why it didn't work, or an empty string.
	 */
	private function swap( string $saved, string $live, string $kind ): string {
		$failed = '';
		if ( file_exists( $live ) || is_link( $live ) ) {
			$failed = $this->free_path( 'failed/' . $kind, basename( $live ) );
			if ( '' === $failed || ! @rename( $live, $failed ) ) {
				return 'could not move ' . $live . ' away' . self::last_error();
			}
		} elseif ( ! is_dir( dirname( $live ) ) ) {
			@mkdir( dirname( $live ), 0755, true );
		}

		if ( @rename( $saved, $live ) || self::copy_tree( $saved, $live ) ) {
			return '';
		}

		$error = self::last_error();
		if ( '' !== $failed && ! file_exists( $live ) ) {
			@rename( $failed, $live );
		}

		return 'could not put ' . $live . ' back' . $error;
	}

	/**
	 * Puts the saved WordPress folders and files back, if WordPress was updated in this deploy. The
	 * database version stays: WordPress's database upgrades work with older code of the same branch.
	 *
	 * @param string $by Who asks for it.
	 *
	 * @return array<int, array> What was done.
	 * @phpstan-return list<Step>
	 */
	public function rollback_core( string $by ): array {
		$core = $this->state['core'];
		if ( null === $core || 0 === $core['at'] || ! $core['copied'] ) {
			return array();
		}
		if ( '' !== $core['back'] ) {
			return array( self::step( 'core', 'WordPress', 'already', $core['from'] ) );
		}

		$errors = array();
		foreach ( $core['dirs'] as $name ) {
			$saved = $this->dir . '/core/' . $name;
			if ( is_dir( $saved ) ) {
				$error = $this->swap( $saved, $this->state['root'] . '/' . $name, 'core' );
				if ( '' !== $error ) {
					$errors[] = $error;
				}
			}
		}
		foreach ( $core['files'] as $name ) {
			$error = $this->restore_file( $this->dir . '/core/' . $name, $this->state['root'] . '/' . $name );
			if ( '' !== $error && 'same' !== $error ) {
				$errors[] = $error;
			}
		}

		if ( array() !== $errors ) {
			return array( self::step( 'core', 'WordPress', 'failed', implode( '; ', $errors ) ) );
		}
		$this->state['core']['back'] = $by;
		$this->save();
		self::forget_code();

		return array( self::step( 'core', 'WordPress', 'restored', $core['from'] ) );
	}

	/**
	 * Restores `.htaccess`, `wp-config.php` and the other saved single files that changed.
	 *
	 * @param string[] $names Only these; all when empty.
	 *
	 * @return array<int, array> What was done; nothing for files that are as they were.
	 * @phpstan-return list<Step>
	 */
	public function restore_files( array $names = array() ): array {
		$steps = array();
		foreach ( $this->state['files'] as $file ) {
			if ( array() !== $names && ! in_array( $file['name'], $names, true ) ) {
				continue;
			}

			if ( '' === $file['copy'] ) { // It didn't exist before the deploy.
				if ( is_file( $file['live'] ) ) {
					$to      = $this->free_path( 'failed/files', str_replace( '/', '-', $file['name'] ) );
					$ok      = '' !== $to && @rename( $file['live'], $to );
					$steps[] = self::step( 'file', $file['name'], $ok ? 'removed' : 'failed', $ok ? 'it did not exist before' : self::last_error() );
				}
				continue;
			}

			$error = $this->restore_file( $this->dir . '/' . $file['copy'], $file['live'] );
			if ( 'same' !== $error ) {
				$steps[] = self::step( 'file', $file['name'], '' === $error ? 'restored' : 'failed', $error );
			}
		}
		if ( array() !== $steps ) {
			self::forget_code();
		}

		return $steps;
	}

	/**
	 * Copies a saved file back.
	 *
	 * @param string $copy Saved copy.
	 * @param string $live Where it belongs.
	 *
	 * @return string `same` when nothing had to be done, an empty string when it worked, else why not.
	 */
	private function restore_file( string $copy, string $live ): string {
		if ( ! is_file( $copy ) ) {
			return 'the saved copy of ' . basename( $live ) . ' is missing';
		}
		if ( is_file( $live ) && hash_file( 'sha256', $live ) === hash_file( 'sha256', $copy ) ) {
			return 'same';
		}
		if ( is_file( $live ) ) {
			$failed = $this->free_path( 'failed/files', basename( $live ) );
			if ( '' !== $failed ) {
				@copy( $live, $failed );
			}
		}

		// Next to the file first, then in its place in one step. Some hosts only allow writing the file itself.
		$temp = $live . '.' . bin2hex( random_bytes( 8 ) ) . '.us-new'; // Nobody can guess the name: it may be a copy of wp-config.php.
		if ( @copy( $copy, $temp ) ) {
			$mode = is_file( $live ) ? @fileperms( $live ) : @fileperms( $copy );
			@chmod( $temp, false === $mode ? 0644 : $mode & 0777 );
			if ( @rename( $temp, $live ) ) {
				return '';
			}
			@unlink( $temp );
		}

		return @copy( $copy, $live ) ? '' : 'could not write ' . $live . self::last_error();
	}

	/**
	 * Ends maintenance mode.
	 *
	 * @return array<int, array> What was done; nothing when it was off.
	 * @phpstan-return list<Step>
	 */
	public function remove_maintenance(): array {
		$file = $this->state['root'] . '/.maintenance';
		if ( ! is_file( $file ) ) {
			return array();
		}

		$ok = @unlink( $file );
		self::forget_code();

		return array( self::step( 'maintenance', '.maintenance', $ok ? 'removed' : 'failed', $ok ? '' : self::last_error() ) );
	}

	/**
	 * Switches a plugin off by renaming its folder to `<name>.off`.
	 *
	 * @param string $target Plugin file or folder, e.g. `foo/foo.php`.
	 *
	 * @return array<int, array> What was done.
	 * @phpstan-return list<Step>
	 */
	public function disable_plugin( string $target ): array {
		$name = explode( '/', $target )[0];
		$path = $this->plugins_dir() . '/' . $name;
		if ( '' === $name || false !== strpos( $name, '\\' ) || '.' === $name[0] || ! file_exists( $path ) ) {
			return array( self::step( 'disable', $target, 'failed', 'no such plugin' ) );
		}

		$off = $path . '.off';
		$n   = 2;
		while ( file_exists( $off ) ) {
			$off = $path . '.off' . $n;
			++$n;
		}
		$ok = @rename( $path, $off );
		self::forget_code();

		return array( self::step( 'disable', $target, $ok ? 'disabled' : 'failed', $ok ? basename( $off ) : self::last_error() ) );
	}

	/**
	 * Undoes disable_plugin(): the site is still broken without the plugin, so it wasn't to blame.
	 *
	 * @param string $target Plugin file or folder, e.g. `foo/foo.php`.
	 *
	 * @return array<int, array> What was done.
	 * @phpstan-return list<Step>
	 */
	public function enable_plugin( string $target ): array {
		$name = explode( '/', $target )[0];
		$path = $this->plugins_dir() . '/' . $name;
		if ( '' === $name || false !== strpos( $name, '\\' ) || '.' === $name[0] || file_exists( $path ) || ! file_exists( $path . '.off' ) ) {
			return array( self::step( 'disable', $target, 'failed', 'it is not switched off' ) );
		}

		$ok = @rename( $path . '.off', $path );
		self::forget_code();

		return array( self::step( 'disable', $target, $ok ? 'restored' : 'failed', $ok ? '' : self::last_error() ) );
	}

	/**
	 * Returns the plugins folder.
	 *
	 * @return string Folder.
	 */
	private function plugins_dir(): string {
		foreach ( $this->state['moves'] as $move ) {
			if ( 'plugin' === $move['type'] ) {
				return dirname( $move['live'] );
			}
		}

		return $this->state['content'] . '/plugins';
	}

	/**
	 * Called when a page died: puts the folder with the broken file back, if this deploy updated it.
	 * For the developer's own files, all of them go back.
	 *
	 * @param string $file    File of the fatal error.
	 * @param string $message What PHP said about it: the app shows it.
	 * @param int    $line    Line of the error.
	 *
	 * @return bool True when the old version is back.
	 */
	public function undo_broken( string $file, string $message = '', int $line = 0 ): bool {
		$i    = $this->move_of( $file );
		$code = $this->has_code_for( $file );
		if ( ! $code && ( null === $i || '' !== $this->state['moves'][ $i ]['back'] ) ) {
			return false;
		}

		$lock = self::lock( dirname( $this->dir ) );
		if ( null === $lock ) { // An update is being installed, or another request is doing this.
			return false;
		}

		// Another request may have been faster.
		$fresh = self::open( $this->dir );
		$done  = false;
		if ( null !== $fresh ) {
			$fresh->state['error'] = $this->error_text( $file, $message, $line );
		}
		if ( null !== $fresh && $code ) {
			if ( $fresh->has_code_for( $file ) ) {
				$steps = $fresh->rollback_code( 'watchdog' );
				$done  = array() === array_diff( array_column( $steps, 'result' ), array( 'restored' ) );
				$fresh->remove_maintenance();
			}
		} elseif ( null !== $fresh && '' === $fresh->state['moves'][ $i ]['back'] && file_exists( $fresh->state['moves'][ $i ]['old'] ) ) {
			$step = $fresh->move_back( $i, 'watchdog' );
			$done = 'restored' === $step['result'];
			$fresh->save();
			$fresh->remove_maintenance();
			self::forget_code();
		}
		flock( $lock, LOCK_UN );
		fclose( $lock );

		return $done;
	}

	/**
	 * Describes a fatal error in one line, without the server's folders.
	 *
	 * @param string $file    File.
	 * @param string $message Message, maybe with a stack trace.
	 * @param int    $line    Line.
	 *
	 * @return string Text.
	 */
	private function error_text( string $file, string $message, int $line ): string {
		$message = trim( (string) strtok( $message, "\n" ) );
		$message = (string) preg_replace( '~ in \S.*?:\d+$~', '', $message );
		$message = substr( str_replace( array( $this->state['content'] . '/', $this->state['root'] . '/' ), '', $message ), 0, 300 );
		if ( '' === $message ) {
			return '';
		}
		$file = str_replace( '\\', '/', $file );
		$root = $this->state['content'] . '/';
		$name = 0 === strpos( $file, $root ) ? substr( $file, strlen( $root ) ) : basename( $file );

		return $message . ' in ' . $name . ', line ' . $line;
	}

	/**
	 * Tells whether a file belongs to a theme or plugin that got files of the developer.
	 *
	 * @param string $file File.
	 *
	 * @return bool True when they are there and can be taken back.
	 */
	private function has_code_for( string $file ): bool {
		$code = $this->state['code'] ?? null;
		if ( null === $code || '' !== $code['back'] ) {
			return false;
		}
		foreach ( $code['groups'] as $group ) {
			if ( self::is_below( $file, $group ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tells whether a file is a path, or below it.
	 *
	 * @param string $file File.
	 * @param string $path File or folder.
	 *
	 * @return bool True when it is.
	 */
	private static function is_below( string $file, string $path ): bool {
		$file = str_replace( '\\', '/', $file );
		$real = @realpath( $path );
		foreach ( array( $path, false === $real ? $path : $real ) as $p ) {
			$p = str_replace( '\\', '/', $p );
			if ( $file === $p || 0 === strpos( $file, $p . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Finds the update a file belongs to.
	 *
	 * @param string $file File.
	 *
	 * @return int|null Position in the state's `moves`, or null for a file of something else.
	 */
	private function move_of( string $file ): ?int {
		for ( $i = count( $this->state['moves'] ) - 1; $i >= 0; $i-- ) {
			if ( self::is_below( $file, $this->state['moves'][ $i ]['live'] ) ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Restores dumped tables. Each is loaded into a new table that then takes the live one's place.
	 *
	 * Without names: the tables that may be restored without asking, i.e. `options`, and tables whose
	 * structure an update changed and that got no new rows since. Tables with live data (orders,
	 * customers, comments, …) are only restored when named.
	 *
	 * @param string[] $names    Tables to restore although it loses rows; none for the automatic ones.
	 * @param float    $deadline Unix time to stop at; call again to go on.
	 *
	 * @return array{done: bool, steps: array<int, array>} What was done.
	 * @phpstan-return array{done: bool, steps: list<Step>}
	 */
	public function restore_tables( array $names, float $deadline ): array {
		$steps = array();
		foreach ( $this->state['tables'] as $i => $table ) {
			$named = in_array( $table['name'], $names, true );
			if ( array() !== $names ? ! $named : 'auto' !== $table['policy'] ) {
				continue;
			}
			if ( 'restored' === $table['status'] ) {
				$steps[] = self::step( 'table', $table['name'], 'already', '' );
				continue;
			}
			if ( 'done' !== $table['status'] ) {
				$steps[] = self::step( 'table', $table['name'], 'failed', 'there is no complete copy of it' );
				continue;
			}

			$error = $this->connect();
			if ( '' !== $error ) {
				return array(
					'done'  => true,
					'steps' => array_merge( $steps, array( self::step( 'table', $table['name'], 'failed', $error ) ) ),
				);
			}

			if ( ! $named && substr( $table['name'], -7 ) !== 'options' ) {
				$new = $this->rows_since( $table );
				if ( 0 !== $new ) {
					$steps[] = self::step( 'table', $table['name'], 'kept', null === $new ? 'its new rows could not be counted' : $new . ' rows written since the backup' );
					continue;
				}
			}

			$result = $this->restore_table( $i, $deadline );
			if ( null === $result ) {
				return array(
					'done'  => false,
					'steps' => $steps,
				);
			}
			$steps[] = $result;
		}

		return array(
			'done'  => true,
			'steps' => $steps,
		);
	}

	/**
	 * Tells how many rows the saved tables got since the backup.
	 *
	 * @return array<string, int|null> Table => rows; null when it can't be told.
	 */
	public function new_rows(): array {
		$rows = array();
		if ( array() === $this->state['tables'] || '' !== $this->connect() ) {
			return $rows;
		}
		foreach ( $this->state['tables'] as $table ) {
			$rows[ $table['name'] ] = $this->rows_since( $table );
		}

		return $rows;
	}

	/**
	 * Counts the rows a table got since its dump.
	 *
	 * @param array $table Table.
	 * @phpstan-param Table $table
	 *
	 * @return int|null Rows, or null when the table can't be read.
	 */
	private function rows_since( array $table ): ?int {
		$name = self::quote( $table['name'] );
		if ( '' !== $table['key'] && '' !== $table['max_key'] ) {
			return $this->number( 'SELECT COUNT(*) FROM ' . $name . ' WHERE ' . self::quote( $table['key'] ) . ' > ' . (int) $table['max_key'] );
		}

		$now = $this->number( 'SELECT COUNT(*) FROM ' . $name );

		return null === $now ? null : max( 0, $now - $table['rows'] );
	}

	/**
	 * Restores one table, as far as the time allows.
	 *
	 * @param int   $i        Position in the state's `tables`.
	 * @param float $deadline Unix time to stop at.
	 *
	 * @return array|null What was done, or null to go on in another call.
	 * @phpstan-return Step|null
	 */
	private function restore_table( int $i, float $deadline ): ?array {
		$table  = $this->state['tables'][ $i ];
		$name   = $table['name'];
		$temp   = $this->state['db_prefix'] . 'us_new_' . substr( md5( $name ), 0, 12 );
		$handle = @fopen( $this->dir . '/tables/' . $name . '.php', 'rb' );
		if ( false === $handle ) {
			return self::step( 'table', $name, 'failed', 'its copy is missing' );
		}

		fgets( $handle );
		$info = json_decode( (string) fgets( $handle ), true );
		if ( ! is_array( $info ) || ! isset( $info['create'], $info['export_columns'] ) ) {
			fclose( $handle );
			return self::step( 'table', $name, 'failed', 'its copy is damaged' );
		}

		$at = $table['restore'] ?? null;
		if ( null === $at ) {
			$at    = array(
				'offset' => (int) ftell( $handle ),
				'rows'   => 0,
			);
			$error = $this->create_as( (string) $info['create'], $temp );
			if ( '' !== $error ) {
				fclose( $handle );
				return self::step( 'table', $name, 'failed', $error );
			}
		}

		$columns = implode( ', ', array_map( array( self::class, 'quote' ), $info['export_columns'] ) );
		$insert  = 'INSERT INTO ' . self::quote( $temp ) . ' (' . $columns . ') VALUES ';
		fseek( $handle, $at['offset'] );
		do {
			list( $values, $count, $end ) = $this->read_rows( $handle );
			if ( '' !== $values && ! $this->query( $insert . $values ) ) {
				$error = $this->db_error();
				fclose( $handle );
				$this->query( 'DROP TABLE IF EXISTS ' . self::quote( $temp ) );
				unset( $this->state['tables'][ $i ]['restore'] );
				$this->save();
				return self::step( 'table', $name, 'failed', $error );
			}
			$at['offset'] = (int) ftell( $handle );
			$at['rows']  += $count;

			$this->state['tables'][ $i ]['restore'] = $at;
			$this->save();
		} while ( ! $end && microtime( true ) < $deadline );
		fclose( $handle );

		return $end ? $this->finish_table( $i, $temp, $at['rows'] ) : null;
	}

	/**
	 * Reads the next rows of a dump as the values of one INSERT.
	 *
	 * @param resource $handle Dump, at the start of a line.
	 *
	 * @return array{0: string, 1: int, 2: bool} Values, rows, and whether the dump ended.
	 */
	private function read_rows( $handle ): array {
		$values = array();
		$bytes  = 0;
		while ( $bytes < self::INSERT_BYTES ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				return array( implode( ',', $values ), count( $values ), true );
			}
			$row = '[' === $line[0] ? json_decode( $line, true ) : null;
			if ( ! is_array( $row ) ) { // The end line of a part.
				continue;
			}

			$sql      = '(' . implode( ',', array_map( array( $this, 'literal' ), $row ) ) . ')';
			$bytes   += strlen( $sql );
			$values[] = $sql;
		}

		return array( implode( ',', $values ), count( $values ), false );
	}

	/**
	 * Puts a loaded table in the place of the live one.
	 *
	 * @param int    $i    Position in the state's `tables`.
	 * @param string $temp Loaded table.
	 * @param int    $rows Rows loaded.
	 *
	 * @return array What was done.
	 * @phpstan-return Step
	 */
	private function finish_table( int $i, string $temp, int $rows ): array {
		$table = $this->state['tables'][ $i ];
		$name  = $table['name'];
		$old   = $this->state['db_prefix'] . 'us_old_' . substr( md5( $name ), 0, 12 );
		$error = '';

		unset( $this->state['tables'][ $i ]['restore'] );
		if ( $rows !== $table['rows'] || $this->number( 'SELECT COUNT(*) FROM ' . self::quote( $temp ) ) !== $rows ) {
			$error = 'its copy is incomplete';
		} else {
			$this->query( 'DROP TABLE IF EXISTS ' . self::quote( $old ) );
			$exists = null !== $this->number( 'SELECT COUNT(*) FROM ' . self::quote( $name ) );
			$swap   = $exists ? self::quote( $name ) . ' TO ' . self::quote( $old ) . ', ' : '';
			if ( ! $this->query( 'RENAME TABLE ' . $swap . self::quote( $temp ) . ' TO ' . self::quote( $name ) ) ) {
				$error = $this->db_error();
			}
		}

		if ( '' !== $error ) {
			$this->query( 'DROP TABLE IF EXISTS ' . self::quote( $temp ) );
			$this->save();
			return self::step( 'table', $name, 'failed', $error );
		}

		$this->query( 'DROP TABLE IF EXISTS ' . self::quote( $old ) );
		$this->state['tables'][ $i ]['status'] = 'restored';
		$this->save();

		return self::step( 'table', $name, 'restored', $rows . ' rows' );
	}

	/**
	 * Creates an empty table from a saved CREATE TABLE statement, under another name.
	 *
	 * @param string $create Statement.
	 * @param string $name   Name.
	 *
	 * @return string Why it didn't work, or an empty string.
	 */
	private function create_as( string $create, string $name ): string {
		// Constraint names are unique in the database, and the live table still has them.
		$sql = preg_replace( '/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE ' . self::quote( $name ), $create, 1, $count );
		$sql = preg_replace( '/^(\s*)CONSTRAINT `(?:[^`]|``)+` (FOREIGN KEY|CHECK)/m', '$1$2', (string) $sql );
		if ( 1 !== $count ) {
			return 'its copy has no usable structure';
		}

		$this->query( 'DROP TABLE IF EXISTS ' . self::quote( $name ) );

		return $this->query( (string) $sql ) ? '' : $this->db_error();
	}

	/**
	 * Turns a dumped value into SQL.
	 *
	 * @param mixed $value Value as UpdateSentry_Companion_DB_Export writes it.
	 *
	 * @return string SQL literal.
	 */
	private function literal( $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		$prefix = '';
		if ( is_array( $value ) ) { // Bytes that are not valid UTF-8.
			$value  = (string) base64_decode( (string) ( $value['b64'] ?? '' ), true );
			$prefix = '_binary';
		}

		return $prefix . "'" . ( null === $this->db ? '' : $this->db->real_escape_string( (string) $value ) ) . "'";
	}

	/**
	 * Connects to the database with the login from `wp-config.php`.
	 *
	 * @return string Why it didn't work, or an empty string.
	 */
	private function connect(): string {
		if ( null !== $this->db ) {
			return '';
		}
		if ( ! class_exists( 'mysqli' ) ) {
			return 'PHP has no mysqli';
		}

		$login = $this->state['db'] ?? null;
		if ( null === $login ) {
			foreach ( $this->state['files'] as $file ) {
				if ( 'wp-config.php' === $file['name'] ) {
					$login = self::parse_config( is_file( $file['live'] ) ? $file['live'] : $this->dir . '/' . $file['copy'] );
				}
			}
		}
		if ( null === $login || ! isset( $login['DB_NAME'], $login['DB_USER'], $login['DB_PASSWORD'], $login['DB_HOST'] ) ) {
			return 'the database login could not be read from wp-config.php';
		}

		list( $host, $port, $socket ) = self::parse_host( $login['DB_HOST'] );
		mysqli_report( MYSQLI_REPORT_OFF );
		$db    = mysqli_init();
		$flags = (int) ( $login['MYSQL_CLIENT_FLAGS'] ?? 0 );
		if ( false === $db || ! @$db->real_connect( $host, $login['DB_USER'], $login['DB_PASSWORD'], $login['DB_NAME'], $port, $socket, $flags ) ) {
			return 'no connection to the database: ' . (string) mysqli_connect_error();
		}
		// The same as for the dump: some old sites keep UTF-8 in latin1 tables.
		@$db->set_charset( $this->state['db_charset'] );
		$this->db = $db;
		$this->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', SESSION foreign_key_checks = 0" );

		return '';
	}

	/**
	 * Reads the database login out of `wp-config.php` without running it.
	 *
	 * @param string $path File.
	 *
	 * @return array<string, string>|null Constants, or null when one is missing or isn't a plain string.
	 */
	public static function parse_config( string $path ): ?array {
		$code = is_file( $path ) ? (string) @file_get_contents( $path ) : '';
		if ( '' === $code ) {
			return null;
		}

		// Without comments: an old login is often left there.
		if ( function_exists( 'token_get_all' ) ) {
			$plain = '';
			foreach ( token_get_all( $code ) as $token ) {
				if ( ! is_array( $token ) ) {
					$plain .= $token;
				} elseif ( T_COMMENT !== $token[0] && T_DOC_COMMENT !== $token[0] ) {
					$plain .= $token[1];
				}
			}
			$code = $plain;
		}

		$found = array();
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $name ) {
			$pattern = '/\bdefine\s*\(\s*([\'"])' . $name . '\1\s*,\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\$]|\\\\.)*)")\s*[,)]/is';
			if ( 1 !== preg_match( $pattern, $code, $m ) ) {
				return null;
			}
			$found[ $name ] = isset( $m[3] )
				? (string) preg_replace( '/\\\\([\\\\"$])/', '$1', $m[3] )
				: (string) preg_replace( '/\\\\([\\\\\'])/', '$1', $m[2] );
		}

		return $found;
	}

	/**
	 * Splits WordPress's `DB_HOST`.
	 *
	 * @param string $host Host, `host:port`, `host:/socket` or `[ipv6]:port`.
	 *
	 * @return array{0: string, 1: int, 2: string|null} Host, port (0 for the default), socket.
	 */
	private static function parse_host( string $host ): array {
		$socket = null;
		$at     = strpos( $host, ':/' );
		if ( false !== $at ) {
			$socket = substr( $host, $at + 1 );
			$host   = substr( $host, 0, $at );
		}
		if ( 1 === preg_match( '/^\[([0-9a-f:.]+)\](?::(\d+))?$/i', $host, $m ) ) {
			return array( $m[1], (int) ( $m[2] ?? 0 ), $socket );
		}
		if ( 1 === preg_match( '/^([^:]*):(\d+)$/', $host, $m ) ) {
			return array( $m[1], (int) $m[2], $socket );
		}

		return array( $host, 0, $socket );
	}

	/**
	 * Runs a statement.
	 *
	 * @param string $sql Statement.
	 *
	 * @return bool False when it failed.
	 */
	private function query( string $sql ): bool {
		return null !== $this->db && false !== $this->db->query( $sql );
	}

	/**
	 * Runs a query for one number.
	 *
	 * @param string $sql Query.
	 *
	 * @return int|null Number, or null when the query failed.
	 */
	private function number( string $sql ): ?int {
		$result = null === $this->db ? false : $this->db->query( $sql );
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;

		return is_array( $row ) ? (int) $row[0] : null;
	}

	/**
	 * Returns the database's last error.
	 *
	 * @return string Message.
	 */
	private function db_error(): string {
		return null === $this->db ? 'no connection to the database' : 'database: ' . $this->db->error;
	}

	/**
	 * Quotes an identifier.
	 *
	 * @param string $name Identifier.
	 *
	 * @return string Quoted.
	 */
	private static function quote( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Stores the state.
	 *
	 * @return void
	 */
	private function save(): void {
		self::write( $this->dir . '/state.php', $this->state );
	}

	/**
	 * Returns a path below the backup folder that doesn't exist yet.
	 *
	 * @param string $sub  Folder below the backup folder.
	 * @param string $name File or folder name.
	 *
	 * @return string Path, empty when the folder can't be made.
	 */
	private function free_path( string $sub, string $name ): string {
		$dir = $this->dir . '/' . $sub;
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return '';
		}

		$path = $dir . '/' . $name;
		$n    = 2;
		while ( file_exists( $path ) ) {
			$path = $dir . '/' . $name . '~' . $n;
			++$n;
		}

		return $path;
	}

	/**
	 * Copies a file or folder, for when it can't be renamed (another file system).
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 *
	 * @return bool False when something could not be copied.
	 */
	private static function copy_tree( string $from, string $to ): bool {
		if ( is_file( $from ) ) {
			return @copy( $from, $to );
		}
		if ( ! is_dir( $from ) || ( ! is_dir( $to ) && ! @mkdir( $to, 0755, true ) ) ) {
			return false;
		}

		foreach ( (array) @scandir( $from ) as $name ) {
			if ( '.' !== $name && '..' !== $name && ! self::copy_tree( $from . '/' . $name, $to . '/' . $name ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Makes PHP read changed files again.
	 *
	 * @return void
	 */
	public static function forget_code(): void {
		clearstatcache( true );
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
	}

	/**
	 * Returns PHP's last warning, for a message.
	 *
	 * @return string Text in brackets, or an empty string.
	 */
	private static function last_error(): string {
		$error = error_get_last();

		return null === $error ? '' : ' (' . $error['message'] . ')';
	}

	/**
	 * Describes one step.
	 *
	 * @param string $what   `files`, `core`, `file`, `table`, `maintenance` or `disable`.
	 * @param string $name   What it was done to.
	 * @param string $result `restored`, `already`, `kept`, `removed`, `disabled` or `failed`.
	 * @param string $detail More about it.
	 *
	 * @return array Step.
	 * @phpstan-return Step
	 */
	private static function step( string $what, string $name, string $result, string $detail ): array {
		return array(
			'what'   => $what,
			'name'   => $name,
			'result' => $result,
			'detail' => $detail,
		);
	}
}
