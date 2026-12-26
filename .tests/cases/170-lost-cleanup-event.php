<?php
// A lost sspa_cleanup_event comes back on the next admin or WP-Cron request, never on a visitor's, and the
// cleanup that follows clears a large backlog. 0.77.0 never puts the event back, so the backlog stays.
function sspa_170_check($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
global $wpdb;
$backlog = 60000;
$like = $wpdb->esc_like('sspa_used_') . '%';
$captures = SSPA_Schema::table('captures');

/** Read through the database: the requests below run in other processes. */
$scheduled = static function () {
    wp_cache_flush();
    return wp_next_scheduled('sspa_cleanup_event');
};
$request = static function ($path) {
    $response = wp_remote_get(home_url($path), array('timeout' => 60, 'sslverify' => false));
    return is_wp_error($response) ? $response->get_error_message() : (int) wp_remote_retrieve_response_code($response);
};
$count = static function ($old) use ($wpdb, $like) {
    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) ' . ($old ? '<' : '>=') . ' %d',
        $wpdb->options, $like, time() - HOUR_IN_SECONDS
    ));
};

// Clear on the way in, then plant four months of leftovers and a token used a minute ago.
$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $like));
$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created < %s', $captures, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)));
for ($i = 0; $i < $backlog; $i += 5000) {
    $rows = array();
    for ($j = $i; $j < $i + 5000; $j++) {
        $rows[] = "('sspa_used_" . md5('170-' . $j) . "','" . (time() - 7200 - $j * 170) . "','off')";
    }
    $wpdb->query("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES " . implode(',', $rows)); // phpcs:ignore
}
$wpdb->insert($wpdb->options, array('option_name' => 'sspa_used_170recent', 'option_value' => (string) (time() - 60), 'autoload' => 'off'));
sspa_170_check($backlog === $count(true), 'fixture: ' . $backlog . ' leftover rows over an hour old');

wp_clear_scheduled_hook('sspa_cleanup_event');
sspa_170_check(!$scheduled(), 'fixture: the event is lost');

// Hold WordPress's cron lock, so this visitor does not start a second WP-Cron run. Two overlapping runs that both
// add the event in the same second can lose it again until the next request, which is WordPress's own race.
set_transient('doing_cron', sprintf('%.22F', microtime(true)));
$code = $request('/');
sspa_170_check(200 === $code && !$scheduled(), 'a visitor request does no scheduling work (HTTP ' . $code . ')');

delete_transient('doing_cron');
$code = $request('/wp-cron.php?doing_wp_cron');
// wp-cron.php answers before it loads WordPress, so the work follows the response.
for ($i = 0; $i < 10 && !$scheduled(); $i++) { sleep(1); }
sspa_170_check(200 === $code && (bool) $scheduled(), 'a WP-Cron request puts the event back (HTTP ' . $code . ')');

wp_cache_flush();
wp_clear_scheduled_hook('sspa_cleanup_event');
$code = $request('/wp-admin/admin-post.php');
sspa_170_check((bool) $scheduled(), 'an admin request puts the event back (HTTP ' . $code . ')');
$event = wp_get_scheduled_event('sspa_cleanup_event');
sspa_170_check($event && 'hourly' === $event->schedule && $event->timestamp <= time() + HOUR_IN_SECONDS, 'it is hourly and due within the hour');

// Bring it forward and let WP-Cron run it, as it would an hour later.
if ($event) {
    wp_unschedule_event($event->timestamp, 'sspa_cleanup_event');
    wp_schedule_event(time() - 1, 'hourly', 'sspa_cleanup_event');
}
$started = microtime(true);
delete_transient('doing_cron');
$request('/wp-cron.php?doing_wp_cron');
for ($i = 0; $i < 30 && $count(true) > 0; $i++) { sleep(1); }
echo 'DIAGNOSTIC: cleanup request took ' . round(microtime(true) - $started, 2) . " s\n";
sspa_170_check(0 === $count(true), 'the cleanup clears the whole backlog (left: ' . $count(true) . ')');
sspa_170_check(1 === $count(false), 'a token used within the hour is kept');
$next = $scheduled();
sspa_170_check($next && $next > time(), 'the event stays scheduled for the next hour');
