#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-nntp-packet.php';
require_once __DIR__ . '/class-cm-fido-nntp-echomail.php';
require_once __DIR__ . '/class-cm-fido-nntp-catalog.php';
require_once __DIR__ . '/class-cm-fido-nntp-session.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-nntp-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}

try {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $root = $options['wp-path'] ?? getenv('WP_ROOT');
    if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        throw new RuntimeException('Set WP_ROOT or pass the WordPress directory with --wp-path.');
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $host = getenv('WP_SERVER_NAME') ?: 'localhost';
    $_SERVER['HTTP_HOST'] = $host;
    $_SERVER['SERVER_NAME'] = $host;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['SERVER_PORT'] = '443';
    $_SERVER['HTTPS'] = 'on';
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress reads this bootstrap constant before loading themes.
    define('WP_USE_THEMES', false);
    require_once __DIR__ . '/wordpress-bootstrap-guard.php';
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
    try {
        require rtrim($root, '/') . '/wp-load.php';
    } finally {
        $finishBootstrap();
    }
    if (!class_exists('CM_FIDO_NNTP_Settings')) {
        throw new RuntimeException('Fido For WordPress is unavailable.');
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $config = CM_FIDO_NNTP_Settings::settings();
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $listeners = [];
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach (CM_FIDO_NNTP_Settings::listeners($config) as $listener) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $port = $listener['port'];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $tls = $listener['tls'];
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid NNTP listener port.');
        }
        if ($tls && (!extension_loaded('openssl') || !is_readable($config['cert']) || !is_readable($config['key']))) {
            throw new RuntimeException('The NNTP TLS listener needs OpenSSL and a readable certificate and key.');
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $endpoint = $listener['endpoint'];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $context = stream_context_create($tls ? ['ssl' => [
            'local_cert' => $config['cert'], 'local_pk' => $config['key'],
            'disable_compression' => true, 'verify_peer' => false,
        ]] : []);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $socket = @stream_socket_server('tcp://' . $endpoint, $code, $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if (!$socket) {
            throw new RuntimeException('Unable to bind NNTP on ' . $endpoint . '.');
        }
        stream_set_blocking($socket, false);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $listeners[(int) $socket] = ['socket' => $socket, 'tls' => $tls, 'label' => $listener['label']];
    }
    if (!$listeners) {
        fprintf(STDOUT, '%s', "NNTP is disabled. Configure a listener port in Packet Settings.\n");
        exit;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $labels = array_column($listeners, 'label');
    fprintf(STDOUT, '%s', 'NNTP listening on ' . implode(', ', $labels) . "\n");
    $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $sources = ['packet' => new CM_FIDO_NNTP_Packet((array) $config['packet_excluded'], $domain, true, (array) $config['packet_read_only'])];
    if (!empty($config['echo_enabled'])) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $sources['fidonet'] = new CM_FIDO_NNTP_Echomail((array) $config['fidonet_excluded'], $domain, true, (array) $config['fidonet_read_only']);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $source = new CM_FIDO_NNTP_Catalog($sources);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $clients = [];
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $attempts = [];
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $nextStatus = 0;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $statusPath = CM_FIDO_NNTP_Settings::statusPath();

    while (true) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $now = time();
        if ($now >= $nextStatus) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $tmp = $statusPath . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode(['at' => $now, 'listeners' => $labels])) !== false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- NNTP uses live client sockets and atomic local status updates.
                @rename($tmp, $statusPath);
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $nextStatus = $now + 20;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $attempts = array_filter($attempts, static fn(array $rate): bool => $rate['until'] > $now);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $read = array_column($listeners, 'socket');
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $write = [];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        foreach ($clients as $id => &$client) {
            if ($now - $client['last'] >= ($client['tls'] ? 10 : 180)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- NNTP uses live client sockets and atomic local status updates.
                fclose($client['socket']);
                unset($clients[$id]);
                continue;
            }
            if (!$client['session']->closing && strlen($client['input']) < 4096) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $read[] = $client['socket'];
            }
            if ($client['output'] !== '' || $client['response'] !== null) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $write[] = $client['socket'];
            }
        }
        unset($client);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $except = null;
        if (@stream_select($read, $write, $except, 0, 200000) === false) {
            usleep(50000);
            continue;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        foreach ($read as $socket) {
            $id = (int) $socket;
            if (isset($listeners[$id])) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $connection = @stream_socket_accept($socket, 0, $remote);
                if (!$connection) {
                    continue;
                }
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $ip = trim(substr((string) $remote, 0, strrpos((string) $remote, ':') ?: 0), '[]');
                if (count($clients) >= 24 || count(array_filter($clients, static fn(array $c): bool => $c['ip'] === $ip)) >= 6) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- NNTP uses live client sockets and atomic local status updates.
                    fclose($connection);
                    continue;
                }
                stream_set_blocking($connection, false);
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $tls = $listeners[$id]['tls'];
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $session = new CM_FIDO_NNTP_Session($source, static function (string $name, string $pass) use (&$attempts, $ip): int {
                        $now = time();
                        $rate = $attempts[$ip] ?? ['until' => 0, 'count' => 0];
                        if ($rate['until'] <= $now) {
                            $rate = ['until' => $now + 60, 'count' => 0];
                        }
                        if ($rate['count'] >= 6 || (count($attempts) >= 4096 && !isset($attempts[$ip]))) {
                            return 0;
                        }
                        $attempts[$ip] = ['until' => $rate['until'], 'count' => $rate['count'] + 1];
                        $user = wp_authenticate($name, $pass);
                        if (is_wp_error($user) || !user_can($user, 'read')) {
                            return 0;
                        }
                        unset($attempts[$ip]);
                        return (int) $user->ID;
                });
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $clients[(int) $connection] = [
                    'socket' => $connection, 'tls' => $tls, 'ip' => $ip, 'last' => $now,
                    'input' => '', 'output' => $tls ? '' : $session->greeting(), 'response' => null, 'session' => $session,
                ];
                continue;
            }
            if (!isset($clients[$id])) {
                continue;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $client = &$clients[$id];
            if ($client['tls']) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $result = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
                    | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER') ? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER : 0));
                if ($result === true) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['tls'] = false;
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['output'] = $client['session']->greeting();
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['last'] = $now;
                } elseif ($result === false) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- NNTP uses live client sockets and atomic local status updates.
                    fclose($socket);
                    unset($clients[$id]);
                }
                unset($client);
                continue;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- NNTP uses live client sockets and atomic local status updates. This variable belongs to the standalone CLI entry point.
            $data = @fread($socket, 4096);
            if ($data === false || ($data === '' && feof($socket))) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- NNTP uses live client sockets and atomic local status updates.
                fclose($socket);
                unset($clients[$id]);
            } elseif ($data !== '') {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $client['last'] = $now;
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $client['input'] .= $data;
            }
            unset($client);
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        foreach ($clients as $id => &$client) {
            if ($client['tls']) {
                continue;
            }
            if ($client['response'] === null && strlen($client['output']) < 4096 && !$client['session']->closing) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $end = strpos($client['input'], "\n");
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $limit = $client['session']->lineLimit();
                if (($end === false && strlen($client['input']) > $limit) || ($end !== false && $end > $limit)) {
                    $client['session']->closing = true;
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['output'] .= "501 Command too long\r\n";
                } elseif ($end !== false) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $line = rtrim(substr($client['input'], 0, $end), "\r");
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['input'] = substr($client['input'], $end + 1);
                    if (($end === 0 && $limit === 511) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $line)) {
                        if ($limit === 511) {
                            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                            $client['output'] .= "501 Invalid command\r\n";
                        } else {
                            $client['session']->closing = true;
                            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                            $client['output'] .= "441 Invalid article data\r\n";
                        }
                    } else {
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                        $client['response'] = $client['session']->command($line);
                    }
                }
            }
            if ($client['response'] !== null && strlen($client['output']) < 8192) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $response = $client['response'];
                if ($response->valid()) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['output'] .= $response->current();
                    $response->next();
                } else {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['response'] = null;
                }
            }
            if ($client['output'] !== '' && in_array($client['socket'], $write, true)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- NNTP uses live client sockets and atomic local status updates. This variable belongs to the standalone CLI entry point.
                $written = @fwrite($client['socket'], substr($client['output'], 0, 8192));
                if ($written === false) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['response'] = null;
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['output'] = '';
                    $client['session']->closing = true;
                } elseif ($written > 0) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['output'] = substr($client['output'], $written);
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                    $client['last'] = $now;
                }
            }
            if ($client['session']->closing && $client['output'] === '' && $client['response'] === null) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- NNTP uses live client sockets and atomic local status updates.
                fclose($client['socket']);
                unset($clients[$id]);
            }
        }
        unset($client);
    }
} catch (Throwable $error) {
    fprintf(STDERR, '%s', 'NNTP worker failed: ' . $error->getMessage() . "\n");
    exit(1);
}
