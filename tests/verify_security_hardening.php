<?php
/**
 * Local security hardening & PHP 8.3 compatibility verification test suite
 * for Pelago Pay for WooCommerce v3.0.2.
 *
 * Run with: php -d error_reporting=E_ALL -d display_errors=1 tests/verify_security_hardening.php
 */

declare(strict_types=1);

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

// Fail immediately on ANY PHP 8.3 deprecation, notice, or warning!
set_error_handler(
    static function ( int $severity, string $message, string $file, int $line ): bool {
        if ( ! ( error_reporting() & $severity ) ) {
            return false;
        }
        throw new ErrorException( "PHP Error [$severity]: $message in $file:$line", 0, $severity, $file, $line );
    }
);

$testsPassed = 0;

function assert_true( bool $condition, string $label ): void {
    global $testsPassed;
    if ( ! $condition ) {
        fwrite( STDERR, "[FAIL] $label\n" );
        exit( 1 );
    }
    $testsPassed++;
}

function assert_same( $expected, $actual, string $label ): void {
    global $testsPassed;
    if ( $expected !== $actual ) {
        fwrite(
            STDERR,
            sprintf(
                "[FAIL] %s: expected %s, got %s\n",
                $label,
                var_export( $expected, true ),
                var_export( $actual, true )
            )
        );
        exit( 1 );
    }
    $testsPassed++;
}

// ---------------------------------------------------------------------------
// Minimal WordPress & WooCommerce stubs for isolated deterministic execution
// ---------------------------------------------------------------------------
define( 'ABSPATH', dirname( __DIR__ ) . '/pelagopay-gateway/' );

$GLOBALS['__mock_wp_options'] = array(
    'active_plugins' => array( 'woocommerce/woocommerce.php' ),
);
$GLOBALS['__mock_wc_logs']    = array();
$GLOBALS['__mock_wc_notices'] = array();
$GLOBALS['__mock_wc_orders']  = array();
$GLOBALS['__mock_wp_actions'] = array();

