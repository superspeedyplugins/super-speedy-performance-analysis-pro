<?php
defined('ABSPATH') || exit;

/**
 * An error inside the traffic recorder. The visitor's page carries on, the recording stops, and the
 * administrator is told what happened. Loaded only when there is something to report.
 */
class SSPA_Traffic_Fault {

    /** array('message' => string, 'since' => int, 'stopped' => bool). The installed observer writes it too. */
    const OPTION = 'sspa_traffic_fault';
    const REASON = 'recorder_error';
    const DISMISS = 'sspa_traffic_fault_dismiss';

    /** The reasons a recorder leaves when it removes itself, and the stop reason each one gives its collection. */
    public static function recorder_stops() {
        return array(
            'event_limit' => SSPA_Traffic_Codes::STOP_EVENT_LIMIT,
            'database_error' => SSPA_Traffic_Codes::STOP_DATABASE_ERROR,
            self::REASON => 10, // SSPA_Traffic_Codes::STOP_RECORDER_ERROR, which an older copy's class does not have.
        );
    }

    /** Stop the recording because of an error. Never throws: it runs inside visitors' requests. */
    public static function stop($config, $error, $reason = self::REASON) {
        $message = self::describe($error);
        error_log('Super Speedy Performance Analysis stopped its traffic recording: ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- once per recording: the recorder removes itself on the next line.
        try {
            self::retire($config, $reason);
            SSPA_Traffic_Authority::with_short_waits(static function () use ($message) {
                update_option(self::OPTION, array('message' => $message, 'since' => time(), 'stopped' => true), true);
            });
        } catch (Throwable $second) {
            error_log('Super Speedy Performance Analysis could not record why its traffic recording stopped: ' . self::describe($second)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the only place left to report it.
        }
    }

    public static function describe($error) {
        $file = str_replace('\\', '/', $error->getFile());
        return substr(wp_strip_all_tags($error->getMessage()), 0, 300) . ' (' . basename(dirname($file)) . '/' . basename($file) . ':' . $error->getLine() . ')';
    }

    /** Remove the installed observer, leaving the reason beside its configuration. */
    public static function retire($config, $reason) {
        $observer = isset($config['observer_path']) ? $config['observer_path'] : '';
        $stopped = isset($config['stopped_path']) ? $config['stopped_path'] : '';
        if ($observer && $stopped && is_file($observer)) {
            require_once dirname(__DIR__) . '/class-sspa-filesystem.php';
            $marked = SSPA_Filesystem::put_contents($stopped, sanitize_key($reason), 0600);
            $deleted = SSPA_Filesystem::direct()->delete($observer);
            if (!$deleted) {
                // The observer does nothing without its configuration, so this stops it as well.
                SSPA_Filesystem::direct()->delete(dirname($stopped) . '/traffic-config.json');
            }
            if (!$marked || !$deleted) {
                update_option('sspa_traffic_retirement_error', 'Could not retire the traffic observer.', false);
            }
        }
        if ($observer && function_exists('opcache_invalidate')) {
            @opcache_invalidate($observer, true);
        }
    }

    public static function notice() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!current_user_can('manage_options') || !$screen || !(in_array($screen->id, array('dashboard', 'plugins'), true) || preg_match('/(?:^|_page_)sspa$/', $screen->id))) {
            return;
        }
        $fault = get_option(self::OPTION);
        if (is_array($fault) && !empty($fault['stopped']) && isset($fault['message'])) {
            $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS), self::DISMISS);
            /* translators: %s: the error. */
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('Performance Analysis stopped its traffic recording because of an error: %s. Your site is not affected. You can start a new recording on the Traffic tab.', 'super-speedy-performance-analysis'), rtrim($fault['message'], '.')))
                . ' <a href="' . esc_url($dismiss) . '">' . esc_html__('Dismiss', 'super-speedy-performance-analysis') . '</a></p></div>';
        }
        if (SSPA_Traffic_Helper::is_paused()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Performance Analysis has paused the traffic recording because the database tables it writes to are locked, for example by a backup. It tries again every minute and carries on by itself.', 'super-speedy-performance-analysis') . '</p></div>';
        }
    }

    public static function dismiss() {
        check_admin_referer(self::DISMISS);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied.', 'super-speedy-performance-analysis'), 403);
        }
        delete_option(self::OPTION);
        wp_safe_redirect(wp_get_referer() ?: admin_url('plugins.php'));
        exit;
    }
}
