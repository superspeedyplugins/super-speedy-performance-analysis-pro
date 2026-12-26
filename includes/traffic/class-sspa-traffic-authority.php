<?php
defined('ABSPATH') || exit;

/**
 * Site-local collection authority. The state (generation, enabled) is a non-autoloaded
 * option; MySQL named locks serialise lifecycle changes against in-flight observer writes.
 *
 * A reader-writer lock built from GET_LOCK(), which is exclusive only: a reader takes one of N
 * slot locks at random, a writer takes the writer lock and then every slot in a fixed order, so
 * it waits for in-flight readers and blocks new ones. Lock names are server-wide, so they carry
 * a hash of this site's database and table prefix. Locks belong to the database connection and
 * are released if the request dies. (Until 0.61.6 this was flock() on an empty file in uploads,
 * which the wordpress.org Plugin Check refuses: WP_Filesystem cannot lock.)
 */
class SSPA_Traffic_Authority {
    /** The empty lock file used before 0.61.6, removed by migrate(). */
    const FILE = 'sspa-traffic.lock';
    const OPTION = 'sspa_traffic_authority';
    /** The state file used before 0.53.1, read once by migrate(). */
    const LEGACY_FILE = 'sspa-traffic-authority.php';
    const LEGACY_GUARD = "<?php exit; ?>\n";
    const SLOTS = 8;
    /** A reader waits this long for its slot, then skips observing that request (counted). */
    const READER_TIMEOUT = 1;
    const WRITER_TIMEOUT = 30;
    const SKIPS_PREFIX = 'sspa_traffic_lock_skips_';
    const PAUSES_PREFIX = 'sspa_traffic_lock_pauses_';
    const PAUSED_FILE = 'sspa-traffic-observer.paused';
    /** After a write waited for a locked table, nothing is recorded for this many seconds. */
    const PAUSE = 60;
    /** This request is the one trying again after a pause. */
    private static $retrying = false;
    private static $short_waits = false;
    /** An error has stopped the recording in this request. */
    private static $stopped = false;
    /** @var string[] Lock names held by this request, in acquisition order. */
    private static $held = array();
    private static $exclusive = false;

    public static function path() {
        $uploads = wp_upload_dir(null, false);
        return $uploads['basedir'] . '/super-speedy-performance-analysis/' . self::FILE;
    }

    /** True once Traffic has ever taken authority on this site. */
    public static function exists() {
        return null !== self::stored();
    }

    public static function migrate() {
        if (is_file(self::path())) {
            // The pre-0.61.6 flock file. An observer still running old code may hold it for the
            // length of one request; deleting the path does not disturb an open handle.
            SSPA_Filesystem::direct()->delete(self::path());
        }
        $dir = dirname(self::path());
        $files = array(
            SSPA_MU_DIR . '/sspa-traffic-authority.json',
            $dir . '/sspa-traffic-authority.json',
            $dir . '/' . self::LEGACY_FILE,
        );
        if (!is_file($files[0]) && !is_file($files[1]) && !is_file($files[2])) { return; }
        self::synchronized(true, static function() use ($files) {
            $state = self::read();
            // Newest location first: the uploads authority supersedes the legacy MU authority.
            foreach (array_reverse($files) as $legacy) {
                if (!is_file($legacy)) { continue; }
                if (!$state) {
                    $raw = (string) SSPA_Filesystem::get_contents($legacy);
                    $legacy_state = json_decode(0 === strpos($raw, self::LEGACY_GUARD) ? substr($raw, strlen(self::LEGACY_GUARD)) : $raw, true);
                    if (!is_array($legacy_state) || !isset($legacy_state['generation'], $legacy_state['enabled']) || !is_string($legacy_state['generation'])) {
                        throw new RuntimeException('The legacy traffic authority file is invalid.');
                    }
                    self::write($legacy_state);
                    $state = $legacy_state;
                }
                if (!SSPA_Filesystem::direct()->delete($legacy)) { throw new RuntimeException('Cannot remove legacy traffic authority.'); }
            }
        });
    }

