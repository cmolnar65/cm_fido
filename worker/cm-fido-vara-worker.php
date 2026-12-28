<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    exit(1);
}

function cm_fido_vara_log(string $event, string $detail = ''): void
{
    fwrite(STDERR, json_encode(['time' => gmdate('c'), 'event' => $event, 'detail' => $detail]) . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write a CLI diagnostic to stderr.
}

function cm_fido_vara_station(array $config): array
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

function cm_fido_vara_run(): void
{
    require_once __DIR__ . '/wordpress-bootstrap-guard.php';
    $root = cm_fido_worker_wp_root((string) (getenv('WP_ROOT') ?: ''));
    if ($root === null) {
        throw new RuntimeException('Set WP_ROOT to the directory containing wp-load.php.');
    }
    $server = (getenv('WP_SERVER_NAME') ?: 'localhost');
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = $server;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTPS'] = 'on';
    $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
    try {
        require_once $root . '/wp-load.php';
    } finally {
        $finishBootstrap();
    }

    if (!class_exists('CM_FIDO_KISS_Port_Settings')) {
        throw new RuntimeException('Activate Anything Goes BBS before starting the VARA worker.');
    }
    require_once __DIR__ . '/class-cm-fido-packet-terminal-session.php';
    require_once __DIR__ . '/class-cm-fido-packet-terminal-data.php';
    require_once __DIR__ . '/class-cm-fido-packet-terminal-activity.php';
    require_once __DIR__ . '/class-cm-fido-packet-terminal-auth.php';
    require_once __DIR__ . '/class-cm-fido-vara-port.php';
    require_once __DIR__ . '/class-cm-fido-kiss-mail-poll.php';
    $state = CM_FIDO_KISS_Port_Settings::varaStateDirectory();
    $lock = fopen($state . '/worker.lock', 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Manage the local descriptor that holds the worker lock.
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not lock the VARA worker state directory.');
    }
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $handler = static function () use (&$stop): void { $stop = true; };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }
    $configured = CM_FIDO_KISS_Port_Settings::ports();
    $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
    $config = array_replace_recursive(CM_FIDO_Packet_Mail_Settings::defaults(),
        (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []));
    $ports = [];
    try {
        foreach ($configured as $number => $port) {
            if (($port['driver'] ?? '') === 'vara' && !empty($port['enabled']) && !empty($system['enable_packet_mail'])) {
                $ports[$number] = new CM_FIDO_VARA_Port($port, cm_fido_vara_station($config),
                    CM_FIDO_KISS_Port_Settings::varaSocketPath((int) $number));
                $spool = $state . '/mail-port-' . $number;
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Create the modem spool with local group permissions and check worker write access.
                if (empty($port['listen_only']) && (is_dir($spool) || @mkdir($spool, 0750)) && !is_link($spool) && is_writable($spool)) {
                    $ports[$number]->enableForwarding($spool, static function (array $event) use ($number): void {
                        cm_fido_vara_log($event['event'], json_encode(['port' => $number] + $event));
                    });
                }
            }
        }
        $nextStatus = 0;
        $nextForwardingRefresh = 0;
        $forwardingRoutes = [];
        do {
            $now = microtime(true);
            if ($now >= $nextForwardingRefresh) {
                $forwardingRoutes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(
                    CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners());
                $nextForwardingRefresh = $now + 60;
            }
            foreach ($ports as $number => $port) {
                $interlocked = false;
                foreach ($ports as $otherNumber => $other) {
                    if ($number !== $otherNumber && $port->group() === $other->group() && $other->reservesRadio()) {
                        $interlocked = true;
                        break;
                    }
                }
                $port->tick($now, $interlocked);
                $port->tickForwarding($forwardingRoutes);
            }
            if ($now >= $nextStatus) {
                CM_FIDO_RF_History::flush('vara');
                CM_FIDO_DB_Diagnostics::flush();
                foreach ($ports as $number => $port) {
                    $port->publishMonitor(CM_FIDO_KISS_Port_Status::monitorPath((int) $number, $state));
                }
                $snapshot = ['updated_at' => gmdate('c'), 'running' => true,
                    'ports' => array_values(array_map(static fn(CM_FIDO_VARA_Port $port): array => $port->status(), $ports))];
                $file = $state . '/status.json';
                if (file_put_contents($file . '.tmp', json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false
                    || !rename($file . '.tmp', $file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish a complete worker state snapshot with an atomic local rename.
                    throw new RuntimeException('Could not publish VARA status.');
                }
                $nextStatus = $now + 1;
            }
            usleep(20000);
        } while (!$stop && $ports !== []);
    } finally {
        foreach ($ports as $number => $port) {
            $port->close();
            $monitor = CM_FIDO_KISS_Port_Status::monitorPath((int) $number, $state);
            @unlink($monitor); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove transient worker state from the local runtime directory.
            @unlink($monitor . '.tmp'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove transient worker state from the local runtime directory.
        }
        CM_FIDO_RF_History::flush('vara');
        @unlink($state . '/status.json'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove transient worker state from the local runtime directory.
        fclose($lock); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Manage the local descriptor that holds the worker lock.
    }
}

try {
    umask(0027);
    cm_fido_vara_run();
} catch (Throwable $error) {
    cm_fido_vara_log('vara_worker_error', $error->getMessage());
    exit(1);
}
