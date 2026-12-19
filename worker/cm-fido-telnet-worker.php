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
        fprintf(STDOUT, '%s', gmdate('c') . ' ' . $event . ($id > 0 ? ' session=' . $id : '')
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
            if ($client['session']->idleExpired($now, CM_FIDO_TELNET_IDLE_SECONDS)
                || ($now - $client['last_write'] >= 30 && $client['session']->output !== '')
                || ($client['session']->closing && $client['session']->output === '')) {
                $client['session']->end();
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the disconnected client socket.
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
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the idle client socket.
                fclose($client['socket']);
                unset($webClients[$key]);
                cm_fido_telnet_log($logging, 'terminal_closed_web', $client['id']);
            }
        }

        if ($now !== $lastMonitorRead) {
            $lastMonitorRead = $now;
            $snapshots = [];
            $radioPorts = null;
            $sessions = array_column($clients, 'session');
            foreach ($webClients as $client) {
                $session = $client['connection']->session();
                if ($session !== null) {
                    $sessions[] = $session;
                }
            }
            foreach ($sessions as $session) {
                foreach ($session->monitorPorts() as $port) {
                    if (!array_key_exists($port, $snapshots)) {
                        $path = $monitorPath;
                        if ($port !== 1) {
                            $radioPorts ??= CM_FIDO_KISS_Port_Settings::ports();
                            $directory = match ($radioPorts[$port]['driver'] ?? '') {
                                'vara' => CM_FIDO_KISS_Port_Settings::varaStateDirectory(),
                                'js8', 'js8net' => CM_FIDO_KISS_Port_Settings::js8StateDirectory(),
                                default => null,
                            };
                            $path = CM_FIDO_KISS_Port_Status::monitorPath($port, $directory);
                        }
                        $snapshots[$port] = CM_FIDO_KISS_Port_Status::monitorSnapshot($path);
                    }
                    if ($snapshots[$port] !== null) {
                        $session->monitor($snapshots[$port], $port);
                    }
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
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send the refusal directly on the newly accepted socket.
                    @fwrite($accepted, $reply);
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the refused connection socket.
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
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the nonblocking web terminal socket.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the nonblocking terminal socket.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve partial writes on the nonblocking terminal socket.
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
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s,%s,%s,%s,%s)",
        $wpdb->options, CM_FIDO_Packet_Mail_Settings::OPTION_NAME, CM_FIDO_Terminal_Callers::OPTION, CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION,
        CM_FIDO_Door_Settings::OPTION, CM_FIDO_Terminal_Screens::OPTION, CM_FIDO_Settings::OPTION_NAME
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
            fprintf(STDERR, "Web terminal unavailable: CM_FIDO_WEB_TERMINAL_PORT is invalid.\n");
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
                fprintf(STDERR, "Port 2 %s listener unavailable: %s is already in use.\n", $kind, $address);
                continue;
            }
            foreach ($opened as $resource) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a staged listener socket after a bind conflict.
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
                    fprintf(STDERR, "Port 2 %s listener unavailable at %s: %s\n", $kind, $address, $error);
                    continue;
                }
                foreach ($opened as $resource) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a staged listener socket after a failed bind.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close a retired listener socket after a settings change.
            fclose($resource);
        }
    }
    foreach ($opened as $kind => $resource) {
        fprintf(STDOUT, "Port 2 %s listening at %s\n", $kind, $active[$kind]);
    }
    return [$next, $active];
}

// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The PHP CLI supplies the entry-point path before WordPress loads. realpath() compares it to this worker file.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

