<?php
/**
 * Saves what a deploy may have to put back.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Backup of one deploy, made in as many requests as the server's time limit needs: single files
 * first, then table dumps, then WordPress itself when it is going to be updated. Plugin and theme
 * folders stay where they are; `/update` moves each away at the moment it replaces it.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 * @phpstan-import-type Table from UpdateSentry_Recovery
 * @phpstan-type TableRequest array{name: string, schema_changed: bool}
 */
class UpdateSentry_Companion_Backup {

	/**
	 * Largest table that is dumped although it would only be restored on request.
	 */
	private const MAX_CONFIRM_BYTES = 268435456;

	/**
	 * Bytes of a dump written between two looks at the clock and two saves of the state.
	 */
	private const PART_BYTES = 16777216;

	/**
	 * Tables with live data, as patterns of names without the prefix: content, people, orders,
	 * background jobs, and what forms, shops, courses and memberships store. Never restored unasked.
	 */
	private const LIVE_DATA = '/^(?:\d+_)?(?:posts|postmeta|comments|commentmeta|users|usermeta|signups|terms|termmeta|term_relationships|term_taxonomy|links'
		. '|wc_.*|woocommerce_.*|actionscheduler_.*|edd_.*|gf_.*|rg_.*|wpforms_.*|frm_.*|nf3_.*|fluentform_.*|fluentcrm_.*|fc_.*|e_submissions.*|db7_forms|cf7.*|wpcf7.*'
		. '|forminator_.*|mepr_.*|pmpro_.*|learndash_.*|tutor_.*|bookly_.*|amelia_.*|booking.*|bp_.*|bbp_.*|mailpoet_.*|newsletter.*|give_.*)$/';

	/**
	 * Single files in the site's root worth a copy, when they exist.
	 */
	private const ROOT_FILES = array( '.user.ini', 'php.ini', 'web.config', 'index.php' );

	/**
	 * Files in wp-content that cache plugins write and rewrite.
	 */
	private const DROP_INS = array( 'advanced-cache.php', 'object-cache.php', 'db.php' );

	/**
	 * Deploy.
	 *
	 * @var UpdateSentry_Companion_Deploy
	 */
	private UpdateSentry_Companion_Deploy $deploy;

	/**
	 * Backup folder of the run.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Time budget of the request.
	 *
	 * @var UpdateSentry_Companion_Time_Budget
	 */
	private UpdateSentry_Companion_Time_Budget $budget;

	/**
	 * Tables and files this request worked on.
	 *
	 * @var int
	 */
	private int $pieces = 0;

	/**
	 * Sets up the backup.
	 *
	 * @param UpdateSentry_Companion_Deploy      $deploy Deploy that began.
	 * @param UpdateSentry_Companion_Time_Budget $budget Time budget.
	 */
	public function __construct( UpdateSentry_Companion_Deploy $deploy, UpdateSentry_Companion_Time_Budget $budget ) {
		$this->deploy = $deploy;
		$this->dir    = $deploy->store()->dir();
		$this->budget = $budget;
	}

	/**
	 * Goes on with the backup as far as the time allows.
	 *
	 * @param array $tables Tables the updates changed when they were tested.
	 * @param bool  $core   Whether WordPress itself is going to be updated.
	 * @phpstan-param list<TableRequest> $tables
	 *
	 * @return array|WP_Error State after this request, or why the backup is impossible.
	 * @phpstan-return State|WP_Error
	 */
	public function run( array $tables, bool $core ) {
		$state = $this->deploy->state() ?? $this->start( $tables, $core );
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		foreach ( array_keys( $state['tables'] ) as $i ) {
			while ( in_array( $state['tables'][ $i ]['status'], array( 'pending', 'partial' ), true ) ) {
				if ( $this->out_of_time() ) {
					return $state;
				}
				$table = $this->dump( $state['tables'][ $i ] );
				if ( null === $table ) {
					return self::write_error();
				}
				$state['tables'][ $i ] = $table;
				if ( ! $this->deploy->save( $state ) ) {
					return self::write_error();
				}
			}
		}

		if ( null !== $state['core'] && ! $state['core']['copied'] ) {
			$copied = $this->copy_core( $state['root'], $state['core']['dirs'], $state['core']['files'] );
			if ( null === $copied ) {
				return self::write_error();
			}
			$state['core']['copied'] = $copied;
			if ( ! $this->deploy->save( $state ) ) {
				return self::write_error();
			}
		}

		return $state;
	}

	/**
	 * Tells whether this request has to end. Each request does something first, however little time there is.
	 *
	 * @return bool True to stop.
	 */
	private function out_of_time(): bool {
		++$this->pieces;

		return $this->pieces > 1 && $this->budget->exhausted( min( 2.0, $this->budget->seconds() / 4 ) );
	}

