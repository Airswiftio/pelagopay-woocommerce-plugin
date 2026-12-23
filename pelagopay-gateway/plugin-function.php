<?php

// Prevent direct access to files.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'add_to_woo_pelago_payment_gateway' ) ) {
    function add_to_woo_pelago_payment_gateway( $gateways ) {
        if ( ! is_array( $gateways ) ) {
            $gateways = array();
        }
        $gateways[] = 'WC_Pelago_Pay_Gateway';
        return $gateways;
    }
}

if ( ! function_exists( 'wc_pelago_payment_plugin_links' ) ) {
    /**
     * Adds plugin page links.
     *
     * @since 1.0.0
     * @param array $links All plugin links.
     * @return array
     */
    function wc_pelago_payment_plugin_links( $links ) {
        if ( ! is_array( $links ) ) {
            $links = array();
        }
        $adminurl     = 'admin.php?page=wc-settings&tab=checkout&section=pelago_payment';
        $plugin_links = array(
            '<a href="' . esc_url( admin_url( $adminurl ) ) . '">' . esc_html__( 'Setting', 'woocommerce' ) . '</a>',
        );
        return array_merge( $plugin_links, $links );
    }
}

if ( ! function_exists( 'home_notice' ) ) {
    function home_notice( $msg ): string {
        return '<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">
<div class="woocommerce-error">' . esc_html( (string) $msg ) . '</div>
</div>';
    }
}
