#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
$options = getopt('', ['wp-path:', 'call:', 'send', 'relay-sync', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-winlink-poll.php --wp-path=/path/to/wordpress --call=CALLSIGN [--send | --relay-sync]\n";
    exit;
}
$path = is_string($options['wp-path'] ?? null) ? rtrim($options['wp-path'], '/') . '/wp-load.php' : '';
$call = is_string($options['call'] ?? null) ? strtoupper($options['call']) : '';
if (!is_file($path) || !preg_match('/^[A-Z0-9]{1,10}$/D', $call)) {
    fwrite(STDERR, "Specify a WordPress root and one base callsign. Use --help for usage.\n");
    exit(2);
}
require $path;
if (!class_exists('CM_FIDO_Winlink')) {
    fwrite(STDERR, "Fido For WordPress is unavailable.\n");
    exit(1);
}
try {
    if (isset($options['send'], $options['relay-sync'])) {
        throw new RuntimeException('Choose either --send or --relay-sync.');
    }
    if (isset($options['relay-sync'])) {
        fwrite(STDOUT, 'Winlink Relay SYNC status: ' . CM_FIDO_Winlink::relaySync($call) . "\n");
    } else {
        fwrite(STDOUT, 'Winlink messages received: ' . CM_FIDO_Winlink::poll($call, isset($options['send'])) . "\n");
    }
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
