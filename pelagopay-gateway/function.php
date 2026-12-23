<?php

// Prevent direct access to files.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'PELAGO_HTTP_CONNECT_TIMEOUT' ) ) {
    define( 'PELAGO_HTTP_CONNECT_TIMEOUT', 10 );
}

if ( ! defined( 'PELAGO_HTTP_TIMEOUT' ) ) {
    define( 'PELAGO_HTTP_TIMEOUT', 15 );
}

if ( ! defined( 'PELAGO_CURRENCY_HTTP_TIMEOUT' ) ) {
    // Allow slightly longer budget (20s) than upstream Go pgpay multi-provider total fetch window (15s).
    define( 'PELAGO_CURRENCY_HTTP_TIMEOUT', 20 );
}

if ( ! function_exists( 'to_utf8' ) ) {
    /**
     * Safely normalize string or array of strings to UTF-8 (PHP 8.3 compatible).
     *
     * @param mixed $data Input data.
     * @return mixed
     */
    function to_utf8( $data = '' ) {
        if ( is_array( $data ) ) {
            foreach ( $data as $key => $value ) {
                $data[ $key ] = to_utf8( $value );
            }
            return $data;
        }

        if ( ! is_string( $data ) || $data === '' ) {
            return $data;
        }

        if ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( $data, 'UTF-8' ) ) {
            return $data;
        }

        if ( function_exists( 'mb_detect_encoding' ) && function_exists( 'mb_convert_encoding' ) ) {
            $detected = mb_detect_encoding( $data, array( 'UTF-8', 'GBK', 'ISO-8859-1', 'BIG5' ), true );
            if ( is_string( $detected ) && $detected !== '' && strtoupper( $detected ) !== 'UTF-8' ) {
                $converted = mb_convert_encoding( $data, 'UTF-8', $detected );
                if ( is_string( $converted ) ) {
                    return $converted;
                }
            }
        }

        return $data;
    }
}

if ( ! function_exists( 'pelago_read_secret_file' ) ) {
    /**
     * Read secret value from a local file path if valid and readable.
     *
     * @param mixed $filePath Path to secret file.
     * @return string
     */
    function pelago_read_secret_file( $filePath ): string {
        if ( ! is_string( $filePath ) ) {
            return '';
        }
        $filePath = trim( $filePath );
        if ( $filePath === '' || strpos( $filePath, "\0" ) !== false ) {
            return '';
        }
        if ( ! is_file( $filePath ) || ! is_readable( $filePath ) ) {
            return '';
        }
        $contents = @file_get_contents( $filePath );
        if ( ! is_string( $contents ) ) {
            return '';
        }
        return trim( $contents );
    }
}

if ( ! function_exists( 'pelago_read_env_raw' ) ) {
    /**
     * Read raw environment variable across PHP SAPI/FPM configurations.
     *
     * @param string $name Variable name.
     * @return string
     */
    function pelago_read_env_raw( string $name ): string {
        $val = getenv( $name );
        if ( is_string( $val ) && trim( $val ) !== '' ) {
            return trim( $val );
        }
        if ( isset( $_ENV[ $name ] ) && is_scalar( $_ENV[ $name ] ) && trim( (string) $_ENV[ $name ] ) !== '' ) {
            return trim( (string) $_ENV[ $name ] );
        }
        if ( isset( $_SERVER[ $name ] ) && is_scalar( $_SERVER[ $name ] ) && trim( (string) $_SERVER[ $name ] ) !== '' ) {
            return trim( (string) $_SERVER[ $name ] );
        }
        return '';
    }
}

if ( ! function_exists( 'pelago_resolve_config_value' ) ) {
    /**
     * Resolve secret/config with priority: PHP constant -> *_FILE constant -> Env -> *_FILE env -> DB fallback.
     *
     * @param array $names    Candidate constant/env names in priority order.
     * @param mixed $fallback Fallback option value from database.
     * @return string
     */
    function pelago_resolve_config_value( array $names, $fallback = '' ): string {
        foreach ( $names as $name ) {
            if ( ! is_string( $name ) || $name === '' ) {
                continue;
            }
            if ( defined( $name ) ) {
                $constVal = constant( $name );
                if ( is_scalar( $constVal ) && trim( (string) $constVal ) !== '' ) {
                    return trim( (string) $constVal );
                }
            }
            $fileConst = $name . '_FILE';
            if ( defined( $fileConst ) ) {
                $fromFileConst = pelago_read_secret_file( constant( $fileConst ) );
                if ( $fromFileConst !== '' ) {
                    return $fromFileConst;
                }
            }
        }

        foreach ( $names as $name ) {
            if ( ! is_string( $name ) || $name === '' ) {
                continue;
            }
            $envVal = pelago_read_env_raw( $name );
            if ( $envVal !== '' ) {
                return $envVal;
            }
            $fromFileEnv = pelago_read_secret_file( pelago_read_env_raw( $name . '_FILE' ) );
            if ( $fromFileEnv !== '' ) {
                return $fromFileEnv;
            }
        }

        return is_scalar( $fallback ) ? trim( (string) $fallback ) : '';
    }
}

