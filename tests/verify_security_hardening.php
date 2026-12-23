<?php
/**
 * Local security hardening, B1-B3 concurrency/retry/contract regression & PHP 8.3 verification suite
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
// Minimal WordPress, $wpdb (GET_LOCK/RELEASE_LOCK) & WooCommerce stubs
// ---------------------------------------------------------------------------
define( 'ABSPATH', dirname( __DIR__ ) . '/pelagopay-gateway/' );

$GLOBALS['__mock_wp_options']  = array(
    'active_plugins' => array( 'woocommerce/woocommerce.php' ),
);
$GLOBALS['__mock_wc_logs']     = array();
$GLOBALS['__mock_wc_notices']  = array();
$GLOBALS['__mock_wc_orders']   = array();
$GLOBALS['__mock_order_cache'] = array();
$GLOBALS['__mock_wp_actions']  = array();

/**
 * Deterministic MySQL GET_LOCK / RELEASE_LOCK mock supporting Fiber contention & lock tracking.
 */
class Mock_WPDB {
    /** @var array<string,bool> */
    public array $heldLocks = array();
    public int $getLockCalls = 0;
    public int $releaseLockCalls = 0;

    public function prepare( string $query, ...$args ): string {
        $escaped = array_map(
            static function ( $v ) {
                return is_int( $v ) ? (string) $v : "'" . addslashes( (string) $v ) . "'";
            },
            $args
        );
        return vsprintf( str_replace( array( '%s', '%d' ), '%s', $query ), $escaped );
    }

    public function get_var( string $sql ) {
        if ( preg_match( "/SELECT\s+GET_LOCK\('([^']+)',\s*(\d+)\)/i", $sql, $m ) ) {
            $this->getLockCalls++;
            $lockName = $m[1];
            if ( ! empty( $this->heldLocks[ $lockName ] ) ) {
                return '0';
            }
            $this->heldLocks[ $lockName ] = true;
            return '1';
        }
        if ( preg_match( "/SELECT\s+RELEASE_LOCK\('([^']+)'\)/i", $sql, $m ) ) {
            $this->releaseLockCalls++;
            $lockName = $m[1];
            if ( ! empty( $this->heldLocks[ $lockName ] ) ) {
                unset( $this->heldLocks[ $lockName ] );
                return '1';
            }
            return '0';
        }
        return null;
    }
}

$GLOBALS['wpdb'] = new Mock_WPDB();

function clean_post_cache( int $post_id ): void {
    unset( $GLOBALS['__mock_order_cache'][ $post_id ] );
}
function wp_cache_delete( $key, string $group = '' ): bool {
    if ( is_int( $key ) ) {
        unset( $GLOBALS['__mock_order_cache'][ $key ] );
    } elseif ( is_string( $key ) && strpos( $key, 'order-' ) === 0 ) {
        $oid = (int) substr( $key, 6 );
        unset( $GLOBALS['__mock_order_cache'][ $oid ] );
    }
    return true;
}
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

/**
 * Simulates WooCommerce DB storage + stale WP object cache:
 * - `wc_get_order()` returns a cached clone unless `clean_post_cache()` / `wp_cache_delete()` is called!
 * - `save()` writes committed snapshot to `__mock_wc_orders` DB store.
 */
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
    public bool $simulateObjectCache = false;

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
        $this->meta[ $key ] = is_array( $value ) ? $value : (string) $value;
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
        if ( $this->simulateObjectCache ) {
            $stored                                     = clone $this;
            $GLOBALS['__mock_wc_orders'][ $this->id ]   = $stored;
            $GLOBALS['__mock_order_cache'][ $this->id ] = clone $stored;
            return $this->id;
        }
        $GLOBALS['__mock_wc_orders'][ $this->id ] = $this;
        return $this->id;
    }
}

function wc_get_order( $order_id ) {
    $id = is_numeric( $order_id ) ? (int) $order_id : 0;
    if ( isset( $GLOBALS['__mock_order_cache'][ $id ] ) ) {
        return clone $GLOBALS['__mock_order_cache'][ $id ];
    }
    if ( isset( $GLOBALS['__mock_wc_orders'][ $id ] ) ) {
        $obj = $GLOBALS['__mock_wc_orders'][ $id ];
        if ( $obj instanceof Mock_WC_Order && $obj->simulateObjectCache ) {
            $GLOBALS['__mock_order_cache'][ $id ] = clone $obj;
            return clone $obj;
        }
        return $obj;
    }
    return false;
}

