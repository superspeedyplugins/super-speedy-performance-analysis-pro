<?php
/**
 * Plugin Name: SSPA test - slow Markdown export
 * Description: Test-only environment condition for .tests/browser/copy-markdown.e2e.cjs.
 *
 * A customer's large page capture took longer than the browser's five-second user-activation
 * window to export, and Copy Markdown then failed. This reproduces that duration without
 * changing what is exported: with option sspa_test_slow_markdown_export = "delay" it sleeps
 * before the REAL sspa_markdown_export handler runs, and the real handler answers. With
 * "fatal" it raises a PHP fatal error before the handler, so the browser sees the HTTP 500 a
 * crashing server gives. The fatal is a compile error (a function declared twice), not a thrown
 * Error: a theme or plugin exception handler (Neve's ThemeIsle SDK crash reporter) swallows an
 * uncaught Error and the answer becomes an empty 200, so the result would depend on the theme
 * (Release desk, 0.74.0 second run). No handler can catch a compile error; WordPress's own fatal
 * error handler answers it with HTTP 500 whatever the theme. Any other value (or none) does
 * nothing. Never shipped: .tests is stripped from every build.
 */
defined('ABSPATH') || exit;

add_action('wp_ajax_sspa_markdown_export', function () {
    $mode = (string) get_option('sspa_test_slow_markdown_export', '');
    if ('delay' === $mode) {
        sleep(max(1, (int) get_option('sspa_test_slow_markdown_export_seconds', 7)));
    } elseif ('fatal' === $mode) {
        eval('function sspa_test_simulated_fatal() {} function sspa_test_simulated_fatal() {}');
    }
}, 0);
