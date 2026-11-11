<?php
/**
 * Plugin Name: KO – WooCommerce State Restrictions
 * Description: Allows sales only for approved states. Adds a Product-page state selector (with an "Other" option), saves the selection to the Woo session, hides cart/checkout actions when missing or disallowed, and supports Buy With Prime via a “Prime Eligible (Buy With Prime)” checkbox on variations (recommended) and simple products.
 * Version: 1.6.6.19
 * Author: KO
 * Author URI: mailto:6822858@kevinoneill.us
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class KO_WC_State_Restrictions {

	/**
	 * States you ship/sell to directly.
	 * Add more later (e.g. 'SC', 'GA', etc.)
	 */
	private $allowed_states  = [ 'AK', 'DE', 'MT', 'NH', 'NC', 'OR', 'VA' ];

	/**
	 * Sentinel for the “Other” dropdown choice.
	 * NOTE: This is not a real US state code.
	 */
	private $disallowed_code = 'XX';

	private $ajax_action     = 'ko_wc_set_customer_state';
	private $nonce_action    = 'ko_wc_state_nonce';

	/**
	 * Variation meta key for “Prime Eligible (Buy With Prime)”.
	 * Stored on the VARIATION post.
	 */
	private $prime_meta_key  = '_ko_bwp_prime_eligible';

	/**
	 * Product meta key for “Prime Eligible (Buy With Prime)” on SIMPLE products.
	 * Stored on the PRODUCT post.
	 */
	private $prime_product_meta_key = '_ko_bwp_prime_eligible_product';

	private function notice_html() {
		// bold + underlined links (inline styles = theme-proof)
		return 'Currently, we do not sell to your state directly from our website. To make a purchase, please visit our <a href="https://www.amazon.com/stores/page/E6A364B7-2794-487F-B335-AEE298D7A18B" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Amazon Store</a> or find a Charlie\'s Soap Retailer near you on our <a href="https://www.charliesoap.com/locations/" style="font-weight:700;text-decoration:underline;">Locations Page</a>.';
	}

	/**
	 * Product-page message shown when "Other" is selected AND the chosen variation is NOT Prime Eligible.
	
	private function other_state_non_prime_html() {
		return 'Website sales are currently only available to approved states. If you live in another state, please visit our <a href="https://www.amazon.com/stores/page/E6A364B7-2794-487F-B335-AEE298D7A18B" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Amazon Store</a> or find a Charlie\'s Soap Retailer near you on our <a href="https://www.charliesoap.com/locations/" style="font-weight:700;text-decoration:underline;">Locations Page</a>.';
	}

	/**
	 * Product-page message shown when the customer selects "Other" and the chosen
	 * variation is NOT Prime eligible.
	 */
	private function other_non_prime_html() {
		return 'Website sales are currently only available to specific states. If you live in another state, please visit our 
		
		<a href="https://www.amazon.com/stores/page/E6A364B7-2794-487F-B335-AEE298D7A18B" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Amazon Store</a>, <a href="https://www.grove.co/collections/brand-charlies-soap" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Grove Collaborative</a>, <a href="https://www.target.com/b/charlie-s-soap/-/N-fadkn" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Target</a>, <a href="https://www.walmart.com/brand/charliessoap/10006565" target="_blank" rel="noopener noreferrer" style="font-weight:700;text-decoration:underline;">Walmart Marketplace</a>, or find a Charlie\'s Soap Retailer near you on our <a href="https://www.charliesoap.com/locations/" style="font-weight:700;text-decoration:underline;">Locations Page</a>.';
	}

	/**
	 * Prefer shipping state if present, otherwise billing state.
	 */
	private function get_state() {
		$shipping = '';
		$billing  = '';

		if ( function_exists( 'WC' ) && WC()->customer ) {
			$shipping = strtoupper( (string) WC()->customer->get_shipping_state() );
			$billing  = strtoupper( (string) WC()->customer->get_billing_state() );
		}

		return $shipping ?: $billing;
	}

	private function is_state_allowed( $state ) {
		$state = strtoupper( trim( (string) $state ) );
		return in_array( $state, $this->allowed_states, true );
	}

	/**
	 * Manual unpaid-order payment pages use the checkout template/body class,
	 * but they do not behave like the normal cart/checkout state-selection flow.
	 */
	private function is_order_pay_page() {
		return ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) );
	}

	/**
	 * For notices: ONLY show when state is explicitly disallowed (XX) or a real known disallowed state.
	 * (Do NOT show notice when blank.)
	 */
	private function should_show_disallowed_notice() {
		$state = $this->get_state();

		if ( $state === $this->disallowed_code ) return true;

		return ( $state !== '' && ! $this->is_state_allowed( $state ) );
	}

	/**
	 * For gating actions: block if blank OR disallowed OR XX.
	 */
	private function should_block_actions() {
		$state = $this->get_state();

		if ( $state === '' ) return true;
		if ( $state === $this->disallowed_code ) return true;

		return ! $this->is_state_allowed( $state );
	}

	/**
	 * Get Prime-eligible variation IDs for a variable product.
	 * @return int[]
	 */
	private function get_prime_variation_ids_for_product( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) return [];

		$ids = [];
		foreach ( $product->get_children() as $variation_id ) {
			$flag = get_post_meta( $variation_id, $this->prime_meta_key, true );
			if ( $flag === 'yes' ) {
				$ids[] = (int) $variation_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	public function __construct() {

		// Limit US states dropdown to allowed states everywhere (billing/shipping/shipping calculator)
		add_filter( 'woocommerce_states', [ $this, 'limit_us_states_to_allowed' ], 99, 1 );

		// Product page: state selector UI
		// - Variable products: place AFTER the options table, so the user can pick a variation first.
		// - Simple products: place before the add-to-cart button (there is no variations table).
		add_action( 'woocommerce_after_variations_table', [ $this, 'render_product_state_selector_after_variations' ], 8 );
		add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'render_product_state_selector_simple' ], 8 );

		// Cart: hide proceed-to-checkout until state is selected AND allowed
		add_action( 'wp', [ $this, 'maybe_hide_proceed_to_checkout_button' ], 1 );

		// Checkout: hide payment gateways + place order until state is selected + allowed
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'filter_gateways_by_state' ], 99, 1 );
		add_filter( 'woocommerce_order_button_html', [ $this, 'maybe_hide_place_order_button' ], 99, 1 );

		// Backstop: block order submission when missing/disallowed
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'block_order_submission' ], 10, 2 );

		// Notices: ONLY when disallowed state is actually selected/known
		add_action( 'woocommerce_before_cart', [ $this, 'maybe_show_cart_notice' ], 5 );
		add_action( 'woocommerce_before_checkout_form', [ $this, 'maybe_show_checkout_notice' ], 5 );
		add_action( 'woocommerce_before_single_product', [ $this, 'maybe_show_product_notice' ], 5 );

		// AJAX: save selected state to Woo customer/session
		add_action( 'wp_ajax_' . $this->ajax_action, [ $this, 'ajax_set_state' ] );
		add_action( 'wp_ajax_nopriv_' . $this->ajax_action, [ $this, 'ajax_set_state' ] );

		// Variation admin UI: Prime-eligible checkbox
		add_action( 'woocommerce_product_after_variable_attributes', [ $this, 'render_prime_checkbox' ], 10, 3 );
		add_action( 'woocommerce_save_product_variation', [ $this, 'save_prime_checkbox' ], 10, 2 );

		// Simple product admin UI: Prime-eligible checkbox (product-level)
		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render_prime_product_checkbox' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_prime_product_checkbox' ] );

		// Frontend: styling + JS handlers
		add_action( 'wp_footer', [ $this, 'frontend_css_js' ], 50 );
	}

	public function limit_us_states_to_allowed( $states ) {
		if ( isset( $states['US'] ) && is_array( $states['US'] ) ) {
			$new = [];
			foreach ( $this->allowed_states as $code ) {
				$new[ $code ] = $states['US'][ $code ] ?? $code;
			}
			$states['US'] = $new;
		}
		return $states;
	}

	/**
	 * Variable products: render state selector AFTER variation options table.
	 * This keeps the selector visible even when the add-to-cart section is hidden via CSS.
	 */
	public function render_product_state_selector_after_variations() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) return;
		global $product;
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) return;
		if ( ! $product->is_type( 'variable' ) ) return;
		$this->render_product_state_selector();
	}

	/**
	 * Simple products (and other non-variable types): render before add-to-cart button.
	 */
	public function render_product_state_selector_simple() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) return;
		global $product;
		if ( $product && is_a( $product, 'WC_Product' ) && $product->is_type( 'variable' ) ) return;
		$this->render_product_state_selector();
	}

	/**
	 * Product page selector: (options first, then state)
	 */
	public function render_product_state_selector() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) return;

		$current = $this->get_state();
		?>
		<div class="ko-wc-state-selector ko-wc-state-selector--collapsed" style="margin: 1px 0 12px">

			<label for="ko_wc_state_select" class="ko-wc-state-selector-label">
				Select your state to see purchase options:
			</label>

			<select id="ko_wc_state_select" class="select" style="max-width: 360px;">
				<option value="">— Select State —</option>
				<?php foreach ( $this->allowed_states as $code ) : ?>
					<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current, $code ); ?>>
						<?php echo esc_html( WC()->countries->states['US'][ $code ] ?? $code ); ?>
					</option>
				<?php endforeach; ?>
				<option value="<?php echo esc_attr( $this->disallowed_code ); ?>" <?php selected( $current, $this->disallowed_code ); ?>>Other</option>
			</select>

		</div>
		<?php
	}

	public function maybe_hide_proceed_to_checkout_button() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) return;

		if ( $this->should_block_actions() ) {
			remove_action( 'woocommerce_proceed_to_checkout', 'woocommerce_button_proceed_to_checkout', 20 );
		}
	}

	public function filter_gateways_by_state( $gateways ) {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) return $gateways;
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) return $gateways;
		if ( $this->is_order_pay_page() ) return $gateways;

		if ( $this->should_block_actions() ) {
			return [];
		}
		return $gateways;
	}

	public function maybe_hide_place_order_button( $button_html ) {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) return $button_html;
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) return $button_html;
		if ( $this->is_order_pay_page() ) return $button_html;

		if ( $this->should_block_actions() ) {
			return '';
		}
		return $button_html;
	}

	public function block_order_submission( $data, $errors ) {
		if ( $this->is_order_pay_page() ) return;

		$state = '';
		if ( ! empty( $data['shipping_state'] ) ) {
			$state = strtoupper( (string) $data['shipping_state'] );
		} elseif ( ! empty( $data['billing_state'] ) ) {
			$state = strtoupper( (string) $data['billing_state'] );
		}

		// Require allowed state
		if ( $state === '' || $state === $this->disallowed_code || ! $this->is_state_allowed( $state ) ) {
			$errors->add( 'state_restricted', wp_kses_post( $this->notice_html() ) );
		}
	}

	public function maybe_show_cart_notice() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) return;

		if ( $this->should_show_disallowed_notice() ) {
			wc_print_notice( wp_kses_post( $this->notice_html() ), 'error' );
		}
	}

	public function maybe_show_checkout_notice() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) return;
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) return;
		if ( $this->is_order_pay_page() ) return;

		if ( $this->should_show_disallowed_notice() ) {
			wc_print_notice( wp_kses_post( $this->notice_html() ), 'error' );
		}
	}

	public function maybe_show_product_notice() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) return;

		if ( $this->should_show_disallowed_notice() ) {
			wc_print_notice( wp_kses_post( $this->notice_html() ), 'error' );
		}
	}

	public function ajax_set_state() {
		$nonce = isset($_POST['nonce']) ? sanitize_text_field( wp_unslash($_POST['nonce']) ) : '';
		if ( ! wp_verify_nonce( $nonce, $this->nonce_action ) ) {
			wp_send_json_error([ 'message' => 'Bad nonce' ], 403);
		}

		$state = isset($_POST['state']) ? strtoupper( sanitize_text_field( wp_unslash($_POST['state']) ) ) : '';

		// Allow: blank, allowed states, or XX
		$allowed = array_merge( [ '' ], $this->allowed_states, [ $this->disallowed_code ] );
		if ( ! in_array( $state, $allowed, true ) ) {
			wp_send_json_error([ 'message' => 'Bad state' ], 400);
		}

		if ( function_exists('WC') && WC()->customer ) {
			WC()->customer->set_billing_state( $state );
			WC()->customer->set_shipping_state( $state );
			WC()->customer->save();
		}

		wp_send_json_success([ 'state' => $state ]);
	}

	/**
	 * Admin UI: checkbox per variation.
	 */
	public function render_prime_checkbox( $loop, $variation_data, $variation ) {
		$value = get_post_meta( $variation->ID, $this->prime_meta_key, true );
		?>
		<p class="form-row form-row-full">
			<label>
				<input type="checkbox"
					name="ko_bwp_prime_eligible[<?php echo esc_attr( $variation->ID ); ?>]"
					value="yes"
					<?php checked( $value, 'yes' ); ?>
				/>
				<?php echo esc_html__( 'Prime Eligible (Buy With Prime)', 'ko-wc-state-restrictions' ); ?>
			</label>
		</p>
		<?php
	}

	public function save_prime_checkbox( $variation_id, $i ) {
		$key = 'ko_bwp_prime_eligible';
		$posted = isset( $_POST[ $key ][ $variation_id ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ][ $variation_id ] ) ) : '';
		if ( $posted === 'yes' ) {
			update_post_meta( $variation_id, $this->prime_meta_key, 'yes' );
		} else {
			delete_post_meta( $variation_id, $this->prime_meta_key );
		}
	}

	/**
	 * Simple product admin field: Prime Eligible (Buy With Prime)
	 */
	public function render_prime_product_checkbox() {
		if ( ! function_exists( 'woocommerce_wp_checkbox' ) ) return;

		woocommerce_wp_checkbox([
			'id'            => 'ko_bwp_prime_eligible_product',
			'label'         => __( 'Prime Eligible (Buy With Prime)', 'ko-wc-state-restrictions' ),
			'description'   => __( 'If checked, this SIMPLE product is eligible for Buy With Prime when the customer selects “Other”.', 'ko-wc-state-restrictions' ),
			'desc_tip'      => true,
			'value'         => get_post_meta( get_the_ID(), $this->prime_product_meta_key, true ) === 'yes' ? 'yes' : 'no',
			'wrapper_class' => 'show_if_simple',
		]);
	}

	/**
	 * Persist the simple-product Prime Eligible checkbox.
	 */
	public function save_prime_product_checkbox( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) return;

		// Only keep this meta for SIMPLE products.
		if ( ! $product->is_type( 'simple' ) ) {
			delete_post_meta( $product->get_id(), $this->prime_product_meta_key );
			return;
		}

		$posted = isset( $_POST['ko_bwp_prime_eligible_product'] ) ? sanitize_text_field( wp_unslash( $_POST['ko_bwp_prime_eligible_product'] ) ) : 'no';
		if ( $posted === 'yes' ) {
			update_post_meta( $product->get_id(), $this->prime_product_meta_key, 'yes' );
		} else {
			delete_post_meta( $product->get_id(), $this->prime_product_meta_key );
		}
	}

	public function frontend_css_js() {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) return;

		$is_cart     = function_exists('is_cart') ? is_cart() : false;
		$is_checkout = function_exists('is_checkout') ? is_checkout() : false;
		$is_product  = function_exists('is_product') ? is_product() : false;

		if ( ! ( $is_cart || $is_checkout || $is_product ) ) return;

		$nonce = wp_create_nonce( $this->nonce_action );
		$ajax  = admin_url( 'admin-ajax.php' );

		$product_id = 0;
		$prime_variation_ids = [];
		$prime_simple = false;
		if ( $is_product ) {
			global $product;
			if ( $product && is_a( $product, 'WC_Product' ) ) {
				$product_id = (int) $product->get_id();
				$prime_variation_ids = $this->get_prime_variation_ids_for_product( $product_id );
				if ( $product->is_type( 'simple' ) ) {
					$prime_simple = ( get_post_meta( $product_id, $this->prime_product_meta_key, true ) === 'yes' );
				}
			}
		}
		?>