	/**
	 * Tells whether a backup is complete.
	 *
	 * @param array $state State.
	 * @phpstan-param State $state
	 *
	 * @return bool True when updates may start.
	 */
	public static function is_done( array $state ): bool {
		foreach ( $state['tables'] as $table ) {
			if ( in_array( $table['status'], array( 'pending', 'partial' ), true ) ) {
				return false;
			}
		}

		return null === $state['core'] || $state['core']['copied'];
	}

	/**
	 * Makes the state file and copies the single files.
	 *
	 * @param array $tables Tables the updates changed when they were tested.
	 * @param bool  $core   Whether WordPress itself is going to be updated.
	 * @phpstan-param list<TableRequest> $tables
	 *
	 * @return array|WP_Error State, or why it failed.
	 * @phpstan-return State|WP_Error
	 */
	private function start( array $tables, bool $core ) {
		global $wpdb;

		$files = array();
		foreach ( self::single_files() as $name => $live ) {
			$copy = 'files/' . str_replace( '/', '-', $name );
			if ( ! is_file( $live ) ) {
				$copy = '';
			} elseif ( ! wp_mkdir_p( $this->dir . '/files' ) || ! self::copy_file( $live, $this->dir . '/' . $copy ) ) {
				return self::write_error();
			}
			$files[] = array(
				'name' => $name,
				'live' => $live,
				'copy' => $copy,
			);
		}

		$root  = untrailingslashit( ABSPATH );
		$state = array(
			'v'          => 1,
			'run'        => basename( $this->dir ),
			'root'       => $root,
			'content'    => WP_CONTENT_DIR,
			'created'    => time(),
			'db_prefix'  => $wpdb->base_prefix,
			'db_charset' => $wpdb->dbh instanceof \mysqli ? $wpdb->dbh->character_set_name() : 'utf8mb4',
			'db'         => self::login( $files ),
			'recovery'   => array(
				'file' => 'updatesentry-recovery-' . bin2hex( random_bytes( 12 ) ) . '.php',
				'key'  => bin2hex( random_bytes( 32 ) ),
			),
			'files'      => $files,
			'moves'      => array(),
			'core'       => ! $core ? null : array(
				'from'   => UpdateSentry_Companion_Installer::core_version(),
				'to'     => '',
				'dirs'   => array( 'wp-admin', 'wp-includes' ),
				'files'  => self::core_files( $root ),
				'copied' => false,
				'at'     => 0,
				'back'   => '',
			),
			'tables'     => self::tables( $tables ),
		);

		return $this->deploy->save( $state ) ? $state : self::write_error();
	}

	/**
	 * Starts a deploy that only changes pages. Each page's old version is saved right before it changes, and nothing
	 * else does, so there is nothing to copy now.
	 *
	 * @return array|WP_Error State, or why it failed.
	 * @phpstan-return State|WP_Error
	 */
	public function run_pages() {
		global $wpdb;

		$state = $this->deploy->state();
		if ( null === $state ) {
			$state = array(
				'v'          => 1,
				'run'        => basename( $this->dir ),
				'root'       => untrailingslashit( ABSPATH ),
				'content'    => WP_CONTENT_DIR,
				'created'    => time(),
				'db_prefix'  => $wpdb->base_prefix,
				'db_charset' => '',
				'db'         => null,
				'recovery'   => array(
					'file' => '',
					'key'  => '',
				),
				'files'      => array(),
				'moves'      => array(),
				'core'       => null,
				'pages'      => UpdateSentry_Companion_Page_Changes::blank(),
				'tables'     => array(),
			);
			if ( ! $this->deploy->save( $state ) ) {
				return self::write_error();
			}
		}

		return $state;
	}

	/**
	 * Lists the files in WordPress's main folder that an update of WordPress replaces.
	 *
	 * @param string $root WordPress's folder.
	 *
	 * @return string[] File names.
	 * @phpstan-return list<string>
	 */
	private static function core_files( string $root ): array {
		$files = array_diff( array_map( 'basename', (array) glob( $root . '/*.php' ) ), array( 'wp-config.php' ) );
		// Nothing needs these two, but security plugins report a version that doesn't fit.
		foreach ( array( 'readme.html', 'license.txt' ) as $name ) {
			if ( is_file( $root . '/' . $name ) && is_readable( $root . '/' . $name ) ) {
				$files[] = $name;
			}
		}

		return array_values( $files );
	}