function plugin_dir_path( string $file ): string {
    return rtrim( dirname( $file ), '/' ) . '/';
}
function plugin_basename( string $file ): string {
    return basename( dirname( $file ) ) . '/' . basename( $file );
}
function plugins_url( string $path = '', string $plugin = '' ): string {
    return 'https://shop.weroam.xyz/wp-content/plugins/pelagopay-gateway/' . ltrim( $path, '/' );
}
function home_url( string $path = '/' ): string {
    return 'https://shop.weroam.xyz' . $path;
}
function admin_url( string $path = '' ): string {
    return 'https://shop.weroam.xyz/wp-admin/' . ltrim( $path, '/' );
}
function add_query_arg( string $key, string $val, string $url ): string {
    return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . rawurlencode( $key ) . '=' . rawurlencode( $val );
}
function __( string $text, string $domain = 'default' ): string {
    return $text;
}
function esc_html__( string $text, string $domain = 'default' ): string {
    return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html_e( string $text, string $domain = 'default' ): void {
    echo esc_html__( $text, $domain );
}
function esc_html( string $text ): string {
    return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( string $text ): string {
    return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr__( string $text, string $domain = 'default' ): string {
    return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( string $url ): string {
    return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}
function sanitize_text_field( string $str ): string {
    return trim( strip_tags( $str ) );
}
function wpautop( string $pee ): string {
    return '<p>' . $pee . '</p>';
}
function wp_kses_post( string $data ): string {
    return $data;
}
function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
    return json_encode( $data, $options, $depth );
}
function get_option( string $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['__mock_wp_options'] ) ? $GLOBALS['__mock_wp_options'][ $name ] : $default;
}
function apply_filters( string $tag, $value, ...$args ) {
    return $value;
}
function add_filter( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return true;
}
function add_action( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['__mock_wp_actions'][ $tag ][] = $callback;
    return true;
}
function is_plugin_active( string $plugin ): bool {
    return $plugin === 'woocommerce/woocommerce.php';
}
function wc_add_notice( string $message, string $notice_type = 'success' ): void {
    $GLOBALS['__mock_wc_notices'][] = array(
        'type'    => $notice_type,
        'message' => $message,
    );
}
function wp_die( string $message = '', string $title = '', array $args = array() ): void {
    throw new RuntimeException( 'WP_DIE:' . ( $args['response'] ?? 500 ) . ':' . $message );
}

class Mock_WC_Logger {
    public function log( string $level, string $message, array $context = array() ): void {
        $GLOBALS['__mock_wc_logs'][] = array(
            'level'   => $level,
            'message' => $message,
            'context' => $context,
        );
    }
}

function wc_get_logger(): Mock_WC_Logger {
    static $logger = null;
    if ( $logger === null ) {
        $logger = new Mock_WC_Logger();
    }
    return $logger;
}

class WC_Payment_Gateway {
    public $id = '';
    public $has_fields = false;
    public $method_title = '';
    public $method_description = '';
    public $title = '';
    public $description = '';
    public $form_fields = array();
    public $settings = array();

    public function init_settings(): void {
        $saved = get_option( 'woocommerce_' . $this->id . '_settings', array() );
        $this->settings = is_array( $saved ) ? $saved : array();
    }

    public function get_option( string $key, $empty_value = null ) {
        if ( empty( $this->settings ) ) {
            $this->init_settings();
        }
        if ( array_key_exists( $key, $this->settings ) ) {
            return $this->settings[ $key ];
        }
        if ( isset( $this->form_fields[ $key ]['default'] ) ) {
            return $this->form_fields[ $key ]['default'];
        }
        return $empty_value ?? '';
    }

    public function generate_settings_html(): void {}
    public function process_admin_options(): bool {
        return true;
    }
}

class Mock_WC_Order {
    private int $id;
    private string $total;
    private string $currency;
    private string $paymentMethod;
    private string $status;
    private string $type;
    private string $transactionId = '';
    private array $meta = array();
    public array $notes = array();
    public int $statusTransitions = 0;

    public function __construct(
        int $id,
        string $total = '199.00',
        string $currency = 'USD',
        string $paymentMethod = 'pelago_payment',
        string $status = 'pending',
        string $type = 'shop_order'
    ) {
        $this->id            = $id;
        $this->total         = $total;
        $this->currency      = $currency;
        $this->paymentMethod = $paymentMethod;
        $this->status        = $status;
        $this->type          = $type;
    }

    public function get_id(): int {
        return $this->id;
    }
    public function get_type(): string {
        return $this->type;
    }
    public function get_total(): string {
        return $this->total;
    }
    public function get_currency(): string {
        return $this->currency;
    }
    public function get_payment_method(): string {
        return $this->paymentMethod;
    }
    public function get_status(): string {
        return $this->status;
    }
    public function is_paid(): bool {
        return in_array( $this->status, array( 'processing', 'completed' ), true );
    }
    public function set_transaction_id( string $txId ): void {
        $this->transactionId = $txId;
    }
    public function get_transaction_id(): string {
        return $this->transactionId;
    }
    public function update_meta_data( string $key, $value ): void {
        $this->meta[ $key ] = (string) $value;
    }
    public function get_meta( string $key, bool $single = true ) {
        return $this->meta[ $key ] ?? '';
    }
    public function add_order_note( string $note ): void {
        $this->notes[] = $note;
    }
    public function update_status( string $newStatus, string $note = '' ): void {
        $this->status = $newStatus;
        $this->statusTransitions++;
        if ( $note !== '' ) {
            $this->notes[] = $note;
        }
    }
    public function save(): int {
        $GLOBALS['__mock_wc_orders'][ $this->id ] = $this;
        return $this->id;
    }
}

function wc_get_order( $order_id ) {
    $id = is_numeric( $order_id ) ? (int) $order_id : 0;
    return $GLOBALS['__mock_wc_orders'][ $id ] ?? false;
}

// Load plugin entry file!
$pluginDir = dirname( __DIR__ ) . '/pelagopay-gateway';
require_once $pluginDir . '/pelogapay-gateway.php';
pelago_payment_init();

assert_true( class_exists( 'WC_Pelago_Pay_Gateway' ), 'WC_Pelago_Pay_Gateway class initialized cleanly under PHP ' . PHP_VERSION );

// ---------------------------------------------------------------------------
// 1. Static & Global Hygiene Checks
// ---------------------------------------------------------------------------
assert_true( ! function_exists( 'dd' ), 'Global dd() debug helper must be removed' );

foreach ( glob( $pluginDir . '/*.php' ) as $phpFile ) {
    $src = (string) file_get_contents( $phpFile );
    assert_true( strpos( $src, '/wlog' ) === false, basename( $phpFile ) . ' must not contain /wlog remote log endpoint' );
    assert_true(
        ! preg_match( '/CURLOPT_SSL_VERIFYPEER\s*,\s*(?:false|0)/i', $src ),
        basename( $phpFile ) . ' must not disable CURLOPT_SSL_VERIFYPEER'
    );
    assert_true(
        ! preg_match( '/CURLOPT_SSL_VERIFYHOST\s*,\s*(?:false|0)/i', $src ),
        basename( $phpFile ) . ' must not disable CURLOPT_SSL_VERIFYHOST'
    );
}

// ---------------------------------------------------------------------------
// 2. PHP 8.3 UTF-8, USD Formatting, and redirectUrl Whitelist Tests
// ---------------------------------------------------------------------------
assert_same( 'hello', to_utf8( 'hello' ), 'to_utf8 preserves UTF-8 string' );
assert_same( 42, to_utf8( 42 ), 'to_utf8 safely ignores non-string int without PHP 8.3 TypeError' );
assert_same( null, to_utf8( null ), 'to_utf8 safely handles null' );
assert_same( array( 'a' => 'ok', 'n' => 7 ), to_utf8( array( 'a' => 'ok', 'n' => 7 ) ), 'to_utf8 handles mixed arrays' );

assert_same( '199.00', pelago_format_usd_amount( 199 ), 'USD int 199 -> 199.00' );
assert_same( '199.90', pelago_format_usd_amount( 199.9 ), 'USD float 199.9 -> 199.90' );
assert_same( '1.00', pelago_format_usd_amount( '1.00123456' ), 'USD high-precision string 1.00123456 -> 1.00' );
assert_same( '1.01', pelago_format_usd_amount( '1.005' ), 'USD half-up rounding 1.005 -> 1.01' );
assert_same( '0.01', pelago_format_usd_amount( '0.009' ), 'USD 0.009 rounds up to 0.01' );
assert_same( null, pelago_format_usd_amount( '0.004' ), 'USD 0.004 (< 0.01 after rounding) rejected' );
assert_same( null, pelago_format_usd_amount( 0 ), 'USD 0 rejected' );
assert_same( null, pelago_format_usd_amount( -10 ), 'USD negative rejected' );
assert_same( null, pelago_format_usd_amount( 'abc' ), 'USD non-numeric rejected' );

// IEEE-754 1-cent tolerance test (19.99 - 19.98 = 0.010000000000001563 in binary64)
assert_true( pelago_amounts_match_within_tolerance( '19.98', '19.99', 0.01 ), '19.98 matches 19.99 within 0.01 tolerance' );
assert_true( ! pelago_amounts_match_within_tolerance( '19.97', '19.99', 0.01 ), '19.97 rejected against 19.99' );
assert_true( ! pelago_amounts_match_within_tolerance( '1.00', '199.00', 0.01 ), '1.00 rejected against 199.00' );

// redirectUrl whitelist tests
assert_true( pelago_is_valid_redirect_url( 'https://unified-cashier.pelagotech.com/?token=t939hw07psuc0xkf3n' ), 'Valid unified-cashier URL accepted' );
assert_true( pelago_is_valid_redirect_url( 'https://fiat-cashier.pelagotech.com/pay/order123' ), 'Valid fiat-cashier URL accepted' );
assert_true( pelago_is_valid_redirect_url( 'https://stage-unified-cashier.pelagotech.com/?token=abc' ), 'Valid stage-unified-cashier URL accepted' );
assert_true( ! pelago_is_valid_redirect_url( 'http://unified-cashier.pelagotech.com/?token=abc' ), 'Plain HTTP redirectUrl rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'https://pelagotech.com/?token=abc' ), 'Bare domain pelagotech.com rejected (must be *.pelagotech.com)' );
assert_true( ! pelago_is_valid_redirect_url( 'https://evil-pelagotech.com/?token=abc' ), 'Suffix-spoof evil-pelagotech.com rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'https://pelagotech.com.evil.com/?token=abc' ), 'Subdomain-spoof pelagotech.com.evil.com rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'https://unified-cashier.pelagotech.com@evil.com/' ), 'Userinfo @evil.com redirectUrl rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'https://unified-cashier.pelagotech.com:8443/' ), 'Non-443 port redirectUrl rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'https://evil.com\\.pelagotech.com/' ), 'Backslash URL confusion rejected' );
assert_true( ! pelago_is_valid_redirect_url( 'javascript://unified-cashier.pelagotech.com/%0aalert(1)' ), 'javascript: scheme rejected' );

// ---------------------------------------------------------------------------
// 3. Live Self-Signed TLS Rejection & Transport Failure Tests (chttp, wPost, wGet)
// ---------------------------------------------------------------------------
assert_same( false, chttp( array( 'url' => 'http://pgpay.weroam.xyz/api/currency_to_usd' ) ), 'chttp rejects plain HTTP URL' );
assert_same( false, wPost( 'http://api.pelagotech.com/openapi/v2.0/order/create', '{}' ), 'wPost rejects plain HTTP URL' );
assert_same( false, wGet( 'http://api.pelagotech.com/healthz' ), 'wGet rejects plain HTTP URL' );

// Generate ephemeral self-signed TLS cert & spawn temporary background TLS socket server to prove cURL rejects untrusted certs!
$tlsPrivKey = openssl_pkey_new(
    array(
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    )
);
$csr        = openssl_csr_new( array( 'commonName' => 'localhost' ), $tlsPrivKey );
$x509       = openssl_csr_sign( $csr, null, $tlsPrivKey, 1 );
$certPem    = '';
$keyPem     = '';
openssl_x509_export( $x509, $certPem );
openssl_pkey_export( $tlsPrivKey, $keyPem );

$tmpCertFile = tempnam( sys_get_temp_dir(), 'pelago_test_cert_' );
file_put_contents( $tmpCertFile, $certPem . "\n" . $keyPem );

// Find free TCP port by binding temporarily
$probeSock = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
assert_true( is_resource( $probeSock ), 'Bound probe socket' );
$sockName = stream_socket_get_name( $probeSock, false );
fclose( $probeSock );
$tlsPort = (int) explode( ':', (string) $sockName )[1];

$serverCode = sprintf(
    '$ctx = stream_context_create(["ssl" => ["local_cert" => %s, "allow_self_signed" => true, "verify_peer" => false]]);' .
    '$srv = @stream_socket_server("ssl://127.0.0.1:%d", $e, $s, STREAM_SERVER_BIND|STREAM_SERVER_LISTEN, $ctx);' .
    'if (!$srv) exit(1);' .
    '$end = microtime(true) + 4.0;' .
    'while (microtime(true) < $end) { $c = @stream_socket_accept($srv, 1.0); if ($c) { @fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK"); @fclose($c); } }',
    var_export( $tmpCertFile, true ),
    $tlsPort
);
$proc = proc_open(
    array( PHP_BINARY, '-r', $serverCode ),
    array(
        0 => array( 'pipe', 'r' ),
        1 => array( 'pipe', 'w' ),
        2 => array( 'pipe', 'w' ),
    ),
    $pipes
);
usleep( 200000 ); // Wait 200ms for TLS listener

$selfSignedUrl = "https://127.0.0.1:{$tlsPort}/test";
$chttpTlsRes   = chttp(
    array(
        'url'   => $selfSignedUrl,
        'do'    => 'POST',
        'nossl' => '1', // Even with legacy nossl=1 flag, TLS verification MUST NOT be bypassed!
        'data'  => array( 'hello' => 'world' ),
    )
);
$chttpCodeRes  = chttp(
    array(
        'url'  => $selfSignedUrl,
        'code' => '1',
    )
);
$wPostTlsRes   = wPost( $selfSignedUrl, array( 'hello' => 'world' ) );
$wGetTlsRes    = wGet( $selfSignedUrl, array( 'a' => '1' ) );

if ( is_resource( $proc ) ) {
    foreach ( $pipes as $pipe ) {
        if ( is_resource( $pipe ) ) {
            @fclose( $pipe );
        }
    }
    @proc_terminate( $proc, 9 );
    @proc_close( $proc );
}
@unlink( $tmpCertFile );

assert_same( false, $chttpTlsRes, 'chttp strictly rejects self-signed TLS cert even with nossl=1 and returns false' );
assert_same( array( 0, false ), $chttpCodeRes, 'chttp with code=1 returns [0, false] on TLS verification error' );
assert_same( false, $wPostTlsRes, 'wPost strictly rejects self-signed TLS cert and returns false (never curl_error string)' );
assert_same( false, $wGetTlsRes, 'wGet strictly rejects self-signed TLS cert and returns false (never curl_error string)' );

// ---------------------------------------------------------------------------
// 4. Local Desensitized Logging (writeLog -> wc_get_logger(), zero leaks)
// ---------------------------------------------------------------------------
$GLOBALS['__mock_wc_logs'] = array();
writeLog(
    'no',
    'Test payment log https://unified-cashier.pelagotech.com/?token=SUPER_SECRET_CASHIER_TOKEN_999',
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => '5001_1798055000',
        'merchantPrikey'  => 'RAW_PRIVATE_KEY_MATERIAL_SHOULD_NEVER_APPEAR',
        'appKey'          => 'APP_KEY_VALUE_SHOULD_NEVER_APPEAR',
        'X-Pgpay-Token'   => 'PGPAY_TOKEN_SHOULD_NEVER_APPEAR',
        'signature'       => 'SIGNATURE_VALUE_SHOULD_NEVER_APPEAR',
        'billing_email'   => 'alice@example.com',
        'billing_phone'   => '+15551234567',
        'address'         => '0xAbCdEf1234567890',
        'trace'           => 'stack trace with args',
        'redirectUrl'     => 'https://unified-cashier.pelagotech.com/?token=ANOTHER_CASHIER_TOKEN_888',
        'pemBlob'         => "-----BEGIN PRIVATE KEY-----\nSECRET_PEM_BODY_777\n-----END PRIVATE KEY-----",
    )
);

assert_true( count( $GLOBALS['__mock_wc_logs'] ) === 1, 'writeLog emitted 1 local wc_get_logger entry' );
$loggedEntry = $GLOBALS['__mock_wc_logs'][0];
assert_same( 'pelagopay-gateway', $loggedEntry['context']['source'] ?? '', 'wc_get_logger source is pelagopay-gateway' );
$loggedMsg   = $loggedEntry['message'];

foreach ( array(
    'SUPER_SECRET_CASHIER_TOKEN_999',
    'ANOTHER_CASHIER_TOKEN_888',
    'RAW_PRIVATE_KEY_MATERIAL_SHOULD_NEVER_APPEAR',
    'APP_KEY_VALUE_SHOULD_NEVER_APPEAR',
    'PGPAY_TOKEN_SHOULD_NEVER_APPEAR',
    'SIGNATURE_VALUE_SHOULD_NEVER_APPEAR',
    'alice@example.com',
    '+15551234567',
    '0xAbCdEf1234567890',
    'stack trace with args',
    'SECRET_PEM_BODY_777',
) as $forbiddenLeak ) {
    assert_true(
        strpos( $loggedMsg, $forbiddenLeak ) === false,
        "Sanitized local log must never contain sensitive value: $forbiddenLeak"
    );
}
assert_true( strpos( $loggedMsg, '5001_1798055000' ) !== false, 'Sanitized log retains non-sensitive merchantOrderId' );

// Also ensure writeLog handles null / false $data cleanly in PHP 8.3
writeLog( 'yes', 'Currency conversion failed with null response', null );
writeLog( 'yes', 'Transport returned false', false );

// ---------------------------------------------------------------------------
// 5. Ephemeral RSA Keypair Generation & Env / Secret-File Priority Tests
// ---------------------------------------------------------------------------
$merchantKeyRes = openssl_pkey_new(
    array(
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    )
);
$merchantPrivPem = '';
openssl_pkey_export( $merchantKeyRes, $merchantPrivPem );
$merchantPubPem  = openssl_pkey_get_details( $merchantKeyRes )['key'];

$platformKeyRes = openssl_pkey_new(
    array(
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    )
);
$platformPrivPem = '';
openssl_pkey_export( $platformKeyRes, $platformPrivPem );
$platformPubPem  = openssl_pkey_get_details( $platformKeyRes )['key'];

// Extract raw base64 bodies to test both raw base64 and PEM formats
$platformPubBase64 = trim(
    preg_replace( '/-----BEGIN [^-]+-----|-----END [^-]+-----|\s+/', '', $platformPubPem )
);

// Test RSA sign & verify helpers directly
$sampleCanonical = arr2SignStr(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => '5001_1798055000',
        'orderAmount'     => '199.00',
        'orderCurrency'   => 'USD',
    )
);
$sampleSig = encodeSHA256withRSA( $sampleCanonical, $merchantPrivPem );
assert_true( is_string( $sampleSig ) && $sampleSig !== '', 'encodeSHA256withRSA signs with PKCS#8 PEM private key' );
assert_true( verifySHA256withRSA( $sampleCanonical, $sampleSig, $merchantPubPem ), 'verifySHA256withRSA verifies valid signature with PEM public key' );
assert_true( ! verifySHA256withRSA( $sampleCanonical . 'tamper', $sampleSig, $merchantPubPem ), 'verifySHA256withRSA rejects tampered payload' );
assert_true( ! verifySHA256withRSA( $sampleCanonical, 'not_valid_base64!@#', $merchantPubPem ), 'verifySHA256withRSA rejects malformed base64' );
assert_true( ! verifySHA256withRSA( $sampleCanonical, $sampleSig, $platformPubBase64 ), 'verifySHA256withRSA rejects signature from wrong keypair' );
assert_same( false, encodeSHA256withRSA( $sampleCanonical, 'invalid_private_key' ), 'encodeSHA256withRSA returns false on invalid private key' );

// Set stale DB options, then override via environment & *_FILE secret files
$GLOBALS['__mock_wp_options']['woocommerce_pelago_payment_settings'] = array(
    'enabled'           => 'yes',
    'title'             => 'Pelago Pay',
    'description'       => 'Secure checkout',
    'merchantId'        => 'STALE_DB_MERCHANT',
    'appKey'            => 'STALE_DB_APPKEY',
    'merchantPrikey'    => 'STALE_DB_PRIKEY',
    'platformPublicKey' => 'STALE_DB_PUBKEY',
    'testMode'          => 'no',
);

$prikeySecretFile = tempnam( sys_get_temp_dir(), 'pelago_prikey_' );
$pgpaySecretFile  = tempnam( sys_get_temp_dir(), 'pelago_pgpay_' );
file_put_contents( $prikeySecretFile, $merchantPrivPem . "\n" );
file_put_contents( $pgpaySecretFile, "test_pgpay_shared_token_32bytes_minimum_012345\n" );

putenv( 'PELAGO_MERCHANT_ID=10008' );
putenv( 'PELAGO_APP_KEY=env_app_key_test_only' );
putenv( 'PELAGO_MERCHANT_PRIKEY_FILE=' . $prikeySecretFile );
putenv( 'PELAGO_PLATFORM_PUBLIC_KEY=' . $platformPubBase64 );
putenv( 'PGPAY_TOKEN_FILE=' . $pgpaySecretFile );

/**
 * Testable subclass of WC_Pelago_Pay_Gateway to capture outbound payloads/headers
 * and count php://input stream reads without exiting CLI runner.
 */
class Testable_WC_Pelago_Pay_Gateway extends WC_Pelago_Pay_Gateway {
    public array $lastCurrencyCall = array();
    public array $lastPelagoCall   = array();
    public $mockCurrencyReturn     = '';
    public $mockPelagoReturn       = '';
    public string $mockPhpInput    = '';
    public int $phpInputReadCount  = 0;
    public array $lastSentIpnResp  = array();

    protected function request_currency_conversion( string $url, array $data, array $headers = array() ) {
        $this->lastCurrencyCall = array(
            'url'     => $url,
            'data'    => $data,
            'headers' => $headers,
        );
        return $this->mockCurrencyReturn;
    }

    protected function request_pelago_create_order( string $url, string $jsonBody, array $headers ) {
        $this->lastPelagoCall = array(
            'url'     => $url,
            'body'    => $jsonBody,
            'headers' => $headers,
        );
        return $this->mockPelagoReturn;
    }

    protected function read_php_input_stream(): string {
        $this->phpInputReadCount++;
        return $this->mockPhpInput;
    }

    protected function send_ipn_response( string $body, int $httpCode = 200 ): void {
        $this->lastSentIpnResp = array(
            'body'      => $body,
            'http_code' => $httpCode,
        );
    }
}

$gateway = new Testable_WC_Pelago_Pay_Gateway();
assert_same( '10008', $gateway->merchantId, 'Env PELAGO_MERCHANT_ID overrides wp_options' );
assert_same( 'env_app_key_test_only', $gateway->appKey, 'Env PELAGO_APP_KEY overrides wp_options' );
assert_same( trim( $merchantPrivPem ), $gateway->merchantPrikey, 'Secret file PELAGO_MERCHANT_PRIKEY_FILE overrides wp_options' );
assert_same( $platformPubBase64, $gateway->platformPublicKey, 'Env PELAGO_PLATFORM_PUBLIC_KEY overrides wp_options' );

// ---------------------------------------------------------------------------
// 6. End-to-End Checkout (process_payment) & redirectUrl Enforcement Tests
// ---------------------------------------------------------------------------
$order5001 = new Mock_WC_Order( 5001, '199.00', 'USD', 'pelago_payment', 'pending' );
$order5001->save();

// 6a. Test spoofed redirectUrl rejection
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'msg' => 'ok', 'data' => 199.001234 ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'msg'  => '',
        'data' => array(
            'pelagoOrderId'   => 'PO202612240001',
            'merchantOrderId' => '5001_1798055000',
            'expireTime'      => 1798058600000,
            'redirectUrl'     => 'https://phishing-cashier.evil.example/?token=steal',
        ),
    )
);
$spoofResult = $gateway->process_payment( 5001 );
assert_same( 'failure', $spoofResult['result'], 'process_payment must reject non-pelagotech.com redirectUrl' );

