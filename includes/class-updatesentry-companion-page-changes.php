<?php
/**
 * Saves pages of another site here, and takes them back.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pages of one deploy. First `UpdateSentry_Companion_Page_Files` puts each new image into the media library. Then
 * `install()` compares the pages here with what they were when the app copied the site, saves their old versions in the
 * run's folder, makes drafts for the new ones so that all numbers are known, makes the menus the site lacks, and writes
 * one page or template after the other.
 * `undo()` goes back.
 *
 * @phpstan-import-type State from UpdateSentry_Recovery
 * @phpstan-import-type Step from UpdateSentry_Recovery
 * @phpstan-import-type PageFile from UpdateSentry_Recovery
 * @phpstan-import-type PageItem from UpdateSentry_Recovery
 * @phpstan-import-type PageMenu from UpdateSentry_Recovery
 * @phpstan-import-type Page from UpdateSentry_Companion_Pages
 * @phpstan-import-type Package from UpdateSentry_Companion_Page_Package
 * @phpstan-import-type PackedPage from UpdateSentry_Companion_Page_Package
 * @phpstan-type Progress array{done: bool, ok: bool, error: string, pages: list<PageItem>, menus: list<PageMenu>}
 */
class UpdateSentry_Companion_Page_Changes {

	/**
	 * How often saving a page may stop PHP before it isn't tried any more.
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
	 * Sets up the pages of a deploy.
	 *
	 * @param UpdateSentry_Companion_Deploy $deploy Deploy.
	 */
	public function __construct( UpdateSentry_Companion_Deploy $deploy ) {
		$this->deploy = $deploy;
		$this->state  = $deploy->state();
	}

	/**
	 * Returns what the state of a deploy of pages starts with.
	 *
	 * @return array Pages of the state.
	 * @phpstan-return array{media: list<PageFile>, items: list<PageItem>, menus: list<PageMenu>, done: bool, error: string}
	 */
	public static function blank(): array {
		return array(
			'media' => array(),
			'items' => array(),
			'menus' => array(),
			'done'  => false,
			'error' => '',
		);
	}

