<?php
/**
 * CCO_Square_Gateway
 *
 * Square Payment Gateway integration for Custom Checkout.
 *
 * Flow:
 *   1. Frontend: Square Web Payments SDK tokenises the card → yields a sourceId (nonce).
 *   2. JS sends that nonce inside payment_data.square_token to our AJAX handler.
 *   3. This gateway calls the Square Payments API server-side to charge the card.
 *
 * Sandbox API  : https://connect.squareupsandbox.com/v2/payments
 * Production API: https://connect.squareup.com/v2/payments
 */

defined( 'ABSPATH' ) || exit;

class CCO_Square_Gateway extends WC_Payment_Gateway {

    /** @var string Square Access Token */
    public string $access_token;

    /** @var string Square Location ID */
    public string $location_id;

    /** @var string Square Application ID (used by the JS SDK) */
    public string $application_id;

    /** @var bool Whether sandbox / test mode is active */
    public bool $test_mode;

    // -------------------------------------------------------------------------

    public function __construct() {
        $this->id                 = 'cco_square';
        $this->method_title       = __( 'Square Payment', 'custom-checkout' );
        $this->method_description = __( 'Accept credit / debit card payments securely via Square.', 'custom-checkout' );
        $this->has_fields         = false; // Card UI is rendered in our own template.
        $this->supports           = [ 'products' ];

        $this->init_form_fields();
        $this->init_settings();

        $this->title          = $this->get_option( 'title', 'Credit / Debit Card (Square)' );
        $this->description    = $this->get_option( 'description', 'Pay securely via Square.' );
        $this->access_token   = trim( (string) $this->get_option( 'access_token' ) );
        $this->location_id    = trim( (string) $this->get_option( 'location_id' ) );
        $this->application_id = trim( (string) $this->get_option( 'application_id' ) );
        $this->test_mode      = 'yes' === $this->get_option( 'test_mode', 'yes' );

        add_action(
            'woocommerce_update_options_payment_gateways_' . $this->id,
            [ $this, 'process_admin_options' ]
        );
    }

