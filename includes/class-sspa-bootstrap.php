<?php
defined('ABSPATH') || exit;

/** Cheap hook registration. Feature classes load only when WordPress calls their hook. */
class SSPA_Bootstrap {

    /** Our classes whose file was missing or damaged when this request asked for them. */
    private static $unloadable = array();

    public static function autoload($class) {
        if (0 !== strpos($class, 'SSPA_')) {
            return;
        }
        self::$unloadable[$class] = true;
        $slug = 'class-' . strtolower(str_replace('_', '-', $class)) . '.php';
        foreach (array('includes/', 'includes/admin/', 'includes/community/', 'includes/traffic/', 'includes/cli/') as $dir) {
            $file = SSPA_PLUGIN_DIR . $dir . $slug;
            if (is_file($file) && false !== include_once $file) {
                if (class_exists($class, false)) {
                    unset(self::$unloadable[$class]);
                }
                return;
            }
        }
    }

    /** Load the classes register() uses straight away, so that a missing or damaged one stops it before it hooks anything. */
    public static function load() {
        spl_autoload_register(array(__CLASS__, 'autoload'));
        $classes = array('SSPA_Mail', 'SSPA_Auth', 'SSPA_Admin_Bar');
        // SSPA-PRO-START
        if (is_file(SSPA_PLUGIN_DIR . 'includes/class-sspa-watchdog.php')) {
            $classes[] = 'SSPA_Watchdog';
        }
        // SSPA-PRO-END
        if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            $classes[] = 'SSPA_Change_Set';
        }
        if (is_admin()) {
            $classes[] = 'SSPA_Admin_Page';
        }
        foreach ($classes as $class) {
            if (!class_exists($class)) {
                spl_autoload_unregister(array(__CLASS__, 'autoload'));
                throw new RuntimeException('class-' . strtolower(str_replace('_', '-', $class)) . '.php is missing.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed file name of ours; escaped where the notice prints it
            }
        }
    }

    /**
     * A hook callback in a class that loads when the hook runs. The plugin can be replaced between the start
     * of a request and that moment; the callback then sits this request out and says so to an
     * administrator. Any other error is a defect and is not caught.
     */
    public static function late($class, $method) {
        return static function (...$arguments) use ($class, $method) {
            try {
                if (class_exists($class)) {
                    return call_user_func_array(array($class, $method), $arguments);
                }
                self::sit_out('class-' . strtolower(str_replace('_', '-', $class)) . '.php is missing.');
            } catch (Throwable $error) {
                if (!self::is_unloadable($error)) {
                    throw $error;
                }
                self::sit_out($error->getMessage() . ' (' . basename($error->getFile()) . ')');
            }
            return isset($arguments[0]) ? $arguments[0] : null;
        };
    }

    /** Is this error one of our own files being missing or damaged? */
    private static function is_unloadable($error) {
        $ours = str_replace('\\', '/', SSPA_PLUGIN_DIR);
        if ($error instanceof ParseError) {
            return 0 === strpos(str_replace('\\', '/', $error->getFile()), $ours);
        }
        if (preg_match('/^Class ["\'](SSPA_\w+)["\'] not found/i', $error->getMessage(), $match)) {
            return isset(self::$unloadable[$match[1]]);
        }
        return 0 === strpos(str_replace('\\', '/', $error->getMessage()), "Failed opening required '" . $ours);
    }

