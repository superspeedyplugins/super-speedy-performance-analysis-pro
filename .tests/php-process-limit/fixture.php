<?php
/** Test fixture: ?sspa_test_slow=<ms> keeps a PHP process busy and prints how long it ran; ?sspa_test_fpm=1 prints the pool's figures. */
if (isset($_GET['sspa_test_slow'])) {
    $sspa_t0 = hrtime(true);
    usleep(1000 * min(5000, (int) $_GET['sspa_test_slow']));
    echo round((hrtime(true) - $sspa_t0) / 1000000);
    exit;
}
if (isset($_GET['sspa_test_fpm'])) {
    $sspa_status = function_exists('fpm_get_status') ? fpm_get_status() : array();
    unset($sspa_status['procs']);
    echo json_encode($sspa_status);
    exit;
}
