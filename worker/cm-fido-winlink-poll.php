#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = getopt('', ['wp-path:', 'call:', 'send', 'relay-sync', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-winlink-poll.php --wp-path=/path/to/wordpress --call=CALLSIGN [--send | --relay-sync]\n";
    exit;
}
$path = is_string($options['wp-path'] ?? null) ? rtrim($options['wp-path'], '/') . '/wp-load.php' : '';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$call = is_string($options['call'] ?? null) ? strtoupper($options['call']) : '';
if (!is_file($path) || !preg_match('/^[A-Z0-9]{1,10}$/D', $call)) {
    fprintf(STDERR, "Specify a WordPress root and one base callsign. Use --help for usage.\n");
    exit(2);
}
require $path;
if (!class_exists('CM_FIDO_Winlink')) {
    fprintf(STDERR, "Fido For WordPress is unavailable.\n");
    exit(1);
}
try {
    if (isset($options['send'], $options['relay-sync'])) {
        throw new RuntimeException('Choose either --send or --relay-sync.');
    }
    if (isset($options['relay-sync'])) {
        fprintf(STDOUT, "Winlink Relay SYNC status: %s\n", CM_FIDO_Winlink::relaySync($call));
    } else {
        fprintf(STDOUT, "Winlink messages received: %d\n", CM_FIDO_Winlink::poll($call, isset($options['send'])));
    }
} catch (RuntimeException $error) {
    fprintf(STDERR, "%s\n", $error->getMessage());
    exit(1);
}