<style>
/* Constrain notice width */
.woocommerce-error{
	max-width: 80vw;
	margin-left: auto;
	margin-right: auto;
}

/* Red notice background + readable links */
.woocommerce-error{
	background: #c62828 !important;
	border-left-color: #8e0000 !important;
	color: #fff !important;
}
.woocommerce-error a{
	color: #fff !important;
	font-weight: 700 !important;
	text-decoration: underline !important;
}

.ko-wc-state-selector-help{
	display: block;
	font-weight: 600;
	margin: 0 0 6px;
	font-size: 14px;
	line-height: normal;
}

.ko-wc-state-selector-label{
	line-height: 1.7em;
	-webkit-font-smoothing: antialiased;
	color: #333333;
	font-family: 'Montserrat',Helvetica,Arial,Lucida,sans-serif;
	word-wrap: break-word;
	text-align: left;
	font-weight: inherit !important;
	display: block;
	margin: 6px 0 6px;
	font-size: 12px;
}

/* Match Woo variation dropdown style */
.ko-wc-state-selector select{
	-webkit-appearance: none;
	appearance: none;
	width: 100%;
	max-width: 360px;
	min-width: 75%;
	background-color: #ececec;
	background-image: url("data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0ibm9uZSIgc3Ryb2tlPSIjNjY2IiBzdHJva2Utd2lkdGg9IjIiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCI+PHBvbHlsaW5lIHBvaW50cz0iNiA5IDEyIDE1IDE4IDkiIC8+PC9zdmc+");
	background-repeat: no-repeat;
	background-position: calc(100% - 12px) 50%;
	background-size: 16px;
	border: none;
	border-radius: 3px;
	font-family: 'Open Sans', Arial, sans-serif;
	font-size: 20px !important;
	font-weight: bold !important;
	color: #666 !important;
	padding: 8px 40px 8px 12px !important;
	box-sizing: border-box;
	cursor: pointer;
	margin-bottom: 5px;
}

