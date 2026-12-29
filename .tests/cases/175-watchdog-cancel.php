<?php
// Cancelling a measurement of the update watchdog ends its check: no further run, no email. In each of its four
// stages, for the weekly check too. What was already confirmed is still reported, and a checkout test that really
// fails still sends its alert. Real analyses, real slowdowns (an MU plugin that waits) and the real cancel-run ability.
function sspa_175_t($ok, $label) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
}
global $wpdb;
wp_set_current_user(1);
if (!class_exists('WooCommerce')) { echo "FAIL: WooCommerce is not active on the test site (run .tests/setup-site.sh)\n"; return; }
$mails = array();
add_filter('pre_wp_mail', static function ($r, $mail) use (&$mails) {
    if (false === strpos(implode("\n", (array) $mail['headers']), 'X-SSPA-Watchdog')) { return $r; }
    $mails[] = $mail['subject'] . "\n" . $mail['message'];
    return true;
}, 1, 2);

// Clear on the way in.
$active = SSPA_Run_Controller::active_run_id(); if ($active) { SSPA_Run_Controller::cancel($active); }
delete_option('sspa_watchdog_state'); delete_option('sspa_watchdog_log'); delete_option('sspa_test_slow_until');
wp_clear_scheduled_hook('sspa_watchdog_step');
wp_mkdir_p(WPMU_PLUGIN_DIR);
copy(SSPA_PLUGIN_DIR . '.tests/fixtures/watchdog-slow-until.php', WPMU_PLUGIN_DIR . '/zz-sspa-test-slow-until.php');
$settings = SSPA_Watchdog::settings();
SSPA_Watchdog::update_settings(array('checkout' => true, 'threshold_percent' => 25, 'threshold_ms' => 400));
sleep(3); // PHP-FPM looks at changed files every 2 s