function get_committed_order( int $order_id ): Mock_WC_Order {
    return $GLOBALS['__mock_wc_orders'][ $order_id ];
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
// 2. PHP 8.3 UTF-8, Strict Int, USD Formatting, and redirectUrl Whitelist Tests
// ---------------------------------------------------------------------------
assert_same( 'hello', to_utf8( 'hello' ), 'to_utf8 preserves UTF-8 string' );
assert_same( 42, to_utf8( 42 ), 'to_utf8 safely ignores non-string int without PHP 8.3 TypeError' );
assert_same( null, to_utf8( null ), 'to_utf8 safely handles null' );
assert_same( array( 'a' => 'ok', 'n' => 7 ), to_utf8( array( 'a' => 'ok', 'n' => 7 ) ), 'to_utf8 handles mixed arrays' );

assert_same( 2, pelago_parse_strict_int( 2 ), 'pelago_parse_strict_int accepts int 2' );
assert_same( 11, pelago_parse_strict_int( '11' ), 'pelago_parse_strict_int accepts integer string "11"' );
assert_same( null, pelago_parse_strict_int( 1.9 ), 'pelago_parse_strict_int rejects float 1.9 (no truncation)' );
assert_same( null, pelago_parse_strict_int( '1.9' ), 'pelago_parse_strict_int rejects decimal string "1.9"' );
assert_same( null, pelago_parse_strict_int( true ), 'pelago_parse_strict_int rejects bool' );

assert_true( pelago_is_usd_stablecoin_id( 'USDT-TRC20' ), 'USDT-TRC20 recognized as USD stablecoin' );
assert_true( pelago_is_usd_stablecoin_id( 'ETHEREUM-USDC' ), 'ETHEREUM-USDC recognized as USD stablecoin' );
assert_true( pelago_is_usd_stablecoin_id( 'SOLANA-USDC' ), 'SOLANA-USDC recognized as USD stablecoin' );
assert_true( ! pelago_is_usd_stablecoin_id( 'SOLANA-ROAM' ), 'SOLANA-ROAM recognized as non-stablecoin token' );
assert_true( ! pelago_is_usd_stablecoin_id( 'BINANCE-ROAM' ), 'BINANCE-ROAM recognized as non-stablecoin token' );
assert_true( ! pelago_is_usd_stablecoin_id( 'BSC-ROAM' ), 'BSC-ROAM recognized as non-stablecoin token' );

assert_same( '199.00', pelago_format_usd_amount( 199 ), 'USD int 199 -> 199.00' );
assert_same( '19.90', pelago_format_usd_amount( '19.90' ), 'USD string "19.90" -> "19.90"' );
assert_same( '199.90', pelago_format_usd_amount( 199.9 ), 'USD float 199.9 -> 199.90' );
assert_same( '1.00', pelago_format_usd_amount( '1.00123456' ), 'USD high-precision string 1.00123456 -> 1.00' );
assert_same( '1.01', pelago_format_usd_amount( '1.005' ), 'USD half-up rounding 1.005 -> 1.01' );
assert_same( '0.01', pelago_format_usd_amount( '0.009' ), 'USD 0.009 rounds up to 0.01' );
assert_same( null, pelago_format_usd_amount( '0.004' ), 'USD 0.004 (< 0.01 after rounding) rejected' );
assert_same( null, pelago_format_usd_amount( 0 ), 'USD 0 rejected' );
assert_same( null, pelago_format_usd_amount( -10 ), 'USD negative rejected' );
assert_same( null, pelago_format_usd_amount( 'abc' ), 'USD non-numeric rejected' );

assert_true( pelago_amounts_match_within_tolerance( '19.98', '19.99', 0.01 ), '19.98 matches 19.99 within 0.01 tolerance' );
assert_true( ! pelago_amounts_match_within_tolerance( '19.97', '19.99', 0.01 ), '19.97 rejected against 19.99' );
assert_true( ! pelago_amounts_match_within_tolerance( '1.00', '199.00', 0.01 ), '1.00 rejected against 199.00' );

assert_true( pelago_is_valid_redirect_url( 'https://unified-cashier.pelagotech.com/?token=t939hw07psuc0xkf3n' ), 'Valid unified-cashier URL accepted' );
assert_true( pelago_is_valid_redirect_url( 'https://fiat-cashier.pelagotech.com/pay/order123' ), 'Valid fiat-cashier URL accepted' );
assert_true( pelago_is_valid_redirect_url( 'https://a.b.unified-cashier.pelagotech.com/pay' ), 'Valid multilevel subdomain accepted' );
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

$tlsPrivKey = openssl_pkey_new(
    array(
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    )
);
$csr     = openssl_csr_new( array( 'commonName' => 'localhost' ), $tlsPrivKey );
$x509    = openssl_csr_sign( $csr, null, $tlsPrivKey, 1 );
$certPem = '';
$keyPem  = '';
openssl_x509_export( $x509, $certPem );
openssl_pkey_export( $tlsPrivKey, $keyPem );

$tmpCertFile = tempnam( sys_get_temp_dir(), 'pelago_test_cert_' );
file_put_contents( $tmpCertFile, $certPem . "\n" . $keyPem );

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
usleep( 200000 );

$selfSignedUrl = "https://127.0.0.1:{$tlsPort}/test";
$chttpTlsRes   = chttp(
    array(
        'url'   => $selfSignedUrl,
        'do'    => 'POST',
        'nossl' => '1',
        'data'  => array( 'hello' => 'world' ),
    )
);
$chttpCodeRes = chttp( array( 'url' => $selfSignedUrl, 'code' => '1' ) );
$wPostTlsRes  = wPost( $selfSignedUrl, array( 'hello' => 'world' ) );
$wGetTlsRes   = wGet( $selfSignedUrl, array( 'a' => '1' ) );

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
assert_same( false, $wPostTlsRes, 'wPost strictly rejects self-signed TLS cert and returns false' );
assert_same( false, $wGetTlsRes, 'wGet strictly rejects self-signed TLS cert and returns false' );

// ---------------------------------------------------------------------------
// 4. Local Desensitized Logging (including free-text header/token & runtime secret scrubbing)
// ---------------------------------------------------------------------------
$GLOBALS['__mock_wc_logs'] = array();
writeLog(
    'no',
    'Test payment log https://unified-cashier.pelagotech.com/?token=SUPER_SECRET_CASHIER_TOKEN_999 and X-App-Key: FREE_TEXT_HEADER_KEY_555',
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
$loggedMsg = $GLOBALS['__mock_wc_logs'][0]['message'];

foreach ( array(
    'SUPER_SECRET_CASHIER_TOKEN_999',
    'FREE_TEXT_HEADER_KEY_555',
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
$merchantPubPem = openssl_pkey_get_details( $merchantKeyRes )['key'];

$platformKeyRes = openssl_pkey_new(
    array(
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    )
);
$platformPrivPem = '';
openssl_pkey_export( $platformKeyRes, $platformPrivPem );
$platformPubPem    = openssl_pkey_get_details( $platformKeyRes )['key'];
$platformPubBase64 = trim( preg_replace( '/-----BEGIN [^-]+-----|-----END [^-]+-----|\s+/', '', $platformPubPem ) );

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
assert_true( verifySHA256withRSA( $sampleCanonical, $sampleSig, $merchantPubPem ), 'verifySHA256withRSA verifies valid signature' );
assert_true( ! verifySHA256withRSA( $sampleCanonical . 'tamper', $sampleSig, $merchantPubPem ), 'verifySHA256withRSA rejects tampered payload' );
assert_true( ! verifySHA256withRSA( $sampleCanonical, 'not_valid_base64!@#', $merchantPubPem ), 'verifySHA256withRSA rejects malformed base64' );
assert_true( ! verifySHA256withRSA( $sampleCanonical, $sampleSig, $platformPubBase64 ), 'verifySHA256withRSA rejects signature from wrong keypair' );
assert_same( false, encodeSHA256withRSA( $sampleCanonical, 'invalid_private_key' ), 'encodeSHA256withRSA returns false on invalid private key' );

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

class Testable_WC_Pelago_Pay_Gateway extends WC_Pelago_Pay_Gateway {
    public array $lastCurrencyCall = array();
    public array $lastPelagoCall   = array();
    public $mockCurrencyReturn     = '';
    public $mockPelagoReturn       = '';
    public string $mockPhpInput    = '';
    public int $phpInputReadCount  = 0;
    public array $lastSentIpnResp  = array();
    public bool $pauseInsideMutex  = false;

    protected function reload_order_fresh( int $orderId ) {
        $order = parent::reload_order_fresh( $orderId );
        if ( $this->pauseInsideMutex && \Fiber::getCurrent() !== null ) {
            $this->pauseInsideMutex = false;
            \Fiber::suspend();
        }
        return $order;
    }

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

// Verify Suggestion 1 fix: upstream free-text error msg is NOT dumped raw into logs and runtime secrets are scrubbed
$logProbeOrder = new Mock_WC_Order( 5000, '19.90', 'USD', 'pelago_payment', 'pending' );
$logProbeOrder->save();
$gateway->mockCurrencyReturn = json_encode( array( 'code' => -1, 'msg' => 'upstream rejected X-App-Key: AUDIT_SENTINEL_NOT_A_SECRET and env_app_key_test_only' ) );
$GLOBALS['__mock_wc_logs']   = array();
$gateway->process_payment( 5000 );
$joinedLogs = json_encode( $GLOBALS['__mock_wc_logs'] );
assert_true( strpos( $joinedLogs, 'AUDIT_SENTINEL_NOT_A_SECRET' ) === false, 'Upstream free-text error msg not dumped into logs' );
assert_true( strpos( $joinedLogs, 'env_app_key_test_only' ) === false, 'Active runtime appKey never appears in logs' );

// Also verify direct writeLog scrubs active runtime secret even if passed in free text
$GLOBALS['__mock_wc_logs'] = array();
writeLog( 'no', 'Exception mentioning env_app_key_test_only and test_pgpay_shared_token_32bytes_minimum_012345', array() );
assert_true( strpos( json_encode( $GLOBALS['__mock_wc_logs'] ), 'env_app_key_test_only' ) === false, 'Runtime appKey scrubbed from free-text message' );
assert_true( strpos( json_encode( $GLOBALS['__mock_wc_logs'] ), 'test_pgpay_shared_token_32bytes_minimum_012345' ) === false, 'Runtime pgpayToken scrubbed from free-text message' );

// ---------------------------------------------------------------------------
// 6. Checkout (process_payment) & redirectUrl Enforcement Tests
// ---------------------------------------------------------------------------
$order5001 = new Mock_WC_Order( 5001, '199.00', 'USD', 'pelago_payment', 'pending' );
$order5001->save();

$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'msg' => 'ok', 'data' => '199.00' ) );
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

$gateway->mockCurrencyReturn = false;
assert_same( 'failure', $gateway->process_payment( 5001 )['result'], 'process_payment fails cleanly when currency chttp returns false' );

$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'msg' => 'ok', 'data' => '199.00' ) );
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

$committed5001        = get_committed_order( 5001 );
$savedMerchantOrderId = $sentPelagoBody['data']['merchantOrderId'];
$savedAttempts5001    = json_decode( (string) $committed5001->get_meta( '_pelago_payment_attempts' ), true );
assert_true( is_array( $savedAttempts5001 ) && isset( $savedAttempts5001[ $savedMerchantOrderId ] ), '_pelago_payment_attempts records valid attempt' );
assert_same( '199.00', $savedAttempts5001[ $savedMerchantOrderId ]['expected_usd'], 'Attempt expected_usd is 199.00' );

// ---------------------------------------------------------------------------
// 7. Helper to sign platform IPN payloads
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

// ---------------------------------------------------------------------------
// 8. Attack & Negative Verification Tests (Anti-Substitution, Amount, Currency, MerchantId)
// ---------------------------------------------------------------------------
// 8a. Small-amount ($1.00 USDT) callback replayed against $199.00 order
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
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
    )
);
$attack1Res = $gateway->handle_ipn_request();
assert_true( ! $attack1Res['ok'], 'Small-amount ($1.00) callback against $199.00 order MUST be rejected' );
assert_same( 'failed:amount mismatch', $attack1Res['body'], 'Amount mismatch returned' );

