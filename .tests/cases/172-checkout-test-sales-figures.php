<?php
// A checkout test must not change the store's sales reports.
//
// Reproduced on 27 December 2026: with orders kept in the posts table and WooCommerce importing orders into
// Analytics while the test is still running, one test lowered net sales by its own total and added a refund,
// a customer and a product to the reports. WordPress trashes the refund together with its order, and
// WooCommerce then never updates the refund's Analytics row.
//
// Drives a real checkout run in each order storage. An MU fixture runs WooCommerce's own queued imports at the
// end of every request, so they happen between the test's steps, as they do on a store with visitors. The
// figures are read the way the owner sees them: the Analytics REST routes and the older Reports screen.
// Shipping is charged and taxed and a coupon is applied, so the order touches every sales report.
require_once __DIR__ . '/../lib/fleet.php';

if (!function_exists('sspa_172_t')) {
    function sspa_172_t($ok, $label) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; }
    function sspa_172_import() {
        $ids = as_get_scheduled_actions(array('hook' => 'wc-admin_import_orders', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50), 'ids');
        foreach ($ids as $id) { ActionScheduler::runner()->process_action($id, 'case 172'); }
        return count($ids);
    }
    function sspa_172_reports() {
        wp_set_current_user(1);
        WC_Cache_Helper::get_transient_version('woocommerce_reports', true);
        $get = static function ($route) {
            $r = new WP_REST_Request('GET', '/wc-analytics/reports/' . $route);
            $r->set_param('after', gmdate('Y-m-d', time() - DAY_IN_SECONDS) . 'T00:00:00');
            $r->set_param('before', gmdate('Y-m-d', time() + DAY_IN_SECONDS) . 'T23:59:59');
            $r->set_param('interval', 'day');
            $r->set_param('per_page', 100);
            return json_decode(wp_json_encode(rest_do_request($r)->get_data()), true);
        };
        $out = array();
        foreach (array('revenue', 'orders', 'products', 'taxes', 'coupons') as $report) {
            $data = $get($report . '/stats');
            unset($data['totals']['segments']);
            $out[$report] = isset($data['totals']) ? $data['totals'] : $data;
        }
        $out['customers'] = count((array) $get('customers'));
        include_once WC()->plugin_path() . '/includes/admin/reports/class-wc-admin-report.php';
        include_once WC()->plugin_path() . '/includes/admin/reports/class-wc-report-sales-by-date.php';
        $old = new WC_Report_Sales_By_Date();
        $old->calculate_current_range('7day');
        $d = $old->get_report_data();
        $out['older reports'] = array('net' => $d->net_sales, 'total' => $d->total_sales, 'orders' => $d->total_orders, 'refunds' => $d->total_refunds, 'tax' => $d->total_tax, 'shipping' => $d->total_shipping);
        return $out;
    }
}

global $wpdb;
if (!class_exists('WooCommerce')) { sspa_172_t(false, 'WooCommerce is active on the suite site'); return; }

$mode = getenv('SSPA_172_MODE');
if (!$mode) {
    wp_mkdir_p(WPMU_PLUGIN_DIR);
    file_put_contents(WPMU_PLUGIN_DIR . '/sspa-case172-imports.php', <<<'MU'
<?php
// Suite case 172: while the case runs, every web request ends by running WooCommerce's queued Analytics imports.
add_action('shutdown', static function () {
    if (PHP_SAPI === 'cli' || !get_option('sspa_case172_active') || !class_exists('ActionScheduler') || !ActionScheduler::is_initialized()) { return; }
    $ids = as_get_scheduled_actions(array('hook' => 'wc-admin_import_orders', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50), 'ids');
    foreach ($ids as $id) { ActionScheduler::runner()->process_action($id, 'case 172'); }
    if ($ids) { update_option('sspa_case172_imports', 1 + (int) get_option('sspa_case172_imports'), false); }
}, PHP_INT_MAX);
// A store plugin that gives every basket a coupon.
add_action('woocommerce_add_to_cart', static function () {
    if (get_option('sspa_case172_active') && WC()->cart && !WC()->cart->has_discount('sspa-case-172')) { WC()->cart->apply_coupon('sspa-case-172'); }
}, 99);
MU
    );
    // Store settings this case needs. They are put back at the end, because later cases use the same store.
    $names = array('woocommerce_custom_orders_table_enabled', 'woocommerce_custom_orders_table_data_sync_enabled', 'woocommerce_analytics_scheduled_import', 'woocommerce_calc_taxes', 'woocommerce_shipping_tax_class');
    $before = array();
    foreach ($names as $name) { $before[$name] = get_option($name, null); }
    // Written directly: WooCommerce refuses to change the storage while older orders exist in the other one.
    $set = static function ($name, $value) use ($wpdb) {
        if (null === $value) { $wpdb->delete($wpdb->options, array('option_name' => $name)); }
        elseif (null === $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name))) { $wpdb->insert($wpdb->options, array('option_name' => $name, 'option_value' => $value, 'autoload' => 'yes')); }
        else { $wpdb->update($wpdb->options, array('option_value' => $value), array('option_name' => $name)); }
        wp_cache_flush();
    };
    foreach ($wpdb->get_col("SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name = 'SSPA case 172'") as $id) { WC_Tax::_delete_tax_rate($id); }
    $rate = WC_Tax::_insert_tax_rate(array('tax_rate_country' => '', 'tax_rate_state' => '', 'tax_rate' => '20', 'tax_rate_name' => 'SSPA case 172', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 0, 'tax_rate_class' => ''));
    $zone = new WC_Shipping_Zone(0);
    $method = $zone->add_shipping_method('flat_rate');
    update_option('woocommerce_flat_rate_' . $method . '_settings', array('title' => 'SSPA case 172', 'tax_status' => 'taxable', 'cost' => '5'));
    WC_Cache_Helper::get_transient_version('shipping', true);
    if (!wc_get_coupon_id_by_code('sspa-case-172')) {
        $coupon = new WC_Coupon();
        $coupon->set_code('sspa-case-172');
        $coupon->set_discount_type('percent');
        $coupon->set_amount(10);
        $coupon->save();
    }
    $set('woocommerce_calc_taxes', 'yes');
    $set('woocommerce_shipping_tax_class', ''); // The test product is not taxable, and by default shipping follows the products.
    $set('woocommerce_analytics_scheduled_import', 'no');
    update_option('sspa_case172_active', 1);
    foreach (array('posts' => array('no', 'no'), 'hpos' => array('yes', 'no'), 'hpos-sync' => array('yes', 'yes')) as $name => $storage) {
        $set('woocommerce_custom_orders_table_enabled', $storage[0]);
        $set('woocommerce_custom_orders_table_data_sync_enabled', $storage[1]);
        putenv('SSPA_172_MODE=' . $name);
        $r = sspa_fleet_cli(array('eval-file', __FILE__));
        echo is_array($r) ? implode("\n", array_filter(array($r['out'] ?? '', $r['err'] ?? ''))) . "\n" : $r . "\n";
    }
    putenv('SSPA_172_MODE');
    delete_option('sspa_case172_active');
    $zone->delete_shipping_method($method);
    WC_Tax::_delete_tax_rate($rate);
    foreach ($before as $name => $value) { $set($name, $value); }
    return;
}

