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
$options = getopt('', ['wp-path:', 'call:', 'send', 'relay-sync', 'diagnose-notice', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-winlink-poll.php --wp-path=/path/to/wordpress --call=CALLSIGN [--send | --relay-sync | --diagnose-notice]\n";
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
    fprintf(STDERR, "Anything Goes BBS is unavailable.\n");
    exit(1);
}
try {
    if ((isset($options['send']) && isset($options['relay-sync']))
        || (isset($options['diagnose-notice']) && (isset($options['send']) || isset($options['relay-sync'])))) {
        throw new RuntimeException('Choose only one of --send, --relay-sync or --diagnose-notice.');
    }
    if (isset($options['relay-sync'])) {
        fprintf(STDOUT, "Winlink Relay SYNC status: %s\n", CM_FIDO_Winlink::relaySync($call));
    } else {
        fprintf(STDOUT, "Winlink messages received: %d\n", CM_FIDO_Winlink::poll($call, isset($options['send']), isset($options['diagnose-notice'])));
    }
} catch (RuntimeException $error) {
    fprintf(STDERR, "%s\n", $error->getMessage());
    exit(1);
}
