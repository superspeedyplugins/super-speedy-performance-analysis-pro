<?php
// Real REST pagination reflects PA's random cache buster into otherwise stable headers.
// This is core output-identity behaviour, independent of the History feature.
function sspa_t($ok, $label) {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
}
$responses = array();
foreach (array('aaaaaaaaaaaa', 'bbbbbbbbbbbb') as $buster) {
    $response = wp_remote_get(add_query_arg(array('per_page' => 1, '_fields' => 'id', 'sspa_nc' => $buster), rest_url('wp/v2/posts')));
    sspa_t(!is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response), 'REST fixture responds successfully');
    if (is_wp_error($response)) {
        return;
    }
    sspa_t(false !== strpos(wp_remote_retrieve_header($response, 'link'), 'sspa_nc=' . $buster), 'pagination really reflects the changing cache buster');
    $responses[] = $response;
}
$body = wp_remote_retrieve_body($responses[0]);
sspa_t($body === wp_remote_retrieve_body($responses[1]), 'real response bodies are identical');
$a = SSPA_Crawler::body_hash($body, wp_remote_retrieve_headers($responses[0]));
$b = SSPA_Crawler::body_hash($body, wp_remote_retrieve_headers($responses[1]));
sspa_t($a === $b, 'identical REST output remains stable despite PA cache busters');
$link = wp_remote_retrieve_header($responses[0], 'link');
sspa_t(SSPA_Crawler::body_hash($body, array('link' => $link)) !== SSPA_Crawler::body_hash($body, array('link' => str_replace('page=2', 'page=999', $link))), 'meaningful pagination changes still change the signature');
sspa_t(SSPA_Crawler::body_hash('{"id":1}') !== SSPA_Crawler::body_hash('{"id":2}'), 'meaningful body changes still change the signature');
sspa_t(SSPA_Crawler::body_hash('<a href="/?sspa_nc=aaaaaaaaaaaa&page=2">Next</a>') === SSPA_Crawler::body_hash('<a href="/?sspa_nc=bbbbbbbbbbbb&page=2">Next</a>'), 'reflected cache busters in response bodies are also normalised');
// The marker inside another link's encoded address, or in JSON (customer report, December 2026).
$encoded = array(
    'a login link carrying the page address' => '<a href="/wp-login.php?redirect_to=https%%3A%%2F%%2Fexample.test%%2Fshop%%2F%%3Fsspa_nc%%3D%s%%26page%%3D2">Log in</a>',
    'an address encoded twice' => '<a href="/go?to=%%252Fshop%%252F%%253Fa%%253D1%%2526sspa_nc%%253D%s">Go</a>',
    'JSON with an escaped ampersand' => '{"next":"\/shop\/?a=1\u0026sspa_nc=%s"}',
    'an HTML-escaped ampersand' => '<a href="/?a=1&amp;sspa_nc=%s">Next</a>',
);
foreach ($encoded as $label => $body) {
    sspa_t(SSPA_Crawler::body_hash(sprintf($body, 'aaaaaaaaaaaa')) === SSPA_Crawler::body_hash(sprintf($body, 'bbbbbbbbbbbb')), $label . ': the marker is not counted as a change');
    sspa_t(SSPA_Crawler::body_hash(sprintf($body, 'aaaaaaaaaaaa')) !== SSPA_Crawler::body_hash(sprintf(str_replace(array('shop', 'a=1'), array('other', 'a=2'), $body), 'aaaaaaaaaaaa')), $label . ': another address still counts');
}
// A real redirect to the login page repeats the whole address it came from.
$locations = array();
foreach (array('aaaaaaaaaaaa', 'bbbbbbbbbbbb') as $buster) {
    $response = wp_remote_get(add_query_arg('sspa_nc', $buster, admin_url('edit.php')), array('redirection' => 0));
    $location = (string) wp_remote_retrieve_header($response, 'location');
    sspa_t(false !== strpos($location, 'sspa_nc%3D' . $buster), 'the login redirect really repeats the marker');
    $locations[] = SSPA_Crawler::body_hash('login', array('location' => $location));
}
sspa_t($locations[0] === $locations[1], 'the login redirect is the same page either way');