// 6b. Test cURL false return handling on currency API & Pelago API (no PHP 8.3 deprecation)
$gateway->mockCurrencyReturn = false;
$curlFailRes1 = $gateway->process_payment( 5001 );
assert_same( 'failure', $curlFailRes1['result'], 'process_payment fails cleanly when currency chttp returns false' );

$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'msg' => 'ok', 'data' => 199 ) );
$gateway->mockPelagoReturn   = false;
$curlFailRes2 = $gateway->process_payment( 5001 );
assert_same( 'failure', $curlFailRes2['result'], 'process_payment fails cleanly when Pelago wPost returns false' );

// 6c. Test valid checkout flow
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'msg' => 'ok', 'data' => 199.00123456 ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'msg'  => '',
        'data' => array(
            'pelagoOrderId'   => 'PO202612240002',
            'merchantOrderId' => '5001_1798055000',
            'expireTime'      => 1798058600000,
            'redirectUrl'     => 'https://unified-cashier.pelagotech.com/?token=valid_tok_123',
        ),
    )
);

$checkoutRes = $gateway->process_payment( 5001 );
assert_same( 'success', $checkoutRes['result'], 'Valid checkout succeeds' );
assert_same( 'https://unified-cashier.pelagotech.com/?token=valid_tok_123', $checkoutRes['redirect'], 'Valid Pelago cashier redirect returned' );
assert_true(
    in_array( 'X-Pgpay-Token: test_pgpay_shared_token_32bytes_minimum_012345', $gateway->lastCurrencyCall['headers'], true ),
    'X-Pgpay-Token header sent to Go pgpay currency endpoint'
);