/* When state is missing/disallowed, hide checkout payment section */
body.ko-wc-state-blocked .woocommerce-checkout-payment,
body.ko-wc-state-blocked #payment,
body.ko-wc-state-blocked .place-order{
	display: none !important;
}

/* Safety fallback: never hide manual unpaid-order payment screens. */
body.woocommerce-order-pay.ko-wc-state-blocked #payment,
body.woocommerce-order-pay.ko-wc-state-blocked .woocommerce-checkout-payment,
body.woocommerce-order-pay.ko-wc-state-blocked .place-order{
	display: block !important;
}

/* When missing/disallowed, hide cart checkout area (Stripe express lives here too) */
body.ko-wc-state-blocked .wc-proceed-to-checkout{
	display: none !important;
}

/* Product pages: when state missing/disallowed, hide ONLY add-to-cart actions (not the variation selectors) */
body.ko-wc-state-blocked.single-product .single_add_to_cart_button,
body.ko-wc-state-blocked.single-product .woocommerce-variation-add-to-cart,
body.ko-wc-state-blocked.single-product form.cart .quantity{
	display: none !important;
}

/* When "Other" is selected AND the chosen variation is Prime-eligible, we only want BWP.
   Hide subscription widget UI (WCS/ATT) that can appear under the variation area. */
