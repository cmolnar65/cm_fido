<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-packet-terminal-session.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-data.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-activity.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-auth.php';
require_once __DIR__ . '/class-cm-fido-web-terminal-connection.php';

const CM_FIDO_TELNET_IDLE_SECONDS = 900;

function cm_fido_telnet_load_wordpress(string $path, string $serverName): void
{
    $root = realpath($path !== '' ? $path : __DIR__ . '/../../../..');
    if ($root === false || !is_file($root . '/wp-load.php')) {
        throw new RuntimeException('Set WP_ROOT or pass --wp-path to the WordPress installation.');
    }
    $_SERVER['SERVER_NAME'] = $serverName;
    $_SERVER['HTTP_HOST'] = $serverName;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTPS'] = 'on';
    require_once __DIR__ . '/wordpress-bootstrap-guard.php';
    $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
    try {
        require_once $root . '/wp-load.php';
    } finally {
        $finishBootstrap();
    }
}

function cm_fido_telnet_log(bool $enabled, string $event, int $id = 0, ?string $terminalType = null): void
{
    if ($enabled) {
        fwrite(STDOUT, gmdate('c') . ' ' . $event . ($id > 0 ? ' session=' . $id : '')
            . ($terminalType !== null ? ' terminal_type=' . $terminalType : '') . "\n");
    }
}

/** Multiplex bounded terminal sessions; no client owns the worker's input loop. */
function cm_fido_telnet_run(array $listeners, array $station, int $limit, bool $logging, callable $reload): void
{
    $clients = [];
    $webClients = [];
    $nextId = 0;
    $lastMonitorRead = 0;
    $monitorPath = getenv('CM_FIDO_PORT1_MONITOR') ?: dirname($station['status_path']) . '/ax25-monitor.json';
    $nextReload = time() + 10;
    while (true) {
        $now = time();
        if ($now >= $nextReload) {
            $nextReload = $now + 10;
            $updated = $reload($listeners);
            if ($updated !== null) {
                [$listeners, $station, $limit, $logging] = $updated;
            }
        }
        foreach ($clients as $key => $client) {
            if ($client['session']->output === '') {
                $clients[$key]['last_write'] = $now;
                $client['last_write'] = $now;
            }
            $client['session']->tick();
            if (($now - $client['session']->lastInput >= CM_FIDO_TELNET_IDLE_SECONDS
                    && !$client['session']->wantsMonitor())
                || ($now - $client['last_write'] >= 30 && $client['session']->output !== '')
                || ($client['session']->closing && $client['session']->output === '')) {
                $client['session']->end();
                fclose($client['socket']);
                unset($clients[$key]);
                cm_fido_telnet_log($logging, 'terminal_closed', $client['id']);
            }
        }

        foreach ($webClients as $key => $client) {
            try {
                $client['connection']->tick($now);
            } catch (Throwable $error) {
                $client['connection']->abort($now);
                cm_fido_telnet_log($logging, 'terminal_web_session_error', $client['id']);
            }
            if ($client['connection']->finished($now)) {
                $client['connection']->end();
                fclose($client['socket']);
                unset($webClients[$key]);
                cm_fido_telnet_log($logging, 'terminal_closed_web', $client['id']);
            }
        }

        if ($now !== $lastMonitorRead) {
            $lastMonitorRead = $now;
            $snapshots = [];
            $sessions = array_column($clients, 'session');
            foreach ($webClients as $client) {
                $session = $client['connection']->session();
                if ($session !== null) {
                    $sessions[] = $session;
                }
            }
            foreach ($sessions as $session) {
                $port = $session->monitorPort();
                if ($port === null) {
                    continue;
                }
                if (!array_key_exists($port, $snapshots)) {
                    $path = $port === 1 ? $monitorPath : CM_FIDO_KISS_Port_Status::monitorPath($port);
                    $snapshots[$port] = CM_FIDO_KISS_Port_Status::monitorSnapshot($path);
                }
                if ($snapshots[$port] !== null) {
                    $session->monitor($snapshots[$port]);
                }
            }
        }

        $read = array_values($listeners);
        $write = [];
        foreach ($clients as $client) {
            if (!$client['session']->closing) {
                $read[] = $client['socket'];
            }
            if ($client['session']->output !== '') {
                $write[] = $client['socket'];
            }
        }
        foreach ($webClients as $client) {
            if ($client['connection']->wantsRead()) {
                $read[] = $client['socket'];
            }
            if ($client['connection']->wantsWrite()) {
                $write[] = $client['socket'];
            }
        }
        $except = null;
        if (@stream_select($read, $write, $except, 0, 250000) === false) {
            throw new RuntimeException('Could not wait for Port 2 socket activity.');
        }

        foreach ($read as $socket) {
            $listenerType = array_search($socket, $listeners, true);
            if ($listenerType !== false) {
                $accepted = @stream_socket_accept($socket, 0, $remote);
                if ($accepted === false) {
                    continue;
                }
                stream_set_blocking($accepted, false);
                if (count($clients) + count($webClients) >= $limit) {
                    $reply = $listenerType === 'web' ? "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"
                        : ($listenerType === 'telnet' ? "No Free Sessions\r\n" : "No Free Sessions\n");
                    @fwrite($accepted, $reply);
                    fclose($accepted);
                    cm_fido_telnet_log($logging, 'terminal_capacity_reached');
                    continue;
                }
                if ($listenerType === 'web') {
                    $webClients[(int) $accepted] = [
                        'socket' => $accepted,
                        'id' => ++$nextId,
                        'connection' => new CM_FIDO_Web_Terminal_Connection($station, $now),
                    ];
                    cm_fido_telnet_log($logging, 'terminal_opened_web', $nextId);
                    continue;
                }
                $clients[(int) $accepted] = [
                    'socket' => $accepted,
                    'id' => ++$nextId,
                    'last_write' => $now,
                    'session' => new CM_FIDO_Packet_Terminal_Session(
                        $station, $listenerType === 'telnet', (string) preg_replace('/:\d+$/D', '', $remote ?? ''),
                        false, $listenerType === 'bpqterm', '', 0,
                        in_array($listenerType, ['telnet', 'ssh'], true) ? $listenerType : ''
                    ),
                ];
                cm_fido_telnet_log($logging, 'terminal_opened_' . $listenerType, $nextId);
                continue;
            }

            if (isset($webClients[(int) $socket])) {
                $connection = $webClients[(int) $socket]['connection'];
                $input = @fread($socket, 4096);
                if ($input !== false && $input !== '') {
                    try {
                        $connection->receive($input, $now);
                    } catch (Throwable $error) {
                        $connection->abort($now);
                        cm_fido_telnet_log($logging, 'terminal_web_input_error', $webClients[(int) $socket]['id']);
                    }
                } elseif ($input === false || feof($socket)) {
                    $connection->abort($now);
                }
                continue;
            }
            $client = $clients[(int) $socket];
            $session = $client['session'];
            $input = @fread($socket, 4096);
            if ($input !== false && $input !== '') {
                $previousType = $session->terminalType();
                $session->receive($input);
                $terminalType = $session->terminalType();
                if ($previousType === null && $terminalType !== null) {
                    cm_fido_telnet_log($logging, 'terminal_type_reported', $client['id'], $terminalType);
                }
            } elseif ($input === false || feof($socket)) {
                $session->closing = true;
                $session->output = '';
            }
        }

        foreach ($write as $socket) {
            if (isset($webClients[(int) $socket])) {
                $webClients[(int) $socket]['connection']->writeTo($socket, $now);
                continue;
            }
            $session = $clients[(int) $socket]['session'];
            if ($session->output === '') {
                continue;
            }
            $written = @fwrite($socket, substr($session->output, 0, 4096));
            if ($written === false) {
                $session->closing = true;
                $session->output = '';
            } elseif ($written > 0) {
                $session->output = substr($session->output, $written);
                $clients[(int) $socket]['last_write'] = $now;
            }
        }
    }
}

function cm_fido_telnet_reload_options(): array
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name IN (%s,%s,%s,%s)",
        CM_FIDO_Packet_Mail_Settings::OPTION_NAME, CM_FIDO_Terminal_Callers::OPTION, CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION,
        CM_FIDO_Door_Settings::OPTION
    ), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('Cannot read current terminal settings.');
    }
    $saved = [];
    foreach ($rows as $row) {
        $saved[$row['option_name']] = maybe_unserialize($row['option_value']);
    }
    return $saved;
}

function cm_fido_telnet_limit(array $port): int
{
    $limit = filter_var($port['maxsessions'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 26]]);
    if ($limit === false) {
        throw new RuntimeException('Save a valid MAXSESSIONS value in Terminal Settings.');
    }
    return $limit;
}

