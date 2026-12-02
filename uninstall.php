<?php
/**
 * Uninstall — remove plugin options and scheduled events. Orders and their payment
 * meta stay: they are the shop's accounting records.
 *
 * @package CatCodeCzechPayWC
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_cc_gopay_settings' );
delete_option( 'woocommerce_cc_comgate_settings' );
delete_option( 'catcode_czpay_first_success' );
delete_metadata( 'user', 0, 'catcode_czpay_notice_dismissed', '', true );
