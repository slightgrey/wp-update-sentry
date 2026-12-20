<?php
/**
 * Takes no orders while updates are being installed, if the app asked for it.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pauses WooCommerce's checkout: a store notice on every page, and an error for whoever places an
 * order. Payment plugins with their own checkout buttons may still take one.
 */
class UpdateSentry_Companion_Checkout_Pause {

	/**
	 * Hooks into WooCommerce when the running deploy wants the checkout closed.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! self::is_paused() ) {
			return;
		}

		add_filter( 'pre_option_woocommerce_demo_store', array( $this, 'show_notice' ) );
		add_filter( 'pre_option_woocommerce_demo_store_notice', array( $this, 'message' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'refuse_order' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_block_order' ), 10, 3 );
	}

	/**
	 * Tells whether the checkout is closed now.
	 *
	 * @return bool True while a deploy wants it.
	 */
	private static function is_paused(): bool {
		if ( ! is_file( UpdateSentry_Companion_Deploy::root() . '/deploy.php' ) ) {
			return false;
		}
		$marker = UpdateSentry_Companion_Deploy::marker();

		return null !== $marker && $marker['pause_checkout'] && time() <= $marker['expires'];
	}

	/**
	 * Filter for the option that shows the store notice.
	 *
	 * @return string `yes`.
	 */
	public function show_notice(): string {
		return 'yes';
	}

	/**
	 * Returns what customers read. Also the filter for the text of the store notice.
	 *
	 * @return string Message.
	 */
	public function message(): string {
		return __( 'We are updating the shop. Orders are possible again in a few minutes; your cart is kept.', 'updatesentry-companion' );
	}

	/**
	 * Stops an order from the classic checkout.
	 *
	 * @return void
	 */
	public function refuse_order(): void {
		wc_add_notice( $this->message(), 'error' ); // @phpstan-ignore function.notFound
	}

	/**
	 * Stops an order from the checkout block.
	 *
	 * @param mixed                $response Answer so far.
	 * @param array<string, mixed> $handler  Route handler.
	 * @param WP_REST_Request      $request  Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed Error for an order, else the answer so far.
	 */
	public function refuse_block_order( $response, $handler, $request ) {
		if ( 'GET' === $request->get_method() || 1 !== preg_match( '#^/wc/store(?:/v\d+)?/checkout#', $request->get_route() ) ) {
			return $response;
		}

		return new WP_Error( 'updatesentry_checkout_paused', $this->message(), array( 'status' => 503 ) );
	}
}
