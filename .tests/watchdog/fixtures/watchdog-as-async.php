<?php
/**
 * Plugin Name: SSPA test - Action Scheduler async runner switch (watchdog journeys)
 * Description: Installed by .tests/watchdog/run.sh. While the option sspa_wd_as_async is not "on",
 * WooCommerce's Action Scheduler never dispatches its async queue runner (the non-blocking loopback
 * POST to admin-ajax.php that costs about a second on this box), so the watchdog's before and after
 * measurements cannot catch it at random. Journey 6 sets the option to "on" to measure that call.
 * Its queue still runs from WP-Cron either way.
 */
// phpcs:ignoreFile
if ('on' !== get_option('sspa_wd_as_async', 'off')) {
    add_filter('action_scheduler_allow_async_request_runner', '__return_false', 1000);
}