    // -------------------------------------------------------------------------
    // Admin form fields
    // -------------------------------------------------------------------------

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [
                'title'   => __( 'Enable / Disable', 'custom-checkout' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable Square Payment Gateway', 'custom-checkout' ),
                'default' => 'yes',
            ],
            'test_mode' => [
                'title'   => __( 'Sandbox Mode', 'custom-checkout' ),
                'type'    => 'checkbox',
                'label'   => __( 'Use Square Sandbox (test) environment', 'custom-checkout' ),
                'default' => 'yes',
            ],
            'title' => [
                'title'   => __( 'Payment Method Title', 'custom-checkout' ),
                'type'    => 'text',
                'default' => __( 'Credit / Debit Card (Square)', 'custom-checkout' ),
            ],
            'description' => [
                'title'   => __( 'Description', 'custom-checkout' ),
                'type'    => 'textarea',
                'default' => __( 'Pay securely via your credit or debit card. Powered by Square.', 'custom-checkout' ),
            ],
            'application_id' => [
                'title'       => __( 'Application ID', 'custom-checkout' ),
                'type'        => 'text',
                'description' => __( 'Found in your Square Developer dashboard. Use the sandbox ID for test mode.', 'custom-checkout' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'access_token' => [
                'title'       => __( 'Access Token', 'custom-checkout' ),
                'type'        => 'password',
                'description' => __( 'Sandbox or Production access token from your Square Developer account.', 'custom-checkout' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
            'location_id' => [
                'title'       => __( 'Location ID', 'custom-checkout' ),
                'type'        => 'text',
                'description' => __( 'Your Square Location ID. Found under Locations in your Square dashboard.', 'custom-checkout' ),
                'default'     => '',
                'desc_tip'    => true,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // Payment processing
    // -------------------------------------------------------------------------

    /**
     * Process payment.
     *
     * Expects $GLOBALS['cco_payment_data']['square_token'] to contain the
     * sourceId / nonce produced by the Square Web Payments SDK on the frontend.
     *
     * @param int $order_id
     * @return array result array for WC
     */
    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wc_add_notice( __( 'Order not found.', 'custom-checkout' ), 'error' );
            return [ 'result' => 'failure' ];
        }

        // Retrieve the card nonce produced by the Square JS SDK.
        $payment_data = $GLOBALS['cco_payment_data'] ?? [];
        $source_id    = sanitize_text_field( $payment_data['square_token'] ?? '' );

        if ( empty( $source_id ) ) {
            wc_add_notice( __( 'Square payment token is missing. Please try again.', 'custom-checkout' ), 'error' );
            $order->add_order_note( 'Square: payment token was empty — order not charged.' );
            return [ 'result' => 'failure' ];
        }

        // Validate gateway credentials before attempting the API call.
        if ( empty( $this->access_token ) || empty( $this->location_id ) ) {
            wc_add_notice( __( 'Payment gateway is not configured. Please contact support.', 'custom-checkout' ), 'error' );
            $order->add_order_note( 'Square: access_token or location_id is not set in gateway settings.' );
            return [ 'result' => 'failure' ];
        }

        $location_currency = $this->get_square_location_currency();
        if ( $location_currency && strtoupper( $order->get_currency() ) !== $location_currency ) {
            $error_msg = sprintf(
                __( 'Square can only process payments in %1$s, but your store currency is %2$s. Please change WooCommerce currency to %1$s or use a Square account/location that supports %2$s.', 'custom-checkout' ),
                $location_currency,
                strtoupper( $order->get_currency() )
            );
            $order->add_order_note( 'Square currency mismatch: order currency ' . strtoupper( $order->get_currency() ) . ' vs location currency ' . $location_currency );
            wc_add_notice( $error_msg, 'error' );
            return [ 'result' => 'failure' ];
        }

        // Square API endpoint.
        $api_url = $this->test_mode
            ? 'https://connect.squareupsandbox.com/v2/payments'
            : 'https://connect.squareup.com/v2/payments';

        // Amount must be in the smallest currency unit (cents for AUD / USD, etc.).
        $amount_cents = (int) round( (float) $order->get_total() * 100 );

        // A unique key prevents duplicate charges on retry.
        $idempotency_key = 'cco-' . $order_id . '-' . time();

        $payload = [
            'source_id'           => $source_id,
            'idempotency_key'     => $idempotency_key,
            'amount_money'        => [
                'amount'   => $amount_cents,
                'currency' => strtoupper( $order->get_currency() ),
            ],
            'location_id'         => $this->location_id,
            'reference_id'        => (string) $order_id,
            'buyer_email_address' => $order->get_billing_email(),
            'billing_address'     => [
                'address_line_1'                  => $order->get_billing_address_1(),
                'address_line_2'                  => $order->get_billing_address_2(),
                'locality'                        => $order->get_billing_city(),
                'administrative_district_level_1' => $order->get_billing_state(),
                'postal_code'                     => $order->get_billing_postcode(),
                'country'                         => $order->get_billing_country(),
                'first_name'                      => $order->get_billing_first_name(),
                'last_name'                       => $order->get_billing_last_name(),
            ],
            'note' => sprintf(
                /* translators: %1$s = site name, %2$d = order id */
                __( 'Order #%2$d from %1$s', 'custom-checkout' ),
                get_bloginfo( 'name' ),
                $order_id
            ),
        ];

        $response = wp_remote_post( $api_url, [
            'method'    => 'POST',
            'timeout'   => 45,
            'sslverify' => true,
            'headers'   => [
                'Square-Version' => '2024-01-18',
                'Authorization'  => 'Bearer ' . $this->access_token,
                'Content-Type'   => 'application/json',
            ],
            'body'      => wp_json_encode( $payload ),
        ] );

        // ── Handle transport / HTTP errors ────────────────────────────────────
        if ( is_wp_error( $response ) ) {
            $msg = $response->get_error_message();
            $order->add_order_note( 'Square HTTP error: ' . $msg );
            wc_add_notice( __( 'Connection to payment provider failed. Please try again.', 'custom-checkout' ), 'error' );
            return [ 'result' => 'failure' ];
        }

        $http_code   = wp_remote_retrieve_response_code( $response );
        $raw_body    = wp_remote_retrieve_body( $response );
        $body        = json_decode( $raw_body, true );

        // Log full response to order notes for debugging.
        $order->add_order_note(
            sprintf( 'Square API response (HTTP %d): %s', $http_code, $raw_body )
        );

        // ── Success ───────────────────────────────────────────────────────────
        if ( isset( $body['payment']['status'] ) && $body['payment']['status'] === 'COMPLETED' ) {
            $transaction_id = $body['payment']['id'] ?? '';

            $order->set_transaction_id( $transaction_id );
            $order->payment_complete( $transaction_id );
            $order->add_order_note(
                sprintf( __( 'Square payment approved. Transaction ID: %s', 'custom-checkout' ), $transaction_id )
            );

            WC()->cart->empty_cart();

            return [
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            ];
        }

        // ── Failure: parse Square error messages ──────────────────────────────
        $error_msg = __( 'Payment declined. Please check your card details and try again.', 'custom-checkout' );

        if ( ! empty( $body['errors'] ) && is_array( $body['errors'] ) ) {
            $first_error = $body['errors'][0];
            $detail      = $first_error['detail']  ?? '';
            $category    = $first_error['category'] ?? '';
            $code        = $first_error['code']     ?? '';

            // Surface a user-friendly message for common decline reasons.
            $friendly = self::friendly_error( $code );
            $error_msg = $friendly ?: ( $detail ?: $error_msg );

            $order->add_order_note(
                sprintf( 'Square error — category: %s | code: %s | detail: %s', $category, $code, $detail )
            );
        }

        wc_add_notice( $error_msg, 'error' );
        $order->update_status( 'failed', $error_msg );

        return [ 'result' => 'failure' ];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Map Square error codes to human-readable messages.
     */
    private static function friendly_error( string $code ): string {
        $map = [
            'CARD_DECLINED'                  => 'Your card was declined. Please try a different card.',
            'VERIFY_CVV_FAILURE'             => 'The card security code (CVV) is incorrect.',
            'VERIFY_AVS_FAILURE'             => 'The billing address does not match your card records.',
            'CARD_EXPIRED'                   => 'Your card has expired. Please use a different card.',
            'INSUFFICIENT_FUNDS'             => 'Insufficient funds on your card.',
            'INVALID_CARD'                   => 'The card number is invalid.',
            'INVALID_EXPIRATION'             => 'The expiry date is invalid.',
            'CARD_NOT_SUPPORTED'             => 'This card type is not supported.',
            'PAYMENT_LIMIT_EXCEEDED'         => 'The payment limit has been exceeded.',
            'GENERIC_DECLINE'                => 'Your card was declined. Please try a different card.',
            'TRANSACTION_LIMIT'              => 'Transaction limit reached. Please contact your bank.',
        ];
        return $map[ $code ] ?? '';
    }

    /**
     * Return gateway config to be shared with the frontend JS.
     * Called by CCO_Assets::enqueue().
     */
    public function get_js_config(): array {
        return [
            'applicationId' => $this->application_id,
            'locationId'    => $this->location_id,
            'isSandbox'     => $this->test_mode,
        ];
    }

    private function get_square_location_currency(): string {
        if ( empty( $this->access_token ) || empty( $this->location_id ) ) {
            return '';
        }

        $api_url = $this->test_mode
            ? 'https://connect.squareupsandbox.com/v2/locations/' . rawurlencode( $this->location_id )
            : 'https://connect.squareup.com/v2/locations/' . rawurlencode( $this->location_id );

        $response = wp_remote_get( $api_url, [
            'timeout'   => 30,
            'sslverify' => true,
            'headers'   => [
                'Square-Version' => '2024-01-18',
                'Authorization'  => 'Bearer ' . $this->access_token,
                'Content-Type'   => 'application/json',
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            return '';
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $body ) || empty( $body['location']['currency'] ) ) {
            return '';
        }

        return strtoupper( $body['location']['currency'] );
    }

    /**
     * validate_fields() is not used here because card capture is done client-side.
     * The nonce absence is caught in process_payment().
     */
    public function validate_fields(): bool {
        return true;
    }
}