    private static function sit_out($message) {
        static $told = false;
        error_log('Super Speedy Performance Analysis sat out part of this request: ' . $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only while the plugin's own files are missing.
        if ($told) {
            return;
        }
        $told = true;
        add_action('admin_notices', static function () use ($message) {
            global $pagenow, $plugin_page;
            if (current_user_can('activate_plugins') && (in_array($pagenow, array('index.php', 'plugins.php', 'update-core.php'), true) || 'sspa' === $plugin_page)) {
                /* translators: %s: the file that is missing, or the PHP error. */
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('Super Speedy Performance Analysis could not load one of its files: %s Your site is not affected. If this does not clear within a few minutes, install the plugin again.', 'super-speedy-performance-analysis'), $message)) . '</p></div>';
            }
        }, PHP_INT_MAX);
    }

    private static function runtime_flags() {
        $flags = get_option('sspa_runtime_flags', null);
        if (!is_array($flags)) {
            $flags = array();
            foreach (array('sspa_dropin_hold', 'sspa_oc_hold', 'sspa_share_optin', 'sspa_share_manual_pending') as $key) {
                $flags[$key] = (bool) get_option($key, false);
            }
            update_option('sspa_runtime_flags', $flags, true);
        }
        return $flags;
    }

    public static function update_runtime_flag($option, $old = null, $new = null) {
        if (!in_array($option, array('sspa_dropin_hold', 'sspa_oc_hold', 'sspa_share_optin', 'sspa_share_manual_pending'), true)) { return; }
        // Read the real stored value for all three option lifecycle hooks.
        $flags = self::runtime_flags();
        $flags[$option] = (bool) get_option($option, false);
        update_option('sspa_runtime_flags', $flags, true);
    }

    public static function privacy_policy() {
        if (function_exists('wp_add_privacy_policy_content')) {
            wp_add_privacy_policy_content('Super Speedy Performance Analysis', wpautop(esc_html__('When enabled by an administrator, Traffic recording stores timestamps, pseudonymous keyed visitor, order and path joins, event codes, timings, query counts, aggregate basket/order values and currency in this site’s database. These observations are not anonymous and are never sent to the community service. Recording stops at its configured time and row limits. Administrators can delete collections in the Traffic tab. Community sharing is a separate explicit opt-in for anonymised profiling-run evidence.', 'super-speedy-performance-analysis')));
        }
    }

    public static function enqueue_toolbar() {
        if (is_admin_bar_showing()) {
            SSPA_Adhoc::enqueue();
            SSPA_Browser_Transport::register_script();
        }
    }

    public static function register() {
        add_action('added_option', array(__CLASS__, 'update_runtime_flag'), 10, 2);
        add_action('updated_option', array(__CLASS__, 'update_runtime_flag'), 10, 3);
        add_action('deleted_option', array(__CLASS__, 'update_runtime_flag'));
        $flags = self::runtime_flags();
        SSPA_Mail::register();
        add_action('admin_init', array(__CLASS__, 'privacy_policy'));
        add_action('admin_notices', array('SSPA_Mail', 'notice'));
        add_action('admin_notices', self::late('SSPA_Traffic_Fault', 'notice'));
        add_action('admin_post_sspa_traffic_fault_dismiss', array('SSPA_Traffic_Fault', 'dismiss'));
        add_action('admin_notices', self::late('SSPA_Install', 'upgrade_notice'));
        add_action('admin_notices', self::late('SSPA_Helper_Files', 'restore_notice'));

        if (SSPA_DB_VERSION !== get_option('sspa_db_version') || SSPA_VERSION !== get_option('sspa_behaviour_version')) {
            add_action('admin_init', self::late('SSPA_Install', 'admin_upgrade'));
        }
        add_action('sspa_process_batch_event', self::late('SSPA_Run_Controller', 'process_batch'));
        add_action('sspa_cleanup_event', self::late('SSPA_Run_Controller', 'cleanup'));
        add_action('sspa_submission_worker_event', self::late('SSPA_Community_Worker', 'run'));
        add_action('sspa_traffic_collection_tick', self::late('SSPA_Traffic_Collection', 'scheduled_tick'), 10, 1);

        // Plugin changes happen in wp-admin, WP-Cron automatic updates and WP-CLI. Do
        // not load the change recorder on ordinary visitor requests.
        $is_cli = defined('WP_CLI') && WP_CLI;
        if (is_admin() || wp_doing_cron() || $is_cli) {
            SSPA_Change_Set::register();
            add_action('init', self::late('SSPA_Install', 'schedule_cleanup'), 99);
        }

        if ($flags['sspa_dropin_hold'] || $flags['sspa_oc_hold']) {
            add_action('plugins_loaded', self::late('SSPA_Helper_Files', 'stale_hold_check'), 20);
        }
        if ($flags['sspa_share_optin'] || $flags['sspa_share_manual_pending']) {
            add_action('init', self::late('SSPA_Community_Worker', 'maybe_nudge'));
        }

        $ajax = array(
            'sspa_ajax_profile' => array('SSPA_Ajax_Profile', 'ajax'),
            'sspa_start_run' => array('SSPA_Run_Controller', 'ajax_start_run'),
            'sspa_process_batch' => array('SSPA_Run_Controller', 'ajax_process_batch'),
            'sspa_run_status' => array('SSPA_Run_Controller', 'ajax_run_status'),
            'sspa_cancel_run' => array('SSPA_Run_Controller', 'ajax_cancel_run'),
            'sspa_plugin_detail' => array('SSPA_Run_Controller', 'ajax_plugin_detail'),
            'sspa_attribution' => array('SSPA_Run_Controller', 'ajax_attribution'),
            'sspa_impact_summary' => array('SSPA_Plugins_Table', 'ajax_summary'),
            'sspa_impact_summary_seen' => array('SSPA_Plugins_Table', 'ajax_summary_seen'),
            'sspa_render_tab' => array('SSPA_Run_Controller', 'ajax_render_tab'),
            'sspa_submission_tick' => array('SSPA_Run_Controller', 'ajax_submission_tick'),
            'sspa_prune_blobs' => array('SSPA_Run_Controller', 'ajax_prune_blobs'),
            'sspa_profiler_toggle' => array('SSPA_Run_Controller', 'ajax_profiler_toggle'),
            'sspa_tools_recheck' => array('SSPA_Run_Controller', 'ajax_tools_recheck'),
            // SSPA-PRO-START
            'sspa_dns_check' => array('SSPA_Run_Controller', 'ajax_dns_check'),
            // SSPA-PRO-END
            'sspa_share_optin' => array('SSPA_Run_Controller', 'ajax_share_optin'),
            'sspa_share_prompt_snooze' => array('SSPA_Share_Prompt', 'ajax_snooze'),
            'sspa_share_prompt_never' => array('SSPA_Share_Prompt', 'ajax_never'),
            'sspa_community_figures' => array('SSPA_Community_Figures', 'ajax_load'),
            'sspa_publisher_toggle' => array('SSPA_Run_Controller', 'ajax_publisher_toggle'),
            'sspa_payload_preview' => array('SSPA_Run_Controller', 'ajax_payload_preview'),
            'sspa_submit_now' => array('SSPA_Run_Controller', 'ajax_submit_now'),
            'sspa_community_backfill' => array('SSPA_Run_Controller', 'ajax_community_backfill'),
            'sspa_outbox_action' => array('SSPA_Run_Controller', 'ajax_outbox_action'),
            'sspa_share_run' => array('SSPA_Run_Controller', 'ajax_share_run'),
            'sspa_uninstall_setting' => array('SSPA_Run_Controller', 'ajax_uninstall_setting'),
            'sspa_history_setting' => array('SSPA_History', 'ajax_setting'),
            'sspa_history_compare' => array('SSPA_History', 'ajax_compare'),
            'sspa_history_assertion' => array('SSPA_History', 'ajax_assertion'),
            'sspa_history_export' => array('SSPA_History', 'ajax_export'),
            'sspa_history_series' => array('SSPA_History_Chart', 'ajax_series'),
            'sspa_history_run' => array('SSPA_History_Run_View', 'ajax_run'),
            'sspa_cache_recon_export' => array('SSPA_Cache_Recon', 'ajax_export'),
            'sspa_cache_delivery_prepare' => array('SSPA_Cache_Delivery', 'ajax_prepare'),
            'sspa_cache_delivery_server_probe' => array('SSPA_Cache_Delivery', 'ajax_server_probe'),
            'sspa_cache_delivery_complete' => array('SSPA_Cache_Delivery', 'ajax_complete'),
            'sspa_parameter_check_prepare' => array('SSPA_Parameter_Check', 'ajax_prepare'),
            'sspa_parameter_check_advance' => array('SSPA_Parameter_Check', 'ajax_advance'),
            'sspa_browser_next' => array('SSPA_Browser_Transport', 'ajax_next'),
            'sspa_browser_record' => array('SSPA_Browser_Transport', 'ajax_record'),
            'sspa_checkout_preflight' => array('SSPA_Checkout_Flow', 'ajax_preflight'),
            'sspa_checkout_start' => array('SSPA_Checkout_Flow', 'ajax_start'),
            'sspa_checkout_result' => array('SSPA_Checkout_Flow', 'ajax_result'),
            'sspa_adhoc_start' => array('SSPA_Adhoc', 'ajax_start'),
            'sspa_adhoc_result' => array('SSPA_Adhoc', 'ajax_result'),
            'sspa_admin_save_prepare' => array('SSPA_Admin_Save', 'ajax_prepare'),
            'sspa_admin_save_finish' => array('SSPA_Admin_Save', 'ajax_finish'),
            'sspa_workflow_targets' => array('SSPA_Workflow_Analysis', 'ajax_targets'),
            'sspa_workflow_launch' => array('SSPA_Workflow_Analysis', 'ajax_launch'),
            'sspa_profile_panel' => array('SSPA_Profile_Panel', 'ajax_panel'),
            'sspa_profile_target' => array('SSPA_Profile_Panel', 'ajax_target'),
            'sspa_profile_export' => array('SSPA_Profile_Panel', 'ajax_export'),
            'sspa_impact_plan' => array('SSPA_Profile_Panel', 'ajax_impact_plan'),
            'sspa_analyse_rows' => array('SSPA_Profile_Panel', 'ajax_analyse_rows'),
            'sspa_markdown_export' => array('SSPA_Markdown_Export', 'ajax_export'),
            'sspa_dismiss_offer' => array('SSPA_Offers', 'ajax_dismiss'),
            'sspa_quote_preview' => array('SSPA_Quote_Request', 'ajax_preview'),
            'sspa_quote_send' => array('SSPA_Quote_Request', 'ajax_send'),
            'sspa_traffic_start' => array('SSPA_Traffic_Ajax', 'start'),
            'sspa_traffic_status' => array('SSPA_Traffic_Ajax', 'status'),
            'sspa_traffic_stop' => array('SSPA_Traffic_Ajax', 'stop'),
            'sspa_traffic_observations' => array('SSPA_Traffic_Ajax', 'observations'),
            'sspa_traffic_delete' => array('SSPA_Traffic_Ajax', 'delete'),
        );
        foreach ($ajax as $action => $callback) {
            add_action('wp_ajax_' . $action, $callback);
        }

        if (!empty($GLOBALS['sspa_flags'])) {
            add_action('template_redirect', self::late('SSPA_Probes', 'maybe_handle'), 0);
            if (isset($GLOBALS['sspa_flags']['ck'])) {
                add_action('plugins_loaded', self::late('SSPA_Checkout_Flow', 'maybe_arm_request'), 1);
            }
        }
        // Keeps a checkout test's order out of the sales reports (WooCommerce 10.7 and later). WooCommerce can
        // import orders in any request, so this is always in place; the class loads only during an import.
        add_filter('woocommerce_analytics_is_test_order', self::late('SSPA_Checkout_Flow', 'is_test_order'), 10, 2);
        // Synthetic measurement accounts are refused the credential login path.
        SSPA_Auth::register();

        // The PA menu is registered first (80) so the analysis nodes below can hang off it.
        SSPA_Admin_Bar::register();
        add_action('admin_bar_menu', self::late('SSPA_Adhoc', 'admin_bar_node'), 90);
        add_action('admin_bar_menu', self::late('SSPA_Admin_Save', 'admin_bar_node'), 91);
        add_action('wp_enqueue_scripts', self::late(__CLASS__, 'enqueue_toolbar'));
        add_action('admin_enqueue_scripts', self::late('SSPA_Adhoc', 'enqueue'));
        add_action('admin_enqueue_scripts', self::late('SSPA_Admin_Save', 'enqueue'));
        add_action('admin_enqueue_scripts', self::late('SSPA_Browser_Transport', 'register_script'));

        // SSPA-PRO-START
        // The update watchdog: measures the site after plugin, theme and core updates and emails the
        // administrator when something got slower. Its file is deleted from the wordpress.org build.
        if (is_file(SSPA_PLUGIN_DIR . 'includes/class-sspa-watchdog.php')) {
            SSPA_Watchdog::register();
        }
        // SSPA-PRO-END
    }
}
