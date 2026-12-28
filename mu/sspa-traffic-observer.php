<?php
// Super Speedy Performance Analysis experimental traffic observer.
// Fixed loader: collection configuration is data, never executable PHP.
defined('ABSPATH') || exit;

(static function () {
    $uploads = wp_upload_dir(null, false);
    $config_path = $uploads['basedir'] . '/super-speedy-performance-analysis/traffic-config.json';
    if (!is_readable($config_path)) {
        return;
    }
    $folder = '%%SSPA_PLUGIN_DIR%%';
    $fault_option = 'sspa_traffic_fault';
    // Autoloaded options only, so that a site without a fault pays no query for asking.
    $noted = static function () use ($fault_option) {
        $options = wp_load_alloptions();
        $fault = isset($options[$fault_option]) ? maybe_unserialize($options[$fault_option]) : null;
        return is_array($fault) && isset($fault['since']) ? $fault : null;
    };
    try {
        $load = static function ($file) use ($folder) {
            $result = is_readable($folder . $file) ? include_once $folder . $file : false;
            if (false === $result) {
                throw new RuntimeException($file . ' is missing.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed file name of ours; escaped where the notice prints it
            }
            if ($result instanceof Throwable) {
                throw $result;
            }
        };
        $load('includes/class-sspa-filesystem.php');
        $config = json_decode(SSPA_Filesystem::get_contents($config_path), true);
        if (!is_array($config) || !isset($config['outcomes_until']) || time() > (int) $config['outcomes_until']) {
            return;
        }
        $config['observer_path'] = __FILE__;
        $config['stopped_path'] = dirname($config_path) . '/sspa-traffic-observer.stopped';
        $load('includes/traffic/class-sspa-traffic-authority.php');
        $load('traffic-observer/bootstrap.php');
        $fault = $noted();
        if ($fault && empty($fault['stopped'])) {
            delete_option($fault_option); // The files load again.
        }
        SSPA_Traffic_Hot_Path::boot($config);
    } catch (Throwable $error) {
        // This file runs before every page, wp-admin and the login included, so whatever is wrong with the
        // plugin's files must not leave here. They are missing for a moment while the plugin is
        // being replaced, so sit this request out, and stop recording if it goes on for five minutes.
        if (!headers_sent()) {
            header('X-SSPA-Traffic-Observer: inactive; plugin files missing');
        }
        $message = $error->getMessage() . ($error instanceof ParseError ? ' (' . basename($error->getFile()) . ' is damaged).' : '');
        $fault = $noted();
        if (!$fault || !empty($fault['stopped'])) {
            $fault = array('message' => $message, 'since' => time(), 'stopped' => false);
            update_option($fault_option, $fault, true);
        } elseif (time() - (int) $fault['since'] > 300) {
            $fault = array('message' => $message, 'since' => (int) $fault['since'], 'stopped' => true);
            update_option($fault_option, $fault, true);
            wp_delete_file(__FILE__);
            if (is_file(__FILE__)) {
                wp_delete_file($config_path); // Without it this file does nothing.
            }
        }
        // The plugin itself may be unable to say so.
        add_action('admin_notices', static function () use ($message) {
            global $pagenow, $plugin_page;
            if (current_user_can('manage_options') && (in_array($pagenow, array('index.php', 'plugins.php', 'update-core.php'), true) || 'sspa' === $plugin_page)) {
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf('Super Speedy Performance Analysis is not recording traffic because one of its files could not be loaded: %s Your site is not affected. If this does not clear within a few minutes, install the plugin again.', $message)) . '</p></div>';
            }
        });
    }
})();