    /**
     * SQLite (the SQLite Database Integration plugin, as on WordPress Playground) has no named
     * locks: GET_LOCK() comes back as neither 1 nor 0. Traffic collection is refused there (Dave,
     * 12 November 2026), so no observer is ever admitted on such a database.
     */
    public static function named_locks_supported() {
        global $wpdb;
        if (defined('DB_ENGINE') && 'sqlite' === DB_ENGINE) {
            return false;
        }
        return !(class_exists('WP_SQLite_DB', false) && $wpdb instanceof WP_SQLite_DB);
    }

    public static function synchronized($exclusive, $callback) {
        if (!self::named_locks_supported()) {
            // No reader can be admitted on this database and no collection can start, so a
            // writer (revocation, deactivation, clean-up) has nothing to exclude.
            if (!$exclusive) {
                throw new SSPA_Traffic_Lock_Unsupported('Traffic collection needs MySQL or MariaDB named locks.');
            }
            return call_user_func($callback);
        }
        if (self::$held) {
            if ($exclusive && !self::$exclusive) {
                throw new RuntimeException('Cannot upgrade a traffic reader lock.');
            }
            return call_user_func($callback);
        }
        $names = $exclusive ? self::writer_names() : array(self::reader_name());
        $acquired = array();
        foreach ($names as $name) {
            if (!self::get_lock($name, $exclusive ? self::WRITER_TIMEOUT : self::READER_TIMEOUT)) {
                self::release($acquired);
                if (!$exclusive) {
                    throw new SSPA_Traffic_Lock_Busy('The traffic reader slot is busy.');
                }
                throw new RuntimeException('Cannot lock the traffic authority.');
            }
            $acquired[] = $name;
        }
        self::$held = $acquired;
        self::$exclusive = $exclusive;
        try {
            return call_user_func($callback);
        } finally {
            self::$held = array();
            self::$exclusive = false;
            self::release($acquired);
        }
    }

    /** Server-wide lock names, scoped to this site's database and table prefix (64-character limit). */
    private static function base() {
        global $wpdb;
        return 'sspa_traffic_' . substr(md5(DB_NAME . '|' . $wpdb->prefix), 0, 24);
    }

    private static function slots() {
        return max(1, min(64, (int) apply_filters('sspa_traffic_lock_slots', self::SLOTS)));
    }

    private static function reader_name() {
        return self::base() . ':r' . random_int(0, self::slots() - 1);
    }

    /** The writer lock, then every reader slot in a fixed order, so writers cannot deadlock. */
    private static function writer_names() {
        $names = array(self::base() . ':w');
        for ($slot = 0, $count = self::slots(); $slot < $count; $slot++) {
            $names[] = self::base() . ':r' . $slot;
        }
        return $names;
    }