// 8b. Unregistered merchantOrderId suffix (5001_9999999999)
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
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
    )
);
$attack2Res = $gateway->handle_ipn_request();
assert_same( 'failed:merchantOrderId mismatch', $attack2Res['body'], 'Unregistered merchantOrderId rejected' );

// 8c. Fiat currency mismatch (199.00 JPY instead of 199.00 USD)
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'scenarioCode'    => 'ONLINE_QRCODE',
            'pelagoOrderId'   => 'PO_FIAT_BAD_CUR',
            'merchantOrderId' => $savedMerchantOrderId,
            'orderAmount'     => '199.00',
            'orderCurrency'   => 'JPY',
            'orderCountry'    => 'China',
            'orderStatus'     => 2,
        )
    )
);
assert_same( 'failed:currency mismatch', $gateway->handle_ipn_request()['body'], 'Fiat JPY currency mismatch rejected' );

// 8d. Crypto missing merchantId & wrong merchantId
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantOrderId' => $savedMerchantOrderId,
            'orderId'         => 'CRYPTO_NO_MID',
            'coinId'          => 'USDT-TRC20',
            'amount'          => '199.00',
            'paidAmount'      => '199.00',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'failed:missing merchantId', $gateway->handle_ipn_request()['body'], 'Crypto callback missing merchantId rejected' );

