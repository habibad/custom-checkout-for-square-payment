<?php
/**
 * CCO_API
 *
 * Registers custom REST endpoints under /wp-json/cco/v1/
 *
 * Endpoints:
 *   GET  /wp-json/cco/v1/cart-summary   — fetch cart data
 *   GET  /wp-json/cco/v1/states         — country → state list
 *   POST /wp-json/cco/v1/apply-coupon   — apply coupon
 *   POST /wp-json/cco/v1/remove-coupon  — remove coupon
 *   POST /wp-json/cco/v1/place-order    — (deprecated stub, use AJAX)
 *
 * AJAX:
 *   wp_ajax[_nopriv]_cco_place_order    — primary order creation + payment
 */

defined( 'ABSPATH' ) || exit;

class CCO_API {

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_action( 'wp_ajax_cco_place_order',        [ __CLASS__, 'ajax_place_order' ] );
        add_action( 'wp_ajax_nopriv_cco_place_order', [ __CLASS__, 'ajax_place_order' ] );

        // Flat 10 % GST fee added to cart.
        add_action( 'woocommerce_cart_calculate_fees', [ __CLASS__, 'add_static_tax_fee' ] );
    }

    // ------------------------------------------------------------------
    // GST Fee
    // ------------------------------------------------------------------

    public static function add_static_tax_fee( $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }

        $taxable_amount = (float) $cart->get_subtotal() - (float) $cart->get_discount_total();
        if ( $taxable_amount > 0 ) {
            $gst_amount = round( $taxable_amount * 0.10, 2 );
            $cart->add_fee( __( 'GST (10%)', 'custom-checkout' ), $gst_amount );
        }
    }

    // ------------------------------------------------------------------
    // Routes
    // ------------------------------------------------------------------

    public static function register_routes() {

        register_rest_route( 'cco/v1', '/cart-summary', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_cart_summary' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( 'cco/v1', '/states', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_states' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'country' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ] );

        register_rest_route( 'cco/v1', '/apply-coupon', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'apply_coupon' ],
            'permission_callback' => [ __CLASS__, 'verify_nonce' ],
        ] );

        register_rest_route( 'cco/v1', '/remove-coupon', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'remove_coupon' ],
            'permission_callback' => [ __CLASS__, 'verify_nonce' ],
        ] );

        // Kept for backwards compatibility — always returns a 400 telling callers to use AJAX.
        register_rest_route( 'cco/v1', '/place-order', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'place_order' ],
            'permission_callback' => [ __CLASS__, 'verify_nonce' ],
            'args'                => self::place_order_args(),
        ] );

        register_rest_route( 'cco/v1', '/shipping-methods', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [ __CLASS__, 'get_shipping_methods' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( 'cco/v1', '/update-shipping', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [ __CLASS__, 'update_shipping_method' ],
            'permission_callback' => [ __CLASS__, 'verify_nonce' ],
        ] );
    }

    // ------------------------------------------------------------------
    // Permission callback
    // ------------------------------------------------------------------

    public static function verify_nonce( WP_REST_Request $request ): bool {
        $nonce = $request->get_header( 'X-CCO-Nonce' )
               ?: $request->get_param( '_cco_nonce' );
        return (bool) wp_verify_nonce( $nonce, 'cco_ajax' );
    }

    // ------------------------------------------------------------------
    // GET /cco/v1/states?country=AU
    // ------------------------------------------------------------------

    public static function get_states( WP_REST_Request $request ): WP_REST_Response {
        $country    = strtoupper( $request->get_param( 'country' ) );
        $all_states = WC()->countries->get_states( $country );

        if ( empty( $all_states ) || ! is_array( $all_states ) ) {
            return new WP_REST_Response( [], 200 );
        }

        $states = [];
        foreach ( $all_states as $code => $name ) {
            $states[] = [
                'code' => $code,
                'name' => html_entity_decode( $name ),
            ];
        }

        return new WP_REST_Response( $states, 200 );
    }

    // ------------------------------------------------------------------
    // GET /cco/v1/cart-summary
    // ------------------------------------------------------------------

    public static function get_cart_summary( WP_REST_Request $request ): WP_REST_Response {
        if ( ! is_null( WC()->session ) && ! WC()->session->has_session() ) {
            WC()->session->init_session_cookie();
        }
        if ( is_null( WC()->cart ) ) {
            wc_load_cart();
        }

        if ( is_null( WC()->cart ) ) {
            return new WP_REST_Response( [ 'message' => 'Cart not initialized.' ], 400 );
        }

        $session_data = ! is_null( WC()->session )
            ? (array) WC()->session->get( 'customer', [] )
            : [];

        if ( ! is_null( WC()->cart ) ) {
            if ( 0 === WC()->cart->get_cart_contents_count() ) {
                WC()->cart->get_cart_from_session();
            }
            WC()->cart->calculate_totals();
        }

        $cart = WC()->cart;

        if ( is_null( $cart ) ) {
            return new WP_REST_Response( [ 'message' => 'Could not initialize WooCommerce cart.' ], 500 );
        }

        $items = [];
        foreach ( $cart->get_cart() as $item_key => $item ) {
            $product = $item['data'];
            $items[] = [
                'key'        => $item_key,
                'product_id' => $item['product_id'],
                'name'       => $product->get_name(),
                'quantity'   => $item['quantity'],
                'price'      => (float) $product->get_price(),
                'line_total' => (float) $item['line_total'],
                'image'      => wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) ?: wc_placeholder_img_src(),
            ];
        }

        $shipping_rates = [];
        if ( $cart->needs_shipping() ) {
            $packages = $cart->get_shipping_packages();
            WC()->shipping()->calculate_shipping( $packages );
            $shipping_packages = WC()->shipping()->get_packages();
            foreach ( $shipping_packages as $i => $package ) {
                if ( isset( $package['rates'] ) ) {
                    foreach ( $package['rates'] as $rate_id => $rate ) {
                        $shipping_rates[] = [
                            'id'       => $rate_id,
                            'label'    => $rate->get_label(),
                            'cost'     => (float) $rate->get_cost(),
                            'selected' => ( $rate_id === current( $cart->get_shipping_methods() ) ),
                        ];
                    }
                }
            }
        }

        $coupon_data = [];
        foreach ( $cart->get_applied_coupons() as $coupon_code ) {
            $coupon_data[] = [
                'code'   => $coupon_code,
                'label'  => strtoupper( $coupon_code ),
                'amount' => (float) $cart->get_coupon_discount_amount( $coupon_code, $cart->display_prices_including_tax() ),
            ];
        }

        $has_address = ! empty( $session_data['country'] );
        $prefix      = $has_address ? '' : 'Estimated ';

        $tax_lines = [];
        foreach ( $cart->get_fees() as $fee ) {
            $tax_lines[] = [
                'label'       => $prefix . $fee->name,
                'amount'      => (float) $fee->total,
                'is_compound' => false,
            ];
        }

        return new WP_REST_Response( [
            'items'              => $items,
            'subtotal'           => (float) $cart->get_subtotal(),
            'discount_total'     => (float) $cart->get_discount_total(),
            'shipping_total'     => (float) $cart->get_shipping_total(),
            'tax_total'          => (float) array_sum( wp_list_pluck( $tax_lines, 'amount' ) ),
            'tax_lines'          => $tax_lines,
            'tax_enabled'        => true,
            'total'              => (float) $cart->get_total( 'edit' ),
            'currency_symbol'    => get_woocommerce_currency_symbol(),
            'needs_shipping'     => $cart->needs_shipping(),
            'shipping_rates'     => $shipping_rates,
            'coupons'            => $cart->get_applied_coupons(),
            'coupon_data'        => $coupon_data,
            'item_count'         => $cart->get_cart_contents_count(),
            'prices_include_tax' => wc_prices_include_tax(),
        ], 200 );
    }

    // ------------------------------------------------------------------
    // POST /cco/v1/apply-coupon
    // ------------------------------------------------------------------

    public static function apply_coupon( WP_REST_Request $request ): WP_REST_Response {
        if ( is_null( WC()->cart ) ) {
            if ( ! function_exists( 'wc_load_cart' ) ) {
                include_once WC_ABSPATH . 'includes/wc-cart-functions.php';
            }
            wc_load_cart();
        }

        if ( ! is_null( WC()->session ) && ! WC()->session->has_session() ) {
            WC()->session->init_session_cookie();
        }

        $body = $request->get_json_params();
        $code = isset( $body['code'] ) ? sanitize_text_field( $body['code'] ) : '';

        if ( empty( $code ) ) {
            return new WP_REST_Response( [ 'message' => 'Coupon code is required.' ], 400 );
        }

        if ( WC()->cart->has_discount( $code ) ) {
            return new WP_REST_Response( [ 'message' => 'Coupon "' . strtoupper( $code ) . '" is already applied.' ], 400 );
        }

        $result = WC()->cart->apply_coupon( $code );

        if ( ! $result ) {
            $notices = wc_get_notices( 'error' );
            $msg     = ! empty( $notices ) ? wp_strip_all_tags( $notices[0]['notice'] ) : 'Invalid coupon code.';
            wc_clear_notices();
            return new WP_REST_Response( [ 'message' => $msg ], 400 );
        }

        wc_clear_notices();
        WC()->cart->calculate_totals();

        return new WP_REST_Response( [ 'success' => true, 'message' => 'Coupon applied!' ], 200 );
    }

    // ------------------------------------------------------------------
    // POST /cco/v1/remove-coupon
    // ------------------------------------------------------------------

    public static function remove_coupon( WP_REST_Request $request ): WP_REST_Response {
        if ( is_null( WC()->cart ) ) {
            if ( ! function_exists( 'wc_load_cart' ) ) {
                include_once WC_ABSPATH . 'includes/wc-cart-functions.php';
            }
            wc_load_cart();
        }

        if ( ! is_null( WC()->session ) && ! WC()->session->has_session() ) {
            WC()->session->init_session_cookie();
        }

        $body = $request->get_json_params();
        $code = isset( $body['code'] ) ? sanitize_text_field( $body['code'] ) : '';

        if ( empty( $code ) ) {
            return new WP_REST_Response( [ 'message' => 'Coupon code is required.' ], 400 );
        }

        WC()->cart->remove_coupon( $code );
        wc_clear_notices();
        WC()->cart->calculate_totals();

        return new WP_REST_Response( [ 'success' => true, 'message' => 'Coupon removed.' ], 200 );
    }

    // ------------------------------------------------------------------
    // POST /cco/v1/place-order  (stub — real order is via AJAX)
    // ------------------------------------------------------------------

    public static function place_order( WP_REST_Request $request ): WP_REST_Response {
        return new WP_REST_Response( [ 'message' => 'Please use the AJAX endpoint (cco_place_order).' ], 400 );
    }

    // ------------------------------------------------------------------
    // AJAX: cco_place_order
    //
    // 1. Verify nonce.
    // 2. Build WC order from cart.
    // 3. Hand off to CCO_Square_Gateway::process_payment().
    // 4. Return JSON with redirect URL on success.
    // ------------------------------------------------------------------

    public static function ajax_place_order() {
        $json  = file_get_contents( 'php://input' );
        $body  = json_decode( $json, true ) ?? [];
        $nonce = $body['nonce'] ?? '';

        if ( ! wp_verify_nonce( $nonce, 'cco_ajax' ) ) {
            wp_send_json_error( [ 'message' => 'Security check failed. Please refresh the page.' ] );
        }

        // ── Ensure WC components are loaded ───────────────────────────────────
        if ( is_null( WC()->cart ) ) {
            wc_load_cart();
        }
        if ( is_null( WC()->customer ) ) {
            WC()->customer = new WC_Customer( get_current_user_id(), true );
        }

        if ( WC()->cart->is_empty() ) {
            wp_send_json_error( [ 'message' => 'Your cart is empty.' ] );
        }

        // ── Collect and sanitise fields ───────────────────────────────────────
        $billing        = $body['billing']        ?? [];
        $shipping       = $body['shipping']       ?? $billing;
        $payment_method = sanitize_text_field( $body['payment_method'] ?? 'cco_square' );
        $order_note     = sanitize_textarea_field( $body['order_note'] ?? '' );

        // Validate Square token presence before doing anything else.
        $square_token = $body['payment_data']['square_token'] ?? '';
        if ( $payment_method === 'cco_square' && empty( $square_token ) ) {
            wp_send_json_error( [ 'message' => 'Payment token is missing. Please re-enter your card details.' ] );
        }

        // ── Sync customer session ─────────────────────────────────────────────
        WC()->customer->set_props( [
            'billing_first_name'  => sanitize_text_field( $billing['first_name'] ?? '' ),
            'billing_last_name'   => sanitize_text_field( $billing['last_name']  ?? '' ),
            'billing_address_1'   => sanitize_text_field( $billing['address_1']  ?? '' ),
            'billing_address_2'   => sanitize_text_field( $billing['address_2']  ?? '' ),
            'billing_city'        => sanitize_text_field( $billing['city']       ?? '' ),
            'billing_state'       => sanitize_text_field( $billing['state']      ?? '' ),
            'billing_postcode'    => sanitize_text_field( $billing['postcode']   ?? '' ),
            'billing_country'     => sanitize_text_field( $billing['country']    ?? '' ),
            'billing_email'       => sanitize_email(      $billing['email']      ?? '' ),
            'billing_phone'       => sanitize_text_field( $billing['phone']      ?? '' ),
            'shipping_first_name' => sanitize_text_field( $shipping['first_name'] ?? '' ),
            'shipping_last_name'  => sanitize_text_field( $shipping['last_name']  ?? '' ),
            'shipping_address_1'  => sanitize_text_field( $shipping['address_1']  ?? '' ),
            'shipping_address_2'  => sanitize_text_field( $shipping['address_2']  ?? '' ),
            'shipping_city'       => sanitize_text_field( $shipping['city']       ?? '' ),
            'shipping_state'      => sanitize_text_field( $shipping['state']      ?? '' ),
            'shipping_postcode'   => sanitize_text_field( $shipping['postcode']   ?? '' ),
            'shipping_country'    => sanitize_text_field( $shipping['country']    ?? '' ),
        ] );
        WC()->customer->save();

        // ── Auto-select first available shipping rate ─────────────────────────
        if ( WC()->cart->needs_shipping() ) {
            WC()->cart->calculate_shipping();
            $packages = WC()->cart->get_shipping_packages();
            if ( ! empty( $packages ) ) {
                $rates = WC()->shipping()->calculate_shipping_for_package( current( $packages ) );
                if ( ! empty( $rates['rates'] ) ) {
                    $first_rate = current( $rates['rates'] );
                    WC()->session->set( 'chosen_shipping_methods', [ $first_rate->id ] );
                }
            }
        }

        WC()->cart->calculate_totals();

        // ── Resolve payment gateway ───────────────────────────────────────────
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();

        if ( ! isset( $gateways[ $payment_method ] ) ) {
            $all_gateways = WC()->payment_gateways()->payment_gateways();
            if ( isset( $all_gateways[ $payment_method ] ) ) {
                $gateways[ $payment_method ] = $all_gateways[ $payment_method ];
            }
        }

        // Last resort: instantiate directly.
        if ( ! isset( $gateways[ $payment_method ] ) && $payment_method === 'cco_square' && class_exists( 'CCO_Square_Gateway' ) ) {
            $gateways['cco_square'] = new CCO_Square_Gateway();
        }

        if ( ! isset( $gateways[ $payment_method ] ) ) {
            wp_send_json_error( [ 'message' => 'Payment method not available. Please check your payment settings.' ] );
        }

        $gateway = $gateways[ $payment_method ];

        // ── Create WC order ───────────────────────────────────────────────────
        $order = wc_create_order( [ 'customer_id' => get_current_user_id() ] );
        if ( is_wp_error( $order ) ) {
            wp_send_json_error( [ 'message' => 'Could not create order: ' . $order->get_error_message() ] );
        }

        // Add cart items.
        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $order->add_product(
                $cart_item['data'],
                $cart_item['quantity'],
                [
                    'variation' => $cart_item['variation'] ?? [],
                    'totals'    => [
                        'subtotal'     => $cart_item['line_subtotal'],
                        'subtotal_tax' => $cart_item['line_subtotal_tax'],
                        'total'        => $cart_item['line_total'],
                        'tax'          => $cart_item['line_tax'],
                        'tax_data'     => $cart_item['line_tax_data'],
                    ],
                ]
            );
        }

        // Add fees (GST etc.).
        foreach ( WC()->cart->get_fees() as $fee ) {
            $item = new WC_Order_Item_Fee();
            $item->set_name( $fee->name );
            $item->set_amount( $fee->amount );
            $item->set_tax_class( $fee->tax_class );
            $item->set_tax_status( $fee->taxable ? 'taxable' : 'none' );
            $item->set_total( $fee->amount );
            $order->add_item( $item );
        }

        // Add shipping.
        $chosen_methods = WC()->session->get( 'chosen_shipping_methods', [] );
        foreach ( WC()->cart->get_shipping_packages() as $pkg_key => $package ) {
            $rates   = WC()->shipping()->calculate_shipping_for_package( $package );
            $rate_id = $chosen_methods[0] ?? ( ! empty( $rates['rates'] ) ? current( $rates['rates'] )->id : '' );
            if ( $rate_id && isset( $rates['rates'][ $rate_id ] ) ) {
                $rate = $rates['rates'][ $rate_id ];
                $item = new WC_Order_Item_Shipping();
                $item->set_method_title( $rate->label );
                $item->set_method_id( $rate->id );
                $item->set_total( wc_format_decimal( $rate->cost ) );
                $item->set_taxes( $rate->taxes );
                $order->add_item( $item );
            }
        }

        // Apply coupons.
        foreach ( WC()->cart->get_applied_coupons() as $code ) {
            $order->apply_coupon( $code );
        }

        // Set billing / shipping addresses.
        $order->set_address( [
            'first_name' => sanitize_text_field( $billing['first_name'] ?? '' ),
            'last_name'  => sanitize_text_field( $billing['last_name']  ?? '' ),
            'address_1'  => sanitize_text_field( $billing['address_1']  ?? '' ),
            'address_2'  => sanitize_text_field( $billing['address_2']  ?? '' ),
            'city'       => sanitize_text_field( $billing['city']       ?? '' ),
            'state'      => sanitize_text_field( $billing['state']      ?? '' ),
            'postcode'   => sanitize_text_field( $billing['postcode']   ?? '' ),
            'country'    => sanitize_text_field( $billing['country']    ?? '' ),
            'email'      => sanitize_email(      $billing['email']      ?? '' ),
            'phone'      => sanitize_text_field( $billing['phone']      ?? '' ),
        ], 'billing' );

        $order->set_address( [
            'first_name' => sanitize_text_field( $shipping['first_name'] ?? '' ),
            'last_name'  => sanitize_text_field( $shipping['last_name']  ?? '' ),
            'address_1'  => sanitize_text_field( $shipping['address_1']  ?? '' ),
            'address_2'  => sanitize_text_field( $shipping['address_2']  ?? '' ),
            'city'       => sanitize_text_field( $shipping['city']       ?? '' ),
            'state'      => sanitize_text_field( $shipping['state']      ?? '' ),
            'postcode'   => sanitize_text_field( $shipping['postcode']   ?? '' ),
            'country'    => sanitize_text_field( $shipping['country']    ?? '' ),
        ], 'shipping' );

        // Set order meta.
        $order->set_payment_method( $gateway );
        $order->set_customer_note( $order_note );
        $order->set_created_via( 'checkout' );
        $order->set_currency( get_woocommerce_currency() );
        $order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );

        $order->calculate_totals();
        $order_id = $order->save();

        // ── Process payment ───────────────────────────────────────────────────
        // Make the Square nonce available to the gateway via $GLOBALS.
        $GLOBALS['cco_payment_data'] = $body['payment_data'] ?? [];

        try {
            $result = $gateway->process_payment( $order_id );
        } catch ( Exception $e ) {
            $order->update_status( 'failed', $e->getMessage() );
            wp_send_json_error( [ 'message' => $e->getMessage() ] );
        }

        if ( isset( $result['result'] ) && $result['result'] === 'success' ) {
            WC()->cart->empty_cart();
            wp_send_json_success( [
                'redirect'  => $result['redirect'],
                'result'    => 'success',
                'order_id'  => $order_id,
            ] );
        }

        // Payment failed — surface WC notices.
        $notices  = wc_get_notices( 'error' );
        $messages = [];
        foreach ( $notices as $notice ) {
            $messages[] = strip_tags( $notice['notice'] );
        }
        wc_clear_notices();

        $order->update_status( 'failed' );

        wp_send_json_error( [
            'message' => implode( ' ', $messages ) ?: 'Payment failed. Please check your card details.',
        ] );

        wp_die();
    }

    // ------------------------------------------------------------------
    // GET /cco/v1/shipping-methods
    // ------------------------------------------------------------------

    public static function get_shipping_methods( WP_REST_Request $request ): WP_REST_Response {
        if ( ! is_null( WC()->session ) && ! WC()->session->has_session() ) {
            WC()->session->init_session_cookie();
        }

        $store_request = new WP_REST_Request( 'GET', '/wc/store/v1/cart/shipping-rates' );
        $response      = rest_do_request( $store_request );
        $data          = rest_get_server()->response_to_data( $response, false );

        if ( $response->is_error() ) {
            return new WP_REST_Response( [
                'message' => $data['message'] ?? 'Could not load shipping methods.',
                'code'    => $data['code']    ?? 'shipping_error',
                'data'    => $data,
            ], $response->get_status() );
        }

        return new WP_REST_Response( $data, 200 );
    }

    // ------------------------------------------------------------------
    // POST /cco/v1/update-shipping
    // ------------------------------------------------------------------

    public static function update_shipping_method( WP_REST_Request $request ): WP_REST_Response {
        $body    = $request->get_json_params();
        $rate_id = sanitize_text_field( $body['rate_id'] ?? '' );

        if ( empty( $rate_id ) ) {
            return new WP_REST_Response( [ 'message' => 'Rate ID is required.' ], 400 );
        }

        $store_request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/select-shipping-rate' );
        $store_request->set_body( wp_json_encode( [ 'rate_id' => $rate_id ] ) );
        $store_request->set_header( 'Content-Type', 'application/json' );

        $response = rest_do_request( $store_request );
        $data     = rest_get_server()->response_to_data( $response, false );

        return new WP_REST_Response( $data, $response->get_status() );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function place_order_args(): array {
        return [
            'billing'      => [ 'required' => true,  'type' => 'object' ],
            'shipping'     => [ 'required' => false, 'type' => 'object' ],
            'order_note'   => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
            'payment_data' => [ 'required' => false, 'type' => 'object' ],
        ];
    }
}