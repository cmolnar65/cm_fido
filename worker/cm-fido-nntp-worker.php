#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-nntp-packet.php';
require_once __DIR__ . '/class-cm-fido-nntp-echomail.php';
require_once __DIR__ . '/class-cm-fido-nntp-catalog.php';
require_once __DIR__ . '/class-cm-fido-nntp-session.php';

$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-nntp-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}

try {
    $root = $options['wp-path'] ?? getenv('WP_ROOT');
    if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
        throw new RuntimeException('Set WP_ROOT or pass the WordPress directory with --wp-path.');
    }
    $host = getenv('WP_SERVER_NAME') ?: 'localhost';
    $_SERVER['HTTP_HOST'] = $host;
    $_SERVER['SERVER_NAME'] = $host;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['SERVER_PORT'] = '443';
    $_SERVER['HTTPS'] = 'on';
    define('WP_USE_THEMES', false);
    require rtrim($root, '/') . '/wp-load.php';
    if (!class_exists('CM_FIDO_NNTP_Settings')) {
        throw new RuntimeException('Fido For WordPress is unavailable.');
    }
    $config = CM_FIDO_NNTP_Settings::settings();
    $listeners = [];
    foreach (['port' => false, 'tls_port' => true] as $field => $tls) {
        $port = (int) $config[$field];
        if ($port === 0) {
            continue;
        }
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid NNTP listener port.');
        }
        if ($tls && (!extension_loaded('openssl') || !is_readable($config['cert']) || !is_readable($config['key']))) {
            throw new RuntimeException('The NNTP TLS listener needs OpenSSL and a readable certificate and key.');
        }
        $bind = $tls && !empty($config['remote']) ? '0.0.0.0' : '127.0.0.1';
        $context = stream_context_create($tls ? ['ssl' => [
            'local_cert' => $config['cert'], 'local_pk' => $config['key'],
            'disable_compression' => true, 'verify_peer' => false,
        ]] : []);
        $socket = @stream_socket_server('tcp://' . $bind . ':' . $port, $code, $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if (!$socket) {
            throw new RuntimeException('Unable to bind NNTP on ' . $bind . ':' . $port . '.');
        }
        stream_set_blocking($socket, false);
        $listeners[(int) $socket] = ['socket' => $socket, 'tls' => $tls, 'label' => $bind . ':' . $port . ($tls ? ' (TLS)' : '')];
    }
    if (!$listeners) {
        fwrite(STDOUT, "NNTP is disabled. Configure a listener port in Packet Settings.\n");
        exit;
    }
    $labels = array_column($listeners, 'label');
    fwrite(STDOUT, 'NNTP listening on ' . implode(', ', $labels) . "\n");
    $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    $sources = ['packet' => new CM_FIDO_NNTP_Packet((array) $config['areas'], $domain)];
    if (!empty($config['echo_enabled'])) {
        $sources['fidonet'] = new CM_FIDO_NNTP_Echomail((array) $config['echo_areas'], $domain);
    }
    $source = new CM_FIDO_NNTP_Catalog($sources);
    $clients = [];
    $attempts = [];
    $nextStatus = 0;
    $statusPath = CM_FIDO_NNTP_Settings::statusPath();

    while (true) {
        $now = time();
        if ($now >= $nextStatus) {
            $tmp = $statusPath . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode(['at' => $now, 'listeners' => $labels])) !== false) {
                @rename($tmp, $statusPath);
            }
            $nextStatus = $now + 20;
            $attempts = array_filter($attempts, static fn(array $rate): bool => $rate['until'] > $now);
        }
        $read = array_column($listeners, 'socket');
        $write = [];
        foreach ($clients as $id => &$client) {
            if ($now - $client['last'] >= ($client['tls'] ? 10 : 180)) {
                fclose($client['socket']);
                unset($clients[$id]);
                continue;
            }
            if (!$client['session']->closing && strlen($client['input']) < 4096) {
                $read[] = $client['socket'];
            }
            if ($client['output'] !== '' || $client['response'] !== null) {
                $write[] = $client['socket'];
            }
        }
        unset($client);
        $except = null;
        if (@stream_select($read, $write, $except, 0, 200000) === false) {
            usleep(50000);
            continue;
        }
        foreach ($read as $socket) {
            $id = (int) $socket;
            if (isset($listeners[$id])) {
                $connection = @stream_socket_accept($socket, 0, $remote);
                if (!$connection) {
                    continue;
                }
                $ip = explode(':', (string) $remote, 2)[0];
                if (count($clients) >= 24 || count(array_filter($clients, static fn(array $c): bool => $c['ip'] === $ip)) >= 6) {
                    fclose($connection);
                    continue;
                }
                stream_set_blocking($connection, false);
                $tls = $listeners[$id]['tls'];
                $clients[(int) $connection] = [
                    'socket' => $connection, 'tls' => $tls, 'ip' => $ip, 'last' => $now,
                    'input' => '', 'output' => $tls ? '' : "201 Packet NNTP reader ready\r\n", 'response' => null,
                    'session' => new CM_FIDO_NNTP_Session($source, static function (string $name, string $pass) use (&$attempts, $ip): bool {
                        $now = time();
                        $rate = $attempts[$ip] ?? ['until' => 0, 'count' => 0];
                        if ($rate['until'] <= $now) {
                            $rate = ['until' => $now + 60, 'count' => 0];
                        }
                        if ($rate['count'] >= 6 || (count($attempts) >= 4096 && !isset($attempts[$ip]))) {
                            return false;
                        }
                        $attempts[$ip] = ['until' => $rate['until'], 'count' => $rate['count'] + 1];
                        $user = wp_authenticate($name, $pass);
                        if (is_wp_error($user) || !user_can($user, 'read')) {
                            return false;
                        }
                        unset($attempts[$ip]);
                        return true;
                    }),
                ];
                continue;
            }
            if (!isset($clients[$id])) {
                continue;
            }
            $client = &$clients[$id];
            if ($client['tls']) {
                $result = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
                    | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER') ? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER : 0));
                if ($result === true) {
                    $client['tls'] = false;
                    $client['output'] = "201 Packet NNTP reader ready\r\n";
                    $client['last'] = $now;
                } elseif ($result === false) {
                    fclose($socket);
                    unset($clients[$id]);
                }
                unset($client);
                continue;
            }
            $data = @fread($socket, 4096);
            if ($data === false || ($data === '' && feof($socket))) {
                fclose($socket);
                unset($clients[$id]);
            } elseif ($data !== '') {
                $client['last'] = $now;
                $client['input'] .= $data;
            }
            unset($client);
        }

        foreach ($clients as $id => &$client) {
            if ($client['tls']) {
                continue;
            }
            if ($client['response'] === null && strlen($client['output']) < 4096 && !$client['session']->closing) {
                $end = strpos($client['input'], "\n");
                if (($end === false && strlen($client['input']) > 511) || ($end !== false && $end > 511)) {
                    $client['session']->closing = true;
                    $client['output'] .= "501 Command too long\r\n";
                } elseif ($end !== false) {
                    $line = rtrim(substr($client['input'], 0, $end), "\r");
                    $client['input'] = substr($client['input'], $end + 1);
                    if ($end === 0 || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $line)) {
                        $client['output'] .= "501 Invalid command\r\n";
                    } else {
                        $client['response'] = $client['session']->command($line);
                    }
                }
            }
            if ($client['response'] !== null && strlen($client['output']) < 8192) {
                $response = $client['response'];
                if ($response->valid()) {
                    $client['output'] .= $response->current();
                    $response->next();
                } else {
                    $client['response'] = null;
                }
            }
            if ($client['output'] !== '' && in_array($client['socket'], $write, true)) {
                $written = @fwrite($client['socket'], substr($client['output'], 0, 8192));
                if ($written === false) {
                    $client['response'] = null;
                    $client['output'] = '';
                    $client['session']->closing = true;
                } elseif ($written > 0) {
                    $client['output'] = substr($client['output'], $written);
                    $client['last'] = $now;
                }
            }
            if ($client['session']->closing && $client['output'] === '' && $client['response'] === null) {
                fclose($client['socket']);
                unset($clients[$id]);
            }
        }
        unset($client);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'NNTP worker failed: ' . $error->getMessage() . "\n");
    exit(1);
}
