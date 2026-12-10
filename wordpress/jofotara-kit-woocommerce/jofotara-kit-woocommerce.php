<?php

/**
 * Plugin Name: JoFotara Kit for WooCommerce
 * Description: Experimental. Sends WooCommerce orders to Jordan's JoFotara e-invoicing system.
 * Version: 0.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: malik7mb7
 * Author URI: https://malik7mb7.com/en/
 * License: MIT
 * Text Domain: jofotara-kit
 */

declare(strict_types=1);

namespace JofotaraKit\WooCommerce;

defined('ABSPATH') || exit;

if (!class_exists(\Jofotara\Invoice::class)) {
    // A built plugin carries the library in lib/; inside the repository it is two folders up.
    $library = __DIR__ . '/lib/autoload.php';
    require_once is_file($library) ? $library : __DIR__ . '/../../php/autoload.php';
}
require_once __DIR__ . '/includes/mapper.php';
require_once __DIR__ . '/includes/sender.php';
require_once __DIR__ . '/includes/admin.php';

register_activation_hook(__FILE__, static function (): void {
    add_option(SETTINGS, [], '', false);
});

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('admin_init', static function (): void {
    register_setting('jofotara_kit', SETTINGS, ['sanitize_callback' => __NAMESPACE__ . '\\sanitize_settings']);
});
add_action('admin_menu', static function (): void {
    add_submenu_page('woocommerce', 'JoFotara', 'JoFotara', 'manage_options', 'jofotara-kit', __NAMESPACE__ . '\\settings_page');
});

// The manual entries in the order actions list.
const ORDER_ACTIONS = [
    'jofotara_kit_send' => ['send', 'Send to JoFotara'],
    'jofotara_kit_rebuild' => ['rebuild', 'JoFotara: rebuild and send'],
    'jofotara_kit_resend_closed' => ['closed', 'JoFotara: resend a cancelled or refunded order'],
];
add_filter('woocommerce_order_actions', static function (array $actions): array {
    return $actions + array_map(static fn (array $action): string => $action[1], ORDER_ACTIONS);
});
foreach (ORDER_ACTIONS as $key => [$mode]) {
    add_action("woocommerce_order_action_{$key}", static function (object $order) use ($mode): void {
        send($order->get_id(), $mode);
    });
}

// Optional automatic send, in the background so that the order screen does not wait.
add_action('woocommerce_order_status_completed', static function (int $orderId): void {
    if ((settings()['auto_send'] ?? '') !== '1') {
        return;
    }
    if (function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('jofotara_kit_async_send', [$orderId], 'jofotara-kit');
    } else {
        send($orderId);
    }
});
add_action('jofotara_kit_async_send', __NAMESPACE__ . '\\send');

add_action('woocommerce_admin_order_data_after_billing_address', __NAMESPACE__ . '\\order_panel');
add_action('woocommerce_order_refunded', __NAMESPACE__ . '\\remind_return');
add_action('woocommerce_order_status_cancelled', __NAMESPACE__ . '\\remind_return');
