<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

use WpOrg\Requests\Requests;

// Two fake outside servers on this machine: 127.0.0.1 and localhost are two hosts for the rules.
const OUT = 'http://localhost:8099';
const IN = 'http://127.0.0.1:8099';

clear_received();
shell_exec('wp staging close all');
// WordPress itself refuses addresses of the local network only for "reject_unsafe_urls".
$seen = static function (): array {
    $lines = received();
    clear_received();

    return $lines;
};

wp_remote_get(OUT . '/read');
wp_remote_head(OUT . '/read');
ok('GET and HEAD go out', $seen() === ['GET /read', 'HEAD /read']);

$answer = wp_remote_post(OUT . '/write/123456789012/x?key=secret', ['body' => ['a' => 'b']]);
ok('POST is blocked', $seen() === [] && is_wp_error($answer), $answer);
$entry = log_entries('request')[0];
ok('… and in the log, without the query and without a part that looks like a key', $entry['path'] === '/write/*/x' && $entry['method'] === 'POST', $entry);

foreach (['post', 'Post', ' POST', 'PUT', 'PATCH', 'DELETE', 'PROPFIND', 'get ', 'OPTIONS', ''] as $method) {
    $answer = wp_remote_request(OUT . '/odd', ['method' => $method]);
    $lines = $seen();
    ok("method \"$method\" does not write", array_diff($lines, ['GET /odd']) === [], $lines);
}
foreach (['X-HTTP-Method-Override', 'x-http-method', 'X-Method-Override'] as $header) {
    wp_remote_get(OUT . '/override', ['headers' => [$header => 'DELETE']]);
    ok("GET with $header is blocked", $seen() === []);
}

foreach (['post', 'put', 'patch', 'delete', 'request'] as $call) {
    try {
        $call === 'delete' ? Requests::delete(OUT . '/direct')
            : ($call === 'request' ? Requests::request(OUT . '/direct', [], 'x', 'POST') : Requests::$call(OUT . '/direct', [], 'x'));
        ok("Requests::$call() is blocked", false);
    } catch (WpOrg\Requests\Exception $exception) {
        ok("Requests::$call() is blocked", $seen() === [] && $exception->getType() === 'safe_staging.blocked', $exception->getMessage());
    }
}
$answers = Requests::request_multiple([
    'read' => ['url' => OUT . '/multiple-read'],
    'write' => ['url' => OUT . '/multiple-write', 'type' => 'POST', 'data' => 'x'],
]);
$lines = $seen();
ok('Requests::request_multiple(): only the reading one goes out', $lines === ['GET /multiple-read'], $lines);

// 127.0.0.1 is allowed by the settings of the test, localhost is not.
wp_remote_post(IN . '/allowed/x');
ok('an allowed POST goes out', $seen() === ['POST /allowed/x']);
wp_remote_post(IN . '/other');
ok('the same host, another path: blocked', $seen() === []);
wp_remote_post(IN . '/allowed/../other');
ok('a path with ".." is blocked', $seen() === []);
foreach ([301, 302, 303, 307, 308] as $code) {
    wp_remote_post(IN . "/allowed/redirect/$code/other", ['body' => 'x']);
    $lines = $seen();
    ok(
        "redirect $code to a path that is not allowed: no second POST",
        $lines === ["POST /allowed/redirect/$code/other"] || $lines === ["POST /allowed/redirect/$code/other", 'GET /other'],
        $lines
    );
}

foreach (['/index/_search', '/index/_msearch', '/index/_mget', '/index/_count'] as $path) {
    wp_remote_post(IN . $path, ['body' => '{}']);
    ok("Elasticsearch reads: $path", $seen() === ["POST $path"]);
    wp_remote_post(OUT . $path, ['body' => '{}']);
    ok("… but not on a server without a rule: $path", $seen() === []);
}
foreach (['/_bulk', '/index/_doc', '/index/_update/1', '/index/_delete_by_query', '/_search/x', '/a,b/_bulk'] as $path) {
    wp_remote_post(IN . $path, ['body' => '{}']);
    ok("Elasticsearch writes are blocked: $path", $seen() === []);
}
wp_remote_post(IN . '/staging-site/_bulk', ['body' => '{}']);
ok('a rule can allow the indexes of staging', $seen() === ['POST /staging-site/_bulk']);
wp_remote_post(IN . '/staging-site,production/_bulk', ['body' => '{}']);
ok('… but not a second index after a comma', $seen() === []);

wp_remote_get(OUT . '/heartbeat/abc');
ok('a GET to a blocked address is blocked', $seen() === []);
$guarded = apply_filters('pre_http_request', false, ['method' => 'GET'], 'https://uptime.betterstack.com/api/v1/heartbeat/abc');
ok('a known heartbeat service is blocked', is_wp_error($guarded));
$guarded = apply_filters('pre_http_request', false, ['method' => 'POST'], 'https://api.wordpress.org/plugins/update-check/1.1/');
ok('the update check of WordPress is allowed', $guarded === false);
$guarded = apply_filters('pre_http_request', false, ['method' => 'POST'], home_url('/wp-json/x'));
ok('the own site is allowed', $guarded === false);
foreach (
    [
        'https://user:pass@example.invalid/',
        'https://' . wp_parse_url(home_url(), PHP_URL_HOST) . '.example.invalid/',
        'https://' . wp_parse_url(home_url(), PHP_URL_HOST) . '@example.invalid/',
        'https://example.invalid\\@' . wp_parse_url(home_url(), PHP_URL_HOST) . '/',
        '//example.invalid/x',
    ] as $url
) {
    $guarded = apply_filters('pre_http_request', false, ['method' => 'POST'], $url);
    ok("POST to $url is blocked", is_wp_error($guarded));
}
foreach (['sk_live_x', 'rk_live_x'] as $key) {
    foreach (['Basic ' . base64_encode($key . ':'), 'Bearer ' . $key] as $value) {
        foreach (['GET', 'POST'] as $method) {
            $guarded = apply_filters('pre_http_request', false, ['method' => $method, 'headers' => ['Authorization' => $value]], 'https://api.stripe.com/v1/charges');
            ok("Stripe, $method with a live key is blocked ($key, " . strtok($value, ' ') . ')', is_wp_error($guarded));
        }
    }
}
$guarded = apply_filters('pre_http_request', false, ['method' => 'POST', 'headers' => ['Authorization' => 'Basic ' . base64_encode('sk_test_x:')]], 'https://api.stripe.com/v1/charges');
ok('Stripe, POST with a test key is allowed', $guarded === false);

// One service for a limited time.
wp_remote_post(OUT . '/service/a');
ok('a closed service is blocked', $seen() === [] && safe_staging_is_closed('service:fake'));
echo staging('allow service:fake --for=30m');
$out = shell_exec('wp eval \'wp_remote_post("' . OUT . '/service/a"); wp_remote_post("' . OUT . '/else"); var_dump(safe_staging_is_closed("service:fake"));\'');
$lines = $seen();
ok('an open service gets its own paths only', $lines === ['POST /service/a'], $lines);
ok('… and the project code can ask', str_contains((string)$out, 'false'), $out);
echo staging('allow service:example');
ok('a second service closes the first', !str_contains(staging('status'), "service:fake\topen"), staging('status'));
echo staging('close all');
$calls = log_entries('request');
ok('the log counts equal requests once', count(array_unique(array_map(serialize(...), $calls))) === count($calls));