$sentPelagoBody = json_decode( $gateway->lastPelagoCall['body'], true );
assert_same( '199.00', $sentPelagoBody['data']['orderAmount'], 'orderAmount normalized to 2-decimal string before signing' );
assert_true(
    verifySHA256withRSA( arr2SignStr( $sentPelagoBody['data'] ), $sentPelagoBody['signature'], $merchantPubPem ),
    'Outbound Pelago v2.0 order creation request carries valid RSA-SHA256 signature'
);

$savedMerchantOrderId = $order5001->get_meta( '_pelago_merchant_order_id' );
assert_same( '199.00', $order5001->get_meta( '_pelago_expected_usd_amount' ), 'Order meta _pelago_expected_usd_amount saved' );
assert_true( strpos( $savedMerchantOrderId, '5001_' ) === 0, 'Order meta _pelago_merchant_order_id saved' );
assert_same( 'PO202612240002', $order5001->get_meta( '_pelago_order_id' ), 'Order meta _pelago_order_id saved' );

// ---------------------------------------------------------------------------
// 7. IPN Single-Read php://input + Strong Binding + Anti-Substitution + Idempotency
// ---------------------------------------------------------------------------
$signPlatformCallback = static function ( array $data ) use ( $platformPrivPem ): string {
    $sig = encodeSHA256withRSA( arr2SignStr( $data, '' ), $platformPrivPem );
    assert_true( is_string( $sig ) && $sig !== '', 'Signed test callback payload' );
    return json_encode(
        array(
            'data'      => $data,
            'signature' => $sig,
        ),
        JSON_UNESCAPED_SLASHES
    );
};

