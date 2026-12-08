<?php
// Run by run.sh upgrader. What a real basket shopper's browser holds on a Cache Upgrader store, and whether the page
// cache serves that shopper; then what the Cache performance check's basket audience sends and
// what it concludes. Real requests to this site; nothing is fabricated.
function sspa_ub_t($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
$ids = wc_get_products(array('status' => 'publish', 'type' => 'simple', 'limit' => 1, 'return' => 'ids'));
$product_id = (int) reset($ids);
$shop = wc_get_page_permalink('shop');

// A real shopper: land on the shop, add a product through WooCommerce's own ajax endpoint.
$jar = array();
$keep = function ($response) use (&$jar) {
    foreach (wp_remote_retrieve_cookies($response) as $cookie) {
        if ('' === trim((string) $cookie->value) || ($cookie->expires && $cookie->expires < time())) { unset($jar[$cookie->name]); continue; }
        $jar[$cookie->name] = $cookie->value;
    }
};
$keep(wp_remote_get($shop, array('timeout' => 30, 'headers' => array('Accept' => 'text/html'))));
$added = wp_remote_post(add_query_arg('wc-ajax', 'add_to_cart', home_url('/')), array('timeout' => 30, 'cookies' => $jar, 'body' => array('product_id' => $product_id, 'quantity' => 1)));
$keep($added);
$body = json_decode(wp_remote_retrieve_body($added), true);
sspa_ub_t(is_array($body) && empty($body['error']), 'a real shopper added product ' . $product_id . ' to the basket');
$names = array_keys($jar);
sort($names);
echo 'Real shopper cookie names: ' . implode(', ', $names) . "\n";
$hits = array();
foreach (array(1, 2) as $n) {
    $r = wp_remote_get($shop, array('timeout' => 30, 'cookies' => $jar, 'headers' => array('Accept' => 'text/html')));
    $hits[] = (string) wp_remote_retrieve_header($r, 'x-cache-handler');
}
sspa_ub_t('cache-enabler-engine' === $hits[1], 'the real basket shopper\'s second shop request is served by the page cache (' . wp_json_encode($hits) . ')');

// The Cache performance check's basket audience on the same page.
delete_option(SSPA_Cache_Delivery::PENDING_OPTION);
$prepared = SSPA_Cache_Delivery::prepare_check();
if (is_wp_error($prepared)) { sspa_ub_t(false, 'a check can be prepared: ' . $prepared->get_error_message()); return; }
global $wpdb;
$sessions = function () use ($wpdb) { return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'woocommerce_sessions')); };
$sessions_before = $sessions();
$sent = array();
$capture = function ($args, $url) use (&$sent) { $sent[] = array_keys((array) $args['cookies']); return $args; };
add_filter('http_request_args', $capture, 10, 2);
$results = array();
foreach (array(array('anonymous', 1), array('anonymous', 2), array('returning', 1), array('returning', 2), array('basket', 1), array('basket', 2)) as $leg) {
    $results[$leg[0] . $leg[1]] = SSPA_Cache_Delivery::probe_server_request($prepared['assessment_id'], 'shop', $leg[0], $leg[1]);
}
remove_filter('http_request_args', $capture, 10);
$sessions_after = $sessions();
sspa_ub_t($sessions_before === $sessions_after, "the check's requests created no WooCommerce session or basket ($sessions_before rows before, $sessions_after after)");
$basket_cookies = end($sent);
echo 'Check basket audience cookie names: ' . implode(', ', (array) $basket_cookies) . "\n";
$layers = function ($row) { return is_array($row) && isset($row['statuses']) ? wp_json_encode($row['statuses']) : wp_json_encode($row); };
echo 'Check basket 2nd request statuses: ' . $layers($results['basket2']) . "\n";
sspa_ub_t(array() === array_diff((array) $basket_cookies, $names) && array() === array_diff($names, (array) $basket_cookies), 'the check\'s basket visitor carries the same cookie names as the real basket shopper');
$served = is_array($results['basket2']) && false !== strpos(wp_json_encode($results['basket2']), 'cache_enabler');
sspa_ub_t($served, 'the check\'s basket visitor is served by the page cache, as the real shopper is');
