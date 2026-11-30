<?php
// A first AJAX window can be stopped while another request ran across its start.
//
// With a persistent object cache, WordPress keeps one shared "notoptions" list of options it
// found missing. A request that reads a missing option adds it to its own copy of that list,
// and writes its whole copy back the next time it misses any other option. If the AJAX
// windows option did not exist yet, a request that read it before start-ajax-window and
// missed another option after it put the option back on the list: every later read then
// answered "AJAX window not found" while the row sat in the database (Release desk, 0.74.0
// full run, MCP loopback journey, 30 November 2026).
//
// Real code paths only: the state is reset the way activation and upgrades leave it
// (SSPA_Schema::create_tables()), request A is a separate WP-CLI process reading the
// windows through SSPA_Ajax_Profile::windows() as the traffic helper does, this process
// starts the window, and request C, another process, stops it.
//
// Own site:  SSPA_SCENARIO=tests-ajax-window-notoptions .tests/run-tests.sh 169-ajax-window-concurrent-request
// Needs a persistent object cache (the parallel-dev sites run Redis). State is reset on the
// way IN; the stopped window and its collection are left behind for inspection.
defined('ABSPATH') || exit;

$GLOBALS['sspa_169_failures'] = 0;
function sspa_169_t($ok, $label) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    if (!$ok) { $GLOBALS['sspa_169_failures']++; }
}
function sspa_169_wp($code) {
    return 'wp eval ' . escapeshellarg($code) . ' 2>&1';
}

sspa_169_t(wp_using_ext_object_cache(), 'a persistent object cache is in use (the race needs one)');

// On the way in: no collection running, and the AJAX state as a fresh activation leaves it.
$active = SSPA_Traffic_Collection::active();
if ($active) {
    SSPA_Traffic_Collection::stop((int) $active['id'], true);
}
delete_option(SSPA_Ajax_Profile::OPTION);
delete_option(SSPA_Endpoint_Profile::OPTION);
wp_cache_delete('notoptions', 'options');
SSPA_Schema::create_tables();

// Request A: reads the windows, then (after this process has started one) misses another option.
$marker = wp_tempnam('sspa-169');
@unlink($marker);
$a_code = 'SSPA_Ajax_Profile::windows(); file_put_contents(' . var_export($marker, true) . ', "read"); sleep(4); get_option("sspa_169_absent_" . wp_rand()); echo "A done";';
$a = proc_open(sspa_169_wp($a_code), array(1 => array('pipe', 'w')), $a_pipes);
$deadline = microtime(true) + 30;
while (!file_exists($marker) && microtime(true) < $deadline) {
    usleep(100000);
}
sspa_169_t(file_exists($marker), 'request A read the AJAX windows before the window started');

$window = SSPA_Ajax_Profile::start(array('scenario' => 'case 169 concurrent request'));
sspa_169_t(!is_wp_error($window) && !empty($window['uuid']), 'start-ajax-window started a window' . (is_wp_error($window) ? ': ' . $window->get_error_message() : ''));

$a_out = stream_get_contents($a_pipes[1]);
fclose($a_pipes[1]);
proc_close($a);
@unlink($marker);
sspa_169_t(false !== strpos($a_out, 'A done'), 'request A finished after the start (' . trim($a_out) . ')');

if (!is_wp_error($window) && !empty($window['uuid'])) {
    global $wpdb;
    $stored = maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", SSPA_Ajax_Profile::OPTION)));
    sspa_169_t(is_array($stored) && isset($stored[$window['uuid']]), 'the window is stored in the database');
    $c = shell_exec(sspa_169_wp('$r = SSPA_Ajax_Profile::stop(' . var_export($window['uuid'], true) . '); echo is_wp_error($r) ? "ERROR " . $r->get_error_message() : "STOPPED";'));
    sspa_169_t(false !== strpos((string) $c, 'STOPPED'), 'request C stops the window (' . trim((string) $c) . ')');
    echo 'Window ' . $window['uuid'] . ' (collection ' . (int) $window['collection_id'] . ') on ' . home_url('/') . "\n";
}

if ($GLOBALS['sspa_169_failures']) {
    echo 'FAIL: ' . $GLOBALS['sspa_169_failures'] . " assertion(s) failed\n";
    exit(1);
}
echo "PASS: case 169\n";
