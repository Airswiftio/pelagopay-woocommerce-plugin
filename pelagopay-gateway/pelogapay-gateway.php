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
            protected const MAX_STORED_ATTEMPTS = 20;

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

                // Register loaded runtime secret values so free-text error logging scrubs accidental upstream echoes.
                pelago_register_runtime_secret( $this->appKey );
                pelago_register_runtime_secret( $this->merchantPrikey );
                pelago_register_runtime_secret( $this->pgpayToken );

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
             * Acquire per-order database advisory mutex (MySQL GET_LOCK) to serialize concurrent IPN/checkout writes.
             *
             * @param int $orderId        WooCommerce order ID.
             * @param int $timeoutSeconds Maximum wait time in seconds.
             * @return bool True if lock acquired, false on timeout/error.
             */
            protected function acquire_order_mutex( int $orderId, int $timeoutSeconds = 10 ): bool {
                global $wpdb;
                $lockName = 'pelago_ipn_' . $orderId;
                if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
                    $acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lockName, $timeoutSeconds ) );
                    return (string) $acquired === '1';
                }
                // Fail-closed if WordPress database connection is unavailable so concurrent writes never bypass mutual exclusion.
                return false;
            }

            /**
             * Release per-order database advisory mutex (MySQL RELEASE_LOCK).
             *
             * @param int $orderId WooCommerce order ID.
             * @return void
             */
            protected function release_order_mutex( int $orderId ): void {
                global $wpdb;
                $lockName = 'pelago_ipn_' . $orderId;
                if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
                    $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
                }
            }

            /**
             * Clear WordPress/WooCommerce object caches and reload fresh order state inside order mutex.
             *
             * @param int $orderId WooCommerce order ID.
             * @return mixed Fresh WC_Order object or false.
             */
            protected function reload_order_fresh( int $orderId ) {
                if ( function_exists( 'clean_post_cache' ) ) {
                    clean_post_cache( $orderId );
                }
                if ( class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
                    \WC_Cache_Helper::invalidate_cache_group( 'orders' );
                }
                if ( function_exists( 'wp_cache_delete' ) ) {
                    wp_cache_delete( 'order-' . $orderId, 'orders' );
                    wp_cache_delete( $orderId, 'posts' );
                    wp_cache_delete( $orderId, 'post_meta' );
                }
                return wc_get_order( $orderId );
            }

            /**
             * Read append-only payment attempts map from order meta (supports array or JSON string storage).
             * Also migrates any single `_pelago_merchant_order_id` entry if present.
             *
             * @param object $order WooCommerce order instance.
             * @return array<string,array<string,mixed>>
             */
            protected function get_order_payment_attempts( $order ): array {
                $raw      = $order->get_meta( '_pelago_payment_attempts', true );
                $attempts = array();

                if ( is_array( $raw ) ) {
                    $attempts = $raw;
                } elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
                    $decoded = json_decode( $raw, true );
                    if ( is_array( $decoded ) ) {
                        $attempts = $decoded;
                    }
                }

                $normalized = array();
                foreach ( $attempts as $moid => $info ) {
                    $moidKey = trim( (string) $moid );
                    if ( $moidKey === '' || ! is_array( $info ) ) {
                        continue;
                    }
                    $normalized[ $moidKey ] = $info;
                }

                // Backward compatibility with single-meta orders created prior to multi-attempt map.
                $singleMoid = trim( (string) $order->get_meta( '_pelago_merchant_order_id', true ) );
                $singleUsd  = trim( (string) $order->get_meta( '_pelago_expected_usd_amount', true ) );
                $singleCur  = strtoupper( trim( (string) $order->get_meta( '_pelago_expected_currency', true ) ) );
                if ( $singleMoid !== '' && ! isset( $normalized[ $singleMoid ] ) && $singleUsd !== '' ) {
                    $normalized[ $singleMoid ] = array(
                        'expected_usd' => $singleUsd,
                        'currency'     => ( $singleCur !== '' ) ? $singleCur : 'USD',
                        'created_at'   => 0,
                        'state'        => 'legacy_single',
                    );
                }

                return $normalized;
            }

            /**
             * Determine whether an attempt record has reached a confirmed non-settleable terminal failure/timeout/cancel state.
             *
             * @param array $attempt Attempt metadata array.
             * @return bool
             */
            protected function is_terminal_failed_attempt( array $attempt ): bool {
                if ( ! empty( $attempt['terminal'] ) ) {
                    return true;
                }
                $state = isset( $attempt['state'] ) ? strtolower( trim( (string) $attempt['state'] ) ) : '';
                return in_array(
                    $state,
                    array( 'create_failed', 'timeout', 'cancelled', 'failed', 'exchange_failed' ),
                    true
                );
            }

            /**
             * Persist payment attempts map (stored as JSON string for consistent WP postmeta / HPOS / test stub behavior).
             * ONLY prunes oldest confirmed-terminal (`terminal === true`) entries when count exceeds MAX_STORED_ATTEMPTS;
             * NEVER evicts active/pending or settled attempts!
             *
             * @param object $order    WooCommerce order instance.
             * @param array  $attempts Map of merchantOrderId => attempt metadata.
             * @return void
             */
            protected function save_order_payment_attempts( $order, array $attempts ): void {
                if ( count( $attempts ) > self::MAX_STORED_ATTEMPTS ) {
                    $settledMoid = trim( (string) $order->get_meta( '_pelago_settled_merchant_order_id', true ) );
                    foreach ( array_keys( $attempts ) as $moid ) {
                        if ( count( $attempts ) <= self::MAX_STORED_ATTEMPTS ) {
                            break;
                        }
                        if ( $settledMoid !== '' && hash_equals( $settledMoid, (string) $moid ) ) {
                            continue;
                        }
                        $info = $attempts[ $moid ];
                        if ( is_array( $info ) && ( ( $info['state'] ?? '' ) !== 'settled' ) && $this->is_terminal_failed_attempt( $info ) ) {
                            unset( $attempts[ $moid ] );
                        }
                    }
                }

                $encoded = function_exists( 'wp_json_encode' )
                    ? wp_json_encode( $attempts, JSON_UNESCAPED_SLASHES )
                    : json_encode( $attempts, JSON_UNESCAPED_SLASHES );

                $order->update_meta_data( '_pelago_payment_attempts', is_string( $encoded ) ? $encoded : '{}' );
            }

            /**
             * Mark a specific attempt as confirmed-terminal (`terminal = true`) inside the order mutex.
             *
             * @param int    $orderId         WooCommerce order ID.
             * @param string $merchantOrderId Attempt identifier.
             * @param string $terminalState   Terminal reason (e.g. create_failed, invalid_redirect).
             * @return void
             */
            protected function mark_attempt_terminal_under_mutex( int $orderId, string $merchantOrderId, string $terminalState ): void {
                if ( $merchantOrderId === '' || ! $this->acquire_order_mutex( $orderId, 10 ) ) {
                    return;
                }
                try {
                    $freshOrder = $this->reload_order_fresh( $orderId );
                    if ( ! is_object( $freshOrder ) ) {
                        return;
                    }
                    $attempts = $this->get_order_payment_attempts( $freshOrder );
                    if ( isset( $attempts[ $merchantOrderId ] ) && is_array( $attempts[ $merchantOrderId ] ) ) {
                        if ( ( $attempts[ $merchantOrderId ]['state'] ?? '' ) !== 'settled' ) {
                            $attempts[ $merchantOrderId ]['state']    = $terminalState;
                            $attempts[ $merchantOrderId ]['terminal'] = true;
                            $this->save_order_payment_attempts( $freshOrder, $attempts );
                            $freshOrder->save();
                        }
                    }
                } finally {
                    $this->release_order_mutex( $orderId );
                }
            }

            /**
             * Generate a collision-free `<orderId>_<unixTs>[_<seq>]` merchantOrderId within max 32 chars.
             *
             * @param int   $orderId          WooCommerce order ID.
             * @param array $existingAttempts Existing attempts map on order.
             * @return string
             */
            protected function generate_unique_merchant_order_id( int $orderId, array $existingAttempts ): string {
                $base      = $orderId . '_' . time();
                $candidate = $base;
                $seq       = 1;
                while ( isset( $existingAttempts[ $candidate ] ) ) {
                    $candidate = $base . '_' . $seq;
                    $seq++;
                }
                return $candidate;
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
                        'time' => PELAGO_CURRENCY_HTTP_TIMEOUT,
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

                    $numeric_order_id = (int) $order->get_id();
                    $is_test_mode     = ( $this->testMode === 'yes' );
                    $default_pgpay    = $is_test_mode ? 'https://pgpay-stage.weroam.xyz' : 'https://pgpay.weroam.xyz';
                    $override_pgpay   = pelago_resolve_config_value( array( 'PELAGO_PGPAY_API_URL', 'PGPAY_API_URL' ), '' );
                    $api_url          = ( $override_pgpay !== '' && pelago_is_https_url( $override_pgpay ) )
                        ? rtrim( $override_pgpay, '/' )
                        : $default_pgpay;
                    $pelago_api_url   = $is_test_mode ? 'https://stage-api.pelagotech.com' : 'https://api.pelagotech.com';

                    $required_configs = array(
                        'merchantId'        => 'merchantId is not set',
                        'appKey'            => 'appKey is not set',
                        'merchantPrikey'    => 'merchantPrikey is not set',
                        'platformPublicKey' => 'platformPublicKey is not set',
                    );

                    foreach ( $required_configs as $config => $error_msg ) {
                        if ( trim( (string) $this->$config ) === '' ) {
                            $order->add_order_note( 'PelagoPay configuration error: ' . $error_msg );
                            writeLog( $this->testMode, 'Configuration missing: ' . $config, array( 'order_id' => $numeric_order_id ) );
                            wc_add_notice( 'Payment configuration error, please contact merchant!', 'error' );
                            return array( 'result' => 'failure' );
                        }
                    }

                    $store_total      = $order->get_total();
                    $payment_currency = strtolower( trim( (string) $order->get_currency() ) );

                    $currency_data = array(
                        'order_id'     => $numeric_order_id,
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
                        $upstream_code = is_array( $res ) && isset( $res['code'] ) ? $res['code'] : null;
                        $order->add_order_note( 'Currency conversion failed.' );
                        writeLog(
                            $this->testMode,
                            'Currency conversion failed',
                            array(
                                'order_id'      => $numeric_order_id,
                                'upstream_code' => $upstream_code,
                            )
                        );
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
                            array( 'order_id' => $numeric_order_id )
                        );
                        wc_add_notice( 'Currency conversion failed, please try again later!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    // Validate private key signing capability BEFORE mutating order attempts metadata.
                    $probe_sign = encodeSHA256withRSA( 'pelago_sign_probe', $this->merchantPrikey );
                    if ( ! is_string( $probe_sign ) || $probe_sign === '' ) {
                        $order->add_order_note( 'PelagoPay request signing failed.' );
                        writeLog( $this->testMode, 'RSA signing failed during process_payment', array( 'order_id' => $numeric_order_id ) );
                        wc_add_notice( 'Payment configuration error, please contact merchant!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    // Append new attempt inside per-order mutex without overwriting previous valid attempts!
                    if ( ! $this->acquire_order_mutex( $numeric_order_id, 10 ) ) {
                        writeLog( $this->testMode, 'Failed to acquire order mutex during process_payment', array( 'order_id' => $numeric_order_id ) );
                        wc_add_notice( 'Order is currently being processed, please wait a moment!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $merchant_order_id = '';
                    try {
                        $freshOrder = $this->reload_order_fresh( $numeric_order_id );
                        if ( is_object( $freshOrder ) ) {
                            $order = $freshOrder;
                        }
                        $statusNow = strtolower( trim( (string) $order->get_status() ) );
                        if (
                            ( method_exists( $order, 'is_paid' ) && $order->is_paid() ) ||
                            in_array( $statusNow, array( 'processing', 'completed', 'refunded' ), true )
                        ) {
                            wc_add_notice( 'This order has already been paid.', 'error' );
                            return array( 'result' => 'failure' );
                        }

                        $attempts    = $this->get_order_payment_attempts( $order );
                        $activeCount = 0;
                        foreach ( $attempts as $existingInfo ) {
                            if ( is_array( $existingInfo ) && ! $this->is_terminal_failed_attempt( $existingInfo ) ) {
                                $activeCount++;
                            }
                        }

                        if ( $activeCount >= self::MAX_STORED_ATTEMPTS ) {
                            $order->add_order_note( 'PelagoPay checkout blocked: maximum active payment attempts (' . self::MAX_STORED_ATTEMPTS . ') reached.' );
                            $order->save();
                            writeLog(
                                $this->testMode,
                                'Rejected new checkout attempt: maximum active attempts reached',
                                array(
                                    'order_id'        => $numeric_order_id,
                                    'active_attempts' => $activeCount,
                                )
                            );
                            wc_add_notice(
                                'Too many pending payment sessions for this order. Please complete your existing payment link or place a new order.',
                                'error'
                            );
                            return array( 'result' => 'failure' );
                        }

                        $merchant_order_id              = $this->generate_unique_merchant_order_id( $numeric_order_id, $attempts );
                        $attempts[ $merchant_order_id ] = array(
                            'expected_usd' => $expected_usd,
                            'currency'     => 'USD',
                            'created_at'   => time(),
                            'state'        => 'initiated',
                            'terminal'     => false,
                        );
                        $this->save_order_payment_attempts( $order, $attempts );
                        $order->update_meta_data( '_pelago_expected_currency', 'USD' );
                        // Maintain legacy meta only if none exists yet, never clobbering an active attempt on retry failure.
                        if ( trim( (string) $order->get_meta( '_pelago_merchant_order_id', true ) ) === '' ) {
                            $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                            $order->update_meta_data( '_pelago_expected_usd_amount', $expected_usd );
                        }
                        $order->save();
                    } finally {
                        $this->release_order_mutex( $numeric_order_id );
                    }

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
                        writeLog( $this->testMode, 'RSA signing failed for order payload', array( 'order_id' => $numeric_order_id ) );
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
                        $upstream_code = is_array( $php_result ) && isset( $php_result['code'] ) ? $php_result['code'] : null;
                        // Only mark confirmed terminal when Pelago explicitly returned a JSON rejection code (code !== 0);
                        // if transport returned false/timeout ($php_result === null), keep attempt active in case upstream created it!
                        if ( is_array( $php_result ) && isset( $php_result['code'] ) ) {
                            $this->mark_attempt_terminal_under_mutex( $numeric_order_id, $merchant_order_id, 'create_failed' );
                        }
                        $order->add_order_note( 'PelagoPay create order failed.' );
                        writeLog(
                            $this->testMode,
                            'Pelago create order failed',
                            array(
                                'order_id'        => $numeric_order_id,
                                'merchantOrderId' => $merchant_order_id,
                                'upstream_code'   => $upstream_code,
                            )
                        );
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
                                'order_id'        => $numeric_order_id,
                                'merchantOrderId' => $merchant_order_id,
                                'redirectUrl'     => $redirect_url,
                            )
                        );
                        wc_add_notice( 'Payment link verification failed, please contact merchant!', 'error' );
                        return array( 'result' => 'failure' );
                    }

                    $pelago_oid = ( ! empty( $php_result['data']['pelagoOrderId'] ) && is_string( $php_result['data']['pelagoOrderId'] ) )
                        ? sanitize_text_field( $php_result['data']['pelagoOrderId'] )
                        : '';

                    // Record created state & pelagoOrderId on this attempt under mutex without disturbing earlier attempts.
                    if ( $this->acquire_order_mutex( $numeric_order_id, 10 ) ) {
                        try {
                            $freshOrder = $this->reload_order_fresh( $numeric_order_id );
                            if ( is_object( $freshOrder ) ) {
                                $order = $freshOrder;
                            }
                            $attempts = $this->get_order_payment_attempts( $order );
                            if ( isset( $attempts[ $merchant_order_id ] ) && is_array( $attempts[ $merchant_order_id ] ) ) {
                                $attempts[ $merchant_order_id ]['state'] = 'created';
                                if ( $pelago_oid !== '' ) {
                                    $attempts[ $merchant_order_id ]['pelago_order_id'] = $pelago_oid;
                                }
                                $this->save_order_payment_attempts( $order, $attempts );
                            }
                            $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                            $order->update_meta_data( '_pelago_expected_usd_amount', $expected_usd );
                            if ( $pelago_oid !== '' ) {
                                $order->update_meta_data( '_pelago_order_id', $pelago_oid );
                            }
                            $order->save();
                        } finally {
                            $this->release_order_mutex( $numeric_order_id );
                        }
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
             * Core IPN processor with strict RSA check, DB advisory mutex, fresh order reload,
             * multi-attempt merchantOrderId binding, production Fiat/Crypto/ROAM amount verification, and idempotency.
             *
             * @return array{ok:bool,http_code:int,body:string}
             */
            public function handle_ipn_request(): array {
                $order           = null;
                $client_order_id = 0;
                $lock_acquired   = false;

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

                    // Enforce strict RSA-SHA256 verification before touching database lock.
                    if ( ! $this->check_ipn_request_is_valid() ) {
                        writeLog(
                            $this->testMode,
                            'Signature verification failed in handle_ipn_request',
                            array( 'merchantOrderId' => $arrOrderData['merchantOrderId'] )
                        );
                        return array( 'ok' => false, 'http_code' => 403, 'body' => 'failed:signature not match' );
                    }

                    $merchant_order_id = trim( $arrOrderData['merchantOrderId'] );
                    if ( ! preg_match( '/^([1-9]\d*)_([A-Za-z0-9_-]{1,28})$/', $merchant_order_id, $idMatches ) ) {
                        writeLog( $this->testMode, 'IPN rejected: malformed merchantOrderId', array( 'merchantOrderId' => $merchant_order_id ) );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid merchantOrderId' );
                    }
                    $client_order_id = (int) $idMatches[1];

                    // B1: Acquire per-order DB advisory lock BEFORE reading order state, and always release in finally.
                    if ( ! $this->acquire_order_mutex( $client_order_id, 10 ) ) {
                        writeLog(
                            $this->testMode,
                            'IPN temporary lock contention: could not acquire order mutex',
                            array( 'order_id' => $client_order_id, 'merchantOrderId' => $merchant_order_id )
                        );
                        return array( 'ok' => false, 'http_code' => 503, 'body' => 'failed:order lock timeout' );
                    }
                    $lock_acquired = true;

                    // Reload fresh uncached order inside mutex so concurrent callbacks see committed state.
                    $order = $this->reload_order_fresh( $client_order_id );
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

                    // Determine payment type from authoritative Pelago production schema:
                    // Fiat carries non-empty scenarioCode & pelagoOrderId (no merchantId); Crypto carries merchantId.
                    $isFiatPayment = ! empty( $arrOrderData['scenarioCode'] ) && ! empty( $arrOrderData['pelagoOrderId'] );

                    // 2. Verify merchantId: mandatory on Crypto callbacks; optional on Fiat callbacks (verified if present).
                    $configured_merchant = trim( (string) $this->merchantId );
                    $has_callback_merch  = isset( $arrOrderData['merchantId'] ) && trim( (string) $arrOrderData['merchantId'] ) !== '';

                    if ( ! $isFiatPayment && ! $has_callback_merch ) {
                        writeLog( $this->testMode, 'IPN rejected: missing merchantId in crypto callback', array( 'order_id' => $client_order_id ) );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:missing merchantId' );
                    }
                    if ( $has_callback_merch ) {
                        $callback_merchant = trim( (string) $arrOrderData['merchantId'] );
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

                    // 3. B2: Multi-attempt merchantOrderId binding (`_pelago_payment_attempts`) + legacy pre-meta USD fallback.
                    $attempts        = $this->get_order_payment_attempts( $order );
                    $matched_attempt = null;
                    $is_legacy_order = empty( $attempts );

                    if ( ! $is_legacy_order ) {
                        if ( ! isset( $attempts[ $merchant_order_id ] ) || ! is_array( $attempts[ $merchant_order_id ] ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: merchantOrderId not registered in _pelago_payment_attempts',
                                array(
                                    'order_id' => $client_order_id,
                                    'received' => $merchant_order_id,
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:merchantOrderId mismatch' );
                        }
                        $matched_attempt = $attempts[ $merchant_order_id ];
                    } else {
                        // Legacy pre-meta order fallback: strictly `<orderId>_<ts>` and USD store currency only.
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
                        if ( strtoupper( trim( (string) $order->get_currency() ) ) !== 'USD' ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: legacy pre-meta non-USD order has no verified USD snapshot',
                                array( 'order_id' => $client_order_id )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:expected amount unavailable' );
                        }
                        $legacyUsd = pelago_format_usd_amount( $order->get_total() );
                        if ( $legacyUsd === null ) {
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:expected amount unavailable' );
                        }
                        $matched_attempt = array(
                            'expected_usd' => $legacyUsd,
                            'currency'     => 'USD',
                            'created_at'   => 0,
                            'state'        => 'legacy_usd',
                        );
                    }

                    $expected_usd_num = pelago_parse_positive_decimal( $matched_attempt['expected_usd'] ?? null );
                    if ( $expected_usd_num === null ) {
                        writeLog(
                            $this->testMode,
                            'IPN rejected: invalid expected_usd in matched attempt',
                            array( 'order_id' => $client_order_id, 'merchantOrderId' => $merchant_order_id )
                        );
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:expected amount unavailable' );
                    }

                    // 4. B3: Strict status integer parsing + production Fiat & Crypto (USDT/USDC vs *-ROAM) contract verification.
                    $orderStatusInt = pelago_parse_strict_int( $arrOrderData['orderStatus'] ?? null );
                    if ( $orderStatusInt === null ) {
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid orderStatus' );
                    }

                    $hasOrderAmount = isset( $arrOrderData['orderAmount'] ) && trim( (string) $arrOrderData['orderAmount'] ) !== '';
                    $rawCoinId      = isset( $arrOrderData['coinId'] ) && is_scalar( $arrOrderData['coinId'] )
                        ? strtoupper( trim( (string) $arrOrderData['coinId'] ) )
                        : '';

                    if ( $isFiatPayment ) {
                        // Fiat notify contract: requires orderCurrency == 'USD' and orderAmount matching expected USD (<= 0.01).
                        $fiatCurrency = isset( $arrOrderData['orderCurrency'] )
                            ? strtoupper( trim( (string) $arrOrderData['orderCurrency'] ) )
                            : '';
                        if ( $fiatCurrency === '' ) {
                            writeLog( $this->testMode, 'IPN rejected: missing orderCurrency in fiat callback', array( 'order_id' => $client_order_id ) );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:currency missing' );
                        }
                        if ( $fiatCurrency !== 'USD' ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: fiat orderCurrency mismatch',
                                array( 'order_id' => $client_order_id, 'received' => $fiatCurrency )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:currency mismatch' );
                        }
                        if ( ! $hasOrderAmount || ! pelago_amounts_match_within_tolerance( $arrOrderData['orderAmount'], $expected_usd_num, 0.01 ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: fiat orderAmount mismatch',
                                array(
                                    'order_id' => $client_order_id,
                                    'expected' => $expected_usd_num,
                                    'received' => $arrOrderData['orderAmount'] ?? null,
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                        }
                    } else {
                        // Crypto notify contract:
                        $payStatusInt = pelago_parse_strict_int( $arrOrderData['payStatus'] ?? null );
                        if ( $payStatusInt === null ) {
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid payStatus' );
                        }

                        // Optional orderAmount/orderCurrency present on newer crypto variants (e.g. orderCurrency="USD" or "USDC").
                        if ( isset( $arrOrderData['orderCurrency'] ) && trim( (string) $arrOrderData['orderCurrency'] ) !== '' ) {
                            $cryptoOrderCur = strtoupper( trim( (string) $arrOrderData['orderCurrency'] ) );
                            if ( ! in_array( $cryptoOrderCur, array( 'USD', 'USDC', 'USDT' ), true ) ) {
                                writeLog(
                                    $this->testMode,
                                    'IPN rejected: unsupported crypto orderCurrency',
                                    array( 'order_id' => $client_order_id, 'received' => $cryptoOrderCur )
                                );
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:currency mismatch' );
                            }
                        }
                        if ( $hasOrderAmount && ! pelago_amounts_match_within_tolerance( $arrOrderData['orderAmount'], $expected_usd_num, 0.01 ) ) {
                            writeLog(
                                $this->testMode,
                                'IPN rejected: crypto orderAmount mismatch',
                                array(
                                    'order_id' => $client_order_id,
                                    'expected' => $expected_usd_num,
                                    'received' => $arrOrderData['orderAmount'],
                                )
                            );
                            return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                        }

                        $isCryptoSettlement = (
                            ( $orderStatusInt === 1 && in_array( $payStatusInt, array( 2, 3 ), true ) ) ||
                            ( $orderStatusInt === 11 && in_array( $payStatusInt, array( 2, 3 ), true ) )
                        );

                        if ( $rawCoinId === '' ) {
                            // Unselected-coin cashier timeout/cancel in production sends coinId=null, amount="0".
                            // Never allow settlement without a selected coinId!
                            if ( $isCryptoSettlement || $orderStatusInt === 1 || $orderStatusInt === 11 ) {
                                writeLog( $this->testMode, 'IPN rejected: crypto success callback missing coinId', array( 'order_id' => $client_order_id ) );
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:missing coinId' );
                            }
                        } elseif ( pelago_is_usd_stablecoin_id( $rawCoinId ) ) {
                            // 1:1 USD stablecoin (USDT-*, USDC-*, *-USDT, *-USDC): `amount` is in USD equivalent.
                            if ( ! $hasOrderAmount && ! pelago_amounts_match_within_tolerance( $arrOrderData['amount'] ?? null, $expected_usd_num, 0.01 ) ) {
                                writeLog(
                                    $this->testMode,
                                    'IPN rejected: stablecoin amount mismatch against expected USD',
                                    array(
                                        'order_id' => $client_order_id,
                                        'coinId'   => $rawCoinId,
                                        'expected' => $expected_usd_num,
                                        'received' => $arrOrderData['amount'] ?? null,
                                    )
                                );
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                            }

                            if ( $isCryptoSettlement ) {
                                $stableAmountNum = pelago_parse_positive_decimal( $arrOrderData['amount'] ?? null );
                                if ( $stableAmountNum === null ) {
                                    return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                                }
                                if ( isset( $arrOrderData['paidAmount'] ) && trim( (string) $arrOrderData['paidAmount'] ) !== '' ) {
                                    $paidNum = pelago_parse_positive_decimal( $arrOrderData['paidAmount'] );
                                    if ( $paidNum === null || round( $paidNum - $stableAmountNum, 6 ) < -0.01 ) {
                                        writeLog(
                                            $this->testMode,
                                            'IPN rejected: stablecoin paidAmount below order amount',
                                            array(
                                                'order_id'   => $client_order_id,
                                                'amount'     => $stableAmountNum,
                                                'paidAmount' => $arrOrderData['paidAmount'],
                                            )
                                        );
                                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:paidAmount insufficient' );
                                    }
                                }
                            }
                        } else {
                            // Non-stablecoin token (e.g. BINANCE-ROAM, BSC-ROAM, SOLANA-ROAM):
                            // `amount` is denominated in token units; USD binding is guaranteed by signed merchantOrderId attempt.
                            $tokenAmountNum = pelago_parse_positive_decimal( $arrOrderData['amount'] ?? null );
                            if ( $tokenAmountNum === null ) {
                                writeLog(
                                    $this->testMode,
                                    'IPN rejected: invalid non-stablecoin token amount',
                                    array( 'order_id' => $client_order_id, 'coinId' => $rawCoinId )
                                );
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:amount mismatch' );
                            }

                            if ( $orderStatusInt === 1 && in_array( $payStatusInt, array( 2, 3 ), true ) ) {
                                // Direct token settlement (orderStatus=1): paidAmount is in token units and must cover amount.
                                $paidTokenNum = pelago_parse_positive_decimal( $arrOrderData['paidAmount'] ?? null );
                                if ( $paidTokenNum === null || round( $paidTokenNum - $tokenAmountNum, 8 ) < -1e-8 ) {
                                    writeLog(
                                        $this->testMode,
                                        'IPN rejected: token paidAmount below required token amount',
                                        array(
                                            'order_id'   => $client_order_id,
                                            'coinId'     => $rawCoinId,
                                            'amount'     => $arrOrderData['amount'] ?? null,
                                            'paidAmount' => $arrOrderData['paidAmount'] ?? null,
                                        )
                                    );
                                    return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:paidAmount insufficient' );
                                }
                            } elseif ( $orderStatusInt === 11 && in_array( $payStatusInt, array( 2, 3 ), true ) ) {
                                // Exchange settlement (orderStatus=11, e.g. BINANCE-ROAM auto-convert):
                                // production callbacks carry converted USD settlement in paidAmount (e.g. "0.100705" for $0.10 order).
                                $settledUsdNum = pelago_parse_positive_decimal( $arrOrderData['paidAmount'] ?? null );
                                if ( $settledUsdNum === null || round( $settledUsdNum - $expected_usd_num, 6 ) < -0.01 ) {
                                    writeLog(
                                        $this->testMode,
                                        'IPN rejected: exchange-settled paidAmount below expected USD',
                                        array(
                                            'order_id'    => $client_order_id,
                                            'coinId'      => $rawCoinId,
                                            'expectedUsd' => $expected_usd_num,
                                            'paidAmount'  => $arrOrderData['paidAmount'] ?? null,
                                        )
                                    );
                                    return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:paidAmount insufficient' );
                                }
                            }
                        }
                    }

                    // 5. Atomic post-lock idempotency & single-settlement guard:
                    $current_status = strtolower( trim( (string) $order->get_status() ) );
                    $settled_moid   = trim( (string) $order->get_meta( '_pelago_settled_merchant_order_id', true ) );
                    $already_paid   = ( method_exists( $order, 'is_paid' ) && $order->is_paid() )
                        || in_array( $current_status, array( 'processing', 'completed', 'refunded' ), true )
                        || $settled_moid !== '';

                    $isIncomingSuccess = $isFiatPayment
                        ? ( $orderStatusInt === 2 )
                        : ( in_array( $orderStatusInt, array( 1, 11 ), true ) && in_array( (int) ( pelago_parse_strict_int( $arrOrderData['payStatus'] ?? null ) ?? -1 ), array( 2, 3 ), true ) );

                    if ( $already_paid ) {
                        // If a DIFFERENT payment attempt was also paid on the same WooCommerce order, log explicit warning for refund/reconciliation and never double-settle!
                        if ( $isIncomingSuccess && $settled_moid !== '' && ! hash_equals( $settled_moid, $merchant_order_id ) ) {
                            $dupFlagKey = '_pelago_dup_paid_' . md5( $merchant_order_id );
                            if ( trim( (string) $order->get_meta( $dupFlagKey, true ) ) === '' ) {
                                $order->update_meta_data( $dupFlagKey, $merchant_order_id );
                                $order->add_order_note(
                                    'PelagoPay duplicate paid attempt ignored (order already settled by ' . $settled_moid . '; duplicate attempt: ' . $merchant_order_id . ').'
                                );
                                $order->save();
                            }
                            writeLog(
                                $this->testMode,
                                'Duplicate paid attempt ignored on already settled order',
                                array(
                                    'order_id'          => $client_order_id,
                                    'settled_attempt'   => $settled_moid,
                                    'duplicate_attempt' => $merchant_order_id,
                                )
                            );
                        }
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    // If this order still has at least one OTHER non-terminal active attempt, a timeout/cancel/fail on THIS attempt must NOT mark the whole order failed/cancelled.
                    $hasOtherActiveAttempt = false;
                    foreach ( $attempts as $candMoid => $candInfo ) {
                        if ( ! hash_equals( (string) $candMoid, $merchant_order_id ) && is_array( $candInfo ) && ! $this->is_terminal_failed_attempt( $candInfo ) ) {
                            $hasOtherActiveAttempt = true;
                            break;
                        }
                    }
                    $isStaleNonSuccessAttempt = ( ! $isIncomingSuccess && $hasOtherActiveAttempt );

                    // Deduplicate identical repeated non-terminal webhook deliveries.
                    $event_fingerprint = hash(
                        'sha256',
                        implode(
                            '|',
                            array(
                                $merchant_order_id,
                                $isFiatPayment ? 'fiat' : 'crypto',
                                (string) $orderStatusInt,
                                (string) ( $arrOrderData['payStatus'] ?? '' ),
                            )
                        )
                    );
                    $last_fingerprint = (string) $order->get_meta( '_pelago_last_ipn_hash', true );
                    if ( $last_fingerprint !== '' && hash_equals( $last_fingerprint, $event_fingerprint ) ) {
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    // Register legacy USD order into _pelago_payment_attempts on first verified callback.
                    if ( $is_legacy_order ) {
                        $attempts[ $merchant_order_id ] = $matched_attempt;
                        $this->save_order_payment_attempts( $order, $attempts );
                    }

                    $pelago_tx_id = '';
                    if ( ! empty( $arrOrderData['pelagoOrderId'] ) && is_scalar( $arrOrderData['pelagoOrderId'] ) ) {
                        $pelago_tx_id = sanitize_text_field( (string) $arrOrderData['pelagoOrderId'] );
                    } elseif ( ! empty( $arrOrderData['orderId'] ) && is_scalar( $arrOrderData['orderId'] ) ) {
                        $pelago_tx_id = sanitize_text_field( (string) $arrOrderData['orderId'] );
                    }

                    if ( $isFiatPayment ) {
                        // Official Pelago Fiat orderStatus: 0=CREATE, 1=PENDING, 2=SUCCESS, 3=TIMEOUT, 4=FAILED.
                        switch ( $orderStatusInt ) {
                            case 2:
                                if ( $pelago_tx_id !== '' && method_exists( $order, 'set_transaction_id' ) ) {
                                    $order->set_transaction_id( $pelago_tx_id );
                                }
                                if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                    $attempts[ $merchant_order_id ]['state']    = 'settled';
                                    $attempts[ $merchant_order_id ]['terminal'] = false;
                                    $this->save_order_payment_attempts( $order, $attempts );
                                }
                                $order->update_meta_data( '_pelago_settled_merchant_order_id', $merchant_order_id );
                                $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                $order->update_status( 'processing', 'Fiat payment successful.' );
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 3:
                                if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                    $attempts[ $merchant_order_id ]['state']    = 'timeout';
                                    $attempts[ $merchant_order_id ]['terminal'] = true;
                                    $this->save_order_payment_attempts( $order, $attempts );
                                }
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                if ( $isStaleNonSuccessAttempt ) {
                                    $order->add_order_note( 'Previous Fiat payment attempt ' . $merchant_order_id . ' timed out.' );
                                } elseif ( $current_status !== 'failed' ) {
                                    $order->update_status( 'failed', 'Fiat payment timeout.' );
                                }
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 4:
                                if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                    $attempts[ $merchant_order_id ]['state']    = 'failed';
                                    $attempts[ $merchant_order_id ]['terminal'] = true;
                                    $this->save_order_payment_attempts( $order, $attempts );
                                }
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                if ( $isStaleNonSuccessAttempt ) {
                                    $order->add_order_note( 'Previous Fiat payment attempt ' . $merchant_order_id . ' failed.' );
                                } elseif ( $current_status !== 'failed' ) {
                                    $order->update_status( 'failed', 'Fiat payment failed.' );
                                }
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            case 0:
                            case 1:
                                $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                                $order->add_order_note( 'Fiat payment pending (status: ' . $orderStatusInt . ').' );
                                $order->save();
                                return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                            default:
                                $order->add_order_note( 'PelagoPay Fiat Gateway Error: unknown status ' . $orderStatusInt );
                                $order->save();
                                return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:PelagoPay Fiat Gateway Error' );
                        }
                    }

                    // Crypto payment orderStatus:
                    // 0=Pending, 1=Success, 2=Timeout, 3=Cancelled, 4=Failed/Refund,
                    // 10=Exchange Pending, 11=Exchange Success, 12=Exchange Failed.
                    $payStatusInt = (int) pelago_parse_strict_int( $arrOrderData['payStatus'] );

                    if ( ! in_array( $orderStatusInt, array( 1, 11 ), true ) ) {
                        if ( $orderStatusInt === 2 || $orderStatusInt === 12 ) {
                            if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                $attempts[ $merchant_order_id ]['state']    = ( $orderStatusInt === 12 ) ? 'exchange_failed' : 'timeout';
                                $attempts[ $merchant_order_id ]['terminal'] = true;
                                $this->save_order_payment_attempts( $order, $attempts );
                            }
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            if ( $isStaleNonSuccessAttempt ) {
                                $order->add_order_note( 'Previous Crypto payment attempt ' . $merchant_order_id . ' timed out/exchange failed.' );
                            } elseif ( $current_status !== 'failed' ) {
                                $note = ( $orderStatusInt === 12 ) ? 'Order exchange failed.' : 'Order is timeout.';
                                $order->update_status( 'failed', $note );
                            }
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $orderStatusInt === 3 ) {
                            if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                $attempts[ $merchant_order_id ]['state']    = 'cancelled';
                                $attempts[ $merchant_order_id ]['terminal'] = true;
                                $this->save_order_payment_attempts( $order, $attempts );
                            }
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            if ( $isStaleNonSuccessAttempt ) {
                                $order->add_order_note( 'Previous Crypto payment attempt ' . $merchant_order_id . ' cancelled.' );
                            } elseif ( $current_status !== 'cancelled' ) {
                                $order->update_status( 'cancelled', 'Order is cancelled.' );
                            }
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $orderStatusInt === 4 ) {
                            if ( isset( $attempts[ $merchant_order_id ] ) ) {
                                $attempts[ $merchant_order_id ]['state']    = 'failed';
                                $attempts[ $merchant_order_id ]['terminal'] = true;
                                $this->save_order_payment_attempts( $order, $attempts );
                            }
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            if ( $isStaleNonSuccessAttempt ) {
                                $order->add_order_note( 'Previous Crypto payment attempt ' . $merchant_order_id . ' failed.' );
                            } elseif ( $current_status !== 'failed' ) {
                                $order->update_status( 'failed', 'Order payment failed.' );
                            }
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }
                        if ( $orderStatusInt === 0 || $orderStatusInt === 10 ) {
                            $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                            $pendingNote = ( $orderStatusInt === 10 )
                                ? 'Crypto exchange pending (status: 10).'
                                : 'Crypto payment pending (status: 0).';
                            $order->add_order_note( $pendingNote );
                            $order->save();
                            return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                        }

                        $order->add_order_note( 'PelagoPay PaymentGateWay Error : unknown orderStatus ' . $orderStatusInt );
                        $order->save();
                        return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:PelagoPay PaymentGateWay Error' );
                    }

                    // orderStatus is 1 (Success) or 11 (Exchange Success): evaluate payStatus strictly.
                    if ( $payStatusInt === 2 || $payStatusInt === 3 ) {
                        if ( $pelago_tx_id !== '' && method_exists( $order, 'set_transaction_id' ) ) {
                            $order->set_transaction_id( $pelago_tx_id );
                        }
                        if ( isset( $attempts[ $merchant_order_id ] ) ) {
                            $attempts[ $merchant_order_id ]['state']    = 'settled';
                            $attempts[ $merchant_order_id ]['terminal'] = false;
                            $this->save_order_payment_attempts( $order, $attempts );
                        }
                        $order->update_meta_data( '_pelago_settled_merchant_order_id', $merchant_order_id );
                        $order->update_meta_data( '_pelago_merchant_order_id', $merchant_order_id );
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        $paidNote = ( $payStatusInt === 3 )
                            ? 'Order has been paid(over pay).'
                            : 'Order has been paid.';
                        $order->update_status( 'processing', $paidNote );
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }
                    if ( $payStatusInt === 1 ) {
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        if ( $isStaleNonSuccessAttempt ) {
                            $order->add_order_note( 'Previous Crypto payment attempt ' . $merchant_order_id . ' partially paid.' );
                        } elseif ( $current_status !== 'failed' ) {
                            $order->update_status( 'failed', 'Order is failed(not enough payment).' );
                        }
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }
                    if ( $payStatusInt === 0 ) {
                        $order->update_meta_data( '_pelago_last_ipn_hash', $event_fingerprint );
                        $order->add_order_note( 'Not Paid !' );
                        $order->save();
                        return array( 'ok' => true, 'http_code' => 200, 'body' => 'SUCCESS' );
                    }

                    $order->add_order_note( 'PelagoPay PaymentGateWay Error : unknown payStatus ' . $payStatusInt );
                    $order->save();
                    return array( 'ok' => false, 'http_code' => 400, 'body' => 'failed:invalid payStatus' );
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
                } finally {
                    if ( $lock_acquired && $client_order_id > 0 ) {
                        $this->release_order_mutex( $client_order_id );
                    }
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