if ( ! function_exists( 'pelago_is_https_url' ) ) {
    /**
     * Validate that a URL is a well-formed HTTPS URL without embedded credentials or control chars.
     *
     * @param mixed $url URL candidate.
     * @return bool
     */
    function pelago_is_https_url( $url ): bool {
        if ( ! is_string( $url ) ) {
            return false;
        }
        $url = trim( $url );
        if ( $url === '' || strlen( $url ) > 2048 ) {
            return false;
        }
        if ( preg_match( '/[\x00-\x1F\x7F\s\\\\]/', $url ) ) {
            return false;
        }
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) ) {
            return false;
        }
        $scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
        if ( $scheme !== 'https' ) {
            return false;
        }
        if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
            return false;
        }
        $host = isset( $parts['host'] ) ? trim( (string) $parts['host'] ) : '';
        if ( $host === '' ) {
            return false;
        }
        return true;
    }
}

if ( ! function_exists( 'pelago_is_valid_redirect_url' ) ) {
    /**
     * Strictly enforce Pelago cashier redirectUrl domain whitelist: https://*.pelagotech.com
     *
     * @param mixed $url Redirect URL returned by Pelago create order API.
     * @return bool
     */
    function pelago_is_valid_redirect_url( $url ): bool {
        if ( ! pelago_is_https_url( $url ) ) {
            return false;
        }
        $parts = parse_url( trim( (string) $url ) );
        if ( ! is_array( $parts ) ) {
            return false;
        }
        if ( isset( $parts['port'] ) && (int) $parts['port'] !== 443 ) {
            return false;
        }
        $host = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
        if ( $host === '' ) {
            return false;
        }
        return preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+pelagotech\.com$/', $host ) === 1;
    }
}

if ( ! function_exists( 'pelago_format_usd_amount' ) ) {
    /**
     * Validate positive USD amount and round half-up to 2 decimal places (minimum 0.01).
     *
     * @param mixed $amount Raw amount (number or numeric string).
     * @return string|null Two-decimal USD string (e.g. "199.00"), or null if invalid / < 0.01.
     */
    function pelago_format_usd_amount( $amount ): ?string {
        if ( is_bool( $amount ) || is_array( $amount ) || is_object( $amount ) || $amount === null ) {
            return null;
        }

        if ( is_int( $amount ) ) {
            if ( $amount <= 0 ) {
                return null;
            }
            $normalized = (string) $amount;
        } elseif ( is_float( $amount ) ) {
            if ( ! is_finite( $amount ) || $amount <= 0.0 ) {
                return null;
            }
            $normalized = number_format( $amount, 8, '.', '' );
        } elseif ( is_string( $amount ) ) {
            $normalized = trim( $amount );
            if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $normalized ) ) {
                return null;
            }
        } else {
            return null;
        }

        $parts    = explode( '.', $normalized, 2 );
        $intPart  = ltrim( $parts[0], '0' );
        $intPart  = ( $intPart === '' ) ? '0' : $intPart;
        $fracPart = isset( $parts[1] ) ? $parts[1] : '';
        $fracPad  = str_pad( $fracPart, 3, '0', STR_PAD_RIGHT );

        $digits = $intPart . substr( $fracPad, 0, 2 );
        $third  = (int) $fracPad[2];

        if ( $third >= 5 ) {
            // Arbitrary-length decimal digit increment to avoid integer overflow.
            $chars = str_split( $digits );
            $carry = 1;
            for ( $i = count( $chars ) - 1; $i >= 0 && $carry > 0; $i-- ) {
                $sum         = ( (int) $chars[ $i ] ) + $carry;
                $chars[ $i ] = (string) ( $sum % 10 );
                $carry       = intdiv( $sum, 10 );
            }
            if ( $carry > 0 ) {
                array_unshift( $chars, (string) $carry );
            }
            $digits = implode( '', $chars );
        }

        $digits = ltrim( $digits, '0' );
        if ( $digits === '' ) {
            // Rounded value is 0.00 (< 0.01).
            return null;
        }

        $digits   = str_pad( $digits, 3, '0', STR_PAD_LEFT );
        $finalInt = substr( $digits, 0, -2 );
        $finalDec = substr( $digits, -2 );

        // Reject excessively huge values (> 999999999.99).
        if ( strlen( $finalInt ) > 9 ) {
            return null;
        }

        return $finalInt . '.' . $finalDec;
    }
}

