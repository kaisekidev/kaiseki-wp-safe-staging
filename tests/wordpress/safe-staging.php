<?php

declare(strict_types=1);

// The settings that the checks in this folder need. 8099 is the port of server.php.
return [
    'production_hosts' => ['shop.example.com'],
    'openers' => ['@team.example'],
    'mail_to' => ['@team.example'],
    'mail_requests' => [['host' => 'api.smtp2go.com', 'method' => 'POST', 'path' => '/v3/*']],
    'allow_requests' => [
        ['host' => '127.0.0.1', 'method' => 'POST', 'path' => '/allowed/*'],
        ['host' => '127.0.0.1', 'method' => 'POST', 'path' => '/staging-*/_bulk'],
    ],
    'block_requests' => [['host' => 'localhost', 'method' => '*', 'path' => '/heartbeat/*']],
    'services' => [
        'fake' => [['host' => 'localhost', 'method' => 'POST', 'path' => '/service/*']],
        'example' => [['host' => 'api.example.invalid', 'method' => 'POST', 'path' => '/v1/*']],
    ],
];
