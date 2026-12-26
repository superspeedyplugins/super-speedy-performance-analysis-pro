<?php
defined('ABSPATH') || exit;

// WordPress locations, defined once under the plugin prefix. Standalone on purpose: the main
// plugin and the MU-armed profiler both require this file, so the profiler never depends on
// the main plugin having loaded. A Fast Ajax/REST trim or a plugin organiser can leave the
// main plugin out of a profiled request; when these lived in the main plugin file, every such
// capture fataled at shutdown on SSPA_CORE_DIR (issue #47, 0.43.14 to 0.49.4).
// With the Pro and wordpress.org editions both installed, the profiler or traffic observer can belong
// to one copy and the plugin to the other, so one request can load two copies of this file.
if (!defined('SSPA_CORE_DIR')) {
    define('SSPA_CONTENT_DIR', WP_CONTENT_DIR);
    define('SSPA_MU_DIR', WPMU_PLUGIN_DIR);
    define('SSPA_PLUGINS_DIR', WP_PLUGIN_DIR);
    define('SSPA_CORE_DIR', ABSPATH);
}

if (!function_exists('sspa_is_own_plugin')) {
    /** Whether a plugin folder is this plugin's: Pro and the free copy have different ones, and an owner can rename it. */
    function sspa_is_own_plugin($folder) {
        return in_array((string) $folder, array('super-speedy-performance-analysis', 'super-speedy-performance-analysis-pro', basename(dirname(__DIR__))), true);
    }
}

// URL tests against the locations WordPress reports, never against literal core paths: the admin,
// the login page and the REST prefix can all be moved or renamed (wp.org review round 3,
// 19 November 2026). Loaded by the main plugin, the profiler and the traffic observer.
// Declared inside a condition, because PHP declares a file's plain functions before running any of it.
// Named differently from 0.78.0 and earlier, whose copies declare sspa_url_path() and the others
// unconditionally: an older copy can then load before or after this one.
if (!function_exists('sspa_location_path')) {
    /** The path of a URL or request URI, always starting with '/'. */
    function sspa_location_path($url) {
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        return '/' . ltrim(is_string($path) ? $path : '', '/');
    }

    /** Whether a URL or request URI is $base's path or below it. */
    function sspa_location_is_under($url, $base) {
        $base = untrailingslashit(sspa_location_path($base));
        $path = sspa_location_path($url);
        return $path === $base || 0 === stripos($path, $base . '/');
    }

    /** Whether a URL is in wp-admin, wherever admin_url() puts it. */
    function sspa_location_is_admin($url) {
        return sspa_location_is_under($url, admin_url('/'));
    }

    /** Whether a URL is the login page, wherever wp_login_url() puts it. */
    function sspa_location_is_login($url) {
        return '' !== (string) $url && untrailingslashit(sspa_location_path($url)) === untrailingslashit(sspa_location_path(wp_login_url()));
    }

    /** Whether a URL is a REST request: under the REST prefix (pretty or index permalinks), or ?rest_route=. */
    function sspa_location_is_rest($url) {
        $url = (string) $url;
        return false !== strpos(trailingslashit(sspa_location_path($url)), '/' . trim(rest_get_url_prefix(), '/') . '/')
            || false !== strpos($url, 'rest_route=');
    }
}
