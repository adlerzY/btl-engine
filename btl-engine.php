<?php

/**
 * Plugin Name: BTL Engine
 * Version: 1.7.12
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce, wp-graphql
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/core/bootstrap.php';
require_once __DIR__ . '/core/SmsNotifications.php';
BTL_Sms_Notifications::boot();

register_activation_hook(__FILE__, function () {
    if (version_compare(PHP_VERSION, '8.0', '<')
        || !class_exists('WooCommerce')
        || !class_exists('WPGraphQL')
        || !function_exists('sodium_crypto_secretbox')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die('BTL Engine به PHP 8، WooCommerce، WPGraphQL و افزونه Sodium نیاز دارد.');
    }
    BTL_Migrations::run_schema_upgrade();
    BTL_Rate_Sync::activate();
    BTL_CdKey_Stock::schedule_cleanup();
    BTL_Customer_Orders::scheduleRecovery();
    BTL_Otp::schedule_cleanup();
    BTL_Login_Throttle::schedule_cleanup();
});

register_deactivation_hook(__FILE__, function () {
    $hooks = [
        'btl_sync_exchange_rates',
        'btl_batch_step',
        'btl_batch_watchdog',
        'btl_revalidate_flush',
        'btl_batch_job',
        'btl_product_chunk_job',
        'btl_cleanup_job',
        'btl_checkout_recovery',
        'btl_cdkey_cleanup_orphans',
        'btl_payment_reconcile',
        'btl_payment_complete',
        'btl_otp_cleanup',
        'btl_login_attempts_cleanup',
        'btl_pricing_discount_boundary',
        'btl_discount_sweep',
        'btl_discount_sweep_continue',
        'btl_sms_send_payment',
        'btl_sms_send_new_ticket',
        'btl_sms_send_ticket_reply',
        'btl_wipe_item_credentials',
        'btl_credential_sweep',
    ];
    if (function_exists('as_unschedule_all_actions')) {
        foreach ($hooks as $hook) {
            as_unschedule_all_actions($hook, null, 'btl');
        }
    }

    delete_option('btl_batch_lock_v2');
    delete_option('btl_revalidate_lock_v2');
    delete_option('btl_rate_sync_last_health_check');
    delete_transient('btl_discount_sweep_armed');
    delete_transient('btl_batch_pending_request');
    foreach ($hooks as $hook) {
        wp_clear_scheduled_hook($hook);
    }
});
