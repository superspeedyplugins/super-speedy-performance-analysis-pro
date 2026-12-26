<?php
defined('ABSPATH') || exit;

// Loaded by the installed observer, on every request while a recording runs. When one of these files is
// missing or will not parse (the plugin may be half way through being replaced), this returns the
// error for the observer to deal with. Observers installed by 0.79.0 and older ignore what this
// returns and call SSPA_Traffic_Hot_Path::boot(), so they get one that does nothing.
try {
    foreach (array(
        // Each with the last thing it declares: a file cut short can still be valid PHP.
        'includes/locations.php' => 'sspa_location_is_rest',
        'includes/traffic/class-sspa-traffic-authority.php' => 'SSPA_Traffic_Lock_Unsupported',
        'includes/traffic/class-sspa-traffic-codes.php' => 'SSPA_Traffic_Codes',
        'traffic-observer/class-sspa-traffic-hot-path.php' => 'SSPA_Traffic_Hot_Path',
    ) as $sspa_traffic_file => $sspa_traffic_last) {
        if (!is_readable(plugin_dir_path(__DIR__) . $sspa_traffic_file) || false === (include_once plugin_dir_path(__DIR__) . $sspa_traffic_file)
            || !(function_exists($sspa_traffic_last) || class_exists($sspa_traffic_last, false))) {
            throw new RuntimeException($sspa_traffic_file . ' is missing or incomplete.');
        }
    }
    unset($sspa_traffic_file, $sspa_traffic_last);
} catch (Throwable $sspa_traffic_error) {
    if (!class_exists('SSPA_Traffic_Hot_Path', false)) {
        class SSPA_Traffic_Hot_Path {
            public static function boot($config) {
                if (!headers_sent()) {
                    header('X-SSPA-Traffic-Observer: inactive; plugin files missing');
                }
            }
        }
    }
    return $sspa_traffic_error;
}