try {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $options = getopt('', ['help', 'wp-path:', 'server-name:', 'bind:', 'ssh-port']);
    if (isset($options['help'])) {
        fprintf(STDOUT, "Usage: php cm-fido-telnet-worker.php [--wp-path=PATH] [--server-name=HOST] [--bind=IP] [--ssh-port]\n");
        exit(0);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $bind = $options['bind'] ?? (getenv('CM_FIDO_TELNET_BIND') ?: '0.0.0.0');
    if (!is_string($bind) || filter_var($bind, FILTER_VALIDATE_IP) === false) {
        throw new RuntimeException('Port 2 bind address must be an IPv4 or IPv6 address.');
    }
    cm_fido_telnet_load_wordpress(
        (string) ($options['wp-path'] ?? getenv('WP_ROOT')),
        (string) ($options['server-name'] ?? (getenv('WP_SERVER_NAME') ?: 'localhost'))
    );
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $system = get_option('cm_fido_settings', []);
    if (!class_exists('CM_FIDO_Packet_Mail_Settings') || empty($system['enable_packet_mail'])) {
        throw new RuntimeException('Enable Amateur Radio Packet Mail before starting Port 2.');
    }
    CM_FIDO_Door_Settings::reload(get_option(CM_FIDO_Door_Settings::OPTION, []));
    CM_FIDO_Terminal_Screens::reload((array) get_option(CM_FIDO_Terminal_Screens::OPTION, []), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $stored = get_option('cm_fido_packet_mail_config', []);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $config = array_replace_recursive(CM_FIDO_Packet_Mail_Settings::defaults(), (array) $stored);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $port = $config['port2'];
    if (isset($options['ssh-port'])) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $sshPort = filter_var($port['sshprt'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($sshPort === false) {
            throw new RuntimeException('Save a valid SSHPRT value in Packet Mail Settings.');
        }
        fprintf(STDOUT, "%d\n", $sshPort);
        exit(0);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $addresses = cm_fido_telnet_addresses($bind, $port);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $limit = cm_fido_telnet_limit($port);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $station = cm_fido_telnet_station($config);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    [$listeners, $bound] = cm_fido_telnet_listeners($addresses);
    CM_FIDO_Web_Terminal::useWorkerSetting(isset($listeners['web']));
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $socketPath = getenv('CM_FIDO_SSH_SOCKET');
    if (is_string($socketPath) && $socketPath !== '') {
        if (file_exists($socketPath)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the verified stale Unix socket at the configured path.
            if (filetype($socketPath) !== 'socket' || !unlink($socketPath)) {
                throw new RuntimeException('Could not remove the stale Port 2 SSH socket.');
            }
        }
        // Restrict the socket at creation, then let the bridge group connect.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $previousMask = umask(0077);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $sshListener = @stream_socket_server('unix://' . $socketPath, $errno, $error);
        umask($previousMask);
        if ($sshListener === false) {
            throw new RuntimeException('Could not open the Port 2 SSH socket: ' . $error);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chgrp, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set the local Unix socket group and mode for the SSH bridge.
        if (!chgrp($socketPath, 'cm-fido-terminal') || !chmod($socketPath, 0660)) {
            throw new RuntimeException('Could not set the Port 2 SSH socket permissions.');
        }
        stream_set_blocking($sshListener, false);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $listeners['ssh'] = $sshListener;
        fprintf(STDOUT, "Port 2 SSH bridge ready\n");
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $previous = $config;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $lastError = '';
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $reload = static function (array $listeners) use ($bind, &$previous, &$bound, &$lastError): ?array {
        try {
            $saved = cm_fido_telnet_reload_options();
            CM_FIDO_Door_Settings::reload($saved[CM_FIDO_Door_Settings::OPTION] ?? []);
            CM_FIDO_Terminal_Screens::reload((array) ($saved[CM_FIDO_Terminal_Screens::OPTION] ?? []), (array) ($saved[CM_FIDO_Settings::OPTION_NAME] ?? []));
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
            fprintf(STDOUT, "Port 2 settings reloaded.\n");
            return [$listeners, $station, $limit, !empty($port['logging'])];
        } catch (Throwable $error) {
            $message = $error->getMessage();
            if ($message !== $lastError) {
                fprintf(STDERR, "Port 2 settings reload deferred: %s\n", $message);
            }
            $lastError = $message;
            return null;
        }
    };
    cm_fido_telnet_run($listeners, $station, $limit, !empty($port['logging']), $reload);
} catch (Throwable $error) {
    fprintf(STDERR, "Port 2 startup or listener failure: %s\n", $error->getMessage());
    exit(1);
}