$gateway->set_ipn_raw_body(
    $signPlatformCallback(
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
    )
);
assert_same( 'failed:merchantId mismatch', $gateway->handle_ipn_request()['body'], 'Wrong merchantId rejected' );

// 8e. Non-Pelago payment method order (Stripe order #5002)
$stripeOrder = new Mock_WC_Order( 5002, '199.00', 'USD', 'stripe', 'pending' );
$stripeOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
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
    )
);
assert_same( 'failed:payment method mismatch', $gateway->handle_ipn_request()['body'], 'Stripe order callback rejected' );

// 8f. Crypto underpaid paidAmount & non-integer status rejection
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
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
    )
);
assert_same( 'failed:paidAmount insufficient', $gateway->handle_ipn_request()['body'], 'Underpaid stablecoin paidAmount rejected' );

$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => $savedMerchantOrderId,
            'orderId'         => 'CRYPTO_FLOAT_STATUS',
            'coinId'          => 'USDT-TRC20',
            'amount'          => '199.00',
            'paidAmount'      => '199.00',
            'orderStatus'     => '1.9',
            'payStatus'       => 2,
        )
    )
);
assert_same( 'failed:invalid orderStatus', $gateway->handle_ipn_request()['body'], 'Decimal orderStatus "1.9" rejected without int truncation' );

// 8g. Valid Crypto USDT IPN via check_ipn_response() — verify SINGLE php://input read!
$validCryptoPayload = $signPlatformCallback(
    array(
        'merchantId'      => '10008',
        'merchantOrderId' => $savedMerchantOrderId,
        'orderId'         => 'CRYPTO_OK_5001',
        'coinId'          => 'USDT-TRC20',
        'amount'          => '198.99',
        'paidAmount'      => '198.99',
        'orderStatus'     => 1,
        'payStatus'       => 2,
    )
);
$gateway->set_ipn_raw_body( null );
$gateway->mockPhpInput      = $validCryptoPayload;
$gateway->phpInputReadCount = 0;
$gateway->check_ipn_response();

assert_same( 1, $gateway->phpInputReadCount, 'php://input read EXACTLY ONCE across check_ipn_request_is_valid + successful_request' );
assert_same( 'SUCCESS', $gateway->lastSentIpnResp['body'] ?? '', 'Valid Crypto IPN returned SUCCESS' );
$committed5001 = get_committed_order( 5001 );
assert_same( 'processing', $committed5001->get_status(), 'Order 5001 transitioned to processing' );
assert_same( 'CRYPTO_OK_5001', $committed5001->get_transaction_id(), 'Pelago orderId recorded as transaction_id' );
assert_same( $savedMerchantOrderId, $committed5001->get_meta( '_pelago_settled_merchant_order_id' ), 'Settled merchantOrderId locked' );

// ---------------------------------------------------------------------------
// 9. B1 Regression: Per-Order DB Advisory Mutex + Stale Cache Reload Prevents Race Downgrade
// ---------------------------------------------------------------------------
// 9a. Concurrent Fiber contention: Worker A holds pelago_ipn_7001 mutex while Worker B arrives -> Worker B gets HTTP 503 (retryable), lock released cleanly!
$race7001                      = new Mock_WC_Order( 7001, '199.00', 'USD', 'pelago_payment', 'pending' );
$race7001->simulateObjectCache = true;
$race7001->update_meta_data( '_pelago_expected_usd_amount', '199.00' );
$race7001->update_meta_data( '_pelago_merchant_order_id', '7001_1798055000' );
$race7001->save();

$base7001 = array(
    'merchantId'      => '10008',
    'merchantOrderId' => '7001_1798055000',
    'orderId'         => 'CO_RACE_7001',
    'coinId'          => 'USDT-TRC20',
    'amount'          => '199.00',
    'paidAmount'      => '199.00',
);

$workerA = new Testable_WC_Pelago_Pay_Gateway();
$workerB = new Testable_WC_Pelago_Pay_Gateway();
$workerA->set_ipn_raw_body( $signPlatformCallback( $base7001 + array( 'orderStatus' => 1, 'payStatus' => 2 ) ) );
$workerB->set_ipn_raw_body( $signPlatformCallback( $base7001 + array( 'orderStatus' => 2, 'payStatus' => 0 ) ) );

$workerA->pauseInsideMutex = true;
$fiberA                    = new Fiber( fn() => $workerA->handle_ipn_request() );
$fiberA->start();

// While Worker A holds GET_LOCK('pelago_ipn_7001'), Worker B attempts concurrent timeout update:
assert_true( ! empty( $GLOBALS['wpdb']->heldLocks['pelago_ipn_7001'] ), 'GET_LOCK pelago_ipn_7001 is held by Worker A' );
$contendedB = $workerB->handle_ipn_request();
assert_same( 503, $contendedB['http_code'], 'Concurrent callback during held mutex returns HTTP 503 for Pelago retry' );
assert_same( 'failed:order lock timeout', $contendedB['body'], 'Contended callback returns lock timeout body' );

// Resume Worker A to finish committing `processing` and release GET_LOCK:
$fiberA->resume();
$resA = $fiberA->getReturn();
assert_same( 'SUCCESS', $resA['body'], 'Worker A commits paid status cleanly' );
assert_true( empty( $GLOBALS['wpdb']->heldLocks['pelago_ipn_7001'] ), 'RELEASE_LOCK freed pelago_ipn_7001 in finally' );

