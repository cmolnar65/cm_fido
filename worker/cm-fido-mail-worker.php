#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-mail-session.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = getopt('', ['help', 'wp-path:']);
if (isset($options['help'])) {
    echo "Set WP_ROOT, MAIL_TLS_CERT, MAIL_TLS_KEY and at least one of POP3S_PORT or SMTPS_PORT.\n";
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$root = $options['wp-path'] ?? getenv('WP_ROOT');
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$certificate = getenv('MAIL_TLS_CERT');
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$key = getenv('MAIL_TLS_KEY');
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$bind = getenv('MAIL_BIND') ?: '127.0.0.1';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$runtime = getenv('RUNTIME_DIRECTORY') ?: '/run/cm-fido-mail';
if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Use the service user's local permissions or its live TLS socket as applicable.
    || !extension_loaded('pcntl') || !extension_loaded('openssl') || !is_writable($runtime)
    || !filter_var($bind, FILTER_VALIDATE_IP)) {
    fprintf(STDERR, '%s', "Mail access requires WP_ROOT, the pcntl and OpenSSL CLI extensions, a writable runtime directory and a valid bind IP.\n");
    exit(1);
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$address = str_contains($bind, ':') ? '[' . $bind . ']' : $bind;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$listeners = [];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
foreach (['pop' => 'POP3S_PORT', 'smtp' => 'SMTPS_PORT'] as $protocol => $variable) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $port = getenv($variable);
    if ($port === false || $port === '' || $port === '0') {
        continue;
    }
    if (filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false
        || !$certificate || !$key || !is_readable($certificate) || !is_readable($key)) {
        fprintf(STDERR, '%s', "Set valid listener ports and a readable TLS certificate and key.\n");
        exit(1);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $context = stream_context_create(['ssl' => [
        'local_cert' => $certificate, 'local_pk' => $key, 'disable_compression' => true,
        'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
    ]]);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $listener = @stream_socket_server("tcp://{$address}:{$port}", $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    if (!$listener) {
        fprintf(STDERR, '%s', "Mail listener could not bind {$address}:{$port}.\n");
        exit(1);
    }
    stream_set_blocking($listener, false);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $listeners[(int) $listener] = [$listener, $protocol];
    fprintf(STDOUT, '%s', "Packet {$protocol} listening with TLS on {$address}:{$port}.\n");
}
if (!$listeners) {
    fprintf(STDOUT, '%s', "POP3S and SMTP submission are disabled.\n");
    exit;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$children = $recent = [];
while (true) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
        unset($children[$pid]);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $now = time();
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $recent = array_filter($recent, static fn(array $slot): bool => $slot['until'] > $now);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $read = array_column($listeners, 0);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $write = $except = [];
    if (@stream_select($read, $write, $except, 1) < 1) {
        continue;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($read as $listener) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $client = @stream_socket_accept($listener, 0, $remote);
        if (!$client) {
            continue;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $ip = substr((string) $remote, 0, (int) strrpos((string) $remote, ':'));
        if (count($children) >= 16 || ($recent[$ip]['count'] ?? 0) >= 16 || count($recent) >= 1024) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the service user's local permissions or its live TLS socket as applicable.
            fclose($client);
            continue;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $recent[$ip] ??= ['until' => $now + 60, 'count' => 0];
        ++$recent[$ip]['count'];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $protocol = $listeners[(int) $listener][1];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $pid = pcntl_fork();
        if ($pid !== 0) {
            if ($pid > 0) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $children[$pid] = true;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the service user's local permissions or its live TLS socket as applicable.
            fclose($client);
            continue;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        foreach ($listeners as [$parentSocket]) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the service user's local permissions or its live TLS socket as applicable.
            fclose($parentSocket);
        }
        pcntl_alarm(660);
        stream_set_blocking($client, true);
        stream_set_timeout($client, 10);
        if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) !== true) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the service user's local permissions or its live TLS socket as applicable.
            fclose($client);
            exit;
        }
        stream_set_timeout($client, 30);
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $host = getenv('WP_SERVER_NAME') ?: 'localhost';
            $_SERVER += ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/', 'SERVER_PORT' => '443', 'HTTPS' => 'on', 'REMOTE_ADDR' => trim($ip, '[]')];
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress reads this bootstrap constant before loading themes.
            define('WP_USE_THEMES', false);
            require rtrim($root, '/') . '/wp-load.php';
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
            $domain = strtolower(getenv('MAIL_PACKET_DOMAIN') ?: (string) wp_parse_url(home_url(), PHP_URL_HOST));
            if (empty($settings['enable_packet_mail']) || !preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D', $domain)) {
                throw new RuntimeException('Packet Mail or its domain is unavailable.');
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $session = new CM_FIDO_Mail_Session($client, $domain, $runtime);
            if ($protocol === 'pop') {
                $session->pop();
            } else {
                $session->smtp();
            }
        } catch (Throwable $error) {
            // The server log deliberately excludes client data and credentials.
            fprintf(STDERR, '%s', "Packet mail session ended on a server error.\n");
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the service user's local permissions or its live TLS socket as applicable.
            @fwrite($client, $protocol === 'pop' ? "-ERR service unavailable\r\n" : "421 4.3.0 service unavailable\r\n");
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the service user's local permissions or its live TLS socket as applicable.
        fclose($client);
        exit;
    }
}