if ( ! function_exists( 'pelago_parse_positive_decimal' ) ) {
    /**
     * Parse positive decimal scalar into float, or return null if invalid.
     *
     * @param mixed $value Value to parse.
     * @return float|null
     */
    function pelago_parse_positive_decimal( $value ): ?float {
        if ( is_bool( $value ) || is_array( $value ) || is_object( $value ) || $value === null ) {
            return null;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            $num = (float) $value;
            return ( is_finite( $num ) && $num > 0.0 ) ? $num : null;
        }
        if ( is_string( $value ) ) {
            $trimmed = trim( $value );
            if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $trimmed ) ) {
                return null;
            }
            $num = (float) $trimmed;
            return ( is_finite( $num ) && $num > 0.0 ) ? $num : null;
        }
        return null;
    }
}

if ( ! function_exists( 'pelago_parse_strict_int' ) ) {
    /**
     * Parse strict integer or integer string (rejects floats, decimal strings like "1.9", booleans, arrays).
     *
     * @param mixed $value Candidate integer value.
     * @return int|null
     */
    function pelago_parse_strict_int( $value ): ?int {
        if ( is_int( $value ) ) {
            return $value;
        }
        if ( is_string( $value ) ) {
            $trimmed = trim( $value );
            if ( preg_match( '/^-?\d+$/', $trimmed ) ) {
                return (int) $trimmed;
            }
        }
        return null;
    }
}

if ( ! function_exists( 'pelago_is_usd_stablecoin_id' ) ) {
    /**
     * Check whether a Pelago crypto coinId is 1:1 USD-pegged stablecoin (e.g. USDT-TRC20, ETHEREUM-USDC).
     *
     * @param string $coinId Normalized uppercase coinId.
     * @return bool
     */
    function pelago_is_usd_stablecoin_id( string $coinId ): bool {
        return preg_match( '/(?:^|[-_])(?:USDT|USDC)(?:$|[-_])/i', trim( $coinId ) ) === 1;
    }
}

if ( ! function_exists( 'pelago_register_runtime_secret' ) ) {
    /**
     * Register active runtime secret values so free-text log messages can scrub accidental upstream echoes.
     *
     * @param mixed $secret Secret string.
     * @return void
     */
    function pelago_register_runtime_secret( $secret ): void {
        if ( ! is_string( $secret ) ) {
            return;
        }
        $trimmed = trim( $secret );
        if ( strlen( $trimmed ) < 8 ) {
            return;
        }
        if ( ! isset( $GLOBALS['__pelago_runtime_secrets'] ) || ! is_array( $GLOBALS['__pelago_runtime_secrets'] ) ) {
            $GLOBALS['__pelago_runtime_secrets'] = array();
        }
        if ( ! in_array( $trimmed, $GLOBALS['__pelago_runtime_secrets'], true ) ) {
            $GLOBALS['__pelago_runtime_secrets'][] = $trimmed;
        }
    }
}

if ( ! function_exists( 'pelago_amounts_match_within_tolerance' ) ) {
    /**
     * Compare callback amount and expected USD amount within tolerance (default <= 0.01).
     *
     * @param mixed $actual    Callback amount.
     * @param mixed $expected  Expected USD amount.
     * @param float $tolerance Maximum allowed absolute difference.
     * @return bool
     */
    function pelago_amounts_match_within_tolerance( $actual, $expected, float $tolerance = 0.01 ): bool {
        $actualNum   = pelago_parse_positive_decimal( $actual );
        $expectedNum = pelago_parse_positive_decimal( $expected );
        if ( $actualNum === null || $expectedNum === null ) {
            return false;
        }
        return round( abs( $actualNum - $expectedNum ), 6 ) <= $tolerance;
    }
}

if ( ! function_exists( 'pelago_is_sensitive_log_key' ) ) {
    /**
     * Determine whether an array/object key holds secrets, signatures, or customer PII.
     *
     * @param string $key Field name.
     * @return bool
     */
    function pelago_is_sensitive_log_key( string $key ): bool {
        $normalized = strtolower( trim( $key ) );
        if ( $normalized === '' ) {
            return false;
        }
        return preg_match(
            '/(?:prikey|private[_-]?key|public[_-]?key|app[_-]?key|api[_-]?key|secret|token|signature|^sign$|[_-]sign$|sign[_-]?key|password|passwd|pwd|authorization|cookie|salt|email|phone|mobile|address|first[_-]?name|last[_-]?name|postcode|zip|card|cvv|cvc|pan|iban|customer[_-]?ip|client[_-]?ip|user[_-]?agent|^trace$)/i',
            $normalized
        ) === 1;
    }
}

