<?php
// Files are named, and a query plan's source chosen, by the site's real content folder. Own site: .tests/renamed-content/run.sh.
defined('ABSPATH') || exit;
passthru('bash ' . escapeshellarg(SSPA_PLUGIN_DIR . '.tests/renamed-content/run.sh'), $sspa_173_exit);
if ($sspa_173_exit !== 0) {
    WP_CLI::error('Renamed content folder regression failed');
}
