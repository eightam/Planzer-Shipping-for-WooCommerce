<?php

/**
 * Plugin Name: Planzer Status Filter
 * Description: Adds an "Übermittlung an Planzer" filter link to the WooCommerce order list. Works with any version of Shipping via Planzer for WooCommerce.
 * Version: 1.0.0
 * Author: 8am
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 7.9
 * Update URI: false
 */

defined('ABSPATH') || exit;

/*
 * Why this exists: WooCommerce only shows a status link when the status is in wc_get_order_statuses(),
 * registered as a post status on that request, and has orders stored under the `wc-` key. The Planzer
 * plugin fails each of these in some versions/settings (status only listed in manual mode, registered
 * after WooCommerce on older versions, orders stored as `planzer-transmit` without prefix). This plugin
 * renders its own link and query instead, and counts both keys.
 */

const PLANZER_SF_STATUS = 'wc-planzer-transmit';
const PLANZER_SF_LEGACY_KEY = 'planzer-transmit';

function planzer_sf_label(): string
{
    $statuses = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : [];

    return $statuses[PLANZER_SF_STATUS] ?? 'Übermittlung an Planzer';
}

function planzer_sf_hpos(): bool
{
    return class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

function planzer_sf_is_current(): bool
{
    $requested = $_GET['status'] ?? $_GET['post_status'] ?? '';

    return is_string($requested) && sanitize_key($requested) === PLANZER_SF_STATUS;
}

function planzer_sf_count(): int
{
    global $wpdb;

    if (planzer_sf_hpos()) {
        $table = $wpdb->prefix . 'wc_orders';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name.
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE type = 'shop_order' AND status IN (%s, %s)", PLANZER_SF_STATUS, PLANZER_SF_LEGACY_KEY));
    }

    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status IN (%s, %s)", PLANZER_SF_STATUS, PLANZER_SF_LEGACY_KEY));
}

/*
 * Register the post status ourselves if the Planzer plugin hasn't (yet). Legacy (non-HPOS) list queries
 * only match registered statuses. Runs late so the Planzer plugin's own registration wins when present.
 */
add_action('init', function () {
    if (get_post_status_object(PLANZER_SF_STATUS)) {
        return;
    }

    register_post_status(PLANZER_SF_STATUS, [
        'label' => planzer_sf_label(),
        'public' => false,
        'exclude_from_search' => false,
        'show_in_admin_all_list' => true,
        'show_in_admin_status_list' => true,
        /* translators: %s: number of orders */
        'label_count' => _n_noop('Übermittlung an Planzer <span class="count">(%s)</span>', 'Übermittlung an Planzer <span class="count">(%s)</span>'),
    ]);
}, 20);

$planzer_sf_views = function (array $views): array {
    $count = planzer_sf_count();

    if ($count === 0) {
        return $views;
    }

    $url = planzer_sf_hpos()
        ? add_query_arg('status', PLANZER_SF_STATUS, admin_url('admin.php?page=wc-orders'))
        : add_query_arg(['post_status' => PLANZER_SF_STATUS, 'post_type' => 'shop_order'], admin_url('edit.php'));

    // Overwrite WooCommerce's own link if it rendered one: its count misses orders stored without prefix.
    $views[PLANZER_SF_STATUS] = sprintf(
        '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
        esc_url($url),
        planzer_sf_is_current() ? ' class="current" aria-current="page"' : '',
        esc_html(planzer_sf_label()),
        number_format_i18n($count)
    );

    return $views;
};
add_filter('views_woocommerce_page_wc-orders', $planzer_sf_views, 20);
add_filter('views_edit-shop_order', $planzer_sf_views, 20);

/*
 * HPOS list: when our filter is active, drop WooCommerce's status condition and add our own.
 * Passing both keys as `status` doesn't work: OrdersTableQuery::sanitize_status() prefixes
 * `planzer-transmit` whenever `wc-planzer-transmit` is a known status and then deduplicates.
 */
add_filter('woocommerce_shop_order_list_table_prepare_items_query_args', function (array $args): array {
    if (planzer_sf_is_current()) {
        $args['status'] = 'all';
        $args['planzer_sf_both_keys'] = true;
    }

    return $args;
});

add_filter('woocommerce_orders_table_query_clauses', function (array $clauses, $query, array $args): array {
    global $wpdb;

    if (empty($args['planzer_sf_both_keys'])) {
        return $clauses;
    }

    $table = $wpdb->prefix . 'wc_orders';
    $condition = $wpdb->prepare("{$table}.status IN (%s, %s)", PLANZER_SF_STATUS, PLANZER_SF_LEGACY_KEY);
    $clauses['where'] = trim((string) ($clauses['where'] ?? '')) === '' ? $condition : "({$clauses['where']}) AND {$condition}";

    return $clauses;
}, 10, 3);