if ( ! function_exists( 'pelago_sanitize_log_string' ) ) {
    /**
     * Redact runtime secrets, PEM blocks, header/URL tokens, and oversized blobs from log strings.
     *
     * @param string $text Raw log string.
     * @return string
     */
    function pelago_sanitize_log_string( string $text ): string {
        if ( $text === '' ) {
            return '';
        }
        $sanitized = $text;
        if ( ! empty( $GLOBALS['__pelago_runtime_secrets'] ) && is_array( $GLOBALS['__pelago_runtime_secrets'] ) ) {
            foreach ( $GLOBALS['__pelago_runtime_secrets'] as $secretVal ) {
                if ( is_string( $secretVal ) && $secretVal !== '' && strpos( $sanitized, $secretVal ) !== false ) {
                    $sanitized = str_replace( $secretVal, '[REDACTED_SECRET]', $sanitized );
                }
            }
        }
        $replaced = preg_replace(
            '/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s',
            '[REDACTED_PEM]',
            $sanitized
        );
        if ( is_string( $replaced ) ) {
            $sanitized = $replaced;
        }
        $replaced = preg_replace(
            '/([?&](?:token|access_token|appKey|app_key|api_key|apikey|key|secret|signature|sign)=)[^&\s#"\']+/i',
            '$1[REDACTED]',
            $sanitized
        );
        if ( is_string( $replaced ) ) {
            $sanitized = $replaced;
        }
        $replaced = preg_replace(
            '/((?:X-App-Key|Merchant-App-Key|X-Pgpay-Token|Authorization|appKey|api_key|apikey|secret|token|signature)\s*[:=]\s*)(?:Bearer\s+)?[^\s,;}"\']+/i',
            '$1[REDACTED]',
            $sanitized
        );
        if ( ! is_string( $replaced ) ) {
            return '[REDACTED]';
        }
        $sanitized = $replaced;
        if ( strlen( $sanitized ) > 512 ) {
            $sanitized = substr( $sanitized, 0, 512 ) . '...[TRUNCATED]';
        }
        return $sanitized;
    }
}

if ( ! function_exists( 'pelago_sanitize_log_data' ) ) {
    /**
     * Recursively sanitize context data before local logging.
     *
     * @param mixed $data  Context data.
     * @param int   $depth Current recursion depth.
     * @return mixed
     */
    function pelago_sanitize_log_data( $data, int $depth = 0 ) {
        if ( $depth > 6 ) {
            return '[MAX_DEPTH]';
        }
        if ( $data === null || is_bool( $data ) || is_int( $data ) || is_float( $data ) ) {
            return $data;
        }
        if ( is_string( $data ) ) {
            return pelago_sanitize_log_string( $data );
        }
        if ( is_object( $data ) ) {
            $data = get_object_vars( $data );
        }
        if ( is_array( $data ) ) {
            $clean = array();
            foreach ( $data as $k => $v ) {
                $keyStr = (string) $k;
                if ( pelago_is_sensitive_log_key( $keyStr ) ) {
                    $clean[ $k ] = '[REDACTED]';
                } else {
                    $clean[ $k ] = pelago_sanitize_log_data( $v, $depth + 1 );
                }
            }
            return $clean;
        }
        return '[UNSERIALIZABLE]';
    }
}

if ( ! function_exists( 'writeLog' ) ) {
    /**
     * Write sanitized local log via WooCommerce wc_get_logger() without remote HTTP logging.
     *
     * @param mixed  $testMode Gateway testMode flag ('yes'|'no').
     * @param string $msg      Log message summary.
     * @param mixed  $data     Optional context data.
     * @return void
     */
    function writeLog( $testMode, $msg, $data = array() ): void {
        $safeMsg  = pelago_sanitize_log_string( (string) $msg );
        $safeData = pelago_sanitize_log_data( $data );

        $entry = array(
            'env'     => ( $testMode === 'yes' ) ? 'stage' : 'prod',
            'message' => $safeMsg,
        );
        if ( $safeData !== array() && $safeData !== null && $safeData !== '' ) {
            $entry['context'] = $safeData;
        }

        if ( function_exists( 'wp_json_encode' ) ) {
            $encoded = wp_json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        } else {
            $encoded = json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        }
        if ( ! is_string( $encoded ) ) {
            $encoded = $safeMsg;
        }

        $level = 'info';
        if ( preg_match( '/(?:fail|error|invalid|exception|mismatch|missing|reject)/i', $safeMsg ) ) {
            $level = 'warning';
        }

        if ( function_exists( 'wc_get_logger' ) ) {
            $logger = wc_get_logger();
            if ( is_object( $logger ) ) {
                $context = array( 'source' => 'pelagopay-gateway' );
                if ( method_exists( $logger, 'log' ) ) {
                    $logger->log( $level, $encoded, $context );
                    return;
                }
                if ( method_exists( $logger, $level ) ) {
                    $logger->{$level}( $encoded, $context );
                    return;
                }
                if ( method_exists( $logger, 'info' ) ) {
                    $logger->info( $encoded, $context );
                    return;
                }
            }
        }

        error_log( '[pelagopay-gateway][' . $level . '] ' . $encoded );
    }
}

