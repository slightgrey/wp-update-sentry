<?php
/**
 * Links that show the drafts of a deploy to people without a login.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * A deploy's drafts share one secret, of which the site keeps only the hash. It opens these drafts and nothing else, only
 * to look at, until it expires.
 *
 * @phpstan-type PreviewSet array{hash: string, expires: int, ids: list<int>}
 */
class UpdateSentry_Companion_Previews {

	/**
	 * Option holding the sets by run id.
	 */
	public const OPTION = 'updatesentry_companion_previews';

	/**
	 * Query parameter with the secret.
	 */
	public const PARAM = 'us_preview';

	/**
	 * Lifetime of the links in seconds.
	 */
	public const TTL = 14 * DAY_IN_SECONDS;

	/**
	 * Statuses of pages that can be shown.
	 */
	private const STATUSES = array( 'draft', 'pending' );

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Page that this request shows, 0 for none.
	 *
	 * @var int
	 */
	private int $shown = 0;

	/**
	 * Secret of this request.
	 *
	 * @var string
	 */
	private string $secret = '';

	/**
	 * Numbers of the drafts that this request's secret opens.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Paths that these drafts will have once they are published => their numbers.
	 *
	 * @var array<string, int>
	 */
	private array $paths = array();

	/**
	 * Sets up the links.
	 *
	 * @param UpdateSentry_Companion_Audit_Log $audit Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Audit_Log $audit ) {
		$this->audit = $audit;
	}

	/**
	 * Returns the sets that still work.
	 *
	 * @return array Sets by run id.
	 * @phpstan-return array<string, PreviewSet>
	 */
	public static function active(): array {
		$sets = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $run => $set ) {
			if ( is_array( $set ) && isset( $set['hash'], $set['expires'], $set['ids'] ) && (int) $set['expires'] > time() ) {
				$sets[ (string) $run ] = array(
					'hash'    => (string) $set['hash'],
					'expires' => (int) $set['expires'],
					'ids'     => array_map( 'intval', array_values( (array) $set['ids'] ) ),
				);
			}
		}

