<?php

// Prevent direct access to files.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Import plugin.php if is_plugin_active is not loaded yet.
if ( ! function_exists( 'is_plugin_active' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
    include_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$pelago_active_plugins = apply_filters( 'active_plugins', get_option( 'active_plugins', array() ) );
$pelago_wc_in_list     = is_array( $pelago_active_plugins ) && in_array( 'woocommerce/woocommerce.php', $pelago_active_plugins, true );
$pelago_wc_is_active   = function_exists( 'is_plugin_active' ) && is_plugin_active( 'woocommerce/woocommerce.php' );

// Check if WooCommerce is installed and active (supports single-site and multisite).
if ( ! $pelago_wc_in_list && ! $pelago_wc_is_active ) {
    if ( ! function_exists( 'woocommerce_not_installed_notice' ) ) {
        function woocommerce_not_installed_notice() {
            echo '<div class="error"><p><strong>' . esc_html__( 'PelagoPay Gateway for WooCommerce requires WooCommerce to be installed and active.', 'woocommerce' ) . '</strong></p></div>';
        }
    }

    add_action( 'admin_notices', 'woocommerce_not_installed_notice' );
    return;
}

// Once WooCommerce is loaded, initialize the Pelago plugin.
add_action( 'plugins_loaded', 'pelago_payment_init', 11 );