if ( ! function_exists( 'pelago_apply_strict_curl_tls' ) ) {
    /**
     * Enforce strict TLS verification, HTTPS-only protocol, and connect/exec timeouts on a cURL handle.
     *
     * @param mixed $ch             cURL handle.
     * @param int   $connectTimeout Connect timeout in seconds.
     * @param int   $execTimeout    Total execution timeout in seconds.
     * @return void
     */
    function pelago_apply_strict_curl_tls( $ch, int $connectTimeout = PELAGO_HTTP_CONNECT_TIMEOUT, int $execTimeout = PELAGO_HTTP_TIMEOUT ): void {
        curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, true );
        curl_setopt( $ch, CURLOPT_SSL_VERIFYHOST, 2 );
        curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, max( 1, $connectTimeout ) );
        curl_setopt( $ch, CURLOPT_TIMEOUT, max( 1, $execTimeout ) );
        if ( defined( 'CURL_SSLVERSION_TLSv1_2' ) ) {
            curl_setopt( $ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2 );
        }
        if ( defined( 'CURLPROTO_HTTPS' ) ) {
            curl_setopt( $ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS );
            curl_setopt( $ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS );
        }
    }
}

if ( ! function_exists( 'chttp' ) ) {
    /**
     * Hardened HTTPS cURL helper (TLS peer/host verification forced; returns false on transport error).
     *
     * @param array $d Request options.
     * @return mixed Response body string, [httpCode, body] when code === '1', or false on failure.
     */
    function chttp( $d = array() ) {
        if ( ! is_array( $d ) ) {
            return false;
        }
        $defaults = array(
            'url'     => '',
            'do'      => '',
            'tz'      => '0',
            'data'    => '',
            'ref'     => '',
            'llq'     => '',
            'agent'   => '',
            'qt'      => array(),
            'cookie'  => '',
            'time'    => '',
            'headon'  => '',
            'code'    => '',
            'to_utf8' => '',
            'gzip'    => '',
            'port'    => '',
        );
        $d        = array_merge( $defaults, $d );
        $wantCode = ( (string) $d['code'] === '1' );

        $url = is_string( $d['url'] ) ? trim( $d['url'] ) : '';
        if ( ! pelago_is_https_url( $url ) ) {
            writeLog( 'no', 'chttp rejected non-HTTPS or invalid URL', array( 'url' => $url ) );
            return $wantCode ? array( 0, false ) : false;
        }

        $headers = array();
        if ( ! empty( $d['llq'] ) && is_string( $d['agent'] ) && $d['agent'] !== '' ) {
            $headers[] = 'User-Agent: ' . str_replace( array( "\r", "\n" ), '', $d['agent'] );
        } else {
            $headers[] = 'User-Agent: PelagoPay-WooCommerce/3.0.2';
        }

        if ( ! empty( $d['ref'] ) && is_string( $d['ref'] ) ) {
            $headers[] = 'Referer: ' . str_replace( array( "\r", "\n" ), '', $d['ref'] );
        }

        if ( is_array( $d['qt'] ) ) {
            foreach ( $d['qt'] as $hdr ) {
                if ( is_string( $hdr ) && $hdr !== '' ) {
                    $headers[] = str_replace( array( "\r", "\n" ), '', $hdr );
                }
            }
        }

        $ch = curl_init( $url );
        if ( $ch === false ) {
            return $wantCode ? array( 0, false ) : false;
        }

        if ( $d['port'] !== '' && is_numeric( $d['port'] ) ) {
            $port = (int) $d['port'];
            if ( $port > 0 && $port <= 65535 ) {
                curl_setopt( $ch, CURLOPT_PORT, $port );
            }
        }

        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );

        if ( (string) $d['gzip'] !== '0' ) {
            curl_setopt( $ch, CURLOPT_ENCODING, 'gzip' );
        }

        if ( (string) $d['tz'] === '1' ) {
            curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, true );
            curl_setopt( $ch, CURLOPT_MAXREDIRS, 3 );
        } else {
            curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );
        }

        $method   = strtoupper( trim( (string) $d['do'] ) );
        $postData = $d['data'];
        if ( in_array( $method, array( 'DELETE', 'PUT' ), true ) ) {
            curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, $method );
        } elseif ( ! empty( $postData ) ) {
            if ( is_array( $postData ) ) {
                $postData = http_build_query( $postData );
            }
            curl_setopt( $ch, CURLOPT_POST, true );
            curl_setopt( $ch, CURLOPT_POSTFIELDS, (string) $postData );
        } elseif ( $method === 'POST' ) {
            curl_setopt( $ch, CURLOPT_POST, true );
        }

        if ( (string) $d['headon'] === '1' ) {
            curl_setopt( $ch, CURLOPT_HEADER, true );
        }

        curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );

        $execTimeout = PELAGO_HTTP_TIMEOUT;
        if ( $d['time'] !== '' && is_numeric( $d['time'] ) ) {
            $parsedTimeout = (int) $d['time'];
            if ( $parsedTimeout > 0 ) {
                $execTimeout = min( $parsedTimeout, 30 );
            }
        }
        pelago_apply_strict_curl_tls( $ch, PELAGO_HTTP_CONNECT_TIMEOUT, $execTimeout );

        $content  = curl_exec( $ch );
        $errno    = curl_errno( $ch );
        $httpCode = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );

        if ( $content === false || $errno !== 0 ) {
            $urlParts = parse_url( $url );
            writeLog(
                'no',
                'chttp transport error',
                array(
                    'curl_errno' => $errno,
                    'host'       => $urlParts['host'] ?? '',
                    'path'       => $urlParts['path'] ?? '',
                )
            );
            curl_close( $ch );
            return $wantCode ? array( 0, false ) : false;
        }

        curl_close( $ch );

        if ( (string) $d['to_utf8'] !== '0' ) {
            $content = to_utf8( $content );
        }

        if ( $wantCode ) {
            return array( $httpCode, $content );
        }

        return $content;
    }
}

