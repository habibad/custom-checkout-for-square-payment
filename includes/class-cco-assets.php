<?php
/**
 * CCO_Assets
 *
 * Enqueues CSS and JS only on the custom checkout page.
 * Nothing is loaded on the default WC checkout or any other page.
 */

defined( 'ABSPATH' ) || exit;

class CCO_Assets {

    public static function init() {
        add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
    }

    public static function enqueue() {
        if ( ! get_query_var( 'cco_checkout' ) ) {
            return; // Only load on our page.
        }

        // ── Retrieve Square gateway settings ──────────────────────────────────
        // We instantiate the gateway temporarily just to read its settings.
        $square_config = [
            'applicationId' => '',
            'locationId'    => '',
            'isSandbox'     => true,
        ];

        if ( class_exists( 'CCO_Square_Gateway' ) ) {
            $gateway = new CCO_Square_Gateway();
            $square_config = $gateway->get_js_config();
        }

        // ── Square Web Payments SDK ───────────────────────────────────────────
        // Sandbox and production use different script URLs.
        $square_sdk_url = $square_config['isSandbox']
            ? 'https://sandbox.web.squarecdn.com/v1/square.js'
            : 'https://web.squarecdn.com/v1/square.js';

        wp_enqueue_script(
            'square-web-payments-sdk',
            $square_sdk_url,
            [],
            null,   // Square controls versioning via the URL itself.
            false   // Load in <head> so it is available when our script runs.
        );

        // ── Plugin styles ─────────────────────────────────────────────────────
        wp_enqueue_style(
            'cco-checkout',
            CCO_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            CCO_VERSION
        );

        // ── Plugin scripts ────────────────────────────────────────────────────
        wp_enqueue_script(
            'cco-checkout',
            CCO_PLUGIN_URL . 'assets/js/checkout.js',
            [ 'jquery', 'square-web-payments-sdk' ],
            CCO_VERSION,
            true   // footer
        );

        // ── Inline config passed to JS ────────────────────────────────────────
        wp_localize_script( 'cco-checkout', 'CCO', [
            'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
            'storeApiBase'   => esc_url( home_url( '/wp-json/wc/store/v1' ) ),
            'apiBase'        => esc_url( home_url( '/wp-json/cco/v1' ) ),
            'wpNonce'        => wp_create_nonce( 'wp_rest' ),
            'nonce'          => wp_create_nonce( 'wc_store_api' ),
            'ajaxNonce'      => wp_create_nonce( 'cco_ajax' ),
            'checkoutNonce'  => wp_create_nonce( 'woocommerce-process_checkout' ),
            'currency'       => get_woocommerce_currency_symbol(),
            'currencyCode'   => get_woocommerce_currency(),
            // Square-specific config used by the Web Payments SDK init in checkout.js
            'square' => [
                'applicationId' => esc_attr( $square_config['applicationId'] ),
                'locationId'    => esc_attr( $square_config['locationId'] ),
                'isSandbox'     => (bool) $square_config['isSandbox'],
            ],
            'i18n' => [
                'placing_order'  => __( 'Placing order…', 'custom-checkout' ),
                'order_failed'   => __( 'Order failed. Please try again.', 'custom-checkout' ),
                'fill_required'  => __( 'Please fill in all required fields.', 'custom-checkout' ),
            ],
        ] );
    }
}