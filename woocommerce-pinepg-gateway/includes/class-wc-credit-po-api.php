<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WC_Credit_Po_API {
    private $environment;
    private $token_username;
    private $api_key;
    private $transaction_username;

    public function __construct( $environment, $token_username, $api_key, $transaction_username ) {
        $this->environment = $environment;
        $this->token_username = $token_username;
        $this->api_key = $api_key;
        $this->transaction_username = $transaction_username;
    }

    public function get_base_url() {
        return $this->environment !== 'production'
            ? 'https://bureaumeauat-acq-apigw.creditpluspinelabs.com'
            : 'https://bureaumeauat-acq-apigw.creditpluspinelabs.com';
    }

    public function get_access_token( $base_url = null ) {
        $base_url = $base_url ?: $this->get_base_url();
        $response = wp_remote_post( $base_url . '/v1/apis/tokens', array(
            'timeout' => 20,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body' => wp_json_encode( array(
                'username' => $this->token_username,
                'apiKey' => $this->api_key,
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            $this->log_api_data( 'credit_po_token_error', array( 'url' => $base_url . '/v1/apis/tokens', 'error' => $response->get_error_message() ) );
            return new WP_Error( 'credit_po_token_request_failed', $response->get_error_message() );
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $response_body, true );
        $this->log_api_data( 'credit_po_token_response', array(
            'url' => $base_url . '/v1/apis/tokens',
            'http_status' => $response_code,
            'response_status' => is_array( $data ) ? ( $data['responseStatus'] ?? null ) : null,
            'response_message' => is_array( $data ) ? ( $data['responseMessage'] ?? null ) : null,
            'data_status' => is_array( $data ) ? ( $data['data']['status'] ?? null ) : null,
        ) );

        if ( ! is_array( $data ) || ( $data['responseStatus'] ?? '' ) !== 'SUCCESS' || empty( $data['token'] ) ) {
            return new WP_Error( 'credit_po_token_invalid', $data['responseMessage'] ?? 'Credit+ PO returned an invalid token response.' );
        }

        return $data['token'];
    }

    public function create_transaction( $order, $redirect_url ) {
        $billing_country = $order->get_billing_country();
        $calling_code = '';
        if ( $billing_country && function_exists( 'WC' ) && WC()->countries ) {
            $calling_code = preg_replace( '/\D/', '', WC()->countries->get_country_calling_code( $billing_country ) );
        }

        $phone = $order->get_billing_phone();
        $mobile_number = preg_replace( '/\D/', '', $phone );
        if ( $calling_code && strpos( $mobile_number, $calling_code ) === 0 ) {
            $mobile_number = substr( $mobile_number, strlen( $calling_code ) );
        } elseif ( strpos( $mobile_number, '00' ) === 0 ) {
            $mobile_number = substr( $mobile_number, 2 );
        } elseif ( strpos( $mobile_number, '0' ) === 0 ) {
            $mobile_number = substr( $mobile_number, 1 );
        }

        if ( '' === $mobile_number ) {
            return new WP_Error( 'credit_po_mobile_required', 'Enter a valid phone number in the billing address to use Credit+ PO checkout.' );
        }

        $shipping_country = $order->get_shipping_country();
        $same_shipping_address = empty( $shipping_country ) || (
            $order->get_billing_address_1() === $order->get_shipping_address_1()
            && $order->get_billing_address_2() === $order->get_shipping_address_2()
            && $order->get_billing_city() === $order->get_shipping_city()
            && $order->get_billing_postcode() === $order->get_shipping_postcode()
            && $order->get_billing_country() === $shipping_country
        );

        $payload = array(
            'amount' => (string) (int) round( (float) $order->get_total() * 100 ),
            'currency' => $order->get_currency(),
            'description' => 'WooCommerce order #' . $order->get_order_number(),
            'transactionType' => 'PURCHASE',
            'paymentMethod' => 'CARD',
            'orderId' => (string) $order->get_order_number(),
            'app' => array(
                'appUtr' => 'wc' . $order->get_id() . wp_generate_password( 12, false, false ),
                'redirectUrl' => $redirect_url,
            ),
            'refundConfig' => array(
                'type' => 'PARTIAL',
                'minAmount' => '100',
            ),
            'customerDetails' => array(
                'firstName' => $order->get_billing_first_name(),
                'lastName' => $order->get_billing_last_name(),
                'isdCode' => $calling_code ? '+' . $calling_code : '',
                'mobileNumber' => $mobile_number,
                'email' => $order->get_billing_email(),
                'billingAddress' => array(
                    'addressLine1' => $order->get_billing_address_1(),
                    'addressLine2' => $order->get_billing_address_2() ?: 'N/A',
                    'city' => $order->get_billing_city(),
                    'state' => $order->get_billing_state(),
                    'countryCode' => $billing_country,
                    'pinCode' => $order->get_billing_postcode(),
                    'isShippingAddressSame' => $same_shipping_address,
                ),
            ),
            'notes' => array( 'location' => $order->get_billing_city() ),
        );

        $base_url = $this->resolve_production_base_url();
        if ( is_wp_error( $base_url ) ) {
            return $base_url;
        }

        $access_token = $this->get_access_token( $base_url );
        if ( is_wp_error( $access_token ) ) {
            return $access_token;
        }

        $this->log_api_data( 'credit_po_transaction_request', array(
            'url' => $base_url . '/checkout/apis/v2/transactions',
            'order_id' => $payload['orderId'],
            'amount' => $payload['amount'],
            'currency' => $payload['currency'],
            'country_code' => $payload['customerDetails']['billingAddress']['countryCode'],
        ) );

        $response = wp_remote_post( $base_url . '/checkout/apis/v2/transactions', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $access_token,
                'X-username' => $this->transaction_username,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode( $payload ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'credit_po_transaction_request_failed', $response->get_error_message() );
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $response_body, true );
        $this->log_api_data( 'credit_po_transaction_response', array(
            'http_status' => $response_code,
            'response_status' => is_array( $data ) ? ( $data['responseStatus'] ?? null ) : null,
            'response_message' => is_array( $data ) ? ( $data['responseMessage'] ?? null ) : null,
            'has_redirect_uri' => is_array( $data ) && ! empty( $data['redirectUri'] ),
            'errors' => is_array( $data ) ? ( $data['errors'] ?? null ) : null,
        ) );

        if ( ! is_array( $data ) || empty( $data['redirectUri'] ) ) {
            $message = is_array( $data )
                ? ( $data['responseMessage'] ?? $data['message'] ?? $data['error_description'] ?? $data['error'] ?? '' )
                : '';

            if ( '' === $message && isset( $data['errors'] ) ) {
                $message = is_string( $data['errors'] )
                    ? $data['errors']
                    : wp_json_encode( $data['errors'] );
            }

            if ( ! is_string( $message ) || '' === $message ) {
                $message = is_array( $data )
                    ? 'No redirectUri in response. Response fields: ' . implode( ', ', array_keys( $data ) )
                    : 'Credit+ PO returned a non-JSON response.';
            }

            return new WP_Error( 'credit_po_transaction_invalid', 'HTTP ' . $response_code . ': ' . sanitize_text_field( $message ) );
        }

        return $data;
    }

    public function get_transaction( $transaction_utr ) {
        $base_url = $this->resolve_production_base_url();
        if ( is_wp_error( $base_url ) ) {
            return $base_url;
        }

        $access_token = $this->get_access_token( $base_url );
        if ( is_wp_error( $access_token ) ) {
            return $access_token;
        }

        $url = add_query_arg( 'transactionUtr', $transaction_utr, $base_url . '/checkout/apis/v2/transactions' );
        $response = wp_remote_get( $url, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $access_token,
                'X-username' => $this->transaction_username,
            ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'credit_po_status_request_failed', $response->get_error_message() );
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $response_body, true );
        $this->log_api_data( 'credit_po_status_response', array(
            'http_status' => $response_code,
            'response_status' => is_array( $data ) ? ( $data['responseStatus'] ?? null ) : null,
            'gateway_status' => is_array( $data ) ? ( $data['gatewayDetails']['status'] ?? null ) : null,
        ) );

        return is_array( $data ) ? $data : new WP_Error( 'credit_po_status_invalid', 'Credit+ PO returned an invalid transaction response.' );
    }

    public function create_refund( $transaction_utr, $order, $amount, $reason = '' ) {
        $base_url = $this->resolve_production_base_url();
        if ( is_wp_error( $base_url ) ) {
            return $base_url;
        }

        $access_token = $this->get_access_token( $base_url );
        if ( is_wp_error( $access_token ) ) {
            return $access_token;
        }

        $refund_note = preg_replace( '~[^A-Za-z0-9 #_,/().&:-]~', '', (string) $reason );
        $refund_note = trim( $refund_note );
        if ( '' === $refund_note ) {
            $refund_note = 'WooCommerce refund';
        }

        $payload = array(
            'transactionUtr' => $transaction_utr,
            'amount' => (string) (int) round( (float) $amount * 100 ),
            'currency' => $order->get_currency(),
            'notes' => array( 'name' => $refund_note ),
            'description' => 'WooCommerce refund for order #' . $order->get_order_number(),
            'app' => array(
                'appUtr' => 'wcrefund' . $order->get_id() . wp_generate_password( 12, false, false ),
            ),
            'orderId' => (string) $order->get_order_number(),
        );

        $url = $base_url . '/checkout/apis/v2/transactions/refunds';

        $response = wp_remote_post( $url, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $access_token,
                'X-username' => $this->transaction_username,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode( $payload ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'credit_po_refund_request_failed', $response->get_error_message() );
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $response_body, true );

        if ( ! is_array( $data ) || ! in_array( strtoupper( $data['responseStatus'] ?? '' ), array( 'SUCCESS', 'REFUNDED', 'REFUNDED_PARTIALLY', 'REFUND_INITIATED' ), true ) ) {
            $message = is_array( $data )
                ? ( $data['responseMessage'] ?? $data['message'] ?? wp_json_encode( $data['errors'] ?? array() ) )
                : 'Credit+ PO returned an invalid refund response.';
            return new WP_Error( 'credit_po_refund_failed', 'HTTP ' . $response_code . ': ' . sanitize_text_field( $message ) );
        }

        return $data;
    }

    public function get_merchant_details() {
        $discovery_url = $this->get_base_url();
        $access_token = $this->get_access_token();
        if ( is_wp_error( $access_token ) ) {
            return $access_token;
        }

        $response = wp_remote_post( $discovery_url . '/checkout/merchants/list', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $access_token,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode( array(
                'username' => $this->transaction_username,
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'credit_po_merchant_lookup_failed', $response->get_error_message() );
        }

        $merchant_response_code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $this->log_api_data( 'credit_po_merchant_response', array(
            'http_status' => $merchant_response_code,
            'response_status' => is_array( $data ) ? ( $data['responseStatus'] ?? null ) : null,
            'bank_name' => is_array( $data ) ? ( $data['bankName'] ?? null ) : null,
            'merchant_id' => is_array( $data ) ? ( $data['merchantId'] ?? null ) : null,
        ) );
        if ( ! is_array( $data ) || ( $data['responseStatus'] ?? '' ) !== 'SUCCESS' ) {
            return new WP_Error( 'credit_po_merchant_lookup_invalid', $data['responseMessage'] ?? 'Credit+ PO merchant lookup failed.' );
        }

        return $data;
    }

    public function resolve_production_base_url() {
        if ( $this->environment !== 'production' ) {
            return $this->get_base_url();
        }

        $merchant = $this->get_merchant_details();
        if ( is_wp_error( $merchant ) ) {
            return $merchant;
        }

        $bank_name = strtoupper( trim( $merchant['bankName'] ?? '' ) );
        $bank_hosts = array(
            'WIO' => 'https://developer.wio.io',
            'ENBD' => 'https://apigw-enbd.creditpluspinelabs.com',
        );

        if ( ! isset( $bank_hosts[$bank_name] ) ) {
            return new WP_Error( 'credit_po_unknown_bank', 'Unsupported Credit+ PO bank: ' . ( $bank_name ?: 'unknown' ) );
        }

        return $bank_hosts[$bank_name];
    }

    private function log_api_data( $type, $data ) {
        $log_dir = defined( 'PINEPG_LOG_DIR' ) ? PINEPG_LOG_DIR : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/pinepg-logs/' : '' );
        if ( '' === $log_dir ) {
            return;
        }

        if ( ! file_exists( $log_dir ) ) {
            wp_mkdir_p( $log_dir );
        }

        $log_file = rtrim( $log_dir, '/\\' ) . '/pinepg-' . date( 'Y-m-d' ) . '.log';
        $message = '[' . current_time( 'mysql' ) . '] ' . strtoupper( $type ) . ': ' . print_r( $data, true ) . "\n";
        file_put_contents( $log_file, $message, FILE_APPEND | LOCK_EX );
    }
}
