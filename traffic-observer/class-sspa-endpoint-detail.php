<?php
defined('ABSPATH') || exit;
/** Explicit, bounded diagnostic sampler. Only named actions are wrapped; filters are untouched. */
class SSPA_Endpoint_Detail {
    /** Timed callbacks on the start-up actions, all plugins together and any one plugin. */
    const TIMED_TOTAL = 1000;
    const TIMED_PER_PLUGIN = 300;
    /** Always timed for every plugin, even once TIMED_TOTAL is reached. */
    const TIMED_RESERVED = 10;
    /** Timed callbacks on the endpoint's own action. Separate, so start-up cannot use them up. */
    const TIMED_ENDPOINT = 100;
    /** Listed registrations at each checkpoint, shared between the plugins. Every one is counted. */
    const LISTED_PER_CHECKPOINT = 500;
    private $plugins = array();
    private $roots = array();
    private $owners = array();
    private $timed = array('startup' => 0, 'endpoint' => 0);
    private $timed_by_plugin = array();
    private $left_out = array();
    private $own_actions = array();
    private $wrapped = array();
    private $originals = array();
    private $last;
    private $overhead = 0;
    private $http = array();
    private $actions;
    public function __construct($action = '') {
        $this->last = microtime(true);
        foreach (wp_get_active_and_valid_plugins() as $plugin) {
            $file = realpath($plugin);
            $plugin = plugin_basename($plugin);
            if ($file) { $this->roots[$plugin] = dirname($plugin) === '.' ? wp_normalize_path($file) : wp_normalize_path(dirname($file)) . '/'; }
        }
        $this->actions = array('plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded', 'admin_init', 'rest_api_init');
        if ($action) { $this->own_actions[] = $action; if (strpos($action, 'wp_ajax_') === 0) { $this->own_actions[] = 'wp_ajax_nopriv_' . substr($action, 8); } }
        $this->actions = array_merge($this->actions, $this->own_actions);
        add_action('muplugins_loaded', SSPA_Traffic_Hot_Path::guard(function () { $this->last = microtime(true); }), PHP_INT_MAX);
        add_action('plugin_loaded', SSPA_Traffic_Hot_Path::guard(array($this, 'included')), PHP_INT_MIN);
        add_action('all', SSPA_Traffic_Hot_Path::guard(array($this, 'dispatch')), PHP_INT_MIN, 1);
        foreach (array('plugins_loaded', 'wp_loaded') as $checkpoint) {
            add_action($checkpoint, SSPA_Traffic_Hot_Path::guard(function () use ($checkpoint) { $this->snapshot($checkpoint); }), PHP_INT_MAX);
        }
        add_filter('query', SSPA_Traffic_Hot_Path::guard(function ($sql) { $this->io('sql_count'); return $sql; }), PHP_INT_MIN);
        add_filter('pre_http_request', SSPA_Traffic_Hot_Path::guard(function ($pre, $args, $url) {
            $plugin = $this->caller();
            if ($plugin) { $this->plugins[$plugin]['io']['http_count']++; $this->http[hash('sha256', $url)][] = array($plugin, microtime(true)); }
            return $pre;
        }), PHP_INT_MIN, 3);
        add_action('http_api_debug', SSPA_Traffic_Hot_Path::guard(function ($response, $context, $class, $args, $url) {
            $key = hash('sha256', $url);
            if (!empty($this->http[$key])) { $start = array_pop($this->http[$key]); $this->plugins[$start[0]]['io']['http_timed_count']++; $this->plugins[$start[0]]['io']['http_ms'] += (microtime(true) - $start[1]) * 1000; }
        }), PHP_INT_MAX, 5);
        add_filter('wp_mail', SSPA_Traffic_Hot_Path::guard(function ($args) { $this->io('mail_count'); return $args; }), PHP_INT_MIN);
    }
    public function included($file) {
        $start = microtime(true); $plugin = plugin_basename($file);
        $this->ensure($plugin);
        $this->plugins[$plugin]['include_ms'] += ($start - $this->last) * 1000;
        $this->roots[$plugin] = dirname($plugin) === '.' ? wp_normalize_path(realpath($file)) : wp_normalize_path(realpath(dirname($file))) . '/';
        $this->last = microtime(true); $this->overhead += ($this->last - $start) * 1000000;
    }
    private function ensure($plugin) {
        if (!isset($this->plugins[$plugin])) { $this->plugins[$plugin] = array('plugin' => $plugin, 'samples' => 1, 'include_ms' => 0,
            'registered_hooks' => array(), 'registered_counts' => array(), 'executed_hooks' => array(), 'io' => array('sql_count' => 0, 'http_count' => 0, 'http_timed_count' => 0, 'http_ms' => 0, 'mail_count' => 0)); }
    }
    /** The plugin a file belongs to. Remembered per file: a store has thousands of callbacks in far fewer files. */
    private function owner($file) {
        if (isset($this->owners[$file])) { return $this->owners[$file]; }
        $plugin = $this->find_owner($file);
        // Before plugins_loaded a plugin can still be added, so "no plugin" is not final yet.
        if ('' !== $plugin || did_action('plugins_loaded')) { $this->owners[$file] = $plugin; }
        return $plugin;
    }
    private function find_owner($file) {
        $file = wp_normalize_path($file);
        foreach ($this->roots as $plugin => $root) { if ($file === $root || (substr($root, -1) === '/' && strpos($file, $root) === 0)) { return $plugin; } }
        foreach (wp_get_active_and_valid_plugins() as $active_file) {
            $plugin = plugin_basename($active_file);
            $root = wp_normalize_path(dirname($active_file)) . '/';
            if ($file === wp_normalize_path($active_file) || (dirname($plugin) !== '.' && strpos($file, $root) === 0)) { $this->ensure($plugin); return $plugin; }
        }
        return '';
    }
    private function reflection($callback) {
        try {
            if (is_array($callback)) { return new ReflectionMethod($callback[0], $callback[1]); }
            if (is_string($callback) && strpos($callback, '::') !== false) { $parts = explode('::', $callback, 2); return new ReflectionMethod($parts[0], $parts[1]); }
            if (is_object($callback) && !($callback instanceof Closure)) { return new ReflectionMethod($callback, '__invoke'); }
            return new ReflectionFunction($callback);
        } catch (ReflectionException $e) { return null; }
    }
    public function dispatch($hook) {
        if (!in_array($hook, $this->actions, true)) { return; }
        $start = microtime(true); global $wp_filter;
        $pool = in_array($hook, $this->own_actions, true) ? 'endpoint' : 'startup';
        if (empty($wp_filter[$hook]) || !($wp_filter[$hook] instanceof WP_Hook)) { return; }
        foreach ($wp_filter[$hook]->callbacks as $priority => &$entries) {
            foreach ($entries as $id => &$entry) {
                $key = $hook . ':' . $priority . ':' . $id;
                if (isset($this->wrapped[$key]) && $entry['function'] === $this->wrapped[$key]) { continue; }
                $callback = $entry['function']; $ref = $this->reflection($callback);
                if (!$ref || !$ref->getFileName()) { continue; }
                $plugin = $this->owner($ref->getFileName()); if ($plugin) { $this->ensure($plugin); }
                if (!$plugin || sspa_is_own_plugin(dirname($plugin))) { continue; }
                // A variadic wrapper cannot promise PHP reference semantics for these callbacks.
                $references = $ref->returnsReference();
                foreach ($ref->getParameters() as $parameter) { $references = $references || $parameter->isPassedByReference(); }
                if ($references) { $this->left_out[$plugin]['reference_callbacks'][$key] = true; continue; }
                if (!$this->may_time($plugin, $pool)) { $this->left_out[$plugin]['endpoint' === $pool ? 'endpoint_callbacks' : 'timed_callbacks'][$key] = true; continue; }
                $this->timed[$pool]++;
                if ('startup' === $pool) { $this->timed_by_plugin[$plugin] = ($this->timed_by_plugin[$plugin] ?? 0) + 1; }
                $wrapper = function (...$args) use ($callback, $plugin, $hook) {
                    $start = microtime(true);
                    if (!isset($this->plugins[$plugin]['executed_hooks'][$hook])) { $this->plugins[$plugin]['executed_hooks'][$hook] = array('hook' => $hook, 'count' => 0, 'inclusive_ms' => 0); }
                    $this->plugins[$plugin]['executed_hooks'][$hook]['count']++;
                    try { return call_user_func_array($callback, $args); }
                    finally { $this->plugins[$plugin]['executed_hooks'][$hook]['inclusive_ms'] += (microtime(true) - $start) * 1000; }
                };
                $this->originals[$key] = $callback; $this->wrapped[$key] = $wrapper; $entry['function'] = $wrapper;
            }
            unset($entry);
        }
        unset($entries);
        $this->overhead += (microtime(true) - $start) * 1000000;
    }
    /** One large plugin must not leave another without room, and start-up must not leave the endpoint without any. */
    private function may_time($plugin, $pool) {
        if ('endpoint' === $pool) { return $this->timed['endpoint'] < self::TIMED_ENDPOINT; }
        $own = $this->timed_by_plugin[$plugin] ?? 0;
        return $own < self::TIMED_RESERVED || ($own < self::TIMED_PER_PLUGIN && $this->timed['startup'] < self::TIMED_TOTAL);
    }
    public function snapshot($checkpoint) {
        $start = microtime(true); global $wp_filter;
        $counts = array(); $listed = array();
        foreach ($wp_filter as $hook => $object) {
            if (!($object instanceof WP_Hook)) { continue; }
            foreach ($object->callbacks as $priority => $entries) {
                foreach ($entries as $id => $entry) {
                    $original = $this->originals[$hook . ':' . $priority . ':' . $id] ?? $entry['function'];
                    $ref = $this->reflection($original);
                    if (!$ref || !$ref->getFileName()) { continue; }
                    $plugin = $this->owner($ref->getFileName()); if ($plugin) { $this->ensure($plugin); }
                    if (!$plugin || sspa_is_own_plugin(dirname($plugin))) { continue; }
                    $counts[$plugin] = ($counts[$plugin] ?? 0) + 1;
                    if ($counts[$plugin] <= self::LISTED_PER_CHECKPOINT) { $listed[$plugin][] = array('hook' => substr($hook, 0, 160), 'priority' => (int) $priority, 'accepted_args' => (int) $entry['accepted_args'], 'checkpoint' => $checkpoint); }
                }
            }
        }
        // Smallest first: what a small plugin does not need goes to the larger ones.
        asort($counts);
        $room = self::LISTED_PER_CHECKPOINT; $waiting = count($counts);
        foreach ($counts as $plugin => $count) {
            $kept = array_slice($listed[$plugin], 0, (int) floor($room / $waiting));
            $room -= count($kept); $waiting--;
            $this->plugins[$plugin]['registered_hooks'] = array_merge($this->plugins[$plugin]['registered_hooks'], $kept);
            $this->plugins[$plugin]['registered_counts'][$checkpoint] = $count;
            if ($count > count($kept)) { $this->left_out[$plugin]['listed_registrations'][$checkpoint] = $count - count($kept); }
        }
        $this->overhead += (microtime(true) - $start) * 1000000;
    }
    private function caller() {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The explicitly enabled detail sampler uses at most 32 argument-free frames to attribute I/O to a plugin, not to log debug output.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
            if (empty($frame['file']) || strpos(wp_normalize_path($frame['file']), wp_normalize_path(__DIR__)) === 0) { continue; }
            $plugin = $this->owner($frame['file']); if ($plugin) { $this->ensure($plugin); } if ($plugin) { return $plugin; }
        }
        return '';
    }
    private function io($field) { $plugin = $this->caller(); if ($plugin) { $this->plugins[$plugin]['io'][$field]++; } }
    public function result() {
        $maximum = array('timed_callbacks' => self::TIMED_TOTAL, 'endpoint_callbacks' => self::TIMED_ENDPOINT, 'listed_registrations' => self::LISTED_PER_CHECKPOINT, 'reference_callbacks' => null);
        foreach ($this->plugins as $name => &$plugin) {
            $plugin['executed_hooks'] = array_values($plugin['executed_hooks']);
            $plugin['limits_reached'] = array();
            foreach ($this->left_out[$name] ?? array() as $limit => $omitted) {
                $plugin['limits_reached'][] = array('limit' => $limit, 'maximum' => 'timed_callbacks' === $limit && $this->timed_by_plugin[$name] >= self::TIMED_PER_PLUGIN ? self::TIMED_PER_PLUGIN : $maximum[$limit], 'omitted' => 'listed_registrations' === $limit ? array_sum($omitted) : count($omitted));
            }
            $plugin['coverage'] = $plugin['limits_reached'] ? 'partial' : 'measured';
        } unset($plugin);
        return array('schema' => 'sspa/endpoint-activity@1', 'plugins' => array_values($this->plugins), 'coverage' => $this->left_out ? 'partial' : 'measured', 'truncated' => (bool) $this->left_out,
            'observer_preparation_us' => round($this->overhead), 'covered_actions' => $this->actions,
            'gaps' => array('Only named action callbacks present before dispatch are timed; callbacks added during dispatch may be missed.', 'Filters and REST direct permission/handler callbacks are not wrapped.', 'Callbacks that exit the request have execution counts but incomplete timing.', 'Registration checkpoints omit callbacks removed between checkpoints.', 'SQL counts are attempts; SQL timing unavailable. Mail counts are construction attempts, not delivery. HTTP timing covers only http_timed_count completed transports.', 'Include deltas include core overhead; inclusive callback times overlap on recursion.', 'Observer preparation excludes stack attribution and storage overhead; benchmark externally.'));
    }
}