// Now simulate stale WP object cache still holding an old 'pending' snapshot when Worker B retries timeout!
$GLOBALS['__mock_order_cache'][7001] = new Mock_WC_Order( 7001, '199.00', 'USD', 'pelago_payment', 'pending' );
$retryTimeoutB                       = $workerB->handle_ipn_request();
assert_same( 'SUCCESS', $retryTimeoutB['body'], 'Retried timeout callback after payment returns idempotent SUCCESS' );
$final7001 = get_committed_order( 7001 );
assert_same( 'processing', $final7001->get_status(), 'B1 FIXED: Stale cache cleared inside lock; paid order NEVER downgraded to failed' );
assert_same( 1, $final7001->statusTransitions, 'Order 7001 transitioned status exactly ONCE' );

// 9b. Double concurrent success callbacks -> exactly 1 status transition!
$workerC = new Testable_WC_Pelago_Pay_Gateway();
$workerC->set_ipn_raw_body( $signPlatformCallback( $base7001 + array( 'orderStatus' => 1, 'payStatus' => 2 ) ) );
assert_same( 'SUCCESS', $workerC->handle_ipn_request()['body'], 'Second success callback returns idempotent SUCCESS' );
assert_same( 1, get_committed_order( 7001 )->statusTransitions, 'Double success caused zero extra status transitions' );

// 9c. Success vs Cancel -> remains processing
$workerCancel = new Testable_WC_Pelago_Pay_Gateway();
$workerCancel->set_ipn_raw_body( $signPlatformCallback( $base7001 + array( 'orderStatus' => 3, 'payStatus' => 0 ) ) );
assert_same( 'SUCCESS', $workerCancel->handle_ipn_request()['body'], 'Late cancel callback returns idempotent SUCCESS' );
assert_same( 'processing', get_committed_order( 7001 )->get_status(), 'Paid order never downgraded to cancelled' );

// ---------------------------------------------------------------------------
// 10. B2 Regression: Multi-Attempt Map (`_pelago_payment_attempts`) Preserves Previous Valid Attempts
// ---------------------------------------------------------------------------
$retryOrder = new Mock_WC_Order( 7002, '199.00', 'USD', 'pelago_payment', 'pending' );
$retryOrder->update_meta_data( '_pelago_expected_usd_amount', '199.00' );
$retryOrder->update_meta_data( '_pelago_merchant_order_id', '7002_1798055000' );
$retryOrder->save();

// Customer clicks checkout retry: currency conversion succeeds, but Pelago order/create network call fails!
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '199.00' ) );
$gateway->mockPelagoReturn   = false;
$failedRetryCheckout         = $gateway->process_payment( 7002 );
assert_same( 'failure', $failedRetryCheckout['result'], 'Retry checkout fails when Pelago create call fails' );

// Now Pelago sends valid paid IPN for the FIRST valid attempt (`7002_1798055000`)!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => '7002_1798055000',
            'orderId'         => 'CO_FIRST_VALID_7002',
            'coinId'          => 'USDT-ERC20',
            'amount'          => '199.00',
            'paidAmount'      => '199.00',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
$firstAttemptIpn = $gateway->handle_ipn_request();
assert_true( $firstAttemptIpn['ok'], 'B2 FIXED: Previous valid attempt 7002_1798055000 is ACCEPTED after failed retry!' );
assert_same( 'SUCCESS', $firstAttemptIpn['body'], 'Previous valid attempt settles order 7002 cleanly' );
$committed7002 = get_committed_order( 7002 );
assert_same( 'processing', $committed7002->get_status(), 'Order 7002 transitioned to processing' );
assert_same( '7002_1798055000', $committed7002->get_meta( '_pelago_settled_merchant_order_id' ), 'Order 7002 locked to settled attempt 7002_1798055000' );

// 10b. Two succeeded checkout attempts on order 7010:
// - Stale timeout on Attempt #1 MUST NOT mark order failed while Attempt #2 is active!
// - Paid callback on Attempt #2 settles order once; subsequent duplicate paid callback on Attempt #1 does NOT double-settle!
$multiOrder = new Mock_WC_Order( 7010, '59.00', 'USD', 'pelago_payment', 'pending' );
$multiOrder->save();

$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '59.00' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_7010_A1',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/?token=a1',
        ),
    )
);
assert_same( 'success', $gateway->process_payment( 7010 )['result'], 'Attempt #1 created' );
$attempt1Id = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];

$gateway->mockPelagoReturn = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_7010_A2',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/?token=a2',
        ),
    )
);
assert_same( 'success', $gateway->process_payment( 7010 )['result'], 'Attempt #2 created' );
$attempt2Id = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];
assert_true( $attempt1Id !== $attempt2Id, 'Unique merchantOrderIds generated even within same second' );

// Attempt #1 times out while customer is paying Attempt #2:
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => $attempt1Id,
            'orderId'         => 'CO_7010_A1',
            'coinId'          => null,
            'amount'          => '0',
            'paidAmount'      => '0',
            'orderStatus'     => 2,
            'payStatus'       => 0,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Stale attempt #1 unselected-coin timeout handled' );
assert_same( 'pending', get_committed_order( 7010 )->get_status(), 'Order 7010 stays pending while newer Attempt #2 is active' );

// Attempt #2 succeeds:
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => $attempt2Id,
            'orderId'         => 'CO_7010_A2',
            'coinId'          => 'SOLANA-USDC',
            'amount'          => '59',
            'paidAmount'      => '59',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Attempt #2 paid callback succeeds' );
assert_same( 'processing', get_committed_order( 7010 )->get_status(), 'Order 7010 settled by Attempt #2' );
assert_same( 1, get_committed_order( 7010 )->statusTransitions, 'Order 7010 transitioned once' );

