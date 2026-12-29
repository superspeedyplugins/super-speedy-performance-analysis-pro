<?php
// Plugin Impact Analysis measures pages without one plugin, and with another theme. The site's addresses, its
// .htaccess and WooCommerce's queued permalink update stay as the whole site has them. Over real HTTP, through the
// crawler's own jobs. Two fixture plugins and a plain theme are rewritten on the way in and left in place.
function sspa_176_t($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ": $label\n"; }

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (!class_exists('WooCommerce')) { echo "FAIL: WooCommerce is active\n"; return; }
$fixtures = array(
    'sspa-addresses' => <<<'G'
<?php
/* Plugin Name: SSPA Addresses (test fixture) */
add_action('init', function () {
    register_post_type('sspa_event', array('public' => true, 'has_archive' => 'sspa-events', 'rewrite' => array('slug' => 'sspa-event')));
    $GLOBALS['wp_rewrite']->add_external_rule('sspa-external$', 'wp-content/sspa-external.php');
});
add_action('after_setup_theme', function () { if (get_option('sspa_176_declares')) { add_theme_support('woocommerce'); } });
G
    , 'sspa-flusher' => <<<'G'
<?php
/* Plugin Name: SSPA Flusher (test fixture) */
add_action('init', function () {
    if (!get_option('sspa_176_flush')) { return; }
    register_post_type('sspa_late', array('public' => true, 'has_archive' => 'sspa-late'));
    if (isset($_GET['sspa_176_flush']) || ('without' === get_option('sspa_176_flush') && !post_type_exists('sspa_event'))) { require_once ABSPATH . 'wp-admin/includes/misc.php'; require_once ABSPATH . 'wp-admin/includes/file.php'; flush_rewrite_rules(); }
}, 20);
// WordPress writes .htaccess only on a server with mod_rewrite.
add_filter('got_rewrite', '__return_true');
G
);
$files = array();
foreach ($fixtures as $slug => $code) {
    wp_mkdir_p(WP_PLUGIN_DIR . '/' . $slug);
    file_put_contents(WP_PLUGIN_DIR . "/$slug/$slug.php", $code);
    $files[$slug] = "$slug/$slug.php";
}
$plain = get_theme_root() . '/sspa-plain';
wp_mkdir_p($plain);
file_put_contents("$plain/style.css", "/*\nTheme Name: SSPA Plain\n*/\n");
file_put_contents("$plain/index.php", "<?php wp_head(); echo 'plain'; wp_footer();\n");
wp_clean_plugins_cache(false);
wp_clean_themes_cache(false);
$theme = get_option('stylesheet');
activate_plugins(array_values($files), '', false, true);
switch_theme('sspa-plain');
SSPA_Helper_Files::ensure_installed(true);
sleep(3); // opcache

// The requests under test run in other processes, so read and write the database itself.
$stored = static function ($name) use ($wpdb) { return (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name)); };
$set = static function ($name, $value) { wp_cache_flush(); update_option($name, $value); wp_cache_flush(); };
$get = static function ($path) { $r = wp_remote_get(home_url($path), array('redirection' => 0, 'timeout' => 60)); return is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_response_code($r); };
$measure = static function ($payload, $path = '/') {
    $job = array('page_key' => 'permalinks', 'url' => home_url($path), 'variant' => 'anon', 'samples' => 1, 'skip_warmup' => true);
    if ($payload) {
        $job['ps'] = md5(wp_json_encode($payload));
        update_option('sspa_isolation_' . $job['ps'], $payload, false);
    }
    $result = (new SSPA_Crawler())->profile_job($job, 0);
    return empty($result['blocked_by']) && 200 === (int) ($result['samples'][0]['code'] ?? 0);
};
$healthy = static function () use ($set, $get, $stored) {
    $set('woocommerce_queue_flush_rewrite_rules', 'no');
    $set('rewrite_rules', '');
    $get('/?full=1'); $get('/?full=2');
    if (200 !== $get('/sspa-events/') || 'no' !== $stored('woocommerce_queue_flush_rewrite_rules')) { echo "FAIL: set-up: the site starts healthy\n"; }
};
$without = array('plugins' => array($files['sspa-addresses']), 'theme' => null);
$swapped = array('plugins' => array(), 'theme' => $theme);
delete_option('sspa_176_flush');
delete_option('sspa_176_declares');

foreach (array('without one plugin' => $without, 'with another theme' => $swapped, 'with everything' => null) as $how => $payload) {
    $healthy();
    $set('rewrite_rules', '');
    sspa_176_t($measure($payload), "a page is measured $how");
    sspa_176_t(200 === ($code = $get('/sspa-events/')), "measured $how: every plugin's pages open afterwards (got $code)");
    sspa_176_t(false !== strpos($stored('rewrite_rules'), 'sspa-events'), "measured $how: the complete addresses are saved");
}

