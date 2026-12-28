<?php
// An archive whose plan reads its table with no usable index is reported against that table,
// with no PHP warning from the analysis.
//
// Before 0.65.0 the archive profile kept only five fields of the plan (scan, filesort, key,
// est_rows, est_rows_total) and the analysis handed that reduced copy to
// SSPA_Explain::summarise(), which reads 'table' whenever 'scan' is set. Every archive with a
// full-table-scan plan raised "Undefined array key "table"" at class-sspa-explain.php:208, and
// its finding said "no usable index on the table" instead of naming the table. Its 'temporary'
// flag was dropped the same way, so "builds a temporary table" was never reported for an
// archive. Seen on the 1,000,000-product benchmark of 13 November 2026 (the shop archive).
//
// Drives two real ad hoc runs of the WooCommerce shop, with 400 published products, through the
// run controller:
// 1. The shop as it is. Whether the database scans wp_posts or uses its type_status_date index is
//    its own choice (MariaDB scanned, MySQL 8.4 uses the index), so the reported plan is compared
//    with the database's own EXPLAIN of the captured query.
// 2. The shop with every index of wp_posts taken away from its main query (USE INDEX (), added by a
//    test MU plugin for this one address). Every database then has to scan the table, the plan shape
//    of the benchmark, and the finding has to name it.
function sspa_161_t($ok, $label) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
}

global $wpdb;

if (!class_exists('WC_Product_Simple') || !function_exists('wc_get_page_permalink')) {
    sspa_161_t(false, 'WooCommerce is active on the suite site');
    return;
}

// --- Fixture on the way in: exactly 400 published simple products named SSPA t161, kept if already there ---
$ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type = 'product' AND post_status = 'publish' AND post_title LIKE %s", $wpdb->posts, 'SSPA t161 %'));
if (400 !== count($ids)) {
    foreach ($ids as $id) {
        wp_delete_post((int) $id, true);
    }
    for ($i = 1; $i <= 400; $i++) {
        $product = new WC_Product_Simple();
        $product->set_name('SSPA t161 product ' . $i);
        $product->set_regular_price('10');
        $product->set_status('publish');
        $product->save();
    }
}

// Only requests carrying this parameter are touched, so no other case is affected. The plugin also
// writes down the query it saw, so the database can be asked about it without the code under test.
wp_mkdir_p(WPMU_PLUGIN_DIR);
file_put_contents(WPMU_PLUGIN_DIR . '/sspa-case161-no-index.php', <<<'PHP'
<?php
// Suite case 161: records the shop's main query, and with =noindex takes every index of wp_posts away from it.
if (isset($_GET['case161'])) {
    add_filter('posts_join', static function ($join, $query) {
        return 'noindex' === $_GET['case161'] && $query->is_main_query() && $query->is_post_type_archive('product') ? ' USE INDEX () ' . $join : $join;
    }, PHP_INT_MAX, 2);
    add_filter('posts_request', static function ($sql, $query) {
        if ($query->is_main_query() && $query->is_post_type_archive('product')) { file_put_contents(WP_CONTENT_DIR . '/sspa-case161.sql', $sql); }
        return $sql;
    }, PHP_INT_MAX, 2);
}
PHP
);

$sql_file = WP_CONTENT_DIR . '/sspa-case161.sql';
if (is_file($sql_file)) { unlink($sql_file); }