// --- One order storage, in its own process ---
$real = new WC_Product_Simple();
$real->set_name('SSPA t172 real sale');
$real->set_regular_price('10');
$real->save();
$order = wc_create_order();
$order->add_product($real, 1);
$order->set_billing_email('t172-real@example.invalid');
$order->calculate_totals();
$order->update_status('completed');
sspa_172_import();
$before = sspa_172_reports();
sspa_172_t($before['revenue']['net_revenue'] >= 10, "[$mode] precondition: a real sale is in the reports");

update_option('sspa_case172_imports', 0, false);
$run = SSPA_Run_Controller::start(array('type' => 'checkout', 'user_id' => 1, 'mail_mode' => 'suppress', 'allow_integrations' => true, 'allow_webhooks' => true));
if (is_wp_error($run)) { sspa_172_t(false, "[$mode] checkout test starts: " . $run->get_error_message()); return; }
$deadline = time() + 200;
do {
    SSPA_Run_Controller::process_batch($run);
    $status = SSPA_Run_Controller::status($run);
} while ($status && in_array($status['status'], array('crawling', 'analysing'), true) && time() < $deadline);
$notes = json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT notes FROM ' . SSPA_Schema::table('runs') . ' WHERE id = %d', $run)), true);
sspa_172_t(isset($notes['outcome']) && 'ok' === $notes['outcome'], "[$mode] the checkout test completed: " . (isset($notes['outcome']) ? $notes['outcome'] : wp_json_encode($notes)));
wp_cache_flush();
sspa_172_t((int) get_option('sspa_case172_imports') >= 2, "[$mode] precondition: imports ran between the test's steps (" . (int) get_option('sspa_case172_imports') . ' requests)');
$test_order = wc_get_orders(array('limit' => 1, 'orderby' => 'id', 'order' => 'DESC', 'type' => 'shop_order', 'status' => 'trash'));
$test_order = $test_order ? $test_order[0] : null;
sspa_172_t($test_order && $test_order->get_id() > $order->get_id() && (float) $test_order->get_total_tax() > 0 && (float) $test_order->get_total_discount() > 0, "[$mode] precondition: the test order is in the bin, was taxed and had a coupon: " . ($test_order ? $test_order->get_total() . ' with tax ' . $test_order->get_total_tax() . ', discount ' . $test_order->get_total_discount() : 'none'));
sspa_172_import();
$after = sspa_172_reports();
foreach ($before as $report => $figures) {
    sspa_172_t($figures == $after[$report], "[$mode] $report unchanged by the checkout test" . ($figures == $after[$report] ? '' : ': ' . wp_json_encode($figures) . ' -> ' . wp_json_encode($after[$report])));
}
if ($test_order) {
    $rows = $wpdb->get_results($wpdb->prepare("SELECT order_id, parent_id, status, total_sales, net_total FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d OR parent_id = %d", $test_order->get_id(), $test_order->get_id()), ARRAY_A);
    echo "[$mode] Analytics rows of the test order: " . wp_json_encode($rows) . "\n";
    sspa_172_t(!$rows, "[$mode] Analytics holds no row of the test order or its refund");
    $refunds = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d UNION SELECT id FROM {$wpdb->prefix}wc_orders WHERE parent_order_id = %d", $test_order->get_id(), $test_order->get_id()));
    $ids = implode(',', array_map('intval', array_merge(array($test_order->get_id()), $refunds)));
    sspa_172_t((bool) $refunds, "[$mode] precondition: the test order has a refund");
    foreach (array('product', 'tax', 'coupon') as $lookup) {
        $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_{$lookup}_lookup WHERE order_id IN ($ids)"); // phpcs:ignore -- integers only.
        sspa_172_t(0 === $left, "[$mode] no $lookup figures of the test order are left ($left rows)");
    }
}