if ( ! function_exists( 'wPost' ) ) {
    /**
     * Hardened HTTPS POST helper (TLS peer/host verification forced; returns false on cURL failure).
     *
     * @param string       $url       HTTPS endpoint URL.
     * @param array|string $post_data Request payload.
     * @param array        $headers   Additional HTTP headers.
     * @return string|false Response body string, or false on failure.
     */
    function wPost( $url = '', $post_data = array(), $headers = array() ) {
        $url = is_string( $url ) ? trim( $url ) : '';
        if ( ! pelago_is_https_url( $url ) ) {
            writeLog( 'no', 'wPost rejected non-HTTPS or invalid URL', array( 'url' => $url ) );
            return false;
        }

        $ch = curl_init();
        if ( $ch === false ) {
            return false;
        }

        curl_setopt( $ch, CURLOPT_URL, $url );
        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
        curl_setopt( $ch, CURLOPT_POST, true );
        curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );

        $default_headers = array(
            'Accept: application/json, */*',
            'Connection: keep-alive',
        );
        $clean_headers   = array();
        if ( is_array( $headers ) ) {
            foreach ( $headers as $hdr ) {
                if ( is_string( $hdr ) && $hdr !== '' ) {
                    $clean_headers[] = str_replace( array( "\r", "\n" ), '', $hdr );
                }
            }
        }
        curl_setopt( $ch, CURLOPT_HTTPHEADER, array_merge( $default_headers, $clean_headers ) );

        if ( is_array( $post_data ) ) {
            $post_data = function_exists( 'wp_json_encode' ) ? wp_json_encode( $post_data ) : json_encode( $post_data );
        }
        curl_setopt( $ch, CURLOPT_POSTFIELDS, is_string( $post_data ) ? $post_data : '' );

        pelago_apply_strict_curl_tls( $ch, PELAGO_HTTP_CONNECT_TIMEOUT, PELAGO_HTTP_TIMEOUT );

        $output = curl_exec( $ch );
        $errno  = curl_errno( $ch );

        if ( $output === false || $errno !== 0 ) {
            $urlParts = parse_url( $url );
            writeLog(
                'no',
                'wPost transport error',
                array(
                    'curl_errno' => $errno,
                    'host'       => $urlParts['host'] ?? '',
                    'path'       => $urlParts['path'] ?? '',
                )
            );
            curl_close( $ch );
            return false;
        }

        curl_close( $ch );
        return $output;
    }
}