	/**
	 * Saves the pages of a package, as far as the time allows.
	 *
	 * @param string                             $sha256 SHA-256 of the package.
	 * @param UpdateSentry_Companion_Time_Budget $budget Time budget.
	 *
	 * @return array|WP_Error Progress, or why it couldn't start.
	 * @phpstan-return Progress|WP_Error
	 */
	public function install( string $sha256, UpdateSentry_Companion_Time_Budget $budget ) {
		if ( ! isset( $this->state['pages'] ) ) {
			return UpdateSentry_Companion_REST_Deploy_Controller::not_running();
		}
		if ( $this->state['pages']['done'] || '' !== $this->state['pages']['error'] ) { // The answer got lost.
			return $this->progress();
		}
		$package = UpdateSentry_Companion_Page_Package::read( $this->deploy->store()->package_path( $sha256 ), $sha256 );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		if ( array() === $this->state['pages']['items'] ) {
			$error = $this->start( $package );
			if ( null !== $error ) {
				return $error;
			}
		}

		$first = true;
		foreach ( array_keys( $this->state['pages']['items'] ) as $i ) { // All numbers have to be known before the first page is written.
			if ( 0 === $this->state['pages']['items'][ $i ]['live'] ) {
				if ( ! $first && $budget->exhausted( 3.0 ) ) {
					return $this->progress();
				}
				$first = false;
				$why   = $this->make_draft( $i, $package );
				if ( '' !== $why ) {
					return $this->fail( $why );
				}
			}
		}

		$references = $this->references( $package );
		foreach ( $this->state['pages']['menus'] ?? array() as $i => $menu ) {
			if ( '' !== $menu['after'] ) {
				continue;
			}
			if ( ! $first && $budget->exhausted( 4.0 ) ) {
				return $this->progress();
			}
			$first = false;
			$why   = $this->make_menu( $i, $menu, $package, $references );
			if ( '' !== $why ) {
				return $this->fail( $why );
			}
		}

		foreach ( $this->state['pages']['items'] as $i => $item ) {
			if ( '' !== $item['after'] ) {
				continue;
			}
			if ( ! $first && $budget->exhausted( 4.0 ) ) {
				return $this->progress();
			}
			$first = false;
			if ( $item['tries'] >= self::TRIES ) {
				/* translators: %s: title of a page. */
				return $this->fail( sprintf( __( 'PHP stops while “%s” is saved.', 'updatesentry-companion' ), $item['title'] ) );
			}
			++$item['tries'];
			$this->set_item( $i, $item );
			try {
				$page = $references->convert( UpdateSentry_Companion_Page_Package::page( $package['pages'][ $i ] ) );
				if ( $item['new'] ) {
					$page['post']['post_status'] = self::new_status( $page['post']['post_status'], $package, $package['pages'][ $i ]['publish'] );
				} elseif ( $package['pages'][ $i ]['keep_status'] ) {
					$page['post']['post_status'] = UpdateSentry_Companion_Pages::one( $item['live'] )['post']['post_status'] ?? $page['post']['post_status'];
				}

				$item['notes'] = UpdateSentry_Companion_Page_Writer::write( $item['live'], $page );
			} catch ( \Throwable $e ) {
				/* translators: 1: title of a page, 2: reason. */
				return $this->fail( sprintf( __( '“%1$s” could not be saved: %2$s', 'updatesentry-companion' ), $item['title'], wp_strip_all_tags( $e->getMessage() ) ) );
			}

			$saved = UpdateSentry_Companion_Pages::one( $item['live'] );
			if ( null === $saved ) { // The writer read it back a moment ago.
				/* translators: %s: title of a page. */
				return $this->fail( sprintf( __( '“%s” is gone after it was saved.', 'updatesentry-companion' ), $item['title'] ) );
			}
			$item['after']  = UpdateSentry_Companion_Pages::fingerprint( $saved );
			$item['status'] = $saved['post']['post_status'];
			$item['link']   = UpdateSentry_Companion_Page_Thrive::is_part( $saved['post']['post_type'] ) ? '' : (string) get_permalink( $item['live'] );
			$this->set_item( $i, $item );
		}

		try {
			$this->refresh_conditions();
		} catch ( \RuntimeException $e ) {
			return $this->fail( $e->getMessage() );
		}

		$this->state['pages']['done'] = true;
		$this->deploy->save( $this->state );

		return $this->progress();
	}

	/**
	 * Tells how far the installation is.
	 *
	 * @return array Progress.
	 * @phpstan-return Progress
	 */
	private function progress(): array {
		$pages = $this->state['pages'] ?? self::blank();

		return array(
			'done'  => $pages['done'] || '' !== $pages['error'],
			'ok'    => '' === $pages['error'],
			'error' => $pages['error'],
			'pages' => $pages['items'],
			'menus' => $pages['menus'] ?? array(),
		);
	}

	/**
	 * Lets Elementor Pro notice the templates of the deploy.
	 *
	 * @return void
	 */
	private function refresh_conditions(): void {
		foreach ( $this->state['pages']['items'] ?? array() as $item ) {
			if ( UpdateSentry_Companion_Pages::TEMPLATE === get_post_type( $item['live'] ) ) {
				UpdateSentry_Companion_Page_Writer::refresh_conditions();

				return;
			}
		}
	}

	/**
	 * Ends the installation because of an error. The app takes it back then.
	 *
	 * @param string $why Reason.
	 *
	 * @return array Progress.
	 * @phpstan-return Progress
	 */
	private function fail( string $why ): array {
		if ( isset( $this->state['pages'] ) ) {
			$this->state['pages']['error'] = $why;
			$this->deploy->save( $this->state );
		}

		return $this->progress();
	}