// 7a. Attack 1: Small-amount ($1.00) valid platform-signed callback replayed against $199.00 order!
$smallAmountPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_9001',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '1.00',
        'paidAmount'      => '1.00',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( $smallAmountPayload );
$attack1Res = $gateway->handle_ipn_request();
assert_true( ! $attack1Res['ok'], 'Small-amount ($1.00) callback against $199.00 order MUST be rejected' );
assert_same( 'failed:amount mismatch', $attack1Res['body'], 'Amount mismatch error code returned' );
assert_same( 'pending', $order5001->get_status(), 'Order 5001 remains pending after small-amount attack' );

// 7b. Attack 2: Forged merchantOrderId suffix (5001_9999999999 instead of saved meta)
$wrongMerchantOrderPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => '5001_9999999999',
        'orderId'         => 'CRYPTO_9002',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '199.00',
        'paidAmount'      => '199.00',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( $wrongMerchantOrderPayload );
$attack2Res = $gateway->handle_ipn_request();
assert_true( ! $attack2Res['ok'], 'Mismatched merchantOrderId MUST be rejected on new orders' );
assert_same( 'failed:merchantOrderId mismatch', $attack2Res['body'], 'merchantOrderId mismatch returned' );
assert_same( 'pending', $order5001->get_status(), 'Order 5001 remains pending after merchantOrderId substitution' );