body.ko-wc-other-prime.single-product .wcsatt-options-wrapper,
body.ko-wc-other-prime.single-product .wcsatt-options-wrapper *{
	display: none !important;
}

/* "Other" state: force BWP-only view (hide ATC, but allow BWP if selected variation is Prime) */
body.ko-wc-state-other.single-product .single_add_to_cart_button,
body.ko-wc-state-other.single-product .woocommerce-variation-add-to-cart,
body.ko-wc-state-other.single-product form.cart .quantity{
	display: none !important;
}
	
/***** Hide Stripe Express Checkout When State Is Restricted *****/

/***** Product Page Express Payment Buttons *****/
body.ko-wc-state-other.single-product .wc-stripe-express-checkout-element,
body.ko-wc-state-blocked.single-product .wc-stripe-express-checkout-element,
body.ko-wc-state-other.single-product #wc-stripe-express-checkout-element,
body.ko-wc-state-blocked.single-product #wc-stripe-express-checkout-element {
	display: none !important;
}

/***** END Hide Stripe Express Checkout When State Is Restricted *****/	

/* Hide Buy With Prime by default; JS will reveal when eligible variation is selected */
.BWP-ko{
	display: none;
}
body.ko-wc-bwp-show .BWP-ko{
	display: block !important;
}
/* Hide subscription purchase options until state is selected (and always hide when blocked) */
body.ko-wc-state-missing .wcsatt-options-wrapper,
body.ko-wc-state-blocked .wcsatt-options-wrapper,
body.ko-wc-other-prime .wcsatt-options-wrapper{
	display: none !important;
}