foreach (array('without one plugin' => $without, 'with another theme' => $swapped) as $how => $payload) {
    $healthy();
    $set('woocommerce_queue_flush_rewrite_rules', 'yes');
    sspa_176_t($measure($payload), "a page is measured $how while WooCommerce has a permalink update queued");
    sspa_176_t('yes' === ($q = $stored('woocommerce_queue_flush_rewrite_rules')), "measured $how: WooCommerce's update is still queued (got $q)");
    sspa_176_t(200 === ($code = $get('/sspa-events/')), "measured $how: every plugin's pages still open (got $code)");
    $get('/?full=3');
    sspa_176_t('no' === $stored('woocommerce_queue_flush_rewrite_rules'), "measured $how: an ordinary page then does the update");
}

// A plugin that is loaded refreshes the addresses during the measured page, for a new page of its own.
$healthy();
$set('sspa_176_flush', 1);
$htaccess = ABSPATH . '.htaccess';
file_put_contents($htaccess, "# BEGIN WordPress\nRewriteRule ^sspa-external$ /wp-content/sspa-external.php [QSA,L]\n# END WordPress\n");
sspa_176_t($measure($without, '/?sspa_176_flush=1'), 'a page is measured on which a plugin refreshes the addresses');
sspa_176_t(200 === ($code = $get('/sspa-events/')), "the other plugin's pages still open (got $code)");
sspa_176_t(200 === ($code = $get('/sspa-late/')), "the refreshing plugin's new page opens too (got $code)");
sspa_176_t(false !== strpos((string) file_get_contents($htaccess), 'sspa-external'), 'and .htaccess keeps every line');
$set('sspa_176_flush', 0);

// A whole Plugin Impact Analysis of Home, from start to finish: every plugin that can be left out, then the theme.
// The flushing plugin refreshes the addresses on each page that lacks the other one.
$finish = static function ($args) {
    $id = SSPA_Run_Controller::start($args + array('page_keys' => array('home'), 'user_id' => 1));
    if (is_wp_error($id)) { return array(0, $id->get_error_message()); }
    $deadline = time() + 900;
    do { SSPA_Run_Controller::process_batch($id); $s = SSPA_Run_Controller::status($id); } while ($s && in_array($s['status'], array('queued', 'crawling', 'analysing'), true) && time() < $deadline);
    return array($id, $s ? $s['status'] : 'gone');
};
$healthy();
file_put_contents($htaccess, "# BEGIN WordPress\nRewriteRule ^sspa-external$ /wp-content/sspa-external.php [QSA,L]\n# END WordPress\n");
$site = static function () use ($stored, $htaccess) {
    return array('plugin list' => $stored('active_plugins'), 'theme' => $stored('stylesheet') . '/' . $stored('template'), 'permalink structure' => $stored('permalink_structure'), 'saved addresses' => $stored('rewrite_rules'), '.htaccess' => (string) file_get_contents($htaccess));
};
list(, $status) = $finish(array('type' => 'spot'));
sspa_176_t('done' === $status, "a normal analysis of Home finishes ($status)");
$set('sspa_176_flush', 'without');
$set('rewrite_rules', '');
$get('/?full=5');
$before = $site();
list($run, $status) = $finish(array('type' => 'deep', 'cache_modes' => false));
sspa_176_t('done' === $status, "a whole Plugin Impact Analysis finishes ($status)");
$measured = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT plugin FROM %i WHERE test_run_id = %d', SSPA_Schema::table('plugin_impacts'), $run));
sspa_176_t(in_array('sspa-addresses', $measured, true) && in_array('sspa-plain', $measured, true), 'it measured Home without the plugin and with another theme (' . implode(', ', $measured) . ')');
$get('/?full=6');
foreach ($site() as $what => $value) { sspa_176_t('' !== $value && $before[$what] === $value, "after it, unchanged: $what"); }
sspa_176_t(200 === ($code = $get('/sspa-events/')), "and every plugin's pages open (got $code)");
$set('sspa_176_flush', 0);

// What WooCommerce recorded about the store's theme.
$set('sspa_176_declares', 1);
$healthy();
sspa_176_t('yes' === $stored('current_theme_supports_woocommerce'), 'set-up: the theme is recorded as supporting WooCommerce');
sspa_176_t($measure($without), 'a page is measured without the plugin that declares it');
sspa_176_t('yes' === ($v = $stored('current_theme_supports_woocommerce')), "the record is unchanged (got $v)");
$set('sspa_176_declares', 0);

switch_theme($theme);
deactivate_plugins(array_values($files), true);
$set('rewrite_rules', '');
$get('/?full=4');
