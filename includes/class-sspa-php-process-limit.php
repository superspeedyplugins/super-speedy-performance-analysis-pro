<?php
defined('ABSPATH') || exit;

/**
 * How often PHP-FPM reached its process limit (pm.max_children), from the figures a profiled request read in
 * the PHP that served it (SSPA_Environment_Probe::php_processes()). The count says that the limit was reached,
 * never that anyone waited, or for how long. It is a minimum: PHP-FPM counts a busy spell once, and counts again
 * only after it has had room to start another process, so a server that stays at its limit all day can say 1.
 */
class SSPA_Php_Process_Limit {

    /**
     * When the count is a finding. A spell every few days can be a backup, an import or one crawler; every day is a
     * pattern. At least one day is counted, and three times are needed, so one spell just after PHP started does not
     * look like many. These lines are judgement, not measured limits.
     */
    const MIN_TIMES = 3;
    const WARN_PER_DAY = 1;
    const CRITICAL_PER_DAY = 24;

    /** A fixed number of processes ("static") has no count: PHP-FPM never tries to start more. */
    private static function counts($figures) {
        return 'static' !== $figures['manager'];
    }

    /** @return string|null 'critical', 'warn', or null when it is not a finding. */
    public static function severity($figures) {
        if (empty($figures['readable']) || !self::counts($figures) || $figures['limit_reached'] < self::MIN_TIMES) {
            return null;
        }
        $per_day = $figures['limit_reached'] / max(1, ($figures['read_at'] - $figures['started']) / DAY_IN_SECONDS);
        if ($per_day >= self::CRITICAL_PER_DAY) {
            return 'critical';
        }
        return $per_day >= self::WARN_PER_DAY ? 'warn' : null;
    }

    /** In the site's own time zone and date format. */
    private static function since($figures) {
        return wp_date((string) get_option('date_format'), (int) $figures['started']);
    }

    /** The Environment box's row. */
    public static function row($figures) {
        if (empty($figures['readable'])) {
            return __('Can\'t be measured on this server', 'super-speedy-performance-analysis');
        }
        $since = self::since($figures);
        if (!self::counts($figures)) {
            if ($figures['most_busy'] >= $figures['processes']) {
                /* translators: 1: number of PHP processes, 2: date */
                return sprintf(__('All %1$s processes were busy at the same time at least once since PHP started on %2$s', 'super-speedy-performance-analysis'), number_format_i18n($figures['processes']), $since);
            }
            /* translators: 1: most PHP processes busy at once, 2: number of PHP processes, 3: date */
            return sprintf(__('At most %1$s of %2$s processes were busy at the same time since PHP started on %3$s', 'super-speedy-performance-analysis'), number_format_i18n($figures['most_busy']), number_format_i18n($figures['processes']), $since);
        }
        if (0 === (int) $figures['limit_reached']) {
            /* translators: %s: date */
            return sprintf(__('Not reached since PHP started on %s', 'super-speedy-performance-analysis'), $since);
        }
        if (1 === (int) $figures['limit_reached']) {
            /* translators: %s: date */
            return sprintf(__('Reached at least once since PHP started on %s', 'super-speedy-performance-analysis'), $since);
        }
        /* translators: 1: number of times, 2: date */
        return sprintf(__('Reached at least %1$s times since PHP started on %2$s', 'super-speedy-performance-analysis'), number_format_i18n($figures['limit_reached']), $since);
    }

    public static function headline($figures) {
        /* translators: 1: number of times, 2: date */
        return sprintf(__('Your server reached its limit of PHP processes at least %1$s times since %2$s', 'super-speedy-performance-analysis'), number_format_i18n($figures['limit_reached']), self::since($figures));
    }

    public static function advice() {
        return __('When every process is busy, new visitors wait before WordPress starts. That wait isn\'t in the page times in this report. Ask your host whether the PHP process limit (pm.max_children) can be raised, and look at your slowest pages first: a faster page frees its process sooner. Each extra process uses memory, so the host needs to check there is enough before raising it.', 'super-speedy-performance-analysis');
    }
}
