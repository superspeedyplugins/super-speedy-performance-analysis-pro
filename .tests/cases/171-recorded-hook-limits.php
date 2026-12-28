<?php
/**
 * Activity sampling on a store with more callbacks than the recorder lists or times.
 * Every figure comes from real admin-ajax requests: the endpoint's own slow callback and a small
 * plugin's callback must stay visible beside a plugin that adds hundreds, and the report must say
 * "partial", and which limit was reached, only when something was left out.
 */
$log = WP_CONTENT_DIR . '/debug.log'; $log_from = is_file($log) ? filesize($log) : 0;
function sspa_hl_t($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
$active = SSPA_Traffic_Collection::active(); if ($active) { SSPA_Traffic_Collection::stop((int) $active['id'], true); }

// The number of callbacks is an option read by the fixture, so both windows run the same files.
$fixtures = array(
    'aa-limits-large/fixture.php' => <<<'FIXTURE'
<?php
/* Plugin Name: Limits large fixture
Version: 1.0 */
$zz_limits_count = (int) get_option('zz_limits_count', 0);
for ($i = 0; $i < $zz_limits_count; $i++) { add_action('init', function () {}, 1); add_action('zz_limits_unused_' . $i, function () {}); }
FIXTURE
    ,
    'zz-limits-small/fixture.php' => <<<'FIXTURE'
<?php
/* Plugin Name: Limits small fixture
Version: 1.0 */
add_action('wp_loaded', function () { if (($_REQUEST['action'] ?? '') === 'zz_limits_fixture') { usleep(40000); } });
add_action('zz_limits_small_unused', function () {});
class ZZ_Limits_Small { public static function idle() {} }
add_action('wp_loaded', 'ZZ_Limits_Small::idle');
FIXTURE
    ,
    'zz-limits-owner/fixture.php' => <<<'FIXTURE'
<?php
/* Plugin Name: Limits endpoint owner fixture
Version: 1.0 */
add_action('wp_ajax_nopriv_zz_limits_fixture', function () { usleep(300000); echo 'done'; });
FIXTURE
    ,
);
// Four large plugins together pass the overall limit before the small one is reached.
foreach (array('ab', 'ac', 'ad') as $prefix) {
    $fixtures[$prefix . '-limits-large/fixture.php'] = str_replace(array('Limits large', 'zz_limits_unused_'), array('Limits large ' . $prefix, 'zz_limits_' . $prefix . '_unused_'), $fixtures['aa-limits-large/fixture.php']);
}
foreach ($fixtures as $file => $source) {
    wp_mkdir_p(dirname(WP_PLUGIN_DIR . '/' . $file));
    file_put_contents(WP_PLUGIN_DIR . '/' . $file, $source);
}
wp_clean_plugins_cache(false);
foreach (array_keys($fixtures) as $file) {
    $activated = activate_plugin($file);
    if (is_wp_error($activated)) { echo 'FAIL: ' . $activated->get_error_message() . "\n"; return; }
}

$window = function ($count, $label) {
    update_option('zz_limits_count', $count);
    $window = SSPA_Ajax_Profile::start(array('scenario' => 'Hook limits', 'label' => $label, 'detail' => true, 'endpoints' => array('admin_ajax:zz_limits_fixture')));
    if (is_wp_error($window)) { echo 'FAIL: ' . $window->get_error_message() . "\n"; return null; }
    $response = wp_remote_post(admin_url('admin-ajax.php'), array('body' => array('action' => 'zz_limits_fixture'), 'timeout' => 30));
    SSPA_Ajax_Profile::stop($window['uuid']);
    sspa_hl_t(!is_wp_error($response) && 0 === strpos(wp_remote_retrieve_body($response), 'done'), "$label: the real request reached its handler");
    $evidence = SSPA_Report::endpoint_evidence($window['collection_id']);
    $endpoint = $evidence['endpoints'][0] ?? array();
    return array('endpoint' => $endpoint, 'plugins' => array_column($endpoint['plugin_activity'] ?? array(), null, 'plugin'));
};
$executed = function ($result, $plugin) { return array_column($result['plugins'][$plugin]['executed_hooks'] ?? array(), null, 'hook'); };
$limits = function ($record) { return array_column($record ?? array(), null, 'limit'); };

$many = $window(1500, 'Many callbacks');
if (!$many) { return; }
$handler = $executed($many, 'zz-limits-owner/fixture.php')['wp_ajax_nopriv_zz_limits_fixture'] ?? null;
sspa_hl_t($handler && 1 === $handler['count'] && $handler['inclusive_ms'] >= 290, "the endpoint's own 300 ms callback is timed after 6,000 earlier callbacks: " . wp_json_encode($handler));
$small = $executed($many, 'zz-limits-small/fixture.php')['wp_loaded'] ?? null;
sspa_hl_t($small && 2 === $small['count'] && $small['inclusive_ms'] >= 35, "a small plugin's 40 ms callback is timed beside four plugins with 1,500 each: " . wp_json_encode($small));
$registered = array_column($many['plugins']['zz-limits-small/fixture.php']['registered_hooks'] ?? array(), 'hook');
sspa_hl_t(in_array('zz_limits_small_unused', $registered, true), "a small plugin's registrations are listed beside four plugins with 3,000 each");
$large = $many['plugins']['aa-limits-large/fixture.php'] ?? array();
sspa_hl_t(3000 === ($large['registered_counts']['wp_loaded'] ?? null), 'every registration of the large plugin is counted: ' . wp_json_encode($large['registered_counts'] ?? null));
$reached = $limits($large['limits_reached'] ?? null);
$timed = array_sum(array_column($large['executed_hooks'] ?? array(), 'count'));
sspa_hl_t($timed > 0 && 1500 === $timed + ($reached['timed_callbacks']['omitted'] ?? 0), "the large plugin's timed and omitted callbacks add up to 1,500: $timed timed, " . wp_json_encode($reached['timed_callbacks'] ?? null));
$last = $many['plugins']['ad-limits-large/fixture.php'] ?? array();
$last_timed = array_sum(array_column($last['executed_hooks'] ?? array(), 'count'));
sspa_hl_t($last_timed >= 10 && $last_timed < 300 && 1000 === ($limits($last['limits_reached'] ?? null)['timed_callbacks']['maximum'] ?? 0), "the overall limit is reached by the fourth large plugin, which still has $last_timed timed");
sspa_hl_t(isset($reached['listed_registrations']) && $reached['listed_registrations']['omitted'] > 0, 'the report names the registration limit: ' . wp_json_encode($reached['listed_registrations'] ?? null));
sspa_hl_t('partial' === ($large['coverage'] ?? ''), 'the plugin with callbacks left out is partial');
sspa_hl_t('measured' === ($many['plugins']['zz-limits-small/fixture.php']['coverage'] ?? ''), 'a plugin with nothing left out is not partial');
sspa_hl_t('partial' === ($many['endpoint']['quality']['activity'] ?? '') && isset($limits($many['endpoint']['quality']['activity_limits'] ?? null)['timed_callbacks']), 'the endpoint says which limits were reached');
sspa_hl_t((bool) preg_grep('/left out/i', $large['gaps'] ?? array()) && !preg_grep('/left out/i', $many['plugins']['zz-limits-small/fixture.php']['gaps'] ?? array()), 'gaps mention a limit only for the plugin that met it');

clearstatcache();
$logged = is_file($log) ? (string) file_get_contents($log, false, null, $log_from) : '';
sspa_hl_t(ini_get('log_errors') && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG && false === strpos($logged, 'class-sspa-endpoint-detail.php'), 'the recorder writes nothing to the debug log, also for a Class::method callback');

// The Traffic screen is what an administrator reads.
$notice = method_exists('SSPA_Report', 'activity_summary') ? SSPA_Report::activity_summary($many['endpoint']['quality']) : '';
sspa_hl_t(false !== stripos($notice, 'not timed'), 'the Traffic screen wording says callbacks were not timed: ' . $notice);

$few = $window(5, 'Few callbacks');
if (!$few) { return; }
$large = $few['plugins']['aa-limits-large/fixture.php'] ?? array();
sspa_hl_t('measured' === ($large['coverage'] ?? '') && array() === ($large['limits_reached'] ?? null), 'with five callbacks the same plugin is measured, with no limit named');
sspa_hl_t(5 === array_sum(array_column($large['executed_hooks'] ?? array(), 'count')) && 10 === ($large['registered_counts']['wp_loaded'] ?? null), 'and its five calls and ten registrations are all there');
sspa_hl_t(isset($few['endpoint']['quality']['activity_limits']) && !isset($limits($few['endpoint']['quality']['activity_limits'])['timed_callbacks']), 'no timing limit is named when none was reached');

// A window recorded by 0.82.0 or earlier has none of the new fields, only "truncated".
global $wpdb; $table = SSPA_Schema::table('traffic_endpoint_observations');
$row = $wpdb->get_row($wpdb->prepare('SELECT id, collection_id, measurement_json FROM %i WHERE measurement_json IS NOT NULL ORDER BY id DESC LIMIT 1', $table), ARRAY_A);
foreach (array('partial' => true, 'measured' => false) as $expected => $truncated) {
    $old = json_decode($row['measurement_json'], true);
    foreach ($old['activity']['plugins'] as &$plugin) { unset($plugin['limits_reached'], $plugin['registered_counts'], $plugin['coverage']); } unset($plugin);
    $old['activity']['coverage'] = 'partial'; $old['activity']['truncated'] = $truncated;
    $wpdb->update($table, array('measurement_json' => wp_json_encode($old)), array('id' => $row['id']));
    $quality = SSPA_Report::endpoint_evidence((int) $row['collection_id'])['endpoints'][0]['quality'];
    sspa_hl_t($expected === $quality['activity'] && array() === $quality['activity_limits'], 'an older window with truncated ' . wp_json_encode($truncated) . " reads as $expected");
}
$wpdb->update($table, array('measurement_json' => $row['measurement_json']), array('id' => $row['id']));
deactivate_plugins(array_keys($fixtures));