// Now if Attempt #1 ALSO gets paid later, order must NOT double-settle, and records reconciliation note:
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => $attempt1Id,
            'orderId'         => 'CO_7010_A1',
            'coinId'          => 'SOLANA-USDC',
            'amount'          => '59',
            'paidAmount'      => '59',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Duplicate paid on different attempt returns SUCCESS without double-settling' );
assert_same( 1, get_committed_order( 7010 )->statusTransitions, 'Still exactly 1 status transition on Order 7010' );
assert_same( $attempt2Id, get_committed_order( 7010 )->get_meta( '_pelago_settled_merchant_order_id' ), 'Settled attempt remains Attempt #2' );

// ---------------------------------------------------------------------------
// 11. B3 Regression: Real Production Pelago Fiat, Unselected-Coin, and *-ROAM Token Callbacks
// ---------------------------------------------------------------------------
// 11a. Exact production Fiat callback shape (order #3945 style: NO merchantId, scenarioCode, pelagoOrderId, orderAmount, orderCurrency="USD")
$fiatOrder = new Mock_WC_Order( 3945, '0.10', 'USD', 'pelago_payment', 'pending' );
$fiatOrder->save();
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '0.10' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_REAL_FIAT_3945',
            'redirectUrl'   => 'https://fiat-cashier.pelagotech.com/?token=fiat3945',
        ),
    )
);
assert_same( 'success', $gateway->process_payment( 3945 )['result'], 'Fiat order 3945 created' );
$fiatMoid = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];

$realFiatCallback = $signPlatformCallback(
    array(
        'expireTime'      => '2026-03-10T08:00:00Z',
        'failedReason'    => '',
        'merchantOrderId' => $fiatMoid,
        'orderAmount'     => '0.1',
        'orderCountry'    => 'China',
        'orderCurrency'   => 'USD',
        'orderStatus'     => 2,
        'paymentUrl'      => 'https://fiat-cashier.pelagotech.com/?token=fiat3945',
        'pelagoOrderId'   => 'PO_REAL_FIAT_3945',
        'scenarioCode'    => 'ONLINE_QRCODE',
    )
);
$gateway->set_ipn_raw_body( $realFiatCallback );
$fiatRes = $gateway->handle_ipn_request();
assert_true( $fiatRes['ok'], 'B3 FIXED: Real production Fiat callback (without merchantId) accepted!' );
assert_same( 'processing', get_committed_order( 3945 )->get_status(), 'Fiat order 3945 settled to processing' );
assert_same( 'PO_REAL_FIAT_3945', get_committed_order( 3945 )->get_transaction_id(), 'Fiat pelagoOrderId saved' );

// 11b. Exact production SOLANA-ROAM direct token payment & timeout (amount in ROAM tokens = "24910.63" for $499.00 USD order)
$roamDirectOrder = new Mock_WC_Order( 3926, '499.00', 'USD', 'pelago_payment', 'pending' );
$roamDirectOrder->save();
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '499.00' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_ROAM_3926',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/?token=roam3926',
        ),
    )
);
assert_same( 'success', $gateway->process_payment( 3926 )['result'], 'ROAM order 3926 created' );
$roamMoid3926 = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];

// Underpaid ROAM token (paid 100 ROAM < required 24910.63 ROAM) with orderStatus=1, payStatus=2 MUST be rejected!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $roamMoid3926,
            'orderId'         => 'CO_ROAM_3926',
            'coinId'          => 'SOLANA-ROAM',
            'amount'          => '24910.63',
            'paidAmount'      => '100.00',
            'refundAmount'    => '0',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'failed:paidAmount insufficient', $gateway->handle_ipn_request()['body'], 'Underpaid SOLANA-ROAM token paidAmount rejected' );

// Full ROAM token payment (paidAmount "24910.63" >= amount "24910.63") succeeds cleanly!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $roamMoid3926,
            'orderId'         => 'CO_ROAM_3926',
            'coinId'          => 'SOLANA-ROAM',
            'amount'          => '24910.63',
            'paidAmount'      => '24910.63',
            'refundAmount'    => '0',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'B3 FIXED: Full SOLANA-ROAM token payment accepted!' );
assert_same( 'processing', get_committed_order( 3926 )->get_status(), 'ROAM order 3926 settled to processing' );

// 11c. Exact production BINANCE-ROAM Exchange Pending (orderStatus=10) -> Exchange Success (orderStatus=11) lifecycle (order #3893)
$roamExOrder = new Mock_WC_Order( 3893, '0.10', 'USD', 'pelago_payment', 'pending' );
$roamExOrder->save();
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '0.10' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_BINANCE_ROAM_3893',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/?token=roam3893',
        ),
    )
);
assert_same( 'success', $gateway->process_payment( 3893 )['result'], 'BINANCE-ROAM order 3893 created' );
$roamMoid3893 = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];

// Step 1: orderStatus=10 (Exchange Pending, paidAmount=null, payStatus=3, amount="0.834355" ROAM) -> records note & returns SUCCESS!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $roamMoid3893,
            'orderId'         => 'CO2025082708184930181',
            'coinId'          => 'BINANCE-ROAM',
            'amount'          => '0.834355',
            'paidAmount'      => null,
            'refundAmount'    => '0',
            'orderStatus'     => 10,
            'payStatus'       => 3,
        )
    )
);
$exPendingRes = $gateway->handle_ipn_request();
assert_true( $exPendingRes['ok'], 'BINANCE-ROAM orderStatus=10 (Exchange Pending) returns 200 SUCCESS without error' );
assert_same( 'pending', get_committed_order( 3893 )->get_status(), 'Order 3893 stays pending during Exchange Pending' );