if ( ! function_exists( 'wGet' ) ) {
    /**
     * Hardened HTTPS GET helper (TLS peer/host verification forced; returns false on cURL failure).
     *
     * @param string $url     HTTPS endpoint URL.
     * @param array  $params  Optional query parameters.
     * @param array  $headers Optional HTTP headers.
     * @return string|false Response body string, or false on failure.
     */
    function wGet( $url = '', $params = array(), $headers = array() ) {
        $url = is_string( $url ) ? trim( $url ) : '';
        if ( ! pelago_is_https_url( $url ) ) {
            writeLog( 'no', 'wGet rejected non-HTTPS or invalid URL', array( 'url' => $url ) );
            return false;
        }

        if ( is_array( $params ) && ! empty( $params ) ) {
            $url .= ( strpos( $url, '?' ) === false ? '?' : '&' ) . http_build_query( $params );
        }

        $ch = curl_init();
        if ( $ch === false ) {
            return false;
        }

        curl_setopt( $ch, CURLOPT_URL, $url );
        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
        curl_setopt( $ch, CURLOPT_HTTPGET, true );
        curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );

        $default_headers = array(
            'Accept: application/json, */*',
            'Connection: keep-alive',
        );
        $clean_headers   = array();
        if ( is_array( $headers ) ) {
            foreach ( $headers as $hdr ) {
                if ( is_string( $hdr ) && $hdr !== '' ) {
                    $clean_headers[] = str_replace( array( "\r", "\n" ), '', $hdr );
                }
            }
        }
        curl_setopt( $ch, CURLOPT_HTTPHEADER, array_merge( $default_headers, $clean_headers ) );

        pelago_apply_strict_curl_tls( $ch, PELAGO_HTTP_CONNECT_TIMEOUT, PELAGO_HTTP_TIMEOUT );

        $output = curl_exec( $ch );
        $errno  = curl_errno( $ch );

        if ( $output === false || $errno !== 0 ) {
            $urlParts = parse_url( $url );
            writeLog(
                'no',
                'wGet transport error',
                array(
                    'curl_errno' => $errno,
                    'host'       => $urlParts['host'] ?? '',
                    'path'       => $urlParts['path'] ?? '',
                )
            );
            curl_close( $ch );
            return false;
        }

        curl_close( $ch );
        return $output;
    }
}

if ( ! function_exists( 'removeEmptyValues' ) ) {
    function removeEmptyValues( $value ) {
        return ! empty( $value ) || ( $value === 0 || $value === '0' || $value === 0.0 );
    }
}

