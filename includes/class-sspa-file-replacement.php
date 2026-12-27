<?php
defined('ABSPATH') || exit;

/**
 * Writes the files this plugin installs outside its own folder.
 *
 * Not a method of SSPA_Filesystem: an older copy's traffic recorder may have loaded that class
 * already in this request, and its version does not have it. That goes for every class the installed
 * recorder loads (SSPA_Filesystem, SSPA_Traffic_Authority, SSPA_Traffic_Codes, SSPA_Traffic_Hot_Path).
 */
class SSPA_File_Replacement {

    /**
     * Replace a file in one step. WordPress loads the files this writes on every request, so a write
     * cut short (a full disk, a quota) must leave the old file as it was.
     *
     * @return true|WP_Error
     */
    public static function replace($path, $content, $mode = 0644) {
        $temporary = $path . '.tmp-' . wp_generate_password(12, false, false);
        try {
            if (!SSPA_Filesystem::direct()->touch($temporary) || !SSPA_Filesystem::direct()->chmod($temporary, $mode)) {
                return new WP_Error('sspa_file_permissions', __('Could not create a temporary file with safe permissions.', 'super-speedy-performance-analysis'));
            }
            if (!SSPA_Filesystem::put_contents($temporary, $content, $mode) || SSPA_Filesystem::get_contents($temporary) !== $content) {
                return new WP_Error('sspa_file_write', __('Could not write the whole file. The disk may be full.', 'super-speedy-performance-analysis'));
            }
            if (!rename($temporary, $path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic publish of a fully written file; WP_Filesystem::move() is not atomic.
                return new WP_Error('sspa_file_rename', __('Could not put the new file in place.', 'super-speedy-performance-analysis'));
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
            return true;
        } finally {
            if (is_file($temporary)) { SSPA_Filesystem::direct()->delete($temporary); }
        }
    }
}