	/**
	 * Lists the single files to copy.
	 *
	 * @return array<string, string> Name => path.
	 */
	private static function single_files(): array {
		$root   = untrailingslashit( ABSPATH );
		$config = $root . '/wp-config.php';
		if ( ! is_file( $config ) && is_file( dirname( $root ) . '/wp-config.php' ) ) {
			$config = dirname( $root ) . '/wp-config.php';
		}

		$files = array(
			'.htaccess'     => $root . '/.htaccess',
			'wp-config.php' => $config,
		);
		foreach ( self::ROOT_FILES as $name ) {
			if ( is_file( $root . '/' . $name ) ) {
				$files[ $name ] = $root . '/' . $name;
			}
		}
		foreach ( self::DROP_INS as $name ) {
			$files[ 'wp-content/' . $name ] = WP_CONTENT_DIR . '/' . $name;
		}

		return $files;
	}

	/**
	 * Returns the database login for the recovery script when it can't be read from `wp-config.php`,
	 * for example because it comes from the environment.
	 *
	 * @param array<int, array{name: string, live: string, copy: string}> $files Saved files.
	 *
	 * @return array<string, string>|null Login, or null when `wp-config.php` is enough.
	 */
	private static function login( array $files ): ?array {
		$login = array(
			'DB_NAME'     => DB_NAME,
			'DB_USER'     => DB_USER,
			'DB_PASSWORD' => DB_PASSWORD,
			'DB_HOST'     => DB_HOST,
		);
		$flags = defined( 'MYSQL_CLIENT_FLAGS' ) ? (int) MYSQL_CLIENT_FLAGS : 0;
		if ( 0 !== $flags ) {
			return $login + array( 'MYSQL_CLIENT_FLAGS' => (string) $flags );
		}

		foreach ( $files as $file ) {
			if ( 'wp-config.php' === $file['name'] && UpdateSentry_Recovery::parse_config( $file['live'] ) === $login ) {
				return null;
			}
		}

		return $login;
	}

	/**
	 * Plans the dumps: `options`, and the tables the updates changed.
	 *
	 * @param array $requested Tables the updates changed when they were tested.
	 * @phpstan-param list<TableRequest> $requested
	 *
	 * @return array<int, array> Tables for the state.
	 * @phpstan-return list<Table>
	 */
	private static function tables( array $requested ): array {
		global $wpdb;

		$wanted = array( $wpdb->options => false );
		foreach ( $requested as $table ) {
			$wanted[ $table['name'] ] = $table['schema_changed'];
		}

		$existing = array();
		foreach ( ( new UpdateSentry_Companion_DB_Catalog() )->tables() as $table ) {
			$existing[ $table['name'] ] = $table;
		}

		$own    = array( $wpdb->prefix . 'updatesentry_audit', $wpdb->prefix . 'updatesentry_nonces', $wpdb->prefix . 'updatesentry_hashes' );
		$tables = array();
		foreach ( $wanted as $name => $schema_changed ) {
			$name  = (string) $name;
			$table = $existing[ $name ] ?? null;
			if ( null === $table || 'table' !== $table['kind'] || in_array( $name, $own, true ) ) { // Not there yet: an update makes it.
				continue;
			}

			$policy   = self::policy( $name, $schema_changed );
			$tables[] = array(
				'name'           => $name,
				'policy'         => $policy,
				'schema_changed' => $schema_changed,
				'status'         => 'confirm' === $policy && $table['bytes'] > self::MAX_CONFIRM_BYTES ? 'too_big' : 'pending',
				'rows'           => 0,
				'bytes'          => 0,
				'cursor'         => '',
				'key'            => '',
				'max_key'        => '',
			);
		}

		return $tables;
	}

	/**
	 * Decides whether a table may be restored without asking (PRD FR10a).
	 *
	 * @param string $name           Table.
	 * @param bool   $schema_changed Whether an update changed its structure.
	 *
	 * @return string `auto` or `confirm`.
	 */
	private static function policy( string $name, bool $schema_changed ): string {
		global $wpdb;

		if ( $wpdb->options === $name ) {
			return 'auto';
		}
		$short = substr( $name, strlen( $wpdb->base_prefix ) );

		return $schema_changed && 1 !== preg_match( self::LIVE_DATA, $short ) ? 'auto' : 'confirm';
	}

