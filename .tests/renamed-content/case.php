<?php
// Run by run.sh on its own site. $args[0] is the content folder's name as the report should show it.
//
// Until 0.84.1 a query plan's source was the first frame under a literal "wp-content/". With the folder
// renamed no frame matched, so the plan named the WordPress core file that called wpdb, not the plugin.
$failures = 0;
$check = static function ($ok, $label) use (&$failures) {
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
};
$folder = $args[0];
$check('wp-content' !== basename(WP_CONTENT_DIR) && is_dir(WP_PLUGIN_DIR), 'fixture: the content folder is ' . WP_CONTENT_DIR);

require_once SSPA_PLUGIN_DIR . 'profiler/class-sspa-component-map.php';
$map = new SSPA_Component_Map();
$check($folder . '/plugins/shop/query.php' === $map->display_file(WP_PLUGIN_DIR . '/shop/query.php'), 'a plugin file is shown under the real folder name: ' . $map->display_file(WP_PLUGIN_DIR . '/shop/query.php'));

$frames = $map->display_frames(array(
    array(ABSPATH . WPINC . '/class-wpdb.php', 10, 'wpdb::get_results'),
    array(ABSPATH . WPINC . '/class-wp-query.php', 20, 'WP_Query::get_posts'),
    array(WP_PLUGIN_DIR . '/shop/query.php', 30, 'shop_products'),
), 6);
$check(2 === count($frames) && 'WP_Query::get_posts' === $frames[0]['function'], "wpdb's own frame is left out");

$sql = 'SELECT ID FROM wp_posts WHERE post_type = \'product\'';
$origin = Closure::bind(static function () use ($sql, $frames) {
    return self::plan_origin(array('sql' => $sql), array(array('sql' => $sql, 'context' => array('frames' => $frames, 'hook_path' => 'wp'))));
}, null, 'SSPA_Markdown_Export')();
$check($folder . '/plugins/shop/query.php' === $origin['source_file'] && 30 === $origin['source_line'], "a plan's source is the plugin's file, not core's: " . $origin['source_file']);
exit($failures ? 1 : 0);