// Every PHP warning raised from PA's EXPLAIN code while a run profiles and analyses.
$warnings = array();
$sspa_161_run = static function ($url) use (&$warnings) {
    set_error_handler(static function ($errno, $errstr, $errfile, $errline) use (&$warnings) {
        if (false !== strpos((string) $errfile, 'class-sspa-explain.php')) {
            $warnings[] = $errstr . ' at ' . basename($errfile) . ':' . $errline;
            return true;
        }
        return false;
    }, E_WARNING | E_NOTICE);
    $run_id = SSPA_Run_Controller::start(array('type' => 'adhoc', 'url' => $url, 'trigger' => 'cli', 'user_id' => 1));
    if (is_wp_error($run_id)) {
        restore_error_handler();
        sspa_161_t(false, 'ad hoc run of ' . $url . ': ' . $run_id->get_error_message());
        return array(0, null);
    }
    $deadline = time() + 240;
    do {
        SSPA_Run_Controller::process_batch($run_id);
        $status = SSPA_Run_Controller::status($run_id);
    } while ($status && in_array($status['status'], array('queued', 'crawling', 'analysing'), true) && time() < $deadline);
    restore_error_handler();
    echo "Run $run_id of $url: " . ($status ? $status['status'] : 'no status') . "\n";
    sspa_161_t($status && 'done' === $status['status'], 'the run finished as done');
    $profile = SSPA_Report::archive_profile($run_id);
    foreach (is_wp_error($profile) ? array() : (array) $profile['archives'] as $e) {
        if (!empty($e['main']) && in_array('product', (array) $e['post_type'], true)) { return array($run_id, $e); }
    }
    return array($run_id, null);
};

// --- 1. The shop as it is: the reported plan is the database's own ---
$url = wc_get_page_permalink('shop');
list($run_id, $entry) = $sspa_161_run(add_query_arg('case161', 'plain', $url));
$sql = is_file($sql_file) ? file_get_contents($sql_file) : '';
$reported = is_array($entry) && !empty($entry['explain']) ? $entry['explain'] : array();
$worst = null;
foreach ('' !== $sql ? (array) $wpdb->get_results('EXPLAIN ' . $sql, ARRAY_A) : array() as $row) {
    if (null === $worst || (int) $row['rows'] > (int) $worst['rows']) { $worst = $row; }
}
echo 'Database plan: ' . wp_json_encode($worst) . "\nReported plan: " . wp_json_encode($reported) . "\n";
sspa_161_t($worst && isset($reported['table']) && $reported['table'] === $worst['table'], 'the shop as it is: the report names the table of the plan\'s largest step');
sspa_161_t($worst && array_key_exists('key', $reported) && (string) $reported['key'] === (string) $worst['key'], 'the shop as it is: the report names the index the database uses, or none');
sspa_161_t($worst && !empty($reported['scan']) === (in_array($worst['type'], array('ALL', 'index'), true) && !$worst['key']), 'the shop as it is: it is reported as a scan only when it is one');

// --- 2. No index to use: the scan is reported against its table ---
list($run_id, $entry) = $sspa_161_run(add_query_arg('case161', 'noindex', $url));
sspa_161_t(false !== strpos((string) file_get_contents($sql_file), 'USE INDEX ()'), 'precondition: the shop query has no index of ' . $wpdb->posts . ' to use');
sspa_161_t(!$warnings, 'no PHP warning from class-sspa-explain.php during profiling and analysis: ' . ($warnings ? implode(' | ', array_unique($warnings)) : 'none'));

// The archive profile names the table its worst step reads.
sspa_161_t(is_array($entry) && !empty($entry['explain']['scan']), 'the archive profile has the shop main query with a scan plan');
sspa_161_t(is_array($entry) && isset($entry['explain']['table']) && $entry['explain']['table'] === $wpdb->posts, 'its plan names the table scanned (' . $wpdb->posts . '): ' . (is_array($entry) ? wp_json_encode($entry['explain']) : 'none'));
sspa_161_t(is_array($entry) && array_key_exists('temporary', (array) $entry['explain']), 'its plan carries the temporary-table flag');

// The finding the user reads names that table.
$findings = $wpdb->get_results($wpdb->prepare('SELECT evidence FROM %i WHERE run_id = %d AND finding_type = %s', SSPA_Schema::table('findings'), $run_id, 'archive_query_unindexed'), ARRAY_A);
$note = null;
foreach ($findings as $f) {
    $evidence = json_decode($f['evidence'], true);
    if (is_array($evidence) && in_array('scan', (array) $evidence['reasons'], true)) { $note = (string) $evidence['plan_note']; break; }
}
sspa_161_t(null !== $note, 'an archive_query_unindexed finding was raised for the scan: ' . count($findings) . ' finding(s)');
sspa_161_t(null !== $note && false !== strpos($note, 'no usable index on ' . $wpdb->posts . ' '), 'its query plan note names ' . $wpdb->posts . ': ' . var_export($note, true));
echo "Site: $url\n";