    private static function get_lock($name, $timeout) {
        global $wpdb;
        // 1 = acquired, 0 = timed out, NULL = error; only 1 is success.
        return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $timeout));
    }

    private static function release($names) {
        global $wpdb;
        foreach (array_reverse($names) as $name) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /** The stored state, read past any object cache so a revocation is seen at once. */
    private static function stored() {
        wp_cache_delete(self::OPTION, 'options');
        $missing = wp_cache_get('notoptions', 'options');
        if (is_array($missing) && isset($missing[self::OPTION])) {
            unset($missing[self::OPTION]);
            wp_cache_set('notoptions', $missing, 'options');
        }
        $state = get_option(self::OPTION, null);
        return null === $state || false === $state ? null : $state;
    }

    private static function read() {
        $state = self::stored();
        if (null === $state) {
            return null;
        }
        if (!is_array($state) || !isset($state['generation'], $state['enabled']) || !is_string($state['generation'])) {
            throw new RuntimeException('The traffic authority state is invalid.');
        }
        return $state;
    }

    /** Called only while holding the exclusive lock. */
    private static function write($state) {
        $state = array('generation' => (string) $state['generation'], 'enabled' => (bool) $state['enabled']);
        if (self::stored() !== $state && !update_option(self::OPTION, $state, false)) {
            throw new RuntimeException('Cannot persist traffic authority.');
        }
    }

    public static function activate() {
        return self::synchronized(true, static function() {
            self::write(array('generation' => bin2hex(random_bytes(16)), 'enabled' => true));
        });
    }

    public static function revoke() {
        if (!self::exists()) { return; }
        return self::synchronized(true, static function() {
            self::write(array('generation' => bin2hex(random_bytes(16)), 'enabled' => false));
        });
    }

    /** Called under the start exclusive lock, before creating any collection row. */
    public static function generation() {
        return self::synchronized(true, static function() {
            try {
                $state = self::read();
            } catch (RuntimeException $damaged) {
                // Already reported when it stopped the recording. An administrator is starting again.
                $state = null;
            }
            if (!$state) {
                // First start after upgrading an already-active plugin.
                if (!self::plugin_active()) {
                    throw new RuntimeException('Traffic collection requires an active plugin.');
                }
                self::write(array('generation' => bin2hex(random_bytes(16)), 'enabled' => true));
                $state = self::read();
            }
            if (!$state['enabled'] || !self::plugin_active()) {
                throw new RuntimeException('Traffic collection authority has been revoked.');
            }
            return $state['generation'];
        });
    }

    /** This copy, in whichever folder it is installed: Pro's folder is not the wordpress.org edition's. */
    private static function plugin_active() {
        return !is_multisite() && in_array(plugin_basename(SSPA_PLUGIN_FILE), (array) get_option('active_plugins', array()), true);
    }

    public static function permits($generation) {
        $state = self::read();
        return is_string($generation) && '' !== $generation && $state && $state['enabled']
            && hash_equals($state['generation'], $generation);
        // Effective active_plugins can exclude PA for an intentionally isolated AJAX
        // request. Real deactivation revokes this durable generation under the same lock.
    }

    /**
     * The reader lock remains held through both event and endpoint writes. A request that cannot
     * get a reader slot within READER_TIMEOUT is not observed, and is counted for its collection
     * so the loss is reported (skips()), never silent.
     *
     * Everything the recorder does runs in here, inside visitors' requests, so nothing thrown leaves
     * it: a locked table pauses the recording, and any other error stops it (SSPA_Traffic_Fault).
     */
    public static function observe($config, $callback) {
        if (empty($config['generation']) || self::$stopped) {
            return false;
        }
        try {
            if (self::paused($config)) {
                return false;
            }
            return self::synchronized(false, static function() use ($config, $callback) {
                // Asked again: another request may have found a locked table while this one waited.
                if (!self::permits($config['generation']) || self::paused($config)) {
                    return false;
                }
                return call_user_func($callback);
            });
        } catch (SSPA_Traffic_Lock_Busy $busy) {
            try {
                if (!self::paused($config)) {
                    self::count_up(self::counter(self::SKIPS_PREFIX, $config['generation']));
                }
            } catch (Throwable $error) {
                self::stop($config, $error);
            }
            return false;
        } catch (SSPA_Traffic_Lock_Unsupported $unsupported) {
            return false;
        } catch (SSPA_Traffic_Tables_Locked $locked) {
            self::pause($config);
            return false;
        } catch (Throwable $error) {
            self::stop($config, $error);
            return false;
        }
    }

    /** Stop the recording because of an error, once per request. */
    public static function stop($config, $error) {
        if (self::$stopped) {
            return;
        }
        self::$stopped = true;
        $file = __DIR__ . '/class-sspa-traffic-fault.php';
        if (class_exists('SSPA_Traffic_Fault', false) || (is_readable($file) && false !== include_once $file)) {
            SSPA_Traffic_Fault::stop($config, $error, $error instanceof SSPA_Traffic_Write_Failed ? 'database_error' : SSPA_Traffic_Fault::REASON);
        } else {
            error_log('Super Speedy Performance Analysis did not record this request: ' . $error->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only when an error meets a missing file of our own, and the recorder cannot remove itself.
        }
    }

    public static function is_stopped() {
        return self::$stopped;
    }

    /**
     * Run the recorder's own writes with a one second limit on waiting for a locked table or row, then
     * put back whatever limits the connection had: other plugins go on using it.
     */
    public static function with_short_waits($callback) {
        global $wpdb;
        if (self::$short_waits) {
            return call_user_func($callback);
        }
        $suppressed = $wpdb->suppress_errors(true);
        self::$short_waits = true;
        $limited = false;
        try {
            $limited = false !== $wpdb->query('SET @sspa_table_wait = @@SESSION.lock_wait_timeout, @sspa_row_wait = @@SESSION.innodb_lock_wait_timeout, SESSION lock_wait_timeout = 1, SESSION innodb_lock_wait_timeout = 1');
            if (!$limited) {
                throw new RuntimeException('The database refused a limit on lock waits: ' . $wpdb->last_error);
            }
            return call_user_func($callback);
        } finally {
            if ($limited) {
                // Fails, harmlessly, only when the connection was replaced: a new one has its own limits.
                $wpdb->query('SET SESSION lock_wait_timeout = @sspa_table_wait, SESSION innodb_lock_wait_timeout = @sspa_row_wait');
            }
            self::$short_waits = false;
            $wpdb->suppress_errors($suppressed);
        }
    }

    private static function paused_file($config) {
        return empty($config['stopped_path']) || !is_string($config['stopped_path']) ? '' : dirname($config['stopped_path']) . '/' . self::PAUSED_FILE;
    }

    /** Seconds since the recording was paused, or null when it is not. */
    public static function pause_age($file) {
        clearstatcache(true, $file);
        return '' !== $file && is_file($file) ? max(0, time() - (int) filemtime($file)) : null;
    }

    private static function paused($config) {
        if (self::$retrying) {
            return false;
        }
        $file = self::paused_file($config);
        $age = self::pause_age($file);
        if (null === $age) {
            return false;
        }
        if ($age < self::PAUSE) {
            return true;
        }
        // One request tries again; touching the file keeps the others out meanwhile.
        self::$retrying = true;
        @touch($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- this plugin's own marker, inside a visitor's request.
        return false;
    }

    private static function pause($config) {
        $file = self::paused_file($config);
        if ('' === $file || !@touch($file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- this plugin's own marker, inside a visitor's request.
            self::stop($config, new RuntimeException('The recording tables are locked and the recording could not be paused.'));
        }
    }

    /** The write after a pause worked: carry on, and count the pause for the report. */
    public static function resumed($config) {
        if (!self::$retrying) {
            return;
        }
        self::$retrying = false;
        if (wp_delete_file(self::paused_file($config)) !== false) {
            self::count_up(self::counter(self::PAUSES_PREFIX, $config['generation']));
        }
    }

    /** Pauses that have ended, plus one still going on. */
    public static function pauses($generation, $file) {
        return self::counted(self::counter(self::PAUSES_PREFIX, $generation)) + (null === self::pause_age($file) ? 0 : 1);
    }

    private static function counter($prefix, $generation) {
        return $prefix . substr(md5((string) $generation), 0, 24);
    }

    /** One atomic statement, so concurrent requests are all counted. */
    private static function count_up($option) {
        self::with_short_waits(static function () use ($option) {
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off')
                 ON DUPLICATE KEY UPDATE option_value = option_value + 1",
                $option
            ));
        });
    }

    private static function counted($option) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option));
    }

    /** Requests a collection could not observe because every attempt timed out on its reader slot. */
    public static function skips($generation) {
        return self::counted(self::counter(self::SKIPS_PREFIX, $generation));
    }

    public static function option($collection_id) {
        return 'sspa_traffic_generation_' . (int) $collection_id;
    }
}

/** A reader could not get its slot in time: skip observing this request. */
class SSPA_Traffic_Lock_Busy extends RuntimeException {}

/** A table the recorder writes to stayed locked: pause the recording. */
class SSPA_Traffic_Tables_Locked extends RuntimeException {}

/** The database refused a write for any other reason. */
class SSPA_Traffic_Write_Failed extends RuntimeException {}

/** The database has no named locks (SQLite): Traffic collection does not run here. */
class SSPA_Traffic_Lock_Unsupported extends RuntimeException {}
