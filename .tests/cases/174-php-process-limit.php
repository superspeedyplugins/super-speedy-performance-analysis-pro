<?php
// How often PHP-FPM reached its process limit: read inside a real page request, shown in that page's
// Environment box, and a finding on the Overview only when it happens often. Limits really being reached is
// proved on Linux by .tests/php-process-limit/run.sh; here the reading, the wording and the lines between
// "row only", "warn" and "critical" are checked on a real run, whose stored figures are then varied.
function sspa_174_t($ok, $label) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
}
global $wpdb;
wp_set_current_user(1);
$active = SSPA_Run_Controller::active_run_id(); if ($active) SSPA_Run_Controller::cancel($active);
$run_id = SSPA_Run_Controller::start(array('type' => 'spot', 'page_keys' => array('home', 'post-single', '404'), 'user_id' => 1));
if (is_wp_error($run_id)) { echo 'FAIL: run start: ' . $run_id->get_error_message() . "\n"; return; }
$deadline = time() + 180;
do {
    SSPA_Run_Controller::process_batch($run_id);
    $status = SSPA_Run_Controller::status($run_id);
} while ($status && in_array($status['status'], array('crawling', 'analysing'), true) && time() < $deadline);
sspa_174_t($status && 'done' === $status['status'], 'a real run finished');

$profiles = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE run_id = %d ORDER BY id', SSPA_Schema::table('profiles'), $run_id), ARRAY_A);
$captures = array();
foreach ($profiles as $p) {
    $capture = $p['profile_blob'] ? json_decode((string) gzuncompress($p['profile_blob']), true) : null;
    if (isset($capture['environment'])) { $captures[$p['id']] = $capture; }
}
$first = $captures ? min(array_keys($captures)) : 0;
$capture = $first ? $captures[$first] : array();
$figures = $capture['environment']['php_processes'] ?? null;
sspa_174_t('fpm-fcgi' === ($capture['environment']['sapi'] ?? '') && !empty($figures['readable']), 'the page read the figures of the PHP-FPM that served it');
sspa_174_t(is_array($figures) && array('readable', 'manager', 'started', 'read_at', 'limit_reached', 'most_busy', 'processes') === array_keys($figures), 'only the figures are kept, no list of other visitors\' requests');
sspa_174_t(!empty($figures['started']) && $figures['started'] <= $figures['read_at'] && $figures['read_at'] >= time() - 300, 'with when PHP started and when it was read');
sspa_174_t(false === strpos((string) wp_json_encode($capture['environment']), 'request-uri') && false === strpos((string) wp_json_encode($capture['environment']), '"procs"'), 'no address or user of another request is stored');
$label = 'PHP process limit';
sspa_174_t(false !== strpos(SSPA_Profile_Panel::environment_html($capture), $label), 'the Environment box has the row');

$row = static function ($figures) use ($capture) {
    $capture['environment']['php_processes'] = $figures;
    if (null === $figures) { unset($capture['environment']['php_processes']); }
    return preg_match('~PHP process limit</th><td>(.*?)</td>~', SSPA_Profile_Panel::environment_html($capture), $m) ? html_entity_decode($m[1], ENT_QUOTES) : '';
};
$now = time();
$f = static function ($reached, $days, $manager = 'dynamic', $busy = 5, $processes = 5) use ($now) {
    return array('readable' => true, 'manager' => $manager, 'started' => $now - (int) round($days * 86400), 'read_at' => $now, 'limit_reached' => $reached, 'most_busy' => $busy, 'processes' => $processes);
};
update_option('date_format', 'Y/m/d'); update_option('timezone_string', 'Pacific/Kiritimati');
$day = wp_date('Y/m/d', $now - 4 * 86400);
sspa_174_t("Reached at least 14 times since PHP started on $day" === $row($f(14, 4)), 'row: how often and since when, in the site\'s own date format and time zone: ' . $row($f(14, 4)));
sspa_174_t("Reached at least once since PHP started on $day" === $row($f(1, 4)), 'row: once');
sspa_174_t("Not reached since PHP started on $day" === $row($f(0, 4)), 'row: not reached');
sspa_174_t("All 10 processes were busy at the same time at least once since PHP started on $day" === $row($f(0, 4, 'static', 10, 10)), 'row: a fixed number of processes, all busy');
sspa_174_t("At most 7 of 10 processes were busy at the same time since PHP started on $day" === $row($f(0, 4, 'static', 7, 10)), 'row: a fixed number of processes, never all busy');
sspa_174_t("Can't be measured on this server" === $row(array('readable' => false)), 'row: not readable');
sspa_174_t('' === $row(null), 'no row for an analysis made before this version');

