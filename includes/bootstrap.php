<?php

declare(strict_types=1);

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/google.php';
require_once __DIR__ . '/youtube.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/discord.php';

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Missing config.php - copy config.example.php to config.php and fill it in.\n");
}

$config = require $configFile;
if (!is_array($config)) {
    throw new RuntimeException('config.php must return an array');
}

if (!empty($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}