// 7c. Attack 3: Currency mismatch (199.00 JPY instead of 199.00 USD)
$wrongCurrencyPayload = $signPlatformCallback(
    array(
        'scenarioCode'    => 'ALIPAY_ONLINE_QRCODE',
        'pelagoOrderId'   => 'PO_FIAT_BAD_CUR',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderAmount'     => '199.00',
        'orderCurrency'   => 'JPY',
        'orderStatus'     => 2,
    )
);
$gateway->set_ipn_raw_body( $wrongCurrencyPayload );
$attack3Res = $gateway->handle_ipn_request();
assert_true( ! $attack3Res['ok'], '199.00 JPY callback against 199.00 USD order MUST be rejected' );
assert_same( 'failed:currency mismatch', $attack3Res['body'], 'currency mismatch returned' );

// 7d. Attack 4: Wrong merchantId ("99999" instead of "10008")
$wrongMerchantIdPayload = $signPlatformCallback(
    array(
        'merchantId'      => '99999',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_9003',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '199.00',
        'paidAmount'      => '199.00',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( $wrongMerchantIdPayload );
$attack4Res = $gateway->handle_ipn_request();
assert_true( ! $attack4Res['ok'], 'Wrong merchantId callback MUST be rejected' );
assert_same( 'failed:merchantId mismatch', $attack4Res['body'], 'merchantId mismatch returned' );

// 7e. Attack 5: Non-Pelago payment method order (e.g. Stripe order #5002)
$stripeOrder = new Mock_WC_Order( 5002, '199.00', 'USD', 'stripe', 'pending' );
$stripeOrder->save();
$stripeAttackPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => '5002_1798055000',
        'orderId'         => 'CRYPTO_9004',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '199.00',
        'paidAmount'      => '199.00',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( $stripeAttackPayload );
$attack5Res = $gateway->handle_ipn_request();
assert_true( ! $attack5Res['ok'], 'Callback targeting Stripe order MUST be rejected' );
assert_same( 'failed:payment method mismatch', $attack5Res['body'], 'payment method mismatch returned' );
assert_same( 'pending', $stripeOrder->get_status(), 'Stripe order untouched' );

// 7f. Attack 6: Crypto underpaid paidAmount ("10.00" with amount="199.00" and payStatus=2)
$underpaidCryptoPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_9005',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '199.00',
        'paidAmount'      => '10.00',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( $underpaidCryptoPayload );
$attack6Res = $gateway->handle_ipn_request();
assert_true( ! $attack6Res['ok'], 'Underpaid paidAmount callback MUST be rejected' );
assert_same( 'failed:paidAmount insufficient', $attack6Res['body'], 'paidAmount insufficient returned' );

// 7g. Valid Crypto IPN via full check_ipn_response() — verify SINGLE php://input read!
$validCryptoPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_OK_5001',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '198.99', // Within 0.01 tolerance of 199.00
        'paidAmount'      => '198.99',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( null );
$gateway->mockPhpInput      = $validCryptoPayload;
$gateway->phpInputReadCount = 0;

$gateway->check_ipn_response();

assert_same( 1, $gateway->phpInputReadCount, 'php://input MUST be read EXACTLY ONCE across check_ipn_request_is_valid + successful_request' );
assert_same( 'SUCCESS', $gateway->lastSentIpnResp['body'] ?? '', 'Valid Crypto IPN returned SUCCESS' );
assert_same( 'processing', $order5001->get_status(), 'Order 5001 transitioned to processing' );
assert_same( 'CRYPTO_OK_5001', $order5001->get_transaction_id(), 'Pelago orderId recorded as WooCommerce transaction_id' );
assert_same( 1, $order5001->statusTransitions, 'Order 5001 status updated once' );

// 7h. Idempotency: Duplicate paid callback & out-of-order timeout callback must NOT re-process or downgrade paid order!
$gateway->set_ipn_raw_body( $validCryptoPayload );
$dupRes = $gateway->handle_ipn_request();
assert_same( 'SUCCESS', $dupRes['body'], 'Duplicate paid callback returns SUCCESS idempotently' );
assert_same( 1, $order5001->statusTransitions, 'Duplicate paid callback did not trigger second status transition' );

$lateTimeoutPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_OK_5001',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '199.00',
        'orderStatus'     => 2, // Timeout
        'payStatus'       => 0,
    )
);
$gateway->set_ipn_raw_body( $lateTimeoutPayload );
$lateTimeoutRes = $gateway->handle_ipn_request();
assert_same( 'SUCCESS', $lateTimeoutRes['body'], 'Out-of-order timeout on already processing order returns SUCCESS' );
assert_same( 'processing', $order5001->get_status(), 'Already processing order MUST NOT be downgraded to failed' );

