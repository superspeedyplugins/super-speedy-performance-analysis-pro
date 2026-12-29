<?php
// The profiler's two files outside the plugin folder are renewed by the first request after the plugin
// changed, a visitor's included, not only in wp-admin. Over HTTP, with the files 0.84.0 installed.
function sspa_rn($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
wp_set_current_user(1);
$active = SSPA_Run_Controller::active_run_id(); if ($active) SSPA_Run_Controller::cancel($active);
$mu = SSPA_Helper_Files::mu_path();
$db = SSPA_Helper_Files::dropin_path();
$cookies = SSPA_Auth::cookies_for('admin', 1);
$visit = static function ($cookies = array(), $url = '') {
    $r = wp_remote_get($url ?: add_query_arg('nocache', wp_rand(), home_url('/')), array('timeout' => 30, 'cookies' => $cookies));
    clearstatcache();
    wp_cache_flush();
    return is_wp_error($r) ? $r->get_error_message() : wp_remote_retrieve_response_code($r);
};
$old = static function ($template, $version, $secret = null, $dir = null) {
    return str_replace(
        array('%%SSPA_VERSION%%', '%%SSPA_MU_VERSION%%', '%%SSPA_DROPIN_VERSION%%', '%%SSPA_SECRET%%', '%%SSPA_PLUGIN_DIR%%'),
        array('0.84.0', $version, $version, $secret ?: SSPA_Token::secret(), addslashes(trailingslashit($dir ?: SSPA_PLUGIN_DIR))),
        file_get_contents(__DIR__ . '/../fixtures/' . $template)
    );
};
$put = static function ($path, $content) { file_put_contents($path, $content); clearstatcache(); };
$settle = static function () { sleep(3); }; // The web server looks at a changed file again after two seconds.
$leftovers = static function () use ($mu, $db) { return array_merge((array) glob($mu . '.tmp-*'), (array) glob($db . '.tmp-*')); };
$old_mu = $old('sspa-loader-1.0.8.php', '1.0.8');
$old_db = $old('sspa-db-1.0.6.php', '1.0.6');

// 1. An update by ZIP: only visitors come.
$enabled = SSPA_Helper_Files::enable_profiler();
sspa_rn(true === $enabled && SSPA_Helper_Files::health()['mu'], 'set-up: the profiler is on and its files are current');
$new_mu = file_get_contents($mu); $new_db = file_get_contents($db);
$put($mu, $old_mu); $put($db, $old_db); $settle();
sspa_rn('stale' === SSPA_Helper_Files::health()['mu_reason'], 'set-up: the files are the ones 0.84.0 installed');
$code = $visit();
sspa_rn(200 === $code, "the visitor gets the page (got $code)");
sspa_rn(file_get_contents($mu) === $new_mu, "a visitor's request renews the loader");
sspa_rn(file_get_contents($db) === $new_db, 'and db.php');
sspa_rn(array() === $leftovers(), 'and leaves no temporary file');
$settle();
touch($mu, 1000000000); touch($db, 1000000000); clearstatcache();
$visit(); $visit();
sspa_rn(1000000000 === filemtime($mu) && 1000000000 === filemtime($db), 'later requests write nothing');

// 2. Back a version and forward to the same one: this version was already checked in wp-admin.
$visit($cookies, admin_url('index.php'));
sspa_rn('' !== (string) get_option('sspa_profiler_auto_checked'), 'set-up: wp-admin has checked this version');
$put($mu, $old_mu); $put($db, $old_db); $settle();
$visit($cookies, admin_url('index.php'));
sspa_rn(file_get_contents($mu) === $new_mu && file_get_contents($db) === $new_db, 'back a version and forward again: an admin page renews both files');
$put($mu, $old_mu); $settle(); $visit();
sspa_rn(file_get_contents($mu) === $new_mu, 'and so does a visitor');

// 3. A visitor's request never writes over anything but this copy's own old files.
$other = $old('sspa-loader-1.0.8.php', '1.0.8', null, WP_PLUGIN_DIR . '/another-copy');
$put($mu, $other); $settle(); $visit();
sspa_rn(file_get_contents($mu) === $other, "a loader naming another copy's folder is left to wp-admin");
$other = $old('sspa-loader-1.0.8.php', '1.0.8', str_repeat('a', 64));
$put($mu, $other); $settle(); $visit();
sspa_rn(file_get_contents($mu) === $other, "a loader with another site's key is left to wp-admin");
$foreign = "<?php\n/**\n * Plugin Name: SSPA case 177 foreign drop-in\n */\n";
$put($mu, $old_mu); $put($db, $foreign); $settle(); $visit();
sspa_rn(file_get_contents($mu) === $new_mu && file_get_contents($db) === $foreign, "the loader is renewed and another plugin's db.php is untouched");
unlink($db);
$put($mu, $old_mu); $settle(); $visit();
sspa_rn(file_get_contents($mu) === $new_mu && !file_exists($db), 'a db.php that is not there is not added by a visitor');

// A template cut short by an upload is never installed. (This checkout is linked into the site, so the cut copy is a scratch file.)
$cut = '.data/177-cut-loader.php';
wp_mkdir_p(SSPA_PLUGIN_DIR . '.data');
$generate = new ReflectionMethod('SSPA_Helper_Files', 'generate');
if (PHP_VERSION_ID < 80100) { $generate->setAccessible(true); }
$template = file_get_contents(SSPA_PLUGIN_DIR . 'mu/sspa-loader.php');
file_put_contents(SSPA_PLUGIN_DIR . $cut, $template);
$whole = $generate->invoke(null, $cut);
file_put_contents(SSPA_PLUGIN_DIR . $cut, substr($template, 0, 6000));
sspa_rn(is_string($whole) && false === $generate->invoke(null, $cut), 'a loader template cut short is refused');

// 4. Switched off stays off.
SSPA_Helper_Files::disable_profiler(); $settle(); $visit();
sspa_rn(!file_exists($mu) && !file_exists($db), 'after Disable profiler, a visitor installs nothing');
SSPA_Helper_Files::enable_profiler();
