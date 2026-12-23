<?php
// Run by run.sh upgrader. Traffic collector on a Cache Upgrader store: a shopper adds twice (two requests), then views
// the shop. Expected: one basket_started and a pre-existing basket observed on the later requests.
function sspa_ut_t($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
global $wpdb;
$events = SSPA_Schema::table('traffic_events');
$collections = SSPA_Schema::table('traffic_collections');
SSPA_Traffic_Helper::remove();
$wpdb->query("DELETE FROM $events");
$wpdb->query("DELETE FROM $collections");
$started = SSPA_Traffic_Collection::start('24h', 'test');
if (is_wp_error($started)) { sspa_ut_t(false, 'collection starts: ' . $started->get_error_message()); return; }
$collection_id = (int) $started['collection']['id'];
$row = SSPA_Traffic_Collection::get($collection_id);
SSPA_Traffic_Helper::install(array('collection_id' => $collection_id, 'collect_until' => strtotime($row['collect_until'] . ' UTC'), 'outcomes_until' => strtotime($row['outcomes_until'] . ' UTC'), 'event_id_stop' => (int) $row['event_id_stop'], 'origin_sample_modulus' => 1, 'key_option' => SSPA_Traffic_Collection::key_option($collection_id)));
sleep(3);
$ids = wc_get_products(array('status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock', 'limit' => 1, 'return' => 'ids'));
$product_id = (int) reset($ids);
$jar = array();
$keep = function ($response) use (&$jar) {
    foreach (wp_remote_retrieve_cookies($response) as $cookie) {
        if ('' === trim((string) $cookie->value) || ($cookie->expires && $cookie->expires < time())) { unset($jar[$cookie->name]); continue; }
        $jar[$cookie->name] = $cookie->value;
    }
};
foreach (array(1, 2) as $n) {
    $keep(wp_remote_post(add_query_arg('wc-ajax', 'add_to_cart', home_url('/')), array('timeout' => 30, 'cookies' => $jar, 'body' => array('product_id' => $product_id, 'quantity' => 1))));
}
$keep(wp_remote_get(wc_get_page_permalink('shop'), array('timeout' => 30, 'cookies' => $jar, 'headers' => array('Accept' => 'text/html'), 'user-agent' => 'Mozilla/5.0')));
echo 'Shopper cookie names: ' . implode(', ', array_keys($jar)) . "\n";
$count = function ($code) use ($wpdb, $events, $collection_id) { return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $events WHERE collection_id = %d AND event_code = %d", $collection_id, $code)); };
$basket_started = $count(SSPA_Traffic_Codes::EVENT_BASKET_STARTED);
$pre_existing = $count(SSPA_Traffic_Codes::EVENT_PRE_EXISTING_BASKET);
sspa_ut_t(1 === $basket_started, "one shopper, one basket: basket_started recorded once (recorded $basket_started)");
sspa_ut_t($pre_existing >= 1, "the requests after the first add see a pre-existing basket (recorded $pre_existing)");
