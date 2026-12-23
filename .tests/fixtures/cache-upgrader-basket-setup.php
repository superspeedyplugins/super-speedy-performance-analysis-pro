<?php
// A WooCommerce store behind a page cache that skips WooCommerce's basket and session cookies
// (as GridPane's nginx srcache does), with Cache Upgrader for WooCommerce's basket and
// logged-in caching on. Idempotent; synthetic data only. Run with wp eval-file.
add_filter('pre_wp_mail', '__return_true');
foreach (array('ssap_enabled', 'ssap_cache_basket', 'ssap_cache_logged_in', 'ssap_ajax_cart', 'ssap_cookie_free', 'ssap_ajax_with_cart', 'ssap_cookie_free_auth', 'ssap_ajax_for_logged_in') as $key) {
    update_option($key, 'yes');
}
update_option('ssap_contribute', 'no');
update_option('ssap_live_test_mode', 'no');
update_option('ssap_ajax_type', 'standard');
$registry = (array) get_option('ssap_addon_registry', array());
$registry['cache-optimisation'] = 'yes';
update_option('ssap_addon_registry', $registry, false);

// Cache Enabler with GridPane's skip rule: logged-in, WooCommerce basket flag and session cookies.
$settings = (array) get_option('cache_enabler', array());
$settings['excluded_cookies'] = '/^(wp-postpass|wordpress_logged_in|comment_author|woocommerce_items_in_cart|woocommerce_cart_hash|wp_woocommerce_session)_?/';
update_option('cache_enabler', $settings);
if (class_exists('Cache_Enabler')) {
    Cache_Enabler::update_backend();
    Cache_Enabler::clear_complete_cache();
}
echo 'Cache Upgrader ' . (defined('SSAPCO_VERSION') ? SSAPCO_VERSION : '?') . '; Super Speedy Ajax ' . (defined('SSAP_VERSION') ? SSAP_VERSION : '?') . '; basket layer on: ' . (class_exists('SSAP_Cookies') && SSAP_Cookies::enabled() ? 'yes' : 'no') . "\n";