// Step 2: orderStatus=11 (Exchange Success, paidAmount="0.100705" USD >= $0.10 expected USD, payStatus=3) -> settles to processing!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $roamMoid3893,
            'orderId'         => 'CO2025082708184930181',
            'coinId'          => 'BINANCE-ROAM',
            'amount'          => '0.834355',
            'paidAmount'      => '0.100705',
            'refundAmount'    => '0',
            'orderStatus'     => 11,
            'payStatus'       => 3,
        )
    )
);
$exSuccessRes = $gateway->handle_ipn_request();
assert_true( $exSuccessRes['ok'], 'BINANCE-ROAM orderStatus=11 (Exchange Success) settles order cleanly' );
assert_same( 'processing', get_committed_order( 3893 )->get_status(), 'Order 3893 transitioned to processing on Exchange Success' );

// 11d. Unselected-coin cashier timeout (coinId=null, amount="0", orderStatus=2) on single-attempt order -> transitions to failed, cannot spoof orderStatus=1!
$unselectedOrder = new Mock_WC_Order( 7020, '199.00', 'USD', 'pelago_payment', 'pending' );
$unselectedOrder->save();
$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '199.00' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_7020',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/?token=7020',
        ),
    )
);
$gateway->process_payment( 7020 );
$moid7020 = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];

// Attack: coinId=null with orderStatus=1 MUST be rejected!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $moid7020,
            'orderId'         => 'CO_7020',
            'coinId'          => null,
            'amount'          => '0',
            'paidAmount'      => '0',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'failed:missing coinId', $gateway->handle_ipn_request()['body'], 'coinId=null cannot settle orderStatus=1' );

// Legitimate unselected-coin timeout (orderStatus=2, payStatus=0):
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $moid7020,
            'orderId'         => 'CO_7020',
            'coinId'          => null,
            'amount'          => '0',
            'paidAmount'      => '0',
            'orderStatus'     => 2,
            'payStatus'       => 0,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Unselected-coin timeout returns SUCCESS' );
assert_same( 'failed', get_committed_order( 7020 )->get_status(), 'Single-attempt unselected-coin timeout marks order failed' );

// 11e. Legacy pre-meta USD order succeeds; legacy pre-meta non-USD order without USD snapshot safely rejected
$legacyUsdOrder = new Mock_WC_Order( 5004, '49.99', 'USD', 'pelago', 'pending' );
$legacyUsdOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'scenarioCode'    => 'ONLINE_QRCODE',
            'pelagoOrderId'   => 'PO_FIAT_5004',
            'merchantOrderId' => '5004_1798055222',
            'orderAmount'     => '49.99',
            'orderCurrency'   => 'USD',
            'orderStatus'     => 2,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Legacy pre-meta USD order accepted' );
assert_same( 'processing', get_committed_order( 5004 )->get_status(), 'Legacy USD order settled' );

$legacyEurOrder = new Mock_WC_Order( 7003, '199.00', 'EUR', 'pelago_payment', 'pending' );
$legacyEurOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => '10008',
            'merchantOrderId' => '7003_1798055000',
            'orderId'         => 'CO_EUR_7003',
            'coinId'          => 'USDT-TRC20',
            'amount'          => '210.00',
            'paidAmount'      => '210.00',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
assert_same( 'failed:expected amount unavailable', $gateway->handle_ipn_request()['body'], 'Legacy pre-meta non-USD order without snapshot never trusts callback amount' );

// ---------------------------------------------------------------------------
// 12. B4 Regression: Official Pelago FAILED Status Mapping (Fiat 4=FAILED, Crypto 4=FAILED)
// ---------------------------------------------------------------------------
$fiatFailedOrder = new Mock_WC_Order( 7105, '0.10', 'USD', 'pelago_payment', 'pending' );
$fiatFailedOrder->update_meta_data( '_pelago_expected_usd_amount', '0.10' );
$fiatFailedOrder->update_meta_data( '_pelago_merchant_order_id', '7105_1798055000' );
$fiatFailedOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'scenarioCode'    => 'ONLINE_QRCODE',
            'pelagoOrderId'   => 'PO_FIAT_FAIL_7105',
            'merchantOrderId' => '7105_1798055000',
            'orderAmount'     => '0.1',
            'orderCurrency'   => 'USD',
            'orderStatus'     => 4,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Fiat orderStatus=4 (FAILED) returns SUCCESS' );
assert_same( 'failed', get_committed_order( 7105 )->get_status(), 'B4 FIXED: Fiat orderStatus=4 maps to failed (not cancelled)' );

$cryptoFailedOrder = new Mock_WC_Order( 7106, '0.10', 'USD', 'pelago_payment', 'pending' );
$cryptoFailedOrder->update_meta_data( '_pelago_expected_usd_amount', '0.10' );
$cryptoFailedOrder->update_meta_data( '_pelago_merchant_order_id', '7106_1798055000' );
$cryptoFailedOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => '7106_1798055000',
            'orderId'         => 'CO_CRYPTO_FAIL_7106',
            'coinId'          => 'SOLANA-USDC',
            'amount'          => '0.1',
            'paidAmount'      => '0',
            'orderStatus'     => 4,
            'payStatus'       => 0,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Crypto orderStatus=4 (FAILED) returns SUCCESS' );
assert_same( 'failed', get_committed_order( 7106 )->get_status(), 'B4 FIXED: Crypto orderStatus=4 maps to failed (not left pending with refund note)' );

// ---------------------------------------------------------------------------
// 13. B2 Boundary Regression (round2-boundaries): Active Attempts Never Evicted at Cap 20
// ---------------------------------------------------------------------------
$capOrder = new Mock_WC_Order( 7201, '199.00', 'USD', 'pelago_payment', 'pending' );
$capOrder->save();

$gateway->mockCurrencyReturn = json_encode( array( 'code' => 1, 'data' => '199.00' ) );
$gateway->mockPelagoReturn   = json_encode(
    array(
        'code' => 0,
        'data' => array(
            'pelagoOrderId' => 'PO_CAP_OK',
            'redirectUrl'   => 'https://unified-cashier.pelagotech.com/pay',
        ),
    )
);