	/**
	 * Saves what is known about a page.
	 *
	 * @param int   $i    Its place in the list.
	 * @param array $item Item.
	 * @phpstan-param PageItem $item
	 *
	 * @return void
	 */
	private function set_item( int $i, array $item ): void {
		if ( isset( $this->state['pages'] ) ) {
			$this->state['pages']['items'][ $i ] = $item;
			$this->deploy->save( $this->state );
		}
	}

	/**
	 * Compares the package with this site and saves the old versions, before anything changes.
	 *
	 * @param array $package Package.
	 * @phpstan-param Package $package
	 *
	 * @return WP_Error|null Why the pages can't be saved.
	 */
	private function start( array $package ): ?WP_Error {
		$ready = array();
		foreach ( $this->state['pages']['media'] ?? array() as $file ) {
			if ( $file['ready'] ) {
				$ready[] = $file['clone'];
			}
		}
		foreach ( $package['pages'] as $page ) {
			if ( UpdateSentry_Companion_Page_Thrive::has_type( $page['post']['post_type'] ) ) {
				if ( UpdateSentry_Companion_Page_Thrive::is_active() ) {
					continue;
				}
				/* translators: %s: title of a template. */
				return new WP_Error( 'updatesentry_bad_request', sprintf( __( '“%s” belongs to Thrive Architect, which isn’t active on this site.', 'updatesentry-companion' ), $page['post']['post_title'] ), array( 'status' => 409 ) );
			}
			if ( ! post_type_exists( $page['post']['post_type'] ) ) {
				/* translators: %s: title of a template. */
				return new WP_Error( 'updatesentry_bad_request', sprintf( __( '“%s” is a template of Elementor, which isn’t active on this site.', 'updatesentry-companion' ), $page['post']['post_title'] ), array( 'status' => 409 ) );
			}
		}
		if ( array() !== array_diff( $package['files'], $ready ) ) {
			return new WP_Error( 'updatesentry_bad_request', __( 'Not all images of the pages are here yet.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		$now     = UpdateSentry_Companion_Pages::load( array_values( array_filter( array_column( $package['pages'], 'live' ) ) ) );
		$changed = array();
		foreach ( $package['pages'] as $page ) {
			$here = $now[ $page['live'] ] ?? null;
			if ( $page['live'] > 0 && ( null === $here || 'trash' === $here['post']['post_status'] || UpdateSentry_Companion_Pages::fingerprint( $here ) !== $page['fingerprint'] ) ) {
				$changed[ $page['id'] ] = $page['post']['post_title'];
			}
		}
		if ( array() !== $changed ) {
			return new WP_Error(
				'updatesentry_changed',
				/* translators: %s: titles of pages. */
				sprintf( __( 'These pages are different on this site by now: %s', 'updatesentry-companion' ), implode( ', ', array_slice( $changed, 0, 10 ) ) ),
				array(
					'status' => 409,
					'pages'  => array_keys( $changed ),
				)
			);
		}

		$error = $this->leftover( $package );
		if ( null !== $error ) {
			return $error;
		}

		$items = array();
		foreach ( $package['pages'] as $page ) {
			$here = $now[ $page['live'] ] ?? null;
			if ( null !== $here && ! $this->save_old( $here ) ) {
				return new WP_Error( 'updatesentry_backup_failed', __( 'The backup could not be written. The disk may be full.', 'updatesentry-companion' ), array( 'status' => 507 ) );
			}
			$items[] = array(
				'clone'  => $page['id'],
				'live'   => $page['live'],
				'new'    => null === $here,
				'title'  => $page['post']['post_title'],
				'status' => '',
				'link'   => '',
				'after'  => '',
				'tries'  => 0,
				'notes'  => array(),
				'back'   => '',
			);
		}
		if ( isset( $this->state['pages'] ) ) {
			$menus = array();
			foreach ( $package['menus'] as $menu ) {
				if ( null === UpdateSentry_Companion_Page_Menus::find( $menu['slug'] ) ) { // Else it is used as it is.
					$menus[] = array(
						'slug'  => $menu['slug'],
						'name'  => $menu['name'],
						'live'  => 0,
						'after' => '',
						'tries' => 0,
						'notes' => array(),
						'back'  => '',
					);
				}
			}
			$this->state['pages']['items'] = $items;
			$this->state['pages']['menus'] = $menus;
		}

		return null !== $this->state && $this->deploy->save( $this->state ) ? null
			: new WP_Error( 'updatesentry_no_filesystem', __( 'The site cannot write to wp-content.', 'updatesentry-companion' ), array( 'status' => 409 ) );
	}

	/**
	 * Looks for addresses of the other site that would stay in the pages.
	 *
	 * @param array $package Package.
	 * @phpstan-param Package $package
	 *
	 * @return WP_Error|null The first page with one.
	 */
	private function leftover( array $package ): ?WP_Error {
		$references = $this->references( $package );
		foreach ( $package['pages'] as $page ) {
			try {
				$left = $references->left( $references->convert( UpdateSentry_Companion_Page_Package::page( $page ) ) );
			} catch ( \RuntimeException $e ) {
				return new WP_Error( 'updatesentry_bad_package', $e->getMessage(), array( 'status' => 409 ) );
			}
			if ( array() !== $left ) {
				return new WP_Error(
					'updatesentry_clone_address',
					/* translators: 1: title of a page, 2: names of fields. */
					sprintf( __( '“%1$s” still has an address of the clone in: %2$s', 'updatesentry-companion' ), $page['post']['post_title'], implode( ', ', array_slice( $left, 0, 5 ) ) ),
					array( 'status' => 409 )
				);
			}
		}
		foreach ( $package['menus'] as $menu ) {
			$left = $references->left_in_menu( $references->convert_menu( $menu ) );
			if ( array() !== $left ) {
				return new WP_Error(
					'updatesentry_clone_address',
					/* translators: 1: name of a menu, 2: names of its items. */
					sprintf( __( 'The menu “%1$s” still has an address of the clone in: %2$s', 'updatesentry-companion' ), $menu['name'], implode( ', ', array_slice( $left, 0, 5 ) ) ),
					array( 'status' => 409 )
				);
			}
		}

		return null;
	}

	/**
	 * Returns what changes numbers and addresses to those of this site.
	 *
	 * @param array $package Package.
	 * @phpstan-param Package $package
	 *
	 * @return UpdateSentry_Companion_Page_References Converter.
	 */
	private function references( array $package ): UpdateSentry_Companion_Page_References {
		$media = array();
		$files = array();
		foreach ( array_merge( $package['media'], $this->state['pages']['media'] ?? array() ) as $file ) {
			$media[ $file['clone'] ] = $file['live'];
			$files[ $file['file'] ]  = $file['live_file'];
		}
		$posts = array();
		foreach ( array_merge( $package['posts'], $this->state['pages']['items'] ?? array() ) as $pair ) {
			if ( $pair['live'] > 0 ) {
				$posts[ $pair['clone'] ] = $pair['live'];
			}
		}
		$links = new UpdateSentry_Companion_Page_Links(
			array(
				$package['uploads'] => wp_upload_dir( null, false )['baseurl'],
				$package['home']    => home_url(),
			),
			$files
		);

		return new UpdateSentry_Companion_Page_References( $package['since'], $media, $posts, $links );
	}

	/**
	 * Makes the draft that a new page goes into.
	 *
	 * @param int   $i       Place of the page in the list.
	 * @param array $package Package.
	 * @phpstan-param Package $package
	 *
	 * @return string Why it failed, or empty.
	 */
	private function make_draft( int $i, array $package ): string {
		global $wpdb;

		$page = $package['pages'][ $i ];
		$item = $this->state['pages']['items'][ $i ] ?? null;
		if ( null === $item ) {
			return '';
		}
		$name = 'us-' . md5( ( $this->state['run'] ?? '' ) . '-' . $page['id'] );
		$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Of a request that died.
		if ( 0 === $id ) {
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'   => $page['post']['post_type'],
						'post_title'  => $page['post']['post_title'],
						'post_name'   => $name,
						'post_status' => 'draft',
						'post_author' => self::author( $page['author'] ),
						'import_id'   => $package['keep_ids'] ? $page['id'] : 0,
					)
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				/* translators: 1: title of a page, 2: reason. */
				return sprintf( __( '“%1$s” could not be made: %2$s', 'updatesentry-companion' ), $page['post']['post_title'], $id->get_error_message() );
			}
		}
		$item['live'] = $id;
		$this->set_item( $i, $item );

		return '';
	}

	/**
	 * Makes a menu that this site doesn't have.
	 *
	 * @param int                                    $i          Its place in the list.
	 * @param array                                  $menu       What is known about it.
	 * @param array                                  $package    Package.
	 * @param UpdateSentry_Companion_Page_References $references Converter that knows the numbers of all pages.
	 * @phpstan-param PageMenu $menu
	 * @phpstan-param Package  $package
	 *
	 * @return string Why it failed, or empty.
	 */
	private function make_menu( int $i, array $menu, array $package, UpdateSentry_Companion_Page_References $references ): string {
		if ( $menu['tries'] >= self::TRIES ) {
			/* translators: %s: name of a menu. */
			return sprintf( __( 'PHP stops while the menu “%s” is made.', 'updatesentry-companion' ), $menu['name'] );
		}
		++$menu['tries'];
		$this->set_menu( $i, $menu );
		foreach ( $package['menus'] as $packed ) {
			if ( $packed['slug'] !== $menu['slug'] ) {
				continue;
			}
			try {
				list( $term, $menu['notes'] ) = UpdateSentry_Companion_Page_Menus::create( $references->convert_menu( $packed ) );
			} catch ( \Throwable $e ) {
				/* translators: 1: name of a menu, 2: reason. */
				return sprintf( __( 'The menu “%1$s” could not be made: %2$s', 'updatesentry-companion' ), $menu['name'], wp_strip_all_tags( $e->getMessage() ) );
			}
			$menu['live']  = $term->term_id;
			$menu['after'] = UpdateSentry_Companion_Page_Menus::hash( $term );
			$this->set_menu( $i, $menu );
			break;
		}

		return '';
	}

	/**
	 * Saves what is known about a menu.
	 *
	 * @param int   $i    Its place in the list.
	 * @param array $menu Menu.
	 * @phpstan-param PageMenu $menu
	 *
	 * @return void
	 */
	private function set_menu( int $i, array $menu ): void {
		if ( isset( $this->state['pages']['menus'] ) ) {
			$this->state['pages']['menus'][ $i ] = $menu;
			$this->deploy->save( $this->state );
		}
	}

	/**
	 * Returns the author of a new page: the same person, if this site knows them and they may write. The user the app
	 * makes in its clone doesn't exist here.
	 *
	 * @param string $login User name on the other site.
	 *
	 * @return int User.
	 */
	private static function author( string $login ): int {
		$user = '' === $login ? false : get_user_by( 'login', $login );
		if ( false !== $user && $user->has_cap( 'edit_posts' ) ) {
			return (int) $user->ID;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);

		return (int) ( $admins[0] ?? 0 );
	}

	/**
	 * Returns the status a new page gets.
	 *
	 * @param string $status  Status on the other site.
	 * @param array  $package Package.
	 * @param bool   $publish Whether this page goes live in any case.
	 * @phpstan-param Package $package
	 *
	 * @return string Status.
	 */
	private static function new_status( string $status, array $package, bool $publish ): string {
		if ( $package['keep_ids'] ) { // Back into the site it comes from.
			return $status;
		}

		return ( $publish || $package['publish'] ) && in_array( $status, array( 'publish', 'private' ), true ) ? $status : 'draft';
	}

	/**
	 * Saves the old version of a page in the run's folder.
	 *
	 * @param array $page Page.
	 * @phpstan-param Page $page
	 *
	 * @return bool False when it can't be written.
	 */
	private function save_old( array $page ): bool {
		$dir = $this->deploy->store()->dir() . '/pages';

		// Base64, because old texts aren't always valid UTF-8, and every byte counts here.
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- The plugin's own file.
		$data = base64_encode(
			serialize(
				array(
					'page'  => $page,
					'dates' => UpdateSentry_Companion_Page_Writer::dates( $page['id'] ),
				)
			)
		);
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions

		return wp_mkdir_p( $dir ) && UpdateSentry_Recovery::write(
			$dir . '/' . $page['id'] . '.php',
			array(
				'title' => $page['post']['post_title'],
				'data'  => $data,
			)
		);
	}

	/**
	 * Takes the pages back, as far as the time allows: changed ones get their old version, new ones go to the trash.
	 * A page that somebody edited after the deploy stays as it is, unless it is in `$lose`.
	 *
	 * @param int[] $lose  Pages whose later edits may be lost.
	 * @param float $until Unix time to stop at.
	 *
	 * @return array{done: bool, steps: array<int, array>} What was done.
	 * @phpstan-return array{done: bool, steps: list<Step>}
	 */
	public function undo( array $lose, float $until ): array {
		UpdateSentry_Companion_Page_Thrive::hold_back();
		if ( isset( $this->state['pages'] ) && ! $this->state['pages']['done'] && '' === $this->state['pages']['error'] ) {
			// A request of a deploy that was given up may still arrive: it saves nothing any more.
			$this->fail( __( 'The deploy was taken back.', 'updatesentry-companion' ) );
		}
		$done  = true;
		$first = true;
		foreach ( $this->state['pages']['items'] ?? array() as $i => $item ) {
			$again = 'failed' === $item['back'] || ( 'kept' === $item['back'] && in_array( $item['live'], $lose, true ) );
			if ( '' !== $item['back'] && ! $again ) {
				continue;
			}
			if ( ! $first && microtime( true ) > $until ) {
				$done = false;
				break;
			}
			$first = false;
			try {
				list( $item['back'], $item['notes'] ) = $this->take_back( $item, in_array( $item['live'], $lose, true ) );
			} catch ( \Throwable $e ) {
				$item['back']  = 'failed';
				$item['notes'] = array( wp_strip_all_tags( $e->getMessage() ) );
			}
			$this->set_item( $i, $item );
		}

		$stay  = false;
		$steps = array();
		foreach ( $this->state['pages']['items'] ?? array() as $item ) {
			$stay = $stay || in_array( $item['back'], array( '', 'kept', 'failed' ), true );
			if ( '' !== $item['back'] ) {
				$steps[] = array(
					'what'   => 'page',
					'name'   => $item['title'],
					'result' => $item['back'],
					'detail' => implode( ' ', $item['notes'] ),
				);
			}
		}
		if ( $done ) {
			try {
				$this->refresh_conditions();
			} catch ( \RuntimeException $e ) {
				$steps[] = array(
					'what'   => 'page',
					'name'   => 'Elementor Pro',
					'result' => 'failed',
					'detail' => $e->getMessage(),
				);
			}
			$steps = array_merge( $steps, $this->undo_menus( $stay ) );
		}
		if ( ! $stay ) { // Else a page may still show the files.
			( new UpdateSentry_Companion_Page_Files( $this->deploy ) )->remove();
			$this->state = $this->deploy->state();
		}

		return array(
			'done'  => $done,
			'steps' => $steps,
		);
	}

	/**
	 * Deletes the menus of the deploy.
	 *
	 * @param bool $stay Whether a page or template stays, which may show them.
	 *
	 * @return array<int, array> What was done.
	 * @phpstan-return list<Step>
	 */
	private function undo_menus( bool $stay ): array {
		$steps = array();
		foreach ( $this->state['pages']['menus'] ?? array() as $i => $menu ) {
			if ( 0 === $menu['live'] && $menu['tries'] > 0 ) { // PHP stopped on the way. It wasn't there before the deploy.
				$term         = UpdateSentry_Companion_Page_Menus::find( $menu['slug'] );
				$menu['live'] = null === $term ? 0 : $term->term_id;
			}
			if ( 0 === $menu['live'] ) {
				continue;
			}
			if ( in_array( $menu['back'], array( '', 'kept', 'failed' ), true ) ) {
				try {
					list( $menu['back'], $menu['notes'] ) = $stay
						? array( 'kept', array( __( 'A page or template that may show it stays.', 'updatesentry-companion' ) ) )
						: UpdateSentry_Companion_Page_Menus::remove( $menu['live'], $menu['after'] );
				} catch ( \Throwable $e ) {
					$menu['back']  = 'failed';
					$menu['notes'] = array( wp_strip_all_tags( $e->getMessage() ) );
				}
				$this->set_menu( $i, $menu );
			}
			$steps[] = array(
				'what'   => 'menu',
				'name'   => $menu['name'],
				'result' => $menu['back'],
				'detail' => implode( ' ', $menu['notes'] ),
			);
		}

		return $steps;
	}

	/**
	 * Takes one page back.
	 *
	 * @param array $item Page.
	 * @param bool  $lose Whether later edits may be lost.
	 * @phpstan-param PageItem $item
	 *
	 * @return array{0: string, 1: string[]} Result and notes.
	 * @phpstan-return array{0: string, 1: list<string>}
	 *
	 * @throws \RuntimeException If the old version can't be read or written.
	 */
	private function take_back( array $item, bool $lose ): array {
		$id = $item['live'];
		if ( 0 === $id || ( ! $item['new'] && 0 === $item['tries'] ) ) { // Nothing was written yet.
			return array( 'already', array() );
		}
		$now = UpdateSentry_Companion_Pages::one( $id );
		if ( '' !== $item['after'] && ! $lose && null !== $now && 'trash' !== $now['post']['post_status'] && UpdateSentry_Companion_Pages::fingerprint( $now ) !== $item['after'] ) {
			return array( 'kept', array( __( 'It was edited after the deploy.', 'updatesentry-companion' ) ) );
		}

		if ( $item['new'] ) {
			if ( null === $now || 'trash' === $now['post']['post_status'] ) {
				return array( 'already', array() );
			}
			$gone = '' === $item['after'] ? wp_delete_post( $id, true ) : wp_trash_post( $id );
			if ( ! $gone ) {
				throw new \RuntimeException( esc_html__( 'It could not be moved to the trash.', 'updatesentry-companion' ) );
			}

			return array( 'removed', array() );
		}

		if ( null === $now ) {
			throw new \RuntimeException( esc_html__( 'It was deleted after the deploy.', 'updatesentry-companion' ) );
		}
		$saved = UpdateSentry_Recovery::read( $this->deploy->store()->dir() . '/pages/' . $id . '.php' );
		$old   = isset( $saved['data'] ) ? unserialize( (string) base64_decode( (string) $saved['data'], true ), array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The plugin's own file, no classes.
		if ( ! is_array( $old ) || ! isset( $old['page']['post'], $old['dates'] ) ) {
			throw new \RuntimeException( esc_html__( 'Its old version is not in the backup.', 'updatesentry-companion' ) );
		}
		$status = $now['post']['post_status'];
		if ( ! $lose && '' !== $item['after'] && 'trash' !== $status && $status !== $item['status'] ) { // Published, or taken offline, after the deploy.
			$old['page']['post']['post_status'] = $status;
			$old['dates']                       = array();
		}
		$notes = UpdateSentry_Companion_Page_Writer::write( $id, $old['page'] );
		UpdateSentry_Companion_Page_Writer::set_dates( $id, $old['dates'] );

		return array( 'restored', $notes );
	}
}