// The finding, by the real engine on the real run, with the first page's figures varied.
$store = static function ($id, $figures) use ($wpdb, $captures) {
    $c = $captures[$id];
    if (null === $figures) { unset($c['environment']['php_processes']); } else { $c['environment']['php_processes'] = $figures; }
    $wpdb->update(SSPA_Schema::table('profiles'), array('profile_blob' => gzcompress(wp_json_encode($c), 6)), array('id' => $id));
};
$later = max(array_keys($captures));
$finding = static function ($figures) use ($wpdb, $run_id, $store, $first) {
    $store($first, $figures);
    $wpdb->delete(SSPA_Schema::table('findings'), array('run_id' => $run_id));
    (new SSPA_Analysis_Engine())->analyse($run_id, array());
    return SSPA_Insights::standalone($run_id, 'php_process_limit');
};
$severity = static function ($figures) use ($finding) { $r = $finding($figures); return $r ? $r['severity'] : 'none'; };
$lines = array(
    array($f(2, 1), 'none', 'twice in a day'), array($f(3, 1), 'warn', 'three times in a day'),
    array($f(2, 0.01), 'none', 'twice in the first minutes'), array($f(3, 0.01), 'warn', 'three times in the first minutes, counted as one day'),
    array($f(23, 0.01), 'warn', '23 in the first minutes, counted as one day'),
    array($f(29, 30), 'none', '29 in 30 days'), array($f(30, 30), 'warn', '30 in 30 days'),
    array($f(23, 1), 'warn', '23 in a day'), array($f(24, 1), 'critical', '24 in a day'),
    array($f(0, 4), 'none', 'never'), array($f(0, 4, 'static', 10, 10), 'none', 'a fixed number, all busy: no count, no finding'),
    array($f(200, 2, 'ondemand'), 'critical', '100 a day, processes started on demand'),
);
foreach ($lines as $line) {
    $got = $severity($line[0]);
    sspa_174_t($line[1] === $got, "finding for {$line[2]}: $got");
}
$store($later, $f(200, 1));
sspa_174_t($later !== $first && 'none' === $severity(array('readable' => false)), 'the first page could not read it: no finding, and no figure from another page or an earlier run');
sspa_174_t('none' === $severity($f(0, 4)), 'only the first page counts, so the analysis\'s own load does not');

$rendered = SSPA_Insights::render($finding($f(14, 4)));
sspa_174_t("Your server reached its limit of PHP processes at least 14 times since $day" === $rendered['headline'], 'headline: ' . $rendered['headline']);
foreach (array('new visitors wait before WordPress starts', 'pm.max_children', 'slowest pages first', 'uses memory') as $part) {
    sspa_174_t(false !== strpos($rendered['detail'], $part), "advice says: $part");
}
$tab = static function () { ob_start(); include SSPA_PLUGIN_DIR . 'includes/admin/tabs/overview.php'; return html_entity_decode(ob_get_clean(), ENT_QUOTES); };
$wpdb->update(SSPA_Schema::table('findings'), array('severity' => 'critical'), array('run_id' => $run_id, 'finding_type' => 'php_process_limit'));
$html = $tab();
sspa_174_t(1 === substr_count($html, $rendered['headline']), 'the Overview shows it once, not again among the top findings');
$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE run_id = %d AND finding_type <> 'php_process_limit'", SSPA_Schema::table('findings'), $run_id));
$html = $tab();
sspa_174_t(false !== strpos($html, $rendered['headline']) && false === strpos($html, 'nice site'), 'as the only finding, the Overview does not also say that no problems were found');
$wpdb->delete(SSPA_Schema::table('findings'), array('run_id' => $run_id));
sspa_174_t(false !== strpos($tab(), 'No performance problems found - nice site.'), 'without any finding, it still does');
$finding($f(0, 4));
sspa_174_t(false === strpos($tab(), 'limit of PHP processes'), 'the Overview says nothing when it was not reached');

$finding($f(14, 4));
$method = new ReflectionMethod('SSPA_Community_Exporter', 'add_findings');
if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
$evidence = array();
$method->invokeArgs(null, array(&$evidence, $run_id, 1, wp_generate_uuid4()));
sspa_174_t(false === strpos((string) wp_json_encode($evidence), 'php_process_limit'), 'the finding is not in the community export');
$store($first, $figures); $store($later, $captures[$later]['environment']['php_processes'] ?? null);
$wpdb->delete(SSPA_Schema::table('findings'), array('run_id' => $run_id));
(new SSPA_Analysis_Engine())->analyse($run_id, array());
delete_option('timezone_string'); update_option('date_format', 'F j, Y');