		return $sets;
	}

	/**
	 * Makes the links of a deploy. Those it had before stop.
	 *
	 * @param string $run Run id.
	 * @param int[]  $ids Pages. Those that aren't drafts are left out.
	 *
	 * @return array|WP_Error Secret with the pages it opens, or why there is none.
	 * @phpstan-return array{secret: string, param: string, expires: int, pages: list<int>}|WP_Error
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	public function make( string $run, array $ids ) {
		$ids = self::showable( $ids );
		if ( array() === $ids ) {
			return new WP_Error( 'updatesentry_no_drafts', __( 'None of these pages is a draft any more.', 'updatesentry-companion' ), array( 'status' => 409 ) );
		}

		$secret       = bin2hex( random_bytes( 20 ) );
		$expires      = time() + self::TTL;
		$sets         = self::active();
		$sets[ $run ] = array(
			'hash'    => hash( 'sha256', $secret ),
			'expires' => $expires,
			'ids'     => $ids,
		);
		update_option( self::OPTION, $sets, false );
		$this->audit->log( 'previews_made', array( 'pages' => count( $ids ) ) );

		return array(
			'secret'  => $secret,
			'param'   => self::PARAM,
			'expires' => $expires,
			'pages'   => $ids,
		);
	}

	/**
	 * Ends the links of a deploy, or all of them.
	 *
	 * @param string $run Run id, empty for all.
	 *
	 * @return void
	 */
	public function end( string $run = '' ): void {
		$sets = self::active();
		$left = '' === $run ? array() : array_diff_key( $sets, array( $run => true ) );
		if ( array() === $left ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $left, false );
		}
		if ( count( $left ) < count( $sets ) ) {
			$this->audit->log( 'previews_ended' );
		}
	}

	/**
	 * Ends all links when the app loses its access: it couldn't end them any more.
	 *
	 * @return void
	 */
	public function end_all(): void {
		$this->end();
	}

	/**
	 * Tells whether a page can be shown.
	 *
	 * @param int $id Page.
	 *
	 * @return bool True for a draft of a page or post without a password.
	 */
	private static function can_show( int $id ): bool {
		$post = get_post( $id );

		return $id > 0 && $post instanceof WP_Post && in_array( $post->post_type, array( 'page', 'post' ), true ) && in_array( $post->post_status, self::STATUSES, true ) && '' === $post->post_password;
	}

	/**
	 * Picks the pages that can be shown.
	 *
	 * @param int[] $ids Pages.
	 *
	 * @return int[] Pages.
	 * @phpstan-return list<int>
	 */
	private static function showable( array $ids ): array {
		return array_values(
			array_filter(
				array_unique( $ids ),
				static function ( int $id ): bool {
					return self::can_show( $id );
				}
			)
		);
	}

	/**
	 * Looks whether the request is for a draft with its secret. If not, WordPress answers as if there was no secret: a draft
	 * is then a page that doesn't exist.
	 *
	 * @param WP $wp WordPress's request.
	 *
	 * @return void
	 */
	public function look( WP $wp ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; the secret is the proof.
		$secret = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$id     = (int) ( $wp->query_vars['page_id'] ?? $wp->query_vars['p'] ?? 0 );
		if ( '' === $secret || $id <= 0 || ! in_array( $method, array( 'get', 'head' ), true ) || isset( $wp->query_vars['feed'] ) || isset( $wp->query_vars['rest_route'] ) ) {
			return;
		}

		$hash = hash( 'sha256', $secret );
		foreach ( self::active() as $set ) {
			if ( ! hash_equals( $set['hash'], $hash ) || ! in_array( $id, $set['ids'], true ) ) {
				continue;
			}
			if ( 'publish' === get_post_status( $id ) ) {
				nocache_headers();
				wp_safe_redirect( (string) get_permalink( $id ) );
				exit;
			}
			if ( self::can_show( $id ) ) {
				$this->shown  = $id;
				$this->secret = $secret;
				$this->ids    = self::showable( $set['ids'] );
				$this->prepare();
			}
			return;
		}
	}

	/**
	 * Gets the request ready to show the draft.
	 *
	 * @return void
	 */
	private function prepare(): void {
		// Caching plugins look at these.
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		defined( 'DONOTCACHEOBJECT' ) || define( 'DONOTCACHEOBJECT', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

		add_filter( 'the_posts', array( $this, 'show' ), PHP_INT_MAX, 2 );
		add_filter( 'comments_open', '__return_false' );
		add_filter( 'pings_open', '__return_false' );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_action( 'template_redirect', array( $this, 'start' ), -PHP_INT_MAX );
		add_action( 'wp_head', array( $this, 'stop_forms' ), -PHP_INT_MAX );
	}

	/**
	 * Gives the main query the draft that WordPress just took out. Its status stays the real one, so nothing that keeps the
	 * page for later, such as an object cache, sees it as published.
	 *
	 * @param WP_Post[] $posts Posts.
	 * @param WP_Query  $query Query.
	 *
	 * @return WP_Post[] Posts.
	 */
	public function show( $posts, $query ) {
		$is_it = $query->is_main_query() && ( (int) $query->get( 'page_id' ) === $this->shown || (int) $query->get( 'p' ) === $this->shown );
		$post  = $is_it && array() === (array) $posts ? get_post( $this->shown ) : null;

		return $post instanceof WP_Post ? array( $post ) : $posts;
	}

	/**
	 * Sends the headers, and starts to change links between the drafts.
	 *
	 * @return void
	 */
	public function start(): void {
		do_action( 'litespeed_control_set_nocache', 'private preview' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own.
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
			// Other sites don't get the secret. They get this site's name, because some videos don't play without it.
			header( 'Referrer-Policy: strict-origin' );
		}

		foreach ( $this->ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post && '' !== $post->post_name ) {
				$sample         = clone $post;
				$sample->filter = 'sample';
				$path           = self::path( (string) get_permalink( $sample ) );
				if ( '' !== $path ) {
					$this->paths[ $path ] = $id;
				}
			}
		}
		ob_start( array( $this, 'change_links' ) );
	}

	/**
	 * Adds the secret to links to the drafts of the deploy. The finished page is changed, not WordPress's addresses, so the
	 * secret gets into nothing that is kept.
	 *
	 * @param string $html Page.
	 *
	 * @return string Page.
	 */
	public function change_links( string $html ): string {
		$done = preg_replace_callback(
			'/(<a(?:rea)?\s(?:[^>]*?\s)?href=)(["\'])(.*?)\2/is',
			function ( array $m ): string {
				$url = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$id  = $this->draft_at( $url );
				if ( 0 === $id ) {
					return $m[0];
				}

				return $m[1] . $m[2] . esc_url( $this->address( $id ) . (string) strstr( $url, '#' ) ) . $m[2];
			},
			$html
		);

		return $done ?? $html;
	}

	/**
	 * Returns the link to a draft.
	 *
	 * @param int $id Page.
	 *
	 * @return string Address.
	 */
	private function address( int $id ): string {
		return add_query_arg(
			array(
				( 'page' === get_post_type( $id ) ? 'page_id' : 'p' ) => $id,
				self::PARAM => $this->secret,
			),
			home_url( '/' )
		);
	}

	/**
	 * Finds the draft that an address is for.
	 *
	 * @param string $url Address.
	 *
	 * @return int Number, 0 when it is something else.
	 */
	private function draft_at( string $url ): int {
		$url  = trim( $url );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) ? strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) : ! in_array( substr( $url, 0, 1 ), array( '/', '?' ), true ) ) {
			return 0; // Another site, or such as # and mailto:.
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$raw = $query['page_id'] ?? $query['p'] ?? 0;
		$id  = is_scalar( $raw ) ? (int) $raw : 0;
		if ( $id > 0 ) {
			return in_array( $id, $this->ids, true ) ? $id : 0;
		}

		return $this->paths[ self::path( $url ) ] ?? 0;
	}

	/**
	 * Returns the path of an address, to compare it.
	 *
	 * @param string $url Address.
	 *
	 * @return string Path without slashes around it.
	 */
	private static function path( string $url ): string {
		return strtolower( trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' ) );
	}

	/**
	 * Prints the script that keeps forms from being sent: they would send real emails. Searching still works.
	 *
	 * @return void
	 */
	public function stop_forms(): void {
		wp_print_inline_script_tag(
			'document.addEventListener("submit",function(e){if((e.target.getAttribute("method")||"get").toLowerCase()==="get"&&!e.target.matches(".elementor-form"))return;e.preventDefault();e.stopImmediatePropagation();alert('
			. wp_json_encode( __( 'This is a preview: forms aren\'t sent.', 'updatesentry-companion' ), JSON_HEX_TAG | JSON_HEX_AMP )
			. ');},true);'
		);
	}
}