	/**
	 * Writes the next part of a table's dump.
	 *
	 * @param array $table Table.
	 * @phpstan-param Table $table
	 *
	 * @return array|null Table with the new position, or null when it can't be written.
	 * @phpstan-return Table|null
	 */
	private function dump( array $table ): ?array {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Appends to the plugin's own file, a row at a time.
		$info = ( new UpdateSentry_Companion_DB_Catalog() )->table_info( $table['name'] );
		$file = wp_mkdir_p( $this->dir . '/tables' ) ? fopen( $this->dir . '/tables/' . $table['name'] . '.php', 'c+b' ) : false;
		if ( false === $file ) {
			return null;
		}

		if ( 'pending' === $table['status'] ) {
			ftruncate( $file, 0 );
			$table['bytes'] = (int) fwrite( $file, UpdateSentry_Recovery::GUARD );
			$table          = self::with_key( $table, $info['key']['columns'], array_column( $info['columns'], 'type', 'name' ) );
		} else { // A part that was cut off is written again.
			ftruncate( $file, $table['bytes'] );
			fseek( $file, $table['bytes'] );
		}

		$failed = false;
		$cursor = '';
		$emit   = static function ( $line ) use ( $file, &$failed, &$cursor ): int {
			$json    = (string) wp_json_encode( $line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
			$written = fwrite( $file, $json );
			$failed  = $failed || strlen( $json ) !== $written;
			if ( is_array( $line ) && 'end' === ( $line['type'] ?? '' ) ) {
				$cursor = (string) $line['next_cursor'];
			}

			return strlen( $json );
		};

		$from    = '' === $table['cursor'] ? null : UpdateSentry_Companion_DB_Export::decode_cursor( $table['cursor'] );
		$summary = ( new UpdateSentry_Companion_DB_Export() )->stream( $info, $from, PHP_INT_MAX, self::PART_BYTES, $this->budget, $emit );
		$flushed = fflush( $file );
		fclose( $file );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		if ( $failed || ! $flushed ) {
			return null;
		}

		$table['rows']  += $summary['rows'];
		$table['bytes'] += $summary['bytes'];
		$table['cursor'] = $cursor;
		$table['status'] = $summary['done'] ? 'done' : 'partial';

		return $table;
	}

	/**
	 * Notes the highest key of a table with a numeric key, to tell later which rows are new.
	 *
	 * @param array                 $table   Table.
	 * @param string[]              $columns Columns of its key.
	 * @param array<string, string> $types   Column => type.
	 * @phpstan-param Table $table
	 *
	 * @return array Table.
	 * @phpstan-return Table
	 */
	private static function with_key( array $table, array $columns, array $types ): array {
		global $wpdb;

		if ( 1 === count( $columns ) && 1 === preg_match( '/^(?:tiny|small|medium|big)?int/i', $types[ $columns[0] ] ?? '' ) ) {
			$sql              = 'SELECT MAX(' . UpdateSentry_Companion_DB_Catalog::quote( $columns[0] ) . ') FROM ' . UpdateSentry_Companion_DB_Catalog::quote( $table['name'] );
			$table['key']     = $columns[0];
			$table['max_key'] = (string) (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers quoted.
		}

		return $table;
	}

	/**
	 * Copies `wp-admin`, `wp-includes` and the PHP files in the root, as far as the time allows.
	 * Files that are there already are skipped, so the next request goes on where this one stopped.
	 *
	 * @param string   $root  WordPress's folder.
	 * @param string[] $dirs  Folders to copy.
	 * @param string[] $files Files to copy.
	 *
	 * @return bool|null True when everything is copied, false to go on, null when it can't be written.
	 */
	private function copy_core( string $root, array $dirs, array $files ): ?bool {
		$to = $this->dir . '/core';
		if ( ! wp_mkdir_p( $to ) ) {
			return null;
		}

		foreach ( $files as $name ) {
			if ( ! self::copy_file( $root . '/' . $name, $to . '/' . $name ) ) {
				return null;
			}
		}

		foreach ( $dirs as $dir ) {
			if ( ! wp_mkdir_p( $to . '/' . $dir ) ) {
				return null;
			}
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $items as $path => $item ) {
				$target = $to . substr( (string) $path, strlen( $root ) );
				if ( $item->isDir() ) {
					if ( ! wp_mkdir_p( $target ) ) {
						return null;
					}
					continue;
				}
				if ( is_file( $target ) && filesize( $target ) === $item->getSize() ) {
					continue;
				}
				if ( $this->out_of_time() ) {
					return false;
				}
				if ( ! self::copy_file( (string) $path, $target ) ) {
					return null;
				}
			}
		}

		return true;
	}

	/**
	 * Copies a file. A copy that was cut off has another size.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 *
	 * @return bool False when it failed.
	 */
	private static function copy_file( string $from, string $to ): bool {
		return copy( $from, $to ) && filesize( $from ) === filesize( $to );
	}

	/**
	 * Says that the backup could not be written.
	 *
	 * @return WP_Error Error.
	 */
	private static function write_error(): WP_Error {
		return new WP_Error( 'updatesentry_backup_failed', __( 'The backup could not be written. The disk may be full.', 'updatesentry-companion' ), array( 'status' => 507 ) );
	}
}