$createdAttemptIds = array();
for ( $i = 0; $i < 20; $i++ ) {
    $res = $gateway->process_payment( 7201 );
    assert_same( 'success', $res['result'], "Active attempt #" . ( $i + 1 ) . " created up to cap 20" );
    $createdAttemptIds[] = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];
}
assert_same( 20, count( array_unique( $createdAttemptIds ) ), '20 distinct active merchantOrderIds created' );

// 21st concurrent active attempt MUST be refused without calling Pelago or evicting attempt #1!
$gateway->lastPelagoCall = array();
$attempt21Res            = $gateway->process_payment( 7201 );
assert_same( 'failure', $attempt21Res['result'], 'B2 BOUNDARY FIXED: 21st concurrent active attempt is refused cleanly' );
assert_same( array(), $gateway->lastPelagoCall, 'Pelago API not called when active attempt cap is full' );

$storedAfter21 = json_decode( (string) get_committed_order( 7201 )->get_meta( '_pelago_payment_attempts' ), true );
assert_same( 20, count( $storedAfter21 ), 'All 20 active attempts remain intact after refused 21st checkout' );
$firstActiveId = $createdAttemptIds[0];
assert_true( isset( $storedAfter21[ $firstActiveId ] ), 'First active attempt was NOT evicted' );

// Confirm attempt #2 reaching confirmed terminal timeout (orderStatus=2) marks terminal=true, freeing 1 slot for a new 21st attempt while keeping attempt #1 active!
$secondActiveId = $createdAttemptIds[1];
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $secondActiveId,
            'orderId'         => 'CO_CAP_SECOND_TIMEOUT',
            'coinId'          => null,
            'amount'          => '0',
            'paidAmount'      => '0',
            'orderStatus'     => 2,
            'payStatus'       => 0,
        )
    )
);
assert_same( 'SUCCESS', $gateway->handle_ipn_request()['body'], 'Attempt #2 confirmed timeout processed' );
assert_same( 'pending', get_committed_order( 7201 )->get_status(), 'Order 7201 remains pending because 19 other active attempts exist' );

$afterTimeoutAttempts = json_decode( (string) get_committed_order( 7201 )->get_meta( '_pelago_payment_attempts' ), true );
assert_same( true, $afterTimeoutAttempts[ $secondActiveId ]['terminal'] ?? false, 'Confirmed timeout attempt #2 marked terminal=true' );

// Now creating a new attempt (#21 overall) succeeds by reclaiming ONLY the confirmed-terminal attempt #2, keeping attempt #1 intact!
$reclaimed21Res = $gateway->process_payment( 7201 );
assert_same( 'success', $reclaimed21Res['result'], 'New checkout succeeds once 1 attempt is confirmed terminal' );
$attempt21Id     = json_decode( $gateway->lastPelagoCall['body'], true )['data']['merchantOrderId'];
$afterReclaimMap = json_decode( (string) get_committed_order( 7201 )->get_meta( '_pelago_payment_attempts' ), true );
assert_same( 20, count( $afterReclaimMap ), 'Map pruned back to 20 by reclaiming only terminal attempt #2' );
assert_true( ! isset( $afterReclaimMap[ $secondActiveId ] ), 'Confirmed-terminal attempt #2 was reclaimed' );
assert_true( isset( $afterReclaimMap[ $firstActiveId ] ), 'Active attempt #1 is STILL preserved after 21st creation!' );
assert_true( isset( $afterReclaimMap[ $attempt21Id ] ), 'Newly created 21st attempt is stored' );

// Now valid paid callback for the VERY FIRST attempt (#1) arrives and MUST settle order 7201 to processing!
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => $firstActiveId,
            'orderId'         => 'CO_CAP_FIRST_PAID',
            'coinId'          => 'SOLANA-USDC',
            'amount'          => '199.00',
            'paidAmount'      => '199.00',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
$firstPaidRes = $gateway->handle_ipn_request();
assert_true( $firstPaidRes['ok'], 'B2 BOUNDARY FIXED: First active attempt settles cleanly even after 21st attempt lifecycle!' );
assert_same( 'processing', get_committed_order( 7201 )->get_status(), 'Order 7201 transitioned to processing via first attempt' );
assert_same( $firstActiveId, get_committed_order( 7201 )->get_meta( '_pelago_settled_merchant_order_id' ), 'Order 7201 settled by first attempt' );

// Also verify fail-closed mutex behavior when $wpdb is missing
$savedWpdb       = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = null;
$noDbOrder       = new Mock_WC_Order( 7299, '10.00', 'USD', 'pelago_payment', 'pending' );
$noDbOrder->update_meta_data( '_pelago_expected_usd_amount', '10.00' );
$noDbOrder->update_meta_data( '_pelago_merchant_order_id', '7299_1798055000' );
$noDbOrder->save();
$gateway->set_ipn_raw_body(
    $signPlatformCallback(
        array(
            'merchantId'      => 10008,
            'merchantOrderId' => '7299_1798055000',
            'orderId'         => 'CO_NODB_7299',
            'coinId'          => 'SOLANA-USDC',
            'amount'          => '10.00',
            'paidAmount'      => '10.00',
            'orderStatus'     => 1,
            'payStatus'       => 2,
        )
    )
);
$noDbRes         = $gateway->handle_ipn_request();
$GLOBALS['wpdb'] = $savedWpdb;
assert_same( 503, $noDbRes['http_code'], 'Mutex fails closed (HTTP 503) if $wpdb is unavailable' );

// Clean up temp secret files
@unlink( $prikeySecretFile );
@unlink( $pgpaySecretFile );

echo sprintf( "[PASS] All %d assertions passed cleanly on PHP %s with zero warnings/deprecations!\n", $testsPassed, PHP_VERSION );
