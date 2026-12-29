<?php
/**
 * Test fixture (case 131): makes the shop search query three seconds slower in the database, so search is the slowest
 * problem on any server. The derived table is read once per query, not once per row. Only on the case's own site.
 */
defined('ABSPATH') || exit;
if (!preg_match('/^tests(-|$)/', basename(rtrim(ABSPATH, '/')))) {
    return;
}
add_filter('posts_join', static function ($join, $query) {
    return !is_admin() && $query->is_main_query() && $query->is_search() ? $join . ' CROSS JOIN (SELECT SLEEP(3) AS waited) AS lead_gen_slow' : $join;
}, 10, 2);

// WooCommerce's Action Scheduler starts its queue from whichever wp-admin page comes first in a minute, with a request to the site
// itself that can hold that page for a second. Which page that is, is chance, and the second hides the page's own SQL share.
add_filter('action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX);