// 7i. Refunded order idempotency: replaying paid callback MUST NOT re-open a refunded order!
$refundedOrder = new Mock_WC_Order( 5003, '88.00', 'USD', 'pelago_payment', 'refunded' );
$refundedOrder->update_meta_data( '_pelago_expected_usd_amount', '88.00' );
$refundedOrder->update_meta_data( '_pelago_merchant_order_id', '5003_1798055111' );
$refundedOrder->save();
$replayOnRefunded = $signPlatformCallback(
    array(
        'scenarioCode'    => 'WECHAT_ONLINE_QRCODE',
        'pelagoOrderId'   => 'PO_FIAT_5003',
        'merchantOrderId' => '5003_1798055111',
        'orderAmount'     => '88.00',
        'orderCurrency'   => 'USD',
        'orderStatus'     => 2,
    )
);
$gateway->set_ipn_raw_body( $replayOnRefunded );
$refundedRes = $gateway->handle_ipn_request();
assert_same( 'SUCCESS', $refundedRes['body'], 'Replayed callback on refunded order returns SUCCESS' );
assert_same( 'refunded', $refundedOrder->get_status(), 'Refunded order MUST NOT flip back to processing' );

// 7j. Valid Fiat payment callback + Legacy pre-meta USD order fallback
$legacyUsdOrder = new Mock_WC_Order( 5004, '49.99', 'USD', 'pelago', 'pending' ); // Also tests 'pelago' payment_method alias
$legacyUsdOrder->save();

