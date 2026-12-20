<?php
/**
 * Puts the images and other files of deployed pages into the media library.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Files of one deploy, one at a time: each comes to the run's `packages` folder first. Only kinds of files that this
 * site allows in its media library are taken, and never one that the server could run.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 * @phpstan-import-type PageFile from UpdateSentry_Recovery
 */
class UpdateSentry_Companion_Page_Files {

	/**
	 * How often making an image's sizes is tried.
	 */
	private const TRIES = 2;

	/**
	 * Deploy.
	 *
	 * @var UpdateSentry_Companion_Deploy
	 */
	private UpdateSentry_Companion_Deploy $deploy;

	/**
	 * State of the deploy.
	 *
	 * @var array|null
	 * @phpstan-var State|null
	 */
	private ?array $state;

	/**
	 * Sets up the files of a deploy.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 */
	public function __construct( UpdateSentry_Companion_Deploy $deploy ) {
		$this->deploy = $deploy;
		$this->state  = $deploy->state();
	}

	/**
	 * Puts a file into the media library. Asked again, it goes on with what is missing.
	 *
	 * @param int                   $from    Number of the file on the other site.
	 * @param string                $sha256  SHA-256 of the file.
	 * @param string                $file    Path on the other site, below the uploads folder.
	 * @param array<string, string> $texts   `title`, `caption`, `description` and `alt`.
	 * @param bool                  $keep_id Whether to use the same number, if it is free.
	 *
	 * @return array|WP_Error The file here, or why it can't be added.
	 * @phpstan-return PageFile|WP_Error
	 */
	public function add( int $from, string $sha256, string $file, array $texts, bool $keep_id ) {
		if ( ! isset( $this->state['pages'] ) || '' !== $this->state['pages']['error'] ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}
		foreach ( array( 'file', 'image', 'media' ) as $name ) {
			require_once ABSPATH . 'wp-admin/includes/' . $name . '.php';
		}

		$at = array_search( $from, array_column( $this->state['pages']['media'], 'clone' ), true );
		if ( false === $at ) {
			$entry = $this->copy( $from, $sha256, $file, $keep_id );
			if ( is_wp_error( $entry ) ) {
				return $entry;
			}
			$at = count( $this->state['pages']['media'] );
			$this->set( $at, $entry );
		} else {
			$entry = $this->state['pages']['media'][ $at ];
		}
		if ( $entry['ready'] ) {
			return $entry;
		}

		$path = wp_upload_dir( null, false )['basedir'] . '/' . $entry['live_file'];
		if ( 0 === $entry['live'] ) {
			$entry['live'] = self::attachment_of( $entry['live_file'] ); // Of a request that died.
		}
		if ( 0 === $entry['live'] ) {
			$id = wp_insert_attachment(
				wp_slash(
					array(
						'post_mime_type' => (string) wp_check_filetype( $path )['type'],
						'post_title'     => $texts['title'],
						'post_excerpt'   => $texts['caption'],
						'post_content'   => $texts['description'],
						'post_status'    => 'inherit',
						'import_id'      => $keep_id ? $from : 0,
					)
				),
				$path,
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				return self::failed( $id->get_error_message() );
			}
			$entry['live'] = $id;
		}
		if ( '' !== $texts['alt'] ) {
			update_post_meta( $entry['live'], '_wp_attachment_image_alt', wp_slash( $texts['alt'] ) );
		}

		// Making the sizes of a large photo can be too much for a small server. WordPress saves each size it made, so
		// the next request goes on with the others.
		++$entry['tries'];
		$this->set( $at, $entry );
		if ( 1 === $entry['tries'] ) {
			wp_update_attachment_metadata( $entry['live'], wp_generate_attachment_metadata( $entry['live'], $path ) );
		} elseif ( $entry['tries'] <= self::TRIES && wp_attachment_is_image( $entry['live'] ) ) {
			wp_update_image_subsizes( $entry['live'] );
		} else {
			$entry['sizes'] = false;
		}

		$entry['live_file'] = (string) get_post_meta( $entry['live'], '_wp_attached_file', true );
		$entry['ready']     = true;
		$this->set( $at, $entry );
		wp_delete_file( $this->deploy->store()->package_path( $sha256 ) );

		return $entry;
	}

