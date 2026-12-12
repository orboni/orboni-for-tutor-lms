<?php

// Deleted from the Plugins screen: the method leaves Tutor's payment settings
// (the secret key with it), its read-backs are unscheduled, and an order's
// lock left by a request that died goes. Orders keep their history lines and
// Orboni's session ids, which are the site's records. On a network, only the
// site it is deleted from.
defined('WP_UNINSTALL_PLUGIN') || exit;

$orboni_tutor_options = get_option('tutor_option');
if (is_array($orboni_tutor_options) && isset($orboni_tutor_options['payment_settings']) && is_string($orboni_tutor_options['payment_settings'])) {
    $orboni_tutor_payments = json_decode($orboni_tutor_options['payment_settings'], true);
    if (is_array($orboni_tutor_payments) && isset($orboni_tutor_payments['payment_methods']) && is_array($orboni_tutor_payments['payment_methods'])) {
        $orboni_tutor_payments['payment_methods'] = array_values(array_filter($orboni_tutor_payments['payment_methods'], static function ($method) {
            return ! is_array($method) || ($method['name'] ?? '') !== 'orboni';
        }));
        $orboni_tutor_options['payment_settings'] = wp_json_encode($orboni_tutor_payments);
        update_option('tutor_option', $orboni_tutor_options);
    }
}

wp_unschedule_hook('orboni_tutor_check_order');

// The orders' locks (Orboni_Tutor_Lock): rows of the options table, left only by a request that died holding one.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own rows, gone with it.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_tutor_lock_').'%'));
