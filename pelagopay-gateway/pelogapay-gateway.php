<?php

/**
 * @wordpress-plugin
 * Plugin Name:         Pelago Pay for WooCommerce
 * Plugin URI:          https://pelagotech.com
 * Description:         Pelago Pay-One Platform. All Payments. Your Way.
 * Version:             3.0.2
 * Author:              Pelago
 * Author URI:          https://pelagotech.com
 * License:             GPL-2.0-or-later
 * License URI:         https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:         wc-pelago
 * Requires at least:   5.8
 * Requires PHP:        7.4
 * WC requires at least: 6.0
 * WC tested up to:     9.2
 */

// Prevent direct access to files.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Include function library.
require_once plugin_dir_path( __FILE__ ) . 'function.php';

// Include plugin function library.
require_once plugin_dir_path( __FILE__ ) . 'plugin-function.php';

// Include init-start library.
require_once plugin_dir_path( __FILE__ ) . 'init-start.php';

function pelago_payment_init() {
    if ( class_exists( 'WC_Payment_Gateway' ) && ! class_exists( 'WC_Pelago_Pay_Gateway' ) ) {
        class WC_Pelago_Pay_Gateway extends WC_Payment_Gateway {
            public $instructions = '';
            public $appKey = '';
            public $merchantPrikey = '';
            public $platformPublicKey = '';
            public $callBackUrl = '';
            public $merchantId = '';
            public $testMode = 'no';

            protected $pgpayToken = '';
            protected $cachedIpnRawBody = null;
            protected $cachedIpnPayload = null;
            protected $cachedIpnSignatureValid = null;

            public function __construct() {
                $this->id                 = 'pelago_payment';
                $this->has_fields         = false;
                $this->method_title       = __( 'Pelago Pay', 'pelago-pay-woo' );
                $this->method_description = __( 'Pelago Pay-One Platform. All Payments. Your Way.', 'pelago-pay-woo' );

                $this->init_form_fields();
                $this->init_settings();

                $this->title        = (string) $this->get_option( 'title', __( 'Pelago Pay', 'pelago-pay-woo' ) );
                $this->description  = (string) $this->get_option( 'description', '' );
                $this->instructions = (string) $this->get_option( 'instructions', $this->description );
                $rawTestMode        = strtolower( trim( (string) $this->get_option( 'testMode', 'no' ) ) );
                $this->testMode     = ( $rawTestMode === 'yes' ) ? 'yes' : 'no';

                // Prefer PHP constants / *_FILE Docker secrets / environment variables over wp_options.
                $this->merchantId        = pelago_resolve_config_value(
                    array( 'PELAGO_MERCHANT_ID', 'PELAGOPAY_MERCHANT_ID', 'WC_PELAGO_MERCHANT_ID' ),
                    $this->get_option( 'merchantId', '' )
                );
                $this->appKey            = pelago_resolve_config_value(
                    array( 'PELAGO_APP_KEY', 'PELAGOPAY_APP_KEY', 'WC_PELAGO_APP_KEY' ),
                    $this->get_option( 'appKey', '' )
                );
                $this->merchantPrikey    = pelago_resolve_config_value(
                    array(
                        'PELAGO_MERCHANT_PRIKEY',
                        'PELAGO_MERCHANT_PRIVATE_KEY',
                        'PELAGOPAY_MERCHANT_PRIKEY',
                        'PELAGOPAY_MERCHANT_PRIVATE_KEY',
                        'WC_PELAGO_MERCHANT_PRIKEY',
                    ),
                    $this->get_option( 'merchantPrikey', '' )
                );
                $this->platformPublicKey = pelago_resolve_config_value(
                    array(
                        'PELAGO_PLATFORM_PUBLIC_KEY',
                        'PELAGO_PUBLIC_KEY',
                        'PELAGOPAY_PLATFORM_PUBLIC_KEY',
                        'WC_PELAGO_PLATFORM_PUBLIC_KEY',
                    ),
                    $this->get_option( 'platformPublicKey', '' )
                );
                $this->pgpayToken        = pelago_resolve_config_value(
                    array( 'PGPAY_TOKEN', 'PELAGO_PGPAY_TOKEN', 'WC_PELAGO_PGPAY_TOKEN' ),
                    ''
                );

                $this->callBackUrl = (string) add_query_arg( 'wc-api', 'wc_pelagopay_gateway', home_url( '/' ) );

                add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
                add_action( 'woocommerce_thank_you_' . $this->id, array( $this, 'thank_you_page' ) );
                add_action( 'woocommerce_api_wc_pelagopay_gateway', array( $this, 'check_ipn_response' ) );
            }

            /**
             * Get gateway icon.
             *
             * @return string
             */
            public function get_icon(): string {
                $icon = apply_filters(
                    'woocommerce_pelago_icon',
                    '<img width="100" src="' . esc_url( plugins_url( 'assets/Pelago_logo_black.png', __FILE__ ) ) . '" alt="' . esc_attr__( 'pelago_logo', 'pelago' ) . '" />',
                    $this->id
                );
                return (string) $icon;
            }

            public function init_form_fields() {
                $this->form_fields = apply_filters(
                    'woo_pelago_pay_fields',
                    array(
                        'enabled'           => array(
                            'title'   => __( 'Enable/Disable', 'pelago-pay-woo' ),
                            'type'    => 'checkbox',
                            'label'   => __( 'Enable or Disable Pelago Pay', 'pelago-pay-woo' ),
                            'default' => 'no',
                        ),
                        'title'             => array(
                            'title'       => __( 'Title', 'pelago-pay-woo' ),
                            'type'        => 'text',
                            'default'     => __( 'Pelago Pay', 'pelago-pay-woo' ),
                            'desc_tip'    => true,
                            'description' => __( 'Title that customers will see in the checkout page.', 'pelago-pay-woo' ),
                        ),
                        'description'       => array(
                            'title'       => __( 'Description', 'pelago-pay-woo' ),
                            'type'        => 'textarea',
                            'default'     => __( 'Pelago Pay-One Platform. All Payments. Your Way.', 'pelago-pay-woo' ),
                            'desc_tip'    => true,
                            'description' => __( 'Description customers will see in the checkout page.', 'pelago-pay-woo' ),
                        ),
                        'instructions'      => array(
                            'title'       => __( 'Instructions', 'pelago-pay-woo' ),
                            'type'        => 'textarea',
                            'default'     => __( 'Default instructions', 'pelago-pay-woo' ),
                            'desc_tip'    => true,
                            'description' => __( 'Instructions that will be added to the thank you page and order email', 'pelago-pay-woo' ),
                        ),
                        'merchantId'        => array(
                            'title'       => __( 'merchantId', 'pelago-pay-woo' ),
                            'type'        => 'text',
                            'description' => __( 'PelagoPay merchantId (overridden if PELAGO_MERCHANT_ID is set in environment/constants).', 'pelago-pay-woo' ),
                            'default'     => '',
                        ),
                        'appKey'            => array(
                            'title'       => __( 'appKey', 'pelago-pay-woo' ),
                            'type'        => 'password',
                            'description' => __( 'PelagoPay appKey (prefer PELAGO_APP_KEY / PELAGO_APP_KEY_FILE instead of storing in database).', 'pelago-pay-woo' ),
                            'default'     => '',
                        ),
                        'merchantPrikey'    => array(
                            'title'       => __( 'merchantPrikey', 'pelago-pay-woo' ),
                            'type'        => 'password',
                            'description' => __( 'Merchant RSA Private Key (prefer PELAGO_MERCHANT_PRIKEY / PELAGO_MERCHANT_PRIKEY_FILE instead of storing in database).', 'pelago-pay-woo' ),
                            'default'     => '',
                        ),
                        'platformPublicKey' => array(
                            'title'       => __( 'platformPublicKey', 'pelago-pay-woo' ),
                            'type'        => 'textarea',
                            'description' => __( 'Platform RSA Public Key (overridden if PELAGO_PLATFORM_PUBLIC_KEY / _FILE is set).', 'pelago-pay-woo' ),
                            'default'     => '',
                        ),
                        'testMode'          => array(
                            'title'   => __( 'Enable/Disable', 'pelago-pay-woo' ),
                            'type'    => 'checkbox',
                            'label'   => __( 'Enable or Disable testMode', 'pelago-pay-woo' ),
                            'default' => 'no',
                        ),
                    )
                );
            }

            /**
             * Check if this gateway is enabled and available.
             *
             * @return bool
             */
            public function is_valid_for_use(): bool {
                return true;
            }

            /**
             * Render admin options safely.
             *
             * @return void
             */
            public function admin_options() {
                ?>
                <h3><?php esc_html_e( 'PelagoPay', 'woocommerce' ); ?></h3>
                <p><?php esc_html_e( 'Completes checkout via PelagoPay', 'woocommerce' ); ?></p>
                <p><?php echo esc_html( 'callBackUrl: ' . (string) $this->callBackUrl ); ?></p>

                <?php if ( $this->is_valid_for_use() ) : ?>
                    <table class="form-table">
                        <?php $this->generate_settings_html(); ?>
                    </table>
                <?php else : ?>
                    <div class="inline error">
                        <p><strong><?php esc_html_e( 'Gateway Disabled', 'woocommerce' ); ?></strong>: <?php esc_html_e( 'PelagoPay does not support your store currency.', 'woocommerce' ); ?></p>
                    </div>
                <?php endif; ?>
                <?php
            }

            /**
             * Execute currency conversion HTTP call (isolated for clean transport & testability).
             *
             * @param string $url     Currency conversion endpoint URL.
             * @param array  $data    Form payload.
             * @param array  $headers Optional headers (e.g. X-Pgpay-Token).
             * @return mixed
             */
            protected function request_currency_conversion( string $url, array $data, array $headers = array() ) {
                return chttp(
                    array(
                        'do'   => 'POST',
                        'url'  => $url,
                        'data' => $data,
                        'qt'   => $headers,
                    )
                );
            }

            /**
             * Execute Pelago v2.0 order creation HTTP call (isolated for clean transport & testability).
             *
             * @param string $url      Pelago create order URL.
             * @param string $jsonBody JSON encoded request payload.
             * @param array  $headers  HTTP headers.
             * @return mixed
             */
            protected function request_pelago_create_order( string $url, string $jsonBody, array $headers ) {
                return wPost( $url, $jsonBody, $headers );
            }

            /**
             * Process checkout payment and redirect customer to whitelisted Pelago cashier.
             *
             * @param int|string $order_id WooCommerce order ID.
             * @return array
             */
            public function process_payment( $order_id ): array {
                $order = null;
                try {
                    $order = wc_get_order( $order_id );
                    if ( ! $order || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
                        writeLog( $this->testMode, 'Invalid order ID during process_payment', array( 'order_id' => $order_id ) );
                        wc_add_notice( 'Order does not exist, please try again!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $is_test_mode   = ( $this->testMode === 'yes' );
                    $default_pgpay  = $is_test_mode ? 'https://pgpay-stage.weroam.xyz' : 'https://pgpay.weroam.xyz';
                    $override_pgpay = pelago_resolve_config_value( array( 'PELAGO_PGPAY_API_URL', 'PGPAY_API_URL' ), '' );
                    $api_url        = ( $override_pgpay !== '' && pelago_is_https_url( $override_pgpay ) )
                        ? rtrim( $override_pgpay, '/' )
                        : $default_pgpay;
                    $pelago_api_url = $is_test_mode ? 'https://stage-api.pelagotech.com' : 'https://api.pelagotech.com';

                    $required_configs = array(
                        'merchantId'        => 'merchantId is not set',
                        'appKey'            => 'appKey is not set',
                        'merchantPrikey'    => 'merchantPrikey is not set',
                        'platformPublicKey' => 'platformPublicKey is not set',
                    );

                    foreach ( $required_configs as $config => $error_msg ) {
                        if ( trim( (string) $this->$config ) === '' ) {
                            $order->add_order_note( 'PelagoPay configuration error: ' . $error_msg );
                            writeLog( $this->testMode, 'Configuration missing: ' . $config, array( 'order_id' => $order->get_id() ) );
                            wc_add_notice( 'Payment configuration error, please contact merchant!', 'error' );
                            return array( 'result' => 'failure' );
                        }
                    }

                    $store_total      = $order->get_total();
                    $payment_currency = strtolower( trim( (string) $order->get_currency() ) );

                    $currency_data = array(
                        'order_id'     => $order->get_id(),
                        'currencyCode' => $payment_currency,
                        'total_amount' => $store_total,
                    );

                    $pgpay_headers = array();
                    if ( $this->pgpayToken !== '' ) {
                        $pgpay_headers[] = 'X-Pgpay-Token: ' . $this->pgpayToken;
                    }

                    $raw_currency_res = $this->request_currency_conversion(
                        $api_url . '/api/currency_to_usd',
                        $currency_data,
                        $pgpay_headers
                    );
                    $res              = ( is_string( $raw_currency_res ) && $raw_currency_res !== '' )
                        ? json_decode( $raw_currency_res, true )
                        : null;

                    if ( ! is_array( $res ) || ! isset( $res['code'] ) || $res['code'] !== 1 || ! isset( $res['data'] ) ) {
                        $error_msg = ( is_array( $res ) && isset( $res['msg'] ) && is_string( $res['msg'] ) )
                            ? sanitize_text_field( $res['msg'] )
                            : 'Currency conversion failed';
                        $order->add_order_note( 'Currency conversion failed: ' . $error_msg );
                        writeLog( $this->testMode, 'Currency conversion failed', array( 'order_id' => $order->get_id(), 'response' => $res ) );
                        wc_add_notice( 'Currency conversion failed, please try again later!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    // Normalize converted USD amount to canonical 2-decimal string (rejects < 0.01 or non-numeric).
                    $expected_usd = pelago_format_usd_amount( $res['data'] );
                    if ( $expected_usd === null ) {
                        $order->add_order_note( 'Currency conversion returned invalid USD amount.' );
                        writeLog(
                            $this->testMode,
                            'Invalid converted USD amount rejected',
                            array( 'order_id' => $order->get_id(), 'raw_amount' => $res['data'] )
                        );
                        wc_add_notice( 'Currency conversion failed, please try again later!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $merchant_order_id = $order->get_id() . '_' . time();

                    // Persist expected USD amount & merchantOrderId BEFORE remote call for strong callback binding.
                    $order->update_meta_data( '_pelago_expected_usd_amount', $expected_usd );
                    $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                    $order->update_meta_data( '_pelago_expected_currency', 'USD' );
                    $order->save();

                    $da0 = array(
                        'merchantId'      => (string) $this->merchantId,
                        'merchantOrderId' => $merchant_order_id,
                        'orderAmount'     => $expected_usd,
                        'orderCurrency'   => 'USD',
                        'notifyUrl'       => (string) $this->callBackUrl,
                    );

                    $sData = arr2SignStr( $da0 );
                    $sign  = encodeSHA256withRSA( $sData, $this->merchantPrikey );
                    if ( ! is_string( $sign ) || $sign === '' ) {
                        $order->add_order_note( 'PelagoPay request signing failed.' );
                        writeLog( $this->testMode, 'RSA signing failed during process_payment', array( 'order_id' => $order->get_id() ) );
                        wc_add_notice( 'Payment configuration error, please contact merchant!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $url       = $pelago_api_url . '/openapi/v2.0/order/create';
                    $post_data = array(
                        'data'      => $da0,
                        'signature' => $sign,
                    );

                    $headers  = array(
                        'Content-Type: application/json',
                        'X-App-Key: ' . $this->appKey,
                    );
                    $jsonBody = function_exists( 'wp_json_encode' ) ? wp_json_encode( $post_data ) : json_encode( $post_data );

                    $raw_pelago = $this->request_pelago_create_order( $url, (string) $jsonBody, $headers );
                    $php_result = ( is_string( $raw_pelago ) && $raw_pelago !== '' )
                        ? json_decode( $raw_pelago, true )
                        : null;

                    if ( ! is_array( $php_result ) || ! isset( $php_result['code'] ) || $php_result['code'] !== 0 ) {
                        $upstream_msg = ( is_array( $php_result ) && isset( $php_result['msg'] ) && is_string( $php_result['msg'] ) )
                            ? sanitize_text_field( $php_result['msg'] )
                            : 'Order creation request failed';
                        $order->add_order_note( 'PelagoPay create order failed: ' . $upstream_msg );
                        writeLog( $this->testMode, 'Pelago create order failed', array( 'order_id' => $order->get_id(), 'response' => $php_result ) );
                        wc_add_notice( 'Payment request failed, please try again later!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $redirect_url = isset( $php_result['data']['redirectUrl'] ) && is_string( $php_result['data']['redirectUrl'] )
                        ? trim( $php_result['data']['redirectUrl'] )
                        : '';

                    if ( $redirect_url === '' || ! pelago_is_valid_redirect_url( $redirect_url ) ) {
                        $order->add_order_note( 'PelagoPay rejected invalid or non-whitelisted redirectUrl.' );
                        writeLog(
                            $this->testMode,
                            'Rejected invalid or non-whitelisted redirectUrl',
                            array(
                                'order_id'    => $order->get_id(),
                                'redirectUrl' => $redirect_url,
                            )
                        );
                        wc_add_notice( 'Payment link verification failed, please contact merchant!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    if ( ! empty( $php_result['data']['pelagoOrderId'] ) && is_string( $php_result['data']['pelagoOrderId'] ) ) {
                        $order->update_meta_data( '_pelago_order_id', sanitize_text_field( $php_result['data']['pelagoOrderId'] ) );
                        $order->save();
                    }

                    return array(
                        'result'   => 'success',
                        'redirect' => $redirect_url,
                    );
                } catch ( \Throwable $e ) {
                    $error_msg = 'Payment processing exception: ' . $e->getMessage();
                    writeLog(
                        $this->testMode,
                        $error_msg,
                        array(
                            'file' => $e->getFile(),
                            'line' => $e->getLine(),
                        )
                    );

                    if ( is_object( $order ) && method_exists( $order, 'add_order_note' ) ) {
                        $order->add_order_note( 'PelagoPay payment processing exception occurred.' );
                    }

                    wc_add_notice( 'Payment processing exception occurred, please contact merchant!', 'error' );
                    return array(
                        'result'   => 'failure',
                        'messages' => home_notice( 'Payment processing exception occurred, please contact merchant!' ),
                    );
                }
            }

            /**
             * Read raw request body from php://input (isolated so unit tests can count stream reads).
             *
             * @return string
             */
            protected function read_php_input_stream(): string {
                $raw = @file_get_contents( 'php://input', false, null, 0, 65537 );
                return is_string( $raw ) ? $raw : '';
            }

            /**
             * Inject or reset cached IPN raw body (used to guarantee single php://input read and enable unit testing).
             *
             * @param string|null $rawBody Raw JSON string, or null to reset cache.
             * @return void
             */
            public function set_ipn_raw_body( ?string $rawBody ): void {
                $this->cachedIpnRawBody        = $rawBody;
                $this->cachedIpnPayload        = null;
                $this->cachedIpnSignatureValid = null;
            }

            /**
             * Read php://input at most ONCE per IPN lifecycle and cache decoded JSON array.
             *
             * @return array|null
             */
            protected function get_ipn_payload(): ?array {
                if ( $this->cachedIpnPayload !== null ) {
                    return is_array( $this->cachedIpnPayload ) ? $this->cachedIpnPayload : null;
                }

                if ( $this->cachedIpnRawBody === null ) {
                    $this->cachedIpnRawBody = $this->read_php_input_stream();
                }

                if ( $this->cachedIpnRawBody === '' || strlen( $this->cachedIpnRawBody ) > 65536 ) {
                    $this->cachedIpnPayload = false;
                    return null;
                }

                $decoded                = json_decode( $this->cachedIpnRawBody, true );
                $this->cachedIpnPayload = is_array( $decoded ) ? $decoded : false;

                return is_array( $this->cachedIpnPayload ) ? $this->cachedIpnPayload : null;
            }

            /**
             * Check IPN request structure and strict RSA-SHA256 signature (single-read cached php://input).
             *
             * @return bool
             */
            public function check_ipn_request_is_valid(): bool {
                if ( is_bool( $this->cachedIpnSignatureValid ) ) {
                    return $this->cachedIpnSignatureValid;
                }

                $data = $this->get_ipn_payload();
                if (
                    empty( $data ) ||
                    ! isset( $data['data'] ) ||
                    ! is_array( $data['data'] ) ||
                    empty( $data['data'] ) ||
                    ! isset( $data['signature'] ) ||
                    ! is_string( $data['signature'] ) ||
                    trim( $data['signature'] ) === ''
                ) {
                    writeLog( $this->testMode, 'IPN validation failed: missing required fields', array() );
                    $this->cachedIpnSignatureValid = false;
                    return false;
                }

                try {
                    $signatureData = $data['data'];
                    $signature     = $data['signature'];

                    $isValid = verifySHA256withRSA(
                        arr2SignStr( $signatureData, '' ),
                        $signature,
                        (string) $this->platformPublicKey
                    );

                    if ( $isValid !== true ) {
                        writeLog(
                            $this->testMode,
                            'IPN validation failed: invalid signature',
                            array( 'merchantOrderId' => $signatureData['merchantOrderId'] ?? '' )
                        );
                        $this->cachedIpnSignatureValid = false;
                        return false;
                    }

                    writeLog(
                        $this->testMode,
                        'IPN signature validation successful',
                        array( 'merchantOrderId' => $signatureData['merchantOrderId'] ?? '' )
                    );
                    $this->cachedIpnSignatureValid = true;
                    return true;
                } catch ( \Throwable $e ) {
                    writeLog( $this->testMode, 'IPN validation error: ' . $e->getMessage(), array() );
                    $this->cachedIpnSignatureValid = false;
                    return false;
                }
            }

            /**
             * Core IPN processor with strict RSA check, strong order/amount/currency/merchantOrderId binding, and idempotency.
             *
             * @return array{ok:bool,http_code:int,body:string}
             */
            public function handle_ipn_request(): array {
                $order = null;
                try {
                    $res_data = $this->get_ipn_payload();
                    if ( empty( $res_data ) ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'null' );
                    }
                    if ( empty( $res_data['data'] ) || ! is_array( $res_data['data'] ) ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:no data' );
                    }
                    $arrOrderData = $res_data['data'];
                    if ( empty( $arrOrderData['merchantOrderId'] ) || ! is_string( $arrOrderData['merchantOrderId'] ) ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:no merchantOrderId' );
                    }
                    if ( empty( $res_data['signature'] ) || ! is_string( $res_data['signature'] ) ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:no signature' );
                    }

                    // Enforce strict RSA-SHA256 verification (reuses cached verification if check_ipn_request_is_valid already ran).
                    if ( ! $this->check_ipn_request_is_valid() ) {
                        writeLog( $this->testMode, 'Signature verification failed in handle_ipn_request', $res_data );
                        return array( 'ok' => false, 'http_code' => 403, 'body' => 'failed:signature not match' );
                    }

                    $merchant_order_id = trim( $arrOrderData['merchantOrderId'] );
                    if ( ! preg_match( '/^([1-9]\d*)_([A-Za-z0-9_-]{1,28})$/', $merchant_order_id, $idMatches ) ) {
                        writeLog( $this->testMode, 'IPN rejected: malformed merchantOrderId', array( 'merchantOrderId' => $merchant_order_id ) );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid merchantOrderId' );
                    }
                    $client_order_id = (int) $idMatches[1];

                    $order = wc_get_order( $client_order_id );
                    if (
                        ! $order ||
                        ! is_object( $order ) ||
                        ! method_exists( $order, 'get_id' ) ||
                        (int) $order->get_id() !== $client_order_id ||
                        ( method_exists( $order, 'get_type' ) && $order->get_type() !== 'shop_order' )
                    ) {
                        writeLog( $this->testMode, 'IPN rejected: order not found', array( 'merchantOrderId' => $merchant_order_id ) );
                        return array( 'ok' => false, 'http_code' => 404, 'body' => 'failed:order not found' );
                    }

                    // 1. Verify order payment method belongs to Pelago gateway.
                    $order_payment_method = strtolower( trim( (string) $order->get_payment_method() ) );
                    if ( ! in_array( $order_payment_method, array( $this->id, 'pelago' ), true ) ) {
                        writeLog(
                            $this->testMode,
                            'IPN rejected: payment method mismatch',
                            array(
                                'order_id'       => $client_order_id,
                                'payment_method' => $order_payment_method,
                            )
                        );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:payment method mismatch' );
                    }

                    // 2. Verify merchantId matches configured gateway merchantId when present in callback.
                    if ( isset( $arrOrderData['merchantId'] ) && trim( (string) $arrOrderData['merchantId'] ) !== '' ) {
                        $configured_merchant = trim( (string) $this->merchantId );
                        $callback_merchant   = trim( (string) $arrOrderData['merchantId'] );
                        if ( $configured_merchant === '' || ! hash_equals( $configured_merchant, $callback_merchant ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: merchantId mismatch',
                                array(
                                    'order_id'          => $client_order_id,
                                    'callback_merchant' => $callback_merchant,
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:merchantId mismatch' );
                        }
                    }

                    // 3. Verify merchantOrderId exact match against saved meta (with strict prefix fallback only for legacy pre-meta orders).
                    $saved_merchant_order_id = trim( (string) $order->get_meta( '_pelago_merchant_order_id', true ) );
                    if ( $saved_merchant_order_id !== '' ) {
                        if ( ! hash_equals( $saved_merchant_order_id, $merchant_order_id ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: merchantOrderId mismatch against order meta',
                                array(
                                    'order_id' => $client_order_id,
                                    'expected' => $saved_merchant_order_id,
                                    'received' => $merchant_order_id,
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:merchantOrderId mismatch' );
                        }
                    } else {
                        $legacyPattern = '/^' . preg_quote( (string) $client_order_id, '/' ) . '_\d{9,13}$/';
                        if ( ! preg_match( $legacyPattern, $merchant_order_id ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: legacy merchantOrderId prefix/timestamp invalid',
                                array(
                                    'order_id' => $client_order_id,
                                    'received' => $merchant_order_id,
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:merchantOrderId invalid' );
                        }
                    }

                    // 4. Verify callback currency & amount against expected USD amount (tolerance <= 0.01).
                    $isFiatPayment = ! empty( $arrOrderData['scenarioCode'] ) && ! empty( $arrOrderData['pelagoOrderId'] );

                    $expected_currency = strtoupper( trim( (string) $order->get_meta( '_pelago_expected_currency', true ) ) );
                    if ( $expected_currency === '' ) {
                        $expected_currency = 'USD';
                    }

                    $callback_currency = '';
                    if ( isset( $arrOrderData['orderCurrency'] ) && trim( (string) $arrOrderData['orderCurrency'] ) !== '' ) {
                        $callback_currency = strtoupper( trim( (string) $arrOrderData['orderCurrency'] ) );
                    } elseif ( isset( $arrOrderData['currency'] ) && trim( (string) $arrOrderData['currency'] ) !== '' ) {
                        $callback_currency = strtoupper( trim( (string) $arrOrderData['currency'] ) );
                    }

                    if ( $isFiatPayment && $callback_currency === '' ) {
                        writeLog( $this->testMode, 'IPN rejected: missing orderCurrency in fiat callback', array( 'order_id' => $client_order_id ) );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:currency missing' );
                    }
                    if ( $callback_currency !== '' && $callback_currency !== $expected_currency ) {
                        writeLog(
                            $this->testMode,
                            'IPN rejected: currency mismatch',
                            array(
                                'order_id' => $client_order_id,
                                'expected' => $expected_currency,
                                'received' => $callback_currency,
                            )
                        );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:currency mismatch' );
                    }

                    $saved_expected_usd = trim( (string) $order->get_meta( '_pelago_expected_usd_amount', true ) );
                    $expected_usd_num   = null;
                    if ( $saved_expected_usd !== '' ) {
                        $expected_usd_num = pelago_parse_positive_decimal( $saved_expected_usd );
                    } elseif ( strtoupper( trim( (string) $order->get_currency() ) ) === 'USD' ) {
                        // Legacy pre-meta in-flight USD order fallback.
                        $expected_usd_num = pelago_parse_positive_decimal( $order->get_total() );
                    }

                    if ( $expected_usd_num === null ) {
                        writeLog(
                            $this->testMode,
                            'IPN rejected: missing expected USD amount for order verification',
                            array( 'order_id' => $client_order_id )
                        );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:expected amount unavailable' );
                    }

                    $callback_amount = $arrOrderData['orderAmount'] ?? ( $arrOrderData['amount'] ?? null );
                    if ( ! pelago_amounts_match_within_tolerance( $callback_amount, $expected_usd_num, 0.01 ) ) {
                        writeLog(
                            $this->testMode,
                            'IPN rejected: callback amount mismatch',
                            array(
                                'order_id' => $client_order_id,
                                'expected' => $expected_usd_num,
                                'received' => $callback_amount,
                            )
                        );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                    }

                    writeLog(
                        $this->testMode,
                        'IPN binding verification passed',
                        array(
                            'order_id'        => $client_order_id,
                            'merchantOrderId' => $merchant_order_id,
                            'orderStatus'     => $arrOrderData['orderStatus'] ?? null,
                            'payStatus'       => $arrOrderData['payStatus'] ?? null,
                        )
                    );

                    // 5. Idempotency guard: never downgrade or re-settle already paid/completed/refunded orders.
                    $current_status = strtolower( trim( (string) $order->get_status() ) );
                    $already_paid   = ( method_exists( $order, 'is_paid' ) && $order->is_paid() )
                        || in_array( $current_status, array( 'processing', 'completed', 'refunded' ), true );

                    if ( $already_paid ) {
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    // Deduplicate identical repeated non-terminal webhook deliveries.
                    $event_fingerprint = hash(
                        'sha256',
                        implode(
                            '|',
                            array(
                                $merchant_order_id,
                                $isFiatPayment ? 'fiat' : 'crypto',
                                (string) ( $arrOrderData['orderStatus'] ?? '' ),
                                (string) ( $arrOrderData['payStatus'] ?? '' ),
                            )
                        )
                    );
                    $last_fingerprint  = (string) $order->get_meta( '_pelago_last_ipn_hash', true );
                    if ( $last_fingerprint !== '' && hash_equals( $last_fingerprint, $event_fingerprint ) ) {
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    // Lock legacy order to first verified merchantOrderId.
                    if ( $saved_merchant_order_id === '' ) {
                        $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                    }

                    $pelago_tx_id = '';
                    if ( ! empty( $arrOrderData['pelagoOrderId'] ) && is_scalar( $arrOrderData['pelagoOrderId'] ) ) {
                        $pelago_tx_id = sanitize_text_field( (string) $arrOrderData['pelagoOrderId'] );
                    } elseif ( ! empty( $arrOrderData['orderId'] ) && is_scalar( $arrOrderData['orderId'] ) ) {
                        $pelago_tx_id = sanitize_text_field( (string) $arrOrderData['orderId'] );
                    }

                    if ( $isFiatPayment ) {
                        if ( ! isset( $arrOrderData['orderStatus'] ) || ! is_numeric( $arrOrderData['orderStatus'] ) ) {
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid orderStatus' );
                        }
                        // Fiat payment orderStatus: 0=Created, 1=Pending, 2=Success, 3=Timeout, 4=Cancelled.
                        $fiatStatus = (int) $arrOrderData['orderStatus'];
                        switch ( $fiatStatus ) {
                            case 2:
                                if ( $pelago_tx_id !== '' && method_exists( $order, 'set_transaction_id' ) ) {
                                    $order->set_transaction_id( $pelago_tx_id );
                                }
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                $order->update_status( 'processing', 'Fiat payment successful.' );
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 3:
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                if ( $current_status !== 'failed' ) {
                                    $order->update_status( 'failed', 'Fiat payment timeout.' );
                                }
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 4:
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                if ( $current_status !== 'cancelled' ) {
                                    $order->update_status( 'cancelled', 'Fiat payment cancelled.' );
                                }
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 0:
                            case 1:
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                $order->add_order_note( 'Fiat payment pending (status: ' . $fiatStatus . ').' );
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            default:
                                $order->add_order_note( 'PelagoPay Fiat Gateway Error: unknown status ' . $fiatStatus );
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:PelagoPay Fiat Gateway Error' );
                        }
                    }

                    // Crypto payment orderStatus: 0=Pending, 1=Success, 2=Timeout, 3=Cancelled, 4=Failed, 10=Exchange Pending, 11=Exchange Success, 12=Exchange Failed.
                    if ( ! isset( $arrOrderData['orderStatus'] ) || ! is_numeric( $arrOrderData['orderStatus'] ) ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid orderStatus' );
                    }
                    $cryptoStatus = (int) $arrOrderData['orderStatus'];

                    if ( $cryptoStatus !== 1 ) {
                        if ( $cryptoStatus === 2 || $cryptoStatus === 12 ) {
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            if ( $current_status !== 'failed' ) {
                                $order->update_status( 'failed', 'Order is timeout.' );
                            }
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $cryptoStatus === 3 ) {
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            if ( $current_status !== 'cancelled' ) {
                                $order->update_status( 'cancelled', 'Order is cancelled.' );
                            }
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $cryptoStatus === 4 ) {
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            $order->add_order_note( 'Order is refund.' );
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $cryptoStatus === 0 || $cryptoStatus === 10 ) {
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            $order->add_order_note( 'Crypto payment pending (status: ' . $cryptoStatus . ').' );
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }

                        $order->add_order_note( 'PelagoPay PaymentGateWay Error : please contact the provider !' );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:PelagoPay PaymentGateWay Error' );
                    }

                    $payStatus = isset( $arrOrderData['payStatus'] ) && is_numeric( $arrOrderData['payStatus'] )
                        ? (int) $arrOrderData['payStatus']
                        : -1;

                    // When marking paid, also verify paidAmount (if provided) covers expected USD within 0.01 tolerance.
                    if ( in_array( $payStatus, array( 2, 3 ), true ) && isset( $arrOrderData['paidAmount'] ) && trim( (string) $arrOrderData['paidAmount'] ) !== '' ) {
                        $paid_num = pelago_parse_positive_decimal( $arrOrderData['paidAmount'] );
                        if ( $paid_num === null || round( $paid_num - $expected_usd_num, 6 ) < -0.01 ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: paidAmount below expected USD amount',
                                array(
                                    'order_id'   => $client_order_id,
                                    'expected'   => $expected_usd_num,
                                    'paidAmount' => $arrOrderData['paidAmount'],
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:paidAmount insufficient' );
                        }
                    }

                    if ( $payStatus === 2 ) {
                        if ( $pelago_tx_id !== '' && method_exists( $order, 'set_transaction_id' ) ) {
                            $order->set_transaction_id( $pelago_tx_id );
                        }
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        $order->update_status( 'processing', 'Order has been paid.' );
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }
                    if ( $payStatus === 3 ) {
                        if ( $pelago_tx_id !== '' && method_exists( $order, 'set_transaction_id' ) ) {
                            $order->set_transaction_id( $pelago_tx_id );
                        }
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        $order->update_status( 'processing', 'Order has been paid(over pay).' );
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }
                    if ( $payStatus === 1 ) {
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        if ( $current_status !== 'failed' ) {
                            $order->update_status( 'failed', 'Order is failed(not enough payment).' );
                        }
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }
                    if ( $payStatus === 0 ) {
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        $order->add_order_note( 'Not Paid !' );
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                    $order->update_status( 'pending', 'Order has been paid(waiting).' );
                    $order->save();
                    return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                } catch ( \Throwable $e ) {
                    writeLog(
                        $this->testMode,
                        'IPN exception: ' . $e->getMessage(),
                        array(
                            'file' => $e->getFile(),
                            'line' => $e->getLine(),
                        )
                    );
                    if ( is_object( $order ) && method_exists( $order, 'add_order_note' ) ) {
                        $order->add_order_note( 'Something went wrong, please contact the merchant for handling(60041)!' );
                    }
                    return array( 'ok' => false, 'http_code' => 500, 'body' => 'failed:internal error' );
                }
            }

            /**
             * Emit IPN HTTP response and terminate request.
             *
             * @param string $body     Response text.
             * @param int    $httpCode HTTP status code.
             * @return void
             */
            protected function send_ipn_response( string $body, int $httpCode = 200 ): void {
                if ( function_exists( 'status_header' ) ) {
                    status_header( $httpCode );
                }
                exit( $body );
            }

            /**
             * Process verified IPN notification.
             *
             * @return void
             */
            public function successful_request() {
                $result = $this->handle_ipn_request();
                $this->send_ipn_response( $result['body'], $result['http_code'] );
            }

            public function thank_you_page() {
                if ( ! empty( $this->instructions ) ) {
                    echo wp_kses_post( wpautop( (string) $this->instructions ) );
                }
            }

            /**
             * WooCommerce IPN endpoint callback (?wc-api=wc_pelagopay_gateway).
             *
             * @return void
             */
            public function check_ipn_response() {
                if ( ob_get_level() > 0 ) {
                    @ob_clean();
                }

                writeLog( $this->testMode, 'IPN callback received', array() );

                if ( $this->check_ipn_request_is_valid() ) {
                    $this->successful_request();
                    $this->set_ipn_raw_body( null );
                } else {
                    writeLog( $this->testMode, 'IPN validation failed at entry', array() );
                    $this->set_ipn_raw_body( null );
                    wp_die(
                        'PelagoPay IPN Request Failure - Invalid signature or missing data',
                        'PelagoPay IPN Error',
                        array( 'response' => 403 )
                    );
                }
            }
        }
    }
}

// Register the payment gateway with WooCommerce.
add_filter( 'woocommerce_payment_gateways', 'add_to_woo_pelago_payment_gateway' );

// Add plugin settings link.
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'wc_pelago_payment_plugin_links' );