	/**
	 * Copies a file from the run's folder into the uploads folder.
	 *
	 * @param int    $from   Number of the file on the other site.
	 * @param string $sha256 SHA-256 of the file.
	 * @param string $file   Path on the other site.
	 * @param bool   $again  Whether the file may be there from before: a clone that is refreshed keeps its uploads.
	 *
	 * @return array|WP_Error Entry for the state, or why it isn't possible.
	 * @phpstan-return PageFile|WP_Error
	 */
	private function copy( int $from, string $sha256, string $file, bool $again ) {
		$source = $this->deploy->store()->package_path( $sha256 );
		if ( ! is_file( $source ) || ! hash_equals( $sha256, (string) hash_file( 'sha256', $source ) ) ) {
			return new WP_Error( 'updatesentry_no_package', __( 'The file is not on the site.', 'updatesentry-companion' ), array( 'status' => 404 ) );
		}

		$name = sanitize_file_name( basename( $file ) );
		if ( ! UpdateSentry_Companion_Page_Parts::may_have_file( basename( $file ) ) || false === wp_check_filetype_and_ext( $source, $name )['type'] ) {
			/* translators: %s: file name. */
			return new WP_Error( 'updatesentry_refused', sprintf( __( 'This site does not allow files like %s.', 'updatesentry-companion' ), $name ), array( 'status' => 400 ) );
		}

		// The same month as there, so that addresses change as little as possible.
		$month = 1 === preg_match( '#^(\d{4}/\d{2})/[^/]+$#D', $file, $m ) && (bool) get_option( 'uploads_use_yearmonth_folders' ) ? $m[1] : null;
		$dir   = wp_upload_dir( $month );
		if ( false !== $dir['error'] ) {
			return self::failed( (string) $dir['error'] );
		}
		$to     = $dir['path'] . '/' . $name;
		$unused = $again && is_file( $to ) && hash_equals( $sha256, (string) hash_file( 'sha256', $to ) ) && 0 === self::attachment_of( ltrim( $dir['subdir'] . '/' . $name, '/' ) );
		if ( ! $unused ) {
			$name = wp_unique_filename( $dir['path'], $name );
			$to   = $dir['path'] . '/' . $name;
			if ( ! copy( $source, $to ) ) {
				return self::failed( __( 'The uploads folder is not writable.', 'updatesentry-companion' ) );
			}
		}
		chmod( $to, (int) fileperms( $dir['path'] ) & 0666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- As WordPress does for uploads.

		return array(
			'clone'     => $from,
			'live'      => 0,
			'file'      => $file,
			'live_file' => ltrim( $dir['subdir'] . '/' . $name, '/' ),
			'tries'     => 0,
			'sizes'     => true,
			'ready'     => false,
			'back'      => '',
		);
	}

	/**
	 * Finds the attachment of a file.
	 *
	 * @param string $file Path below the uploads folder.
	 *
	 * @return int Number, 0 for none.
	 */
	private static function attachment_of( string $file ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $file ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- WordPress has no function for it.
	}

	/**
	 * Saves what is known about a file.
	 *
	 * @param int   $at    Its place in the list.
	 * @param array $entry Entry.
	 * @phpstan-param PageFile $entry
	 *
	 * @return void
	 */
	private function set( int $at, array $entry ): void {
		if ( isset( $this->state['pages'] ) ) {
			$this->state['pages']['media'][ $at ] = $entry;
			$this->deploy->save( $this->state );
		}
	}

	/**
	 * Deletes the files of this deploy that nothing else uses.
	 *
	 * @return void
	 */
	public function remove(): void {
		$own = array_column( $this->state['pages']['items'] ?? array(), 'live' );
		foreach ( $this->state['pages']['media'] ?? array() as $at => $entry ) {
			if ( '' !== $entry['back'] ) {
				continue;
			}
			if ( 0 === $entry['live'] ) {
				$entry['live'] = self::attachment_of( $entry['live_file'] );
			}
			if ( 0 === $entry['live'] ) {
				wp_delete_file( wp_upload_dir( null, false )['basedir'] . '/' . $entry['live_file'] );
				$entry['back'] = 'removed';
			} elseif ( self::is_used( $entry['live'], $entry['live_file'], $own ) ) {
				$entry['back'] = 'kept';
			} else {
				wp_delete_attachment( $entry['live'], true );
				$entry['back'] = 'removed';
			}
			$this->set( $at, $entry );
		}
	}

	/**
	 * Tells whether something else uses a file of this deploy.
	 *
	 * @param int    $id   File.
	 * @param string $file Its path below the uploads folder.
	 * @param int[]  $own  Pages of this deploy.
	 *
	 * @return bool True when it does, or may.
	 */
	private static function is_used( int $id, string $file, array $own ): bool {
		global $wpdb;

		$name = '%/' . $wpdb->esc_like( (string) preg_replace( '/(?:-scaled|-rotated)?\.[A-Za-z0-9]+$/D', '', basename( $file ) ) ) . '%';
		$not  = implode( ',', array_map( 'intval', array_merge( $own, array( $id ) ) ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Numbers only.
		$posts = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->posts WHERE ID NOT IN ($not) AND post_type <> 'revision' AND ( post_content LIKE %s OR post_content LIKE %s )",
				$name,
				'%wp-image-' . $id . '"%'
			)
		);
		$metas = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE m.post_id NOT IN ($not) AND p.post_type <> 'revision' AND ( m.meta_value LIKE %s OR ( m.meta_key = '_thumbnail_id' AND m.meta_value = %s ) )",
				$name,
				(string) $id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $posts + $metas > 0;
	}

	/**
	 * Says that a file can't be added.
	 *
	 * @param string $why Reason.
	 *
	 * @return WP_Error Error.
	 */
	private static function failed( string $why ): WP_Error {
		return new WP_Error( 'updatesentry_no_filesystem', wp_strip_all_tags( $why ), array( 'status' => 409 ) );
	}
}
