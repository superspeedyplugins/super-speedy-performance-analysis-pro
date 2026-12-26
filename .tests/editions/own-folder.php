<?php
// Run by run.sh with `wp eval-file` on a site where the plugin sits in a real folder: it must know itself
// by whatever that folder is called.
wp_set_current_user(1);
global $wpdb;
$own = basename(dirname(SSPA_PLUGIN_FILE));
$is = static function ($ok, $what, $got = '') use ($own) { echo ($ok ? 'PASS' : 'FAIL') . ": folder $own: $what" . ($ok || '' === $got ? '' : " (got $got)") . "\n"; };

$is('never' === SSPA_Unload_Safety::classify($own)['classification'], 'never judged for switching off', wp_json_encode(SSPA_Unload_Safety::classify($own)));
$is(!in_array($own, SSPA_Dependency_Map::isolation_candidates(), true), 'not offered to be switched off');
$is(null === SSPA_Change_Set::record(plugin_basename(SSPA_PLUGIN_FILE), 'updated', '1.0.0', '1.0.1'), 'its own update is not a change to the site');

// A test checkout with the store's integrations left out still marks its order as a test order.
$before = isset($GLOBALS['sspa_flags']) ? $GLOBALS['sspa_flags'] : null;
$GLOBALS['sspa_flags'] = array('ck' => 'flow', 'ig' => '0');
SSPA_Checkout_Flow::maybe_arm_request();
add_action('woocommerce_new_order', 'wp_cache_flush_runtime'); // core's: stays
$is(false !== has_action('woocommerce_new_order', array('SSPA_Checkout_Flow', 'mark_temp_order')), 'a test order is marked before the integrations are left out');
SSPA_Checkout_Flow::unhook_integrations();
$is(false !== has_action('woocommerce_new_order', array('SSPA_Checkout_Flow', 'mark_temp_order')), 'and still is afterwards');
$is(false !== has_action('woocommerce_payment_complete', array('SSPA_Checkout_Flow', 'mark_payment_complete')), 'as is the moment of payment');
remove_all_actions('woocommerce_new_order');
$GLOBALS['sspa_flags'] = $before;

SSPA_Helper_Files::enable_profiler();
$run = SSPA_Run_Controller::start(array('type' => 'spot', 'page_keys' => array('home'), 'user_id' => 1));
if (is_wp_error($run)) { $is(false, 'an analysis starts', $run->get_error_message()); return; }
$until = time() + 240;
do { SSPA_Run_Controller::process_batch($run); $status = SSPA_Run_Controller::status($run); } while (in_array($status['status'], array('crawling', 'analysing'), true) && time() < $until);
$is('done' === $status['status'], 'an analysis completes', $status['status']);
$observed = 0; $charged = 0;
foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE run_id = %d', SSPA_Schema::table('profiles'), $run), ARRAY_A) as $profile) {
    $sql = SSPA_Profile_Panel::capture($profile)['sql'];
    $observed += (int) (isset($sql['profiler_overhead']['count']) ? $sql['profiler_overhead']['count'] : 0);
    foreach ((array) (isset($sql['queries']) ? $sql['queries'] : array()) as $query) { $charged += isset($query['component']) && $own === $query['component'] ? 1 : 0; }
}
$is(0 === $charged, 'none of its own queries are charged to the site', (string) $charged);
$is(0 === substr_count((string) wp_json_encode(SSPA_Report::page_plugin_usage($run)), '"' . $own . '"'), 'not in the plugins a page uses');
$is(0 === (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE run_id = %d AND component = %s', SSPA_Schema::table('findings'), $run, $own)), 'no finding against itself');
$html = (string) SSPA_Plugins_Table::render($run, 'normal');
$is(false !== strpos($html, 'sspa-plugins-page') && false === strpos($html, 'data-plugin="' . $own . '"'), 'no Measure button for itself');