$validFiatLegacy = $signPlatformCallback(
    array(
        'scenarioCode'    => 'ALIPAY_ONLINE_QRCODE',
        'pelagoOrderId'   => 'PO_FIAT_5004',
        'merchantOrderId' => '5004_1798055222',
        'orderAmount'     => '49.99',
        'orderCurrency'   => 'USD',
        'orderStatus'     => 2,
    )
);
$gateway->set_ipn_raw_body( $validFiatLegacy );
$fiatLegacyRes = $gateway->handle_ipn_request();
assert_same( 'SUCCESS', $fiatLegacyRes['body'], 'Valid Fiat callback for legacy USD order succeeded' );
assert_same( 'processing', $legacyUsdOrder->get_status(), 'Legacy USD order transitioned to processing' );
assert_same( 'PO_FIAT_5004', $legacyUsdOrder->get_transaction_id(), 'Fiat pelagoOrderId saved as transaction_id' );
assert_same( '5004_1798055222', $legacyUsdOrder->get_meta( '_pelago_merchant_order_id' ), 'Legacy order locked to verified merchantOrderId' );

// Clean up temp secret files
@unlink( $prikeySecretFile );
@unlink( $pgpaySecretFile );

echo sprintf( "[PASS] All %d assertions passed cleanly on PHP %s with zero warnings/deprecations!\n", $testsPassed, PHP_VERSION );