/* Product pages: state selector UX
   - Keep in DOM but collapsed until a variation is selected
   - Tiny fade/slide when it appears */
body.single-product .ko-wc-state-selector{
	max-height: 400px;
	opacity: 1;
	transform: translateY(0);
	overflow: hidden;
	transition: max-height 180ms ease, opacity 180ms ease, transform 180ms ease;
}
body.single-product.ko-wc-variation-missing .ko-wc-state-selector{
	max-height: 0;
	opacity: 0;
	transform: translateY(-6px);
	pointer-events: none;
	margin: 0 !important;
}
</style>

<script>
(function($){
	const ajaxUrl   = <?php echo wp_json_encode( $ajax ); ?>;
	const nonce     = <?php echo wp_json_encode( $nonce ); ?>;
	const DISALLOWED= <?php echo wp_json_encode( $this->disallowed_code ); ?>;
	const ALLOWED   = <?php echo wp_json_encode( array_values( $this->allowed_states ) ); ?>;
	const PRIME_IDS = <?php echo wp_json_encode( array_values( $prime_variation_ids ) ); ?>;
		const PRIME_SIMPLE = <?php echo wp_json_encode( (bool) $prime_simple ); ?>;
	const OTHER_NON_PRIME_HTML = <?php echo wp_json_encode( $this->other_non_prime_html() ); ?>;
	const STORAGE_KEY = 'ko_wc_state';

	function saveState(state) {
		return $.post(ajaxUrl, {
			action: <?php echo wp_json_encode( $this->ajax_action ); ?>,
			nonce: nonce,
			state: state
		});
	}

	function stateFromSelector(){
		const $sel = $('#ko_wc_state_select');
		return $sel.length ? ($sel.val() || '') : '';
	}

	function wooState() {
		// Cart shipping calculator uses #calc_shipping_state
		return (
			$('#calc_shipping_state').val() ||
			$('#shipping_state').val() ||
			$('#billing_state').val() ||
			''
		).toString();
	}

	function normalizeState(s) {
		return (s || '').toString().trim().toUpperCase();
	}

	function isAllowedState(state){
		state = normalizeState(state);
		if (!state) return false;
		if (state === DISALLOWED) return false;
		return (ALLOWED.indexOf(state) !== -1);
	}

	function getSelectedVariationId(){
		const $vid = $('form.variations_form input.variation_id');
		const v = $vid.length ? parseInt($vid.val() || '0', 10) : 0;
		return isNaN(v) ? 0 : v;
	}

	function resetForVariationChange(){
		// Shoppers can confuse the UI by cycling variations after choosing a state.
		// Reset state selection + related classes whenever variation choices change.
		if (! $('body').hasClass('single-product')) return;

		const $sel = $('#ko_wc_state_select');
		if ($sel.length) {
			$sel.val('');
		}

		try { localStorage.removeItem(STORAGE_KEY); } catch(e) {}

		// Clear state in Woo session/customer so server-side gating stays consistent.
		setBodyClasses();
		saveState('').always(function(){
			setBodyClasses();
		});
	}

	function isPrimeVariation(variationId){
		if (!variationId) return false;
		return (PRIME_IDS.indexOf(variationId) !== -1);
	}

	function enforceOtherNonPrimeMessage(state, isPrime){
		// Only applies on variable product pages, after a variation has been chosen.
		if (! $('body').hasClass('single-product')) return;
		state = normalizeState(state);

		const $sv = $('.woocommerce-variation.single_variation');
		if (! $sv.length) return;

		// Save original HTML once so we can restore it.
		if (typeof $sv.data('koOriginalHtml') === 'undefined') {
			$sv.data('koOriginalHtml', $sv.html());
		}

		const shouldReplace = (state === DISALLOWED && !isPrime);
		if (shouldReplace) {
			$sv.html(OTHER_NON_PRIME_HTML).show();
			$sv.data('koReplaced', true);
		} else if ($sv.data('koReplaced')) {
			$sv.html($sv.data('koOriginalHtml') || '').show();
			$sv.data('koReplaced', false);
		}
	}

	function setBodyClasses(){
		const $body      = $('body');
		const isProduct  = $body.hasClass('single-product');
		const isCart     = $body.hasClass('woocommerce-cart');
		const isCheckout = $body.hasClass('woocommerce-checkout');
		const isOrderPay = $body.hasClass('woocommerce-order-pay');

		// Do not state-gate manual unpaid-order payment pages.
		// These pages use the checkout template/body class, but they do not
		// behave like the normal cart/checkout state-selection flow.
		if (isOrderPay) {
			$body.removeClass('ko-wc-state-blocked ko-wc-state-other');
			return;
		}

		// CART/CHECKOUT rely on Woo native fields
		if (isCart || isCheckout){
			const s = normalizeState(wooState());
			const blocked = !isAllowedState(s);
			$body.toggleClass('ko-wc-state-blocked', blocked);
			$body.toggleClass('ko-wc-state-other', s === DISALLOWED);
			// BWP isn't controlled here
		}

		// PRODUCT relies on custom selector
		if (isProduct){
			const s = normalizeState(stateFromSelector());
			const vid = getSelectedVariationId();

			// Variable products: prime eligibility is per-variation.
			// Simple products: prime eligibility is stored on the product.
			const hasVariationsForm = $('form.variations_form').length > 0;
			const prime = hasVariationsForm ? isPrimeVariation(vid) : !!PRIME_SIMPLE;

				// Variable products: hide state selector until an option (variation) is selected.
				// WooCommerce sometimes updates the hidden .variation_id *after* the found_variation event,
				// so we also re-check on a zero-timeout below.
				if (hasVariationsForm) {
					$('body').toggleClass('ko-wc-variation-missing', !vid);
						$('.ko-wc-state-selector').toggleClass('ko-wc-state-selector--collapsed', !vid);
				} else {
					$('body').removeClass('ko-wc-variation-missing');
						$('.ko-wc-state-selector').removeClass('ko-wc-state-selector--collapsed');
				}

			const blocked = !isAllowedState(s);
			$('body').toggleClass('ko-wc-state-blocked', blocked && s !== DISALLOWED);
			$('body').toggleClass('ko-wc-state-other', s === DISALLOWED);
			$('body').toggleClass('ko-wc-other-prime', (s === DISALLOWED && !!prime));

				// BWP only when a state is selected (allowed OR Other) AND selected variation is Prime
			const showBwp = (s !== '' && !!prime);
			$('body').toggleClass('ko-wc-bwp-show', showBwp);

			// If "Other" is selected and the chosen variation is NOT Prime-eligible, replace
			// the variation output area with a helpful message (no forcing resets).
			enforceOtherNonPrimeMessage(s, prime);
		}
	}

	// Back-compat: older revisions referenced setClasses().
	function setClasses(){
		return setBodyClasses();
	}

	// State selector change: save state + NO reload
	$(document).on('change', '#ko_wc_state_select', function(){
		const state = $(this).val() || '';
		try { localStorage.setItem(STORAGE_KEY, state); } catch(e) {}

		saveState(state).always(function(){
			setBodyClasses();
		});
	});

	// Cart/Checkout native state changes: save to session so server-side notices/blocks are consistent
	$(document).on('change', '#calc_shipping_state, #shipping_state, #billing_state', function(){
		const state = wooState() || '';
		saveState(state).always(function(){
			if ($('body').hasClass('woocommerce-checkout')) {
				$(document.body).trigger('update_checkout');
			}
			if ($('body').hasClass('woocommerce-cart')) {
				$(document.body).trigger('wc_fragment_refresh');
				$(document.body).trigger('updated_cart_totals');
			}
			setBodyClasses();
		});
	});

		// Variation changes (product page)
		$(document).on('woocommerce_variation_has_changed', 'form.variations_form', function(){
			resetForVariationChange();
		});
		$(document).on('found_variation', 'form.variations_form', function(){
			// Let Woo write the hidden variation_id input before we read it.
			setTimeout(setBodyClasses, 0);
		});
		$(document).on('reset_data', 'form.variations_form', function(){
			resetForVariationChange();
		});

	$(document.body).on('updated_checkout updated_cart_totals wc_fragments_refreshed', function(){
		setBodyClasses();
	});

	$(document).ready(function(){
		// Restore state selector from localStorage in cached scenarios
		if ($('body').hasClass('single-product')) {
				// Variable products: hide state selector until a variation is selected
				var $vf = $('form.variations_form');
				if ($vf.length) {
					var vid = ($vf.find('input.variation_id').val() || '').toString();
					var hasVar = (vid && vid !== '0');
					$('body').toggleClass('ko-wc-variation-missing', !hasVar);
				} else {
					$('body').removeClass('ko-wc-variation-missing');
						$('.ko-wc-state-selector').removeClass('ko-wc-state-selector--collapsed');
				}

			const $sel = $('#ko_wc_state_select');
			if ($sel.length) {
				const cur = $sel.val() || '';
				if (!cur) {
					let stored = '';
					try { stored = localStorage.getItem(STORAGE_KEY) || ''; } catch(e) {}
					if (stored) {
						$sel.val(stored);
						saveState(stored).always(function(){
							setBodyClasses();
						});
					}
				}
			}
		}
		setBodyClasses();
	});

})(jQuery);
</script>
		<?php
	}
}

new KO_WC_State_Restrictions();