function cm_fido_telnet_station(array $config): array
{
    $port = $config['port2'];
    $call = strtoupper(trim((string) $config['nodecall']));
    if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $call)) {
        throw new RuntimeException('Save a valid NODECALL in Packet Mail Settings.');
    }
    $alias = strtoupper(trim((string) $config['nodealias']));
    return [
        'node' => preg_match('/^[A-Z0-9]{1,10}$/D', $alias) ? $alias . ':' . $call : $call,
        'bbs' => explode('-', $call, 2)[0],
        'welcome' => (string) $config['ctext'],
        'info' => (string) $config['infomsg'],
        'port_id' => (string) $port['port_id'],
        'port1_id' => (string) $config['port1']['port_id'],
        'status_path' => getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json',
        'mheard' => !empty($config['port1']['mheard']),
        'port2_mheard' => !empty($port['mheard']),
        'version' => (string) CM_FIDO_VERSION,
        'close_on_disconnect' => !empty($port['close_on_disconnect']),
        'terminal_colors' => (array) ($port['terminal_colors'] ?? []),
        'ansi_login' => CM_FIDO_Telnet_Login_Screen::configured((array) ($port['ansi_login'] ?? [])),
    ];
}

function cm_fido_telnet_addresses(string $bind, array $port): array
{
    $host = strpos($bind, ':') === false ? $bind : '[' . $bind . ']';
    $number = filter_var($port['tcpport'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($number === false) {
        throw new RuntimeException('Save a valid TCPPORT value in Packet Mail.');
    }
    $addresses = ['telnet' => "tcp://{$host}:{$number}"];
    $monitor = filter_var($port['fbbport'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]);
    if ($monitor > 0) {
        $addresses['bpqterm'] = "tcp://{$host}:{$monitor}";
    }
    if (!empty($port['web_terminal'])) {
        $web = filter_var(getenv('CM_FIDO_WEB_TERMINAL_PORT') ?: '8024', FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($web === false) {
            fwrite(STDERR, "Web terminal unavailable: CM_FIDO_WEB_TERMINAL_PORT is invalid.\n");
        } else {
            $addresses['web'] = "tcp://127.0.0.1:{$web}";
        }
    }
    return $addresses;
}

/** Open replacements before releasing existing sockets. Accepted clients are independent. */
function cm_fido_telnet_listeners(array $addresses, array $listeners = [], array $bound = []): array
{
    $starting = $listeners === [];
    $next = array_intersect_key($listeners, ['ssh' => true]);
    $opened = [];
    $active = [];
    foreach ($addresses as $kind => $address) {
        if (in_array($address, $active, true)) {
            if ($starting && $kind !== 'telnet') {
                fwrite(STDERR, "Port 2 {$kind} listener unavailable: {$address} is already in use.\n");
                continue;
            }
            foreach ($opened as $resource) {
                fclose($resource);
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Listener failures are written to the CLI error stream.
            throw new RuntimeException("Port 2 listeners cannot share {$address}.");
        }
        $existing = array_search($address, $bound, true);
        if ($existing !== false) {
            $next[$kind] = $listeners[$existing];
        } else {
            $socket = @stream_socket_server($address, $errno, $error);
            if ($socket === false) {
                if ($starting && $kind !== 'telnet') {
                    fwrite(STDERR, "Port 2 {$kind} listener unavailable at {$address}: {$error}\n");
                    continue;
                }
                foreach ($opened as $resource) {
                    fclose($resource);
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Listener failures are written to the CLI error stream.
                throw new RuntimeException("Cannot open {$kind} listener at {$address}: {$error}");
            }
            stream_set_blocking($socket, false);
            $next[$kind] = $opened[$kind] = $socket;
        }
        $active[$kind] = $address;
    }
    foreach ($listeners as $resource) {
        if (!in_array($resource, $next, true)) {
            fclose($resource);
        }
    }
    foreach ($opened as $kind => $resource) {
        fwrite(STDOUT, "Port 2 {$kind} listening at {$active[$kind]}\n");
    }
    return [$next, $active];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

try {
    $options = getopt('', ['help', 'wp-path:', 'server-name:', 'bind:', 'ssh-port']);
    if (isset($options['help'])) {
        fwrite(STDOUT, "Usage: php cm-fido-telnet-worker.php [--wp-path=PATH] [--server-name=HOST] [--bind=IP] [--ssh-port]\n");
        exit(0);
    }
    $bind = $options['bind'] ?? (getenv('CM_FIDO_TELNET_BIND') ?: '0.0.0.0');
    if (!is_string($bind) || filter_var($bind, FILTER_VALIDATE_IP) === false) {
        throw new RuntimeException('Port 2 bind address must be an IPv4 or IPv6 address.');
    }
    cm_fido_telnet_load_wordpress(
        (string) ($options['wp-path'] ?? getenv('WP_ROOT')),
        (string) ($options['server-name'] ?? (getenv('WP_SERVER_NAME') ?: 'localhost'))
    );
    $system = get_option('cm_fido_settings', []);
    if (!class_exists('CM_FIDO_Packet_Mail_Settings') || empty($system['enable_packet_mail'])) {
        throw new RuntimeException('Enable Amateur Radio Packet Mail before starting Port 2.');
    }
    CM_FIDO_Door_Settings::reload(get_option(CM_FIDO_Door_Settings::OPTION, []));
    $stored = get_option('cm_fido_packet_mail_config', []);
    $config = array_replace_recursive(CM_FIDO_Packet_Mail_Settings::defaults(), (array) $stored);
    $port = $config['port2'];
    if (isset($options['ssh-port'])) {
        $sshPort = filter_var($port['sshprt'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($sshPort === false) {
            throw new RuntimeException('Save a valid SSHPRT value in Packet Mail Settings.');
        }
        fwrite(STDOUT, $sshPort . "\n");
        exit(0);
    }
    $addresses = cm_fido_telnet_addresses($bind, $port);
    $limit = cm_fido_telnet_limit($port);
    $station = cm_fido_telnet_station($config);
    [$listeners, $bound] = cm_fido_telnet_listeners($addresses);
    CM_FIDO_Web_Terminal::useWorkerSetting(isset($listeners['web']));
    $socketPath = getenv('CM_FIDO_SSH_SOCKET');
    if (is_string($socketPath) && $socketPath !== '') {
        if (file_exists($socketPath)) {
            if (filetype($socketPath) !== 'socket' || !unlink($socketPath)) {
                throw new RuntimeException('Could not remove the stale Port 2 SSH socket.');
            }
        }
        // Restrict the socket at creation, then let the bridge group connect.
        $previousMask = umask(0077);
        $sshListener = @stream_socket_server('unix://' . $socketPath, $errno, $error);
        umask($previousMask);
        if ($sshListener === false) {
            throw new RuntimeException('Could not open the Port 2 SSH socket: ' . $error);
        }
        if (!chgrp($socketPath, 'cm-fido-terminal') || !chmod($socketPath, 0660)) {
            throw new RuntimeException('Could not set the Port 2 SSH socket permissions.');
        }
        stream_set_blocking($sshListener, false);
        $listeners['ssh'] = $sshListener;
        fwrite(STDOUT, "Port 2 SSH bridge ready\n");
    }
    $previous = $config;
    $lastError = '';
    $reload = static function (array $listeners) use ($bind, &$previous, &$bound, &$lastError): ?array {
        try {
            $saved = cm_fido_telnet_reload_options();
            CM_FIDO_Door_Settings::reload($saved[CM_FIDO_Door_Settings::OPTION] ?? []);
            CM_FIDO_Terminal_Callers::useWorkerSetting(!empty($saved[CM_FIDO_Terminal_Callers::OPTION]),
                $saved[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION] ?? null);
            $next = array_replace_recursive(CM_FIDO_Packet_Mail_Settings::defaults(),
                (array) ($saved[CM_FIDO_Packet_Mail_Settings::OPTION_NAME] ?? []));
            if ($next === $previous) {
                $lastError = '';
                return null;
            }
            $port = $next['port2'];
            $station = cm_fido_telnet_station($next);
            $limit = cm_fido_telnet_limit($port);
            $addresses = cm_fido_telnet_addresses($bind, $port);
            $requested = cm_fido_telnet_addresses($bind, $previous['port2']);
            if ($addresses !== $requested) {
                [$listeners, $bound] = cm_fido_telnet_listeners($addresses, $listeners, $bound);
            }
            CM_FIDO_Web_Terminal::useWorkerSetting(isset($listeners['web']));
            $previous = $next;
            $lastError = '';
            fwrite(STDOUT, "Port 2 settings reloaded.\n");
            return [$listeners, $station, $limit, !empty($port['logging'])];
        } catch (Throwable $error) {
            $message = $error->getMessage();
            if ($message !== $lastError) {
                fwrite(STDERR, 'Port 2 settings reload deferred: ' . $message . "\n");
            }
            $lastError = $message;
            return null;
        }
    };
    cm_fido_telnet_run($listeners, $station, $limit, !empty($port['logging']), $reload);
} catch (Throwable $error) {
    fwrite(STDERR, 'Port 2 startup or listener failure: ' . $error->getMessage() . "\n");
    exit(1);
}