if ( ! function_exists( 'arr2SignStr' ) ) {
    /**
     * Filter empty values, sort keys ascending, and concatenate values for RSA signing/verification.
     *
     * @param array  $d         Data map.
     * @param string $separator Separator string.
     * @return string
     */
    function arr2SignStr( array $d = array(), string $separator = '' ): string {
        $d = array_filter( $d, 'removeEmptyValues' );
        ksort( $d );
        $parts = array();
        foreach ( $d as $val ) {
            if ( is_array( $val ) || is_object( $val ) ) {
                $encoded = json_encode( $val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
                $parts[] = is_string( $encoded ) ? $encoded : '';
            } elseif ( is_bool( $val ) ) {
                $parts[] = $val ? 'true' : 'false';
            } else {
                $parts[] = (string) $val;
            }
        }
        return implode( $separator, $parts );
    }
}

if ( ! function_exists( 'pelago_load_private_key' ) ) {
    /**
     * Parse merchant RSA private key supporting raw base64 (PKCS#8 or PKCS#1), PEM, and escaped \n strings.
     *
     * @param mixed $privateKey0 Raw key config.
     * @return OpenSSLAsymmetricKey|resource|false
     */
    function pelago_load_private_key( $privateKey0 ) {
        if ( ! is_string( $privateKey0 ) ) {
            return false;
        }
        $normalized = trim( str_replace( array( '\r\n', '\n', "\r\n" ), "\n", $privateKey0 ) );
        if ( $normalized === '' ) {
            return false;
        }

        $candidates = array();
        if ( preg_match( '/-----BEGIN ([A-Z0-9 ]+)-----(.*?)-----END \1-----/s', $normalized, $m ) ) {
            $tag          = trim( $m[1] );
            $body         = preg_replace( '/\s+/', '', $m[2] );
            $candidates[] = "-----BEGIN {$tag}-----\n" . wordwrap( (string) $body, 64, "\n", true ) . "\n-----END {$tag}-----";
        } else {
            $body = preg_replace( '/\s+/', '', $normalized );
            if ( ! is_string( $body ) || $body === '' ) {
                return false;
            }
            $wrapped      = wordwrap( $body, 64, "\n", true );
            $candidates[] = "-----BEGIN PRIVATE KEY-----\n" . $wrapped . "\n-----END PRIVATE KEY-----";
            $candidates[] = "-----BEGIN RSA PRIVATE KEY-----\n" . $wrapped . "\n-----END RSA PRIVATE KEY-----";
        }

        foreach ( $candidates as $pem ) {
            $key = @openssl_pkey_get_private( $pem );
            if ( $key !== false ) {
                return $key;
            }
        }

        return false;
    }
}

if ( ! function_exists( 'pelago_load_public_key' ) ) {
    /**
     * Parse platform RSA public key supporting raw base64, PEM, and escaped \n strings.
     *
     * @param mixed $publicKey0 Raw public key config.
     * @return OpenSSLAsymmetricKey|resource|false
     */
    function pelago_load_public_key( $publicKey0 ) {
        if ( ! is_string( $publicKey0 ) ) {
            return false;
        }
        $normalized = trim( str_replace( array( '\r\n', '\n', "\r\n" ), "\n", $publicKey0 ) );
        if ( $normalized === '' ) {
            return false;
        }

        $candidates = array();
        if ( preg_match( '/-----BEGIN ([A-Z0-9 ]+)-----(.*?)-----END \1-----/s', $normalized, $m ) ) {
            $tag          = trim( $m[1] );
            $body         = preg_replace( '/\s+/', '', $m[2] );
            $candidates[] = "-----BEGIN {$tag}-----\n" . wordwrap( (string) $body, 64, "\n", true ) . "\n-----END {$tag}-----";
        } else {
            $body = preg_replace( '/\s+/', '', $normalized );
            if ( ! is_string( $body ) || $body === '' ) {
                return false;
            }
            $wrapped      = wordwrap( $body, 64, "\n", true );
            $candidates[] = "-----BEGIN PUBLIC KEY-----\n" . $wrapped . "\n-----END PUBLIC KEY-----";
            $candidates[] = "-----BEGIN RSA PUBLIC KEY-----\n" . $wrapped . "\n-----END RSA PUBLIC KEY-----";
        }

        foreach ( $candidates as $pem ) {
            $key = @openssl_pkey_get_public( $pem );
            if ( $key !== false ) {
                return $key;
            }
        }

        return false;
    }
}

if ( ! function_exists( 'encodeSHA256withRSA' ) ) {
    /**
     * Sign content with RSA-SHA256 and return base64 signature, or false on failure.
     *
     * @param mixed $content     Canonical string to sign.
     * @param mixed $privateKey0 Merchant RSA private key.
     * @return string|false
     */
    function encodeSHA256withRSA( $content, $privateKey0 = '' ) {
        if ( ! is_string( $content ) || $content === '' ) {
            return false;
        }

        try {
            $privateKey = pelago_load_private_key( $privateKey0 );
            if ( $privateKey === false ) {
                return false;
            }

            $sign = '';
            $ok   = @openssl_sign( $content, $sign, $privateKey, OPENSSL_ALGO_SHA256 );
            if ( $ok !== true || ! is_string( $sign ) || $sign === '' ) {
                return false;
            }

            return base64_encode( $sign );
        } catch ( \Throwable $e ) {
            return false;
        }
    }
}

if ( ! function_exists( 'verifySHA256withRSA' ) ) {
    /**
     * Strict RSA-SHA256 signature verification (returns true ONLY when openssl_verify === 1).
     *
     * @param mixed $content    Canonical signed string.
     * @param mixed $signature  Base64 encoded signature.
     * @param mixed $publicKey0 Platform RSA public key.
     * @return bool
     */
    function verifySHA256withRSA( $content, $signature, $publicKey0 = '' ): bool {
        if ( ! is_string( $content ) || $content === '' || ! is_string( $signature ) || trim( $signature ) === '' ) {
            return false;
        }

        try {
            $publicKey = pelago_load_public_key( $publicKey0 );
            if ( $publicKey === false ) {
                return false;
            }

            $decodedSignature = base64_decode( trim( $signature ), true );
            if ( ! is_string( $decodedSignature ) || $decodedSignature === '' ) {
                return false;
            }

            $result = @openssl_verify( $content, $decodedSignature, $publicKey, OPENSSL_ALGO_SHA256 );
            return $result === 1;
        } catch ( \Throwable $e ) {
            return false;
        }
    }
}
