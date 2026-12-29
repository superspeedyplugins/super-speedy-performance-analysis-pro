<?php
/**
 * Plugin Name: SSPA test: slow visitor requests until a set time
 * Every front-end and REST request waits 0.9 s until the time in sspa_test_slow_until. Case 175 sets it, and it runs out by itself.
 */
if (PHP_SAPI !== 'cli' && !wp_doing_cron() && !is_admin() && (int) get_option('sspa_test_slow_until') > time()) {
    usleep(900000);
}