$slow = static function ($on) { update_option('sspa_test_slow_until', $on ? time() + 600 : 0); };
$measure = static function ($args) {
    $id = SSPA_Run_Controller::start($args + array('user_id' => 1));
    if (is_wp_error($id)) { return $id->get_error_message(); }
    $deadline = time() + 300;
    do {
        SSPA_Run_Controller::process_batch($id);
        $status = SSPA_Run_Controller::status($id);
    } while (in_array($status['status'], array('queued', 'crawling', 'analysing'), true) && time() < $deadline);
    return $status['status'];
};
$current = static function () { return SSPA_Watchdog::state()['current']; };
// Move the check on until it reaches a stage, or ends.
$until = static function ($stage) use ($current) {
    $deadline = time() + 400;
    while (($c = $current()) && $stage !== $c['stage'] && time() < $deadline) { SSPA_Watchdog::run_now(); }
    return $c ? $c['stage'] : 'ended';
};
$cancel = static function () use ($current) {
    $c = $current();
    $id = (int) $c['runs'][$c['stage']];
    wp_get_ability('sspa/cancel-run')->execute(array('run_id' => $id));
    return SSPA_Run_Controller::run_row($id)['status'];
};
$newest = static function () use ($wpdb) { return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', SSPA_Schema::table('runs'))); };
// Cancel, then one step of the check as WP-Cron makes it.
$ends = static function ($what, $verdict = 'cancelled', $sent = 0) use ($cancel, $current, $newest, &$mails) {
    $mails = array();
    $state = $cancel();
    $before = $newest();
    SSPA_Watchdog::step();
    $last = SSPA_Watchdog::log()[0] ?? array('verdict' => '-', 'problems' => array(), 'regressions' => array(), 'runs' => array('pages' => 0));
    sspa_175_t('cancelled' === $state && null === $current(), "$what: the check ends");
    sspa_175_t($before === $newest() && !SSPA_Run_Controller::active_run_id(), "$what: nothing else starts");
    sspa_175_t($sent === count($mails), "$what: " . ($sent ? 'one email' : 'no email') . ' (got ' . wp_json_encode(array_map(static function ($m) { return strtok($m, "\n"); }, $mails)) . ')');
    sspa_175_t($verdict === $last['verdict'], "$what: recorded as $verdict (got {$last['verdict']})");
    sspa_175_t(false !== strpos(implode(' ', $last['problems']), 'Cancelled by the cancel-run ability.'), "$what: with who cancelled it");
    // Whatever an unfixed version left running must not disturb the next part.
    $active = SSPA_Run_Controller::active_run_id(); if ($active) { SSPA_Run_Controller::cancel($active); }
    delete_option('sspa_watchdog_state');
    return $last;
};
$start = static function ($kind = 'manual') { $r = SSPA_Watchdog::run($kind); if (is_wp_error($r)) { echo 'FAIL: the check starts: ' . $r->get_error_message() . "\n"; } };

$measure(array('type' => 'spot', 'page_keys' => array('home', 'shop'))); // a cold first shop page would hide the slowdown
sspa_175_t('done' === $measure(array('type' => 'baseline', 'page_keys' => array('home', 'shop'))), 'an earlier analysis to compare with');
sspa_175_t('done' === $measure(array('type' => 'checkout', 'allow_integrations' => true, 'allow_webhooks' => true)), 'an earlier checkout test to compare with');

$start();
sspa_175_t(2 === count($current()['page_keys'] ?? array()) && $current()['baseline_run_id'] > 0, 'the check measures those two pages against it');
$last = $ends('page measurement cancelled');
sspa_175_t('cancelled' === SSPA_Watchdog::verdict_label($last) && false !== strpos(SSPA_Watchdog::last_sentence(SSPA_Watchdog::status()), 'cancelled'), 'the settings say the last check was cancelled');
sspa_175_t(false !== strpos(SSPA_Watchdog::run_badge(SSPA_Run_Controller::run_row($last['runs']['pages'])), 'cancelled'), 'and so does the run in the list');

$start('weekly');
$ends('weekly check cancelled');

$slow(true); $start();
sspa_175_t('confirm' === $until('confirm'), 'slower pages are measured again');
$ends('second page measurement cancelled');

// The slow run is now the latest to compare with, so measure a fast one first. Then three repeats confirm the slowdown.
$slow(false); $measure(array('type' => 'spot', 'page_keys' => array('home', 'shop')));
$slow(true); $start();
sspa_175_t('checkout' === $until('checkout') && !empty($current()['regressions']), 'the slowdown is confirmed before the checkout test');
$last = $ends('checkout test cancelled after a confirmed slowdown', 'regressed', 1);
sspa_175_t(!in_array('checkout_failed', array_column($last['regressions'], 'kind'), true) && false !== strpos($mails[0] ?? '', 'slower'), 'the email reports the slowdown, not a failed checkout');
$slow(false);

$start();
sspa_175_t('checkout' === $until('checkout'), 'with nothing slower, the checkout test follows');
$ends('checkout test cancelled');

$start(); $until('checkout'); $slow(true);
sspa_175_t('checkout_confirm' === $until('checkout_confirm'), 'a slower checkout is tested again');
$ends('second checkout test cancelled');
$slow(false);

// A checkout test that really fails is still an alert: a store address with no usable postcode, as in case 157.
$country = get_option('woocommerce_default_country'); $postcode = get_option('woocommerce_store_postcode');
$start(); $until('checkout');
update_option('woocommerce_default_country', 'AQ'); update_option('woocommerce_store_postcode', ''); WC()->countries = new WC_Countries(); wp_cache_flush();
$mails = array();
sspa_175_t('ended' === $until('none'), 'a check with a failing checkout test ends');
$last = SSPA_Watchdog::log()[0];
sspa_175_t('regressed' === $last['verdict'] && 1 === count($mails) && false !== stripos($mails[0], 'checkout test failed'), 'and sends its alert (got ' . $last['verdict'] . ', ' . strtok($mails[0] ?? 'no email', "\n") . ')');
update_option('woocommerce_default_country', $country); update_option('woocommerce_store_postcode', $postcode); wp_cache_flush();
SSPA_Watchdog::update_settings(array_intersect_key($settings, array_flip(array('checkout', 'threshold_percent', 'threshold_ms'))));
