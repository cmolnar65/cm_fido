<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/**
 * BPQAXIP-compatible UDP receive worker for the amateur-radio packet service.
 *
 * This worker validates AX.25 frames, runs the direct-link engine, and stages
 * received frames. It is independent of the BinkP listener.
 */

const CM_FIDO_AXIP_MAX_DATAGRAM = 500;
const CM_FIDO_AXIP_IP_PROTOCOL = 93;
const CM_FIDO_AXIP_MAX_ADDRESSES = 10;
const CM_FIDO_AXIP_FCS_RESIDUE = 0xF0B8;
const CM_FIDO_AXIP_DEBUG_RETENTION_SECONDS = 604800;
const CM_FIDO_AXIP_SPOOL_CLEANUP_INTERVAL = 900;

require_once __DIR__ . '/class-cm-fido-axip-application.php';
require_once __DIR__ . '/class-cm-fido-axip-refresh.php';
require_once __DIR__ . '/class-cm-fido-axip-selection.php';
require_once __DIR__ . '/class-cm-fido-mail-for.php';
require_once __DIR__ . '/class-cm-fido-aprs-receiver.php';
require_once __DIR__ . '/class-cm-fido-aprs-weather.php';
require_once __DIR__ . '/class-cm-fido-aprs-messenger.php';
require_once __DIR__ . '/class-cm-fido-aprs-mail-notice.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-axip-maintenance.php';
const CM_FIDO_AXIP_MAX_QUEUED_FILES = CM_FIDO_AXIP_Inventory::MAX_FILES;
const CM_FIDO_AXIP_MAX_QUEUED_BYTES = CM_FIDO_AXIP_Inventory::MAX_BYTES;
require_once __DIR__ . '/class-cm-fido-file-retention.php';
require_once __DIR__ . '/cm-fido-ax25-link-engine.php';
require_once __DIR__ . '/class-cm-fido-axip-tcp.php';
require_once __DIR__ . '/class-cm-fido-axip-async-resolver.php';
require_once __DIR__ . '/class-cm-fido-axip-persistence-policy.php';
require_once __DIR__ . '/class-cm-fido-ax25-terminal-bridge.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-auth.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-data.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-activity.php';
require_once __DIR__ . '/class-cm-fido-packet-terminal-session.php';
require_once __DIR__ . '/class-cm-fido-axip-login.php';
require_once __DIR__ . '/class-cm-fido-axip-inbound-fbb.php';
require_once __DIR__ . '/class-cm-fido-axip-fbb-service.php';
require_once __DIR__ . '/class-cm-fido-bpq-chat-link.php';
require_once __DIR__ . '/class-cm-fido-packet-map-reporter.php';
require_once __DIR__ . '/class-cm-fido-axip-monitor.php';
require_once __DIR__ . '/class-cm-fido-ax25-fbb-receiver.php';
require_once __DIR__ . '/cm-fido-ax25-fbb-forwarder.php';
require_once __DIR__ . '/cm-fido-netrom-route-engine.php';
require_once __DIR__ . '/class-cm-fido-netrom-nodes-pacer.php';
require_once __DIR__ . '/class-cm-fido-netrom-nodes-stats.php';
require_once __DIR__ . '/class-cm-fido-netrom-transit.php';
require_once __DIR__ . '/class-cm-fido-netrom-inbound-fbb.php';

if (PHP_SAPI !== 'cli') {
    fprintf(STDERR, "This worker can only run from the command line.\n");
    exit(1);
}

function cm_fido_axip_fail(string $message): void
{
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic text is handled by the worker or its caller.
    throw new RuntimeException($message);
}

function cm_fido_axip_usage(): void
{
    fprintf(STDOUT, "Anything Goes BBS AX/IP/UDP listener\n\nUsage: php worker/cm-fido-axip-worker.php [options]\n\nOptions:\n  --wp-path=PATH       WordPress root containing wp-load.php (or WP_ROOT)\n  --server-name=HOST   Host name used while loading WordPress (or WP_SERVER_NAME)\n  --log=PATH           JSON Lines log (default: /var/lib/cm-fido-packet/axip.jsonl)\n  --spool=PATH         Validated-frame queue (default: /var/lib/cm-fido-packet/ax25-inbound)\n  --status=PATH        Live link status (default: /var/lib/cm-fido-packet/ax25-link-status.json)\n  --syslog             Send event summaries to Syslog (default)\n  --no-syslog          Disable Syslog summaries\n  --debug-spool        Retain handled frames for up to seven days\n  --once               Handle one datagram, then exit\n  --help               Show this help\n\nConfigured UDP, IPv4 Raw IP, and AX/TCP MAP peers are supported. Validated\nframes are queued without the FCS; packet payloads are not written to logs.\n");
}

function cm_fido_axip_options(array $argv): array
{
    $options = [
        'wp_path' => getenv('WP_ROOT') ?: null,
        'server_name' => getenv('WP_SERVER_NAME') ?: 'localhost',
        'log' => '/var/lib/cm-fido-packet/axip.jsonl',
        'spool' => '/var/lib/cm-fido-packet/ax25-inbound',
        'status' => '/var/lib/cm-fido-packet/ax25-link-status.json',
        'syslog' => true,
        'debug_spool' => false,
        'once' => false,
        'help' => false,
    ];
    $names = ['wp-path' => 'wp_path', 'server-name' => 'server_name', 'log' => 'log', 'spool' => 'spool', 'status' => 'status'];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if ($argument === '--once') {
            $options['once'] = true;
            continue;
        }
        if ($argument === '--syslog') {
            $options['syslog'] = true;
            continue;
        }
        if ($argument === '--no-syslog') {
            $options['syslog'] = false;
            continue;
        }
        if ($argument === '--debug-spool') {
            $options['debug_spool'] = true;
            continue;
        }
        $matched = false;
        foreach ($names as $name => $key) {
            $prefix = '--' . $name . '=';
            if (strpos($argument, $prefix) === 0) {
                $options[$key] = substr($argument, strlen($prefix));
                $matched = true;
                break;
            }
            if ($argument === '--' . $name) {
                cm_fido_axip_fail($argument . ' requires a value.');
            }
        }
        if (!$matched) {
            cm_fido_axip_fail('Unknown option: ' . $argument . ' (use --help for usage).');
        }
    }
    return $options;
}

function cm_fido_axip_find_wp_root(?string $requested): ?string
{
    if ($requested !== null && $requested !== '') {
        $root = realpath($requested);
        if ($root === false || !is_file($root . DIRECTORY_SEPARATOR . 'wp-load.php')) {
            cm_fido_axip_fail('WordPress path does not contain wp-load.php.');
        }
        return $root;
    }
    foreach ([getcwd() ?: '.', __DIR__] as $start) {
        $directory = realpath($start);
        while ($directory !== false) {
            if (is_file($directory . DIRECTORY_SEPARATOR . 'wp-load.php')) {
                return $directory;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                break;
            }
            $directory = $parent;
        }
    }
    return null;
}

function cm_fido_axip_load_wordpress(?string $requested, string $server_name): string
{
    if (!function_exists('get_option')) {
        $root = cm_fido_axip_find_wp_root($requested);
        if ($root === null) {
            cm_fido_axip_fail('Could not find wp-load.php; pass --wp-path or set WP_ROOT.');
        }
        $_SERVER['SERVER_NAME'] = $server_name;
        $_SERVER['HTTP_HOST'] = $server_name;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTPS'] = 'on';
        require_once __DIR__ . '/wordpress-bootstrap-guard.php';
        $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
        try {
            require_once $root . DIRECTORY_SEPARATOR . 'wp-load.php';
        } finally {
            $finishBootstrap();
        }
    } else {
        $root = defined('ABSPATH') ? (string) ABSPATH : (getcwd() ?: '.');
    }
    if (!function_exists('get_option')) {
        cm_fido_axip_fail('WordPress did not load its Options API.');
    }
    return (string) (realpath($root) ?: $root);
}

function cm_fido_axip_log(array $event, string $path, bool $syslog): void
{
    if (class_exists('CM_FIDO_Report_History', false)) {
        CM_FIDO_Report_History::record_packet($event);
    }
    $event['time'] = gmdate('c');
    $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($line)) {
        return;
    }
    $directory = dirname($path);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the service log directory locally with its required mode.
    if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
        fprintf(STDERR, "Could not create AX/IP log directory.\n");
        return;
    }
    CM_FIDO_File_Retention::append($path, $line . "\n");
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private service log permissions on the local filesystem.
    @chmod($path, 0640);
    if ($syslog && function_exists('openlog')) {
        openlog('cm-fido-axip', LOG_PID, LOG_DAEMON);
        syslog(LOG_INFO, $line);
        closelog();
    }
}

function cm_fido_axip_log_rejection(array $event, string $path, bool $syslog): void
{
    static $window_start = 0;
    static $written = 0;
    static $suppressed = 0;
    $now = time();
    if ($window_start === 0) {
        $window_start = $now;
    }
    if ($now - $window_start >= 60) {
        if ($suppressed > 0) {
            cm_fido_axip_log(['event' => 'rejected_frame_logs_suppressed', 'count' => $suppressed], $path, $syslog);
        }
        $window_start = $now;
        $written = 0;
        $suppressed = 0;
    }
    if ($written >= 60) {
        $suppressed++;
        return;
    }
    $written++;
    cm_fido_axip_log($event, $path, $syslog);
}

/** CRC-16/X.25 accumulator, including any supplied FCS bytes. */
function cm_fido_axip_crc(string $bytes): int
{
    $crc = 0xFFFF;
    $length = strlen($bytes);
    for ($index = 0; $index < $length; $index++) {
        $crc ^= ord($bytes[$index]);
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
        }
    }
    return $crc & 0xFFFF;
}

/** Encode one AX.25 address for an outgoing UI frame. */
function cm_fido_axip_encode_address(string $callsign, bool $last, bool $command = false): ?string
{
    $callsign = strtoupper(trim($callsign));
    if (!preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $callsign)) {
        return null;
    }
    $parts = explode('-', $callsign, 2);
    $base = str_pad(substr($parts[0], 0, 6), 6, ' ');
    $encoded = '';
    foreach (str_split($base) as $character) {
        $encoded .= chr(ord($character) << 1);
    }
    $ssid = isset($parts[1]) ? (int) $parts[1] : 0;
    $ssidByte = 0x60 | (($ssid & 0x0F) << 1) | ($last ? 1 : 0);
    if ($command) {
        $ssidByte |= 0x80;
    }
    return $encoded . chr($ssidByte);
}

/** Build a BPQ-compatible AX.25 UI/PID 0xCF NODES broadcast datagram. */
function cm_fido_axip_build_nodes_frame(string $localCall, string $payload): ?string
{
    $destination = cm_fido_axip_encode_address('NODES', false);
    $source = cm_fido_axip_encode_address($localCall, true);
    if ($destination === null || $source === null || strlen($payload) < 7 || strlen($payload) > 238 || (strlen($payload) - 7) % 21 !== 0) {
        return null;
    }
    $body = $destination . $source . "\x03\xCF" . $payload;
    $fcs = (~cm_fido_axip_crc($body)) & 0xFFFF;
    return $body . chr($fcs & 0xFF) . chr(($fcs >> 8) & 0xFF);
}

function cm_fido_axip_decode_address(string $field): ?string
{
    return cm_fido_ax25_decode_address($field);
}

/** Validate the AX.25 FCS and address chain; return only safe frame metadata. */
function cm_fido_axip_inspect_frame(string $datagram): array
{
    $length = strlen($datagram);
    if ($length < 17 || $length > CM_FIDO_AXIP_MAX_DATAGRAM) {
        cm_fido_axip_fail('Frame length is outside the supported range.');
    }
    if (cm_fido_axip_crc($datagram) !== CM_FIDO_AXIP_FCS_RESIDUE) {
        cm_fido_axip_fail('AX.25 frame FCS check failed.');
    }
    return cm_fido_ax25_inspect_frame(substr($datagram, 0, -2), CM_FIDO_AXIP_MAX_ADDRESSES);
}

function cm_fido_axip_callsign(string $value): ?string
{
    $value = strtoupper(trim($value));
    return preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $value) ? $value : null;
}

function cm_fido_axip_endpoint(string $remote): array
{
    if (preg_match('/^\[(.+)\]:(\d+)$/', $remote, $matches)) {
        return [$matches[1], (int) $matches[2]];
    }
    $separator = strrpos($remote, ':');
    if ($separator === false) {
        return [$remote, 0];
    }
    return [substr($remote, 0, $separator), (int) substr($remote, $separator + 1)];
}

function cm_fido_axip_prepare_path(string $path, string $wp_root, bool $directory): string
{
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '' || $path[0] !== '/' || preg_match('#(^|/)\.\.?(/|$)#', $path) || is_link($path)) {
        cm_fido_axip_fail('AX/IP log and spool paths must be absolute, without dot segments or symbolic-link targets.');
    }
    if ($directory) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the worker spool locally with its required mode.
        if (!is_dir($path) && !@mkdir($path, 0750, true) && !is_dir($path)) {
            cm_fido_axip_fail('Could not create the AX.25 frame spool directory.');
        }
    } else {
        $parent = dirname($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the service log directory locally with its required mode.
        if (!is_dir($parent) && !@mkdir($parent, 0750, true) && !is_dir($parent)) {
            cm_fido_axip_fail('Could not create the AX/IP log directory.');
        }
    }
    $real = realpath($directory ? $path : dirname($path));
    $real_root = realpath($wp_root);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check access as the actual systemd service user.
    if ($real === false || !is_writable($real)) {
        cm_fido_axip_fail('The AX/IP log or spool path is not writable by the service account.');
    }
    if ($real_root !== false) {
        $real_root = rtrim(str_replace('\\', '/', $real_root), '/');
        $candidate = rtrim(str_replace('\\', '/', $real), '/') . ($directory ? '' : '/' . basename($path));
        if ($candidate === $real_root || strpos($candidate, $real_root . '/') === 0) {
            cm_fido_axip_fail('AX/IP logs and queued frames must be stored outside the WordPress web root.');
        }
    }
    return $directory ? (string) realpath($path) : rtrim((string) realpath(dirname($path)), '/') . '/' . basename($path);
}

function cm_fido_axip_load_config(): array
{
    $system = get_option('cm_fido_settings', []);
    if (!is_array($system) || empty($system['enable_packet_mail'])) {
        return ['enabled' => false];
    }
    $config = get_option('cm_fido_packet_mail_config', []);
    if (!is_array($config)) {
        cm_fido_axip_fail('Packet Mail settings are malformed.');
    }
    $port = is_array($config['port1'] ?? null) ? $config['port1'] : [];
    if (empty($port['config_enabled'])) {
        cm_fido_axip_fail('The Port 1 CONFIG block is disabled. Enable it in Packet Mail settings.');
    }
    $listeners = [];
    foreach (($port['udp_ports'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $number = filter_var($row['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($number !== false) {
            $listeners[(int) $number . ':' . (!empty($row['ipv6']) ? '6' : '4')] = ['port' => (int) $number, 'ipv6' => !empty($row['ipv6'])];
        }
    }
    $default_port = (int) (reset($listeners)['port'] ?? 0);
    $ipv6_available = count(array_filter($listeners, static function (array $listener): bool { return $listener['ipv6']; })) > 0;
    $peers = [];
    foreach (($port['maps'] ?? []) as $row) {
        if (!is_array($row) || empty($row['enabled'])) {
            continue;
        }
        $protocol = strtoupper(trim((string) ($row['protocol'] ?? '')));
        if (!in_array($protocol, ['', 'UDP', 'TCP-MASTER', 'TCP-SLAVE'], true)) {
            continue;
        }
        $tcp_mode = $protocol === 'TCP-MASTER' ? 'master' : ($protocol === 'TCP-SLAVE' ? 'slave' : '');
        $callsign = cm_fido_axip_callsign((string) ($row['callsign'] ?? ''));
        $host = trim((string) ($row['address'] ?? ''));
        $raw = $protocol === '';
        $remote_port = $raw ? 0 : (int) ($row['port'] ?? 0);
        if ($callsign === null || $host === '' || $remote_port < 0 || $remote_port > 65535
            || ($tcp_mode !== '' && $remote_port === 0)) {
            continue;
        }
        if (isset($peers[$callsign])) {
            cm_fido_axip_fail('A callsign appears more than once in enabled AX/IP MAP entries: ' . $callsign . '.');
        }
        $keepalive = (int) ($row['keepalive'] ?? 0);
        $peers[$callsign] = [
            'callsign' => $callsign,
            'host' => $host,
            'port' => $raw ? 0 : ($remote_port > 0 ? $remote_port : $default_port),
            'ipv6' => !$raw && $tcp_mode === '' && $ipv6_available,
            'raw' => $raw,
            'tcp_mode' => $tcp_mode,
            'source_port' => (int) ($row['source_port'] ?? 0),
            'no_update' => !empty($row['no_update']),
            'allow_transit' => !empty($row['allow_transit']),
            'diagnostics' => !empty($row['diagnostics']),
            'broadcast' => !empty($row['broadcast']),
            'keepalive' => !$raw && $tcp_mode === '' && $keepalive > 0 ? (int) (ceil($keepalive / 10) * 10) : 0,
            'netrom_crosslink' => !empty($row['netrom_crosslink']),
            'persistent_link' => !empty($row['persistent_link']),
            'resolved' => [],
            'endpoint' => null,
            'learned_endpoint' => false,
            'last_seen' => null,
            'accepted_frames_received' => 0,
            'last_keepalive' => time(),
        ];
    }
    if ($listeners === [] && !array_filter($peers, static fn(array $peer): bool => $peer['raw'] || $peer['tcp_mode'] !== '')) {
        cm_fido_axip_fail('Add a UDP listener port or an enabled Raw IP or TCP MAP in Packet Mail settings.');
    }
    $quality = filter_var($port['quality'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 255]]);
    $frack_ms = filter_var($port['frack'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 60000]]);
    $retries = filter_var($port['retries'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 20]]);
    $reconnect_delay = filter_var($port['reconnect_delay'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 10, 'max_range' => 86400]]);
    $nodesSettings = [];
    foreach (['nodes_gap' => [1, 60, 5], 'nodes_min_quality' => [85, 255, 85], 'nodes_min_lifetime' => [0, 4499, 0]] as $key => [$min, $max, $default]) {
        $value = filter_var($port[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        $nodesSettings[$key] = $value === false ? $default : $value;
    }
    return $nodesSettings + [
        'enabled' => true,
        'nodecall' => trim((string) ($config['nodecall'] ?? '')),
        'idmsg' => substr((string) ($config['idmsg'] ?? ''), 0, 511),
        'nodealias' => trim((string) ($config['nodealias'] ?? '')),
        'port_quality' => $quality === false ? 0 : (int) $quality,
        'auto_connect' => !array_key_exists('auto_connect', $port) || !empty($port['auto_connect']),
        'retry_outbound_on_restart' => !empty($port['retry_outbound_on_restart']),
        'frack_ms' => $frack_ms === false ? 5000 : (int) $frack_ms,
        'retries' => $retries === false ? 5 : (int) $retries,
        'reconnect_delay' => $reconnect_delay === false ? 300 : (int) $reconnect_delay,
        'admission' => !empty($port['dont_check_source_call']) ? 'observe'
            : (!empty($port['auto_add_quiet']) ? 'quiet' : (!empty($port['auto_add_map']) ? 'broadcast' : 'static')),
        'allow_inp3' => !empty($port['allow_inp3']),
        'netrom_transit' => !empty($port['netrom_transit']),
        'prefer_inp3_routes' => !empty($port['prefer_inp3_routes']),
        'enable_inp3' => !empty($port['enable_inp3']),
        'netrom_crosslink_peers' => array_keys(array_filter($peers, static function (array $peer): bool { return !empty($peer['netrom_crosslink']); })),
        'listeners' => array_values($listeners),
        'peers' => $peers,
    ];
}

function cm_fido_axip_open_sockets(array $listeners): array
{
    $sockets = [];
    foreach ($listeners as $listener) {
        $address = $listener['ipv6'] ? 'udp://[::]:' . $listener['port'] : 'udp://0.0.0.0:' . $listener['port'];
        $error_number = 0;
        $error_string = '';
        $socket = @stream_socket_server($address, $error_number, $error_string, STREAM_SERVER_BIND);
        if (!is_resource($socket)) {
            foreach ($sockets as $opened) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close already-bound UDP listener streams after setup fails.
                fclose($opened['socket']);
            }
            cm_fido_axip_fail('Could not bind UDP listener on port ' . $listener['port'] . ': ' . $error_string . ' (' . $error_number . ').');
        }
        stream_set_blocking($socket, false);
        $sockets[] = ['socket' => $socket, 'port' => $listener['port'], 'ipv6' => $listener['ipv6']];
    }
    return $sockets;
}

/** Open an IPv4 protocol-93 socket and export it for the existing select loop. */
function cm_fido_axip_open_raw_socket(): array
{
    if (!function_exists('socket_create') || !function_exists('socket_export_stream')) {
        cm_fido_axip_fail('Raw IP requires the CLI PHP sockets extension.');
    }
    $socket = @socket_create(AF_INET, SOCK_RAW, CM_FIDO_AXIP_IP_PROTOCOL);
    if ($socket === false) {
        cm_fido_axip_fail('Could not open IPv4 protocol 93: ' . socket_strerror(socket_last_error()) . '. Check CAP_NET_RAW on the AX/IP service.');
    }
    if (!@socket_set_nonblock($socket)) {
        socket_close($socket);
        cm_fido_axip_fail('Could not make the Raw IP socket nonblocking.');
    }
    $stream = @socket_export_stream($socket);
    if (!is_resource($stream)) {
        socket_close($socket);
        cm_fido_axip_fail('Could not add the Raw IP socket to the receive loop.');
    }
    return ['socket' => $stream, 'raw_socket' => $socket, 'port' => 0, 'ipv6' => false];
}

/** Linux supplies an IPv4 header on receive; the AX.25 payload includes its FCS. */
function cm_fido_axip_receive_raw(array $listener): ?array
{
    $packet = $address = '';
    // PHP requires the port output parameter for AF_INET, even on a raw socket.
    $port = 0;
    $length = @socket_recvfrom($listener['raw_socket'], $packet, CM_FIDO_AXIP_MAX_DATAGRAM + 61, 0, $address, $port);
    if ($length === false || $length < 20 || (ord($packet[0]) >> 4) !== 4 || ord($packet[9]) !== CM_FIDO_AXIP_IP_PROTOCOL) {
        return null;
    }
    $header = (ord($packet[0]) & 15) * 4;
    $total = (ord($packet[2]) << 8) | ord($packet[3]);
    if ($header < 20 || $header >= $total || $total !== $length) {
        return null;
    }
    return [substr($packet, $header), $address];
}

/** Match a configured MAP peer, allowing its basecall when AX.25 omits its SSID. */
function cm_fido_axip_match_map_peer(array $peers, string $source_call, string $remote_address, int $remote_port, bool $raw = false): ?string
{
    if (isset($peers[$source_call])) {
        $peer = $peers[$source_call];
        return empty($peer['tcp_mode']) && !empty($peer['raw']) === $raw
            && (!$raw || in_array($remote_address, $peer['resolved'], true)) ? $source_call : null;
    }

    $source_base = explode('-', strtoupper($source_call), 2)[0];
    $matches = [];
    foreach ($peers as $callsign => $peer) {
        if (!is_array($peer) || !empty($peer['tcp_mode']) || !empty($peer['raw']) !== $raw) {
            continue;
        }
        $peer_base = explode('-', strtoupper((string) $callsign), 2)[0];
        if ($source_base === '' || $source_base !== $peer_base) {
            continue;
        }
        if (!in_array($remote_address, (array) ($peer['resolved'] ?? []), true)) {
            continue;
        }
        $expected_port = (int) ($peer['port'] ?? 0);
        if ($expected_port > 0 && $expected_port !== $remote_port) {
            continue;
        }
        $matches[] = (string) $callsign;
    }

    return count($matches) === 1 ? $matches[0] : null;
}

function cm_fido_axip_spool_usage(string $spool): array
{
    clearstatcache();
    $usage = ['files' => 0, 'bytes' => 0, 'pending_files' => 0, 'oldest' => 0];
    foreach (glob($spool . '/*.json', GLOB_NOSORT) ?: [] as $existing_file) {
        $usage['files']++;
        $stat = @stat($existing_file);
        $usage['bytes'] += $stat['size'] ?? 0;
        if ($stat && preg_match('/^\d{14}-[a-f0-9]{16}\.json$/D',basename($existing_file))) {
            ++$usage['pending_files'];
            if (!$usage['oldest'] || $stat['mtime']<$usage['oldest']) $usage['oldest']=$stat['mtime'];
        }
    }
    return $usage;
}

/** Publish complete private records. PHP 8.0 supports flush but lacks fsync. */
function cm_fido_axip_atomic_write(string $path, string $bytes): bool
{
    $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
    $stream = @fopen($tmp, 'xb');
    if (!$stream) return false;
    try {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
        if (!@chmod($tmp, 0640) || @fwrite($stream, $bytes) !== strlen($bytes) || !@fflush($stream)
            || (function_exists('fsync') && !@fsync($stream))) return false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.rename_rename -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
        if (!@fclose($stream) || !@rename($tmp, $path)) return false;
        if (function_exists('fsync')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
            $directory = @fopen(dirname($path), 'r');
            if (!$directory) return false;
            try { return @fsync($directory); }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
            finally { fclose($directory); }
        }
        return true;
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
        if (is_resource($stream)) fclose($stream);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve exclusive local staging, flush, fsync and atomic rename for crash-safe AX/IP state.
        if (file_exists($tmp)) @unlink($tmp);
    }
}

function cm_fido_axip_resources(array $sockets): array
{
    $usage = function_exists('getrusage') ? getrusage() : [];
    $cpu = null;
    if ($usage) {
        $cpu = $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
    }
    $inodes = [];
    $drops = null;
    foreach ($sockets as $entry) {
        if (isset($entry['raw_socket']) || !is_resource($entry['socket'])) continue;
        $stat = @fstat($entry['socket']);
        if (!empty($stat['ino'])) $inodes[$stat['ino']] = true;
    }
    foreach (['/proc/net/udp','/proc/net/udp6'] as $path) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read live UDP drop counters line by line from the Linux proc filesystem using a local stream.
        $file = @fopen($path,'r');
        if (!$file) continue;
        while (($line = fgets($file)) !== false) {
            $fields = preg_split('/\s+/',trim($line));
            if (isset($fields[12],$inodes[$fields[9]]) && is_numeric($fields[12])) {
                $drops = ($drops ?? 0) + (int)$fields[12];
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read live UDP drop counters line by line from the Linux proc filesystem using a local stream.
        fclose($file);
    }
    return ['cpu_seconds'=>$cpu === null ? null : round($cpu,2),'udp_drops'=>$drops];
}

function cm_fido_axip_spool(string $spool, array &$spool_usage, array $frame, array $peer, array $remote, string $socket_port): string
{
    $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $path = $spool . '/' . $id . '.json';
    $record = [
        'version' => 1,
        'received_at' => gmdate('c'),
        'listener_port' => (int) $socket_port,
        'peer_callsign' => $peer['callsign'],
        'transport' => !empty($peer['tcp_mode']) ? 'tcp' : (!empty($peer['raw']) ? 'raw_ip' : 'udp'),
        'remote_address' => $remote[0],
        'remote_port' => $remote[1],
        'destination' => $frame['destination'],
        'source' => $frame['source'],
        'digipeaters' => $frame['digipeaters'],
        'control' => $frame['control'],
        'frame_base64' => base64_encode($frame['frame']),
    ];
    $bytes = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($bytes)) {
        cm_fido_axip_fail('Validated-frame spool has no available capacity.');
    }
    $record_size = strlen($bytes) + 1;
    if ($spool_usage['files'] >= CM_FIDO_AXIP_MAX_QUEUED_FILES
        || $spool_usage['bytes'] + $record_size > CM_FIDO_AXIP_MAX_QUEUED_BYTES) {
        // Recheck before rejecting a frame because files may have been removed externally.
        $spool_usage = cm_fido_axip_spool_usage($spool);
        if ($spool_usage['files'] >= CM_FIDO_AXIP_MAX_QUEUED_FILES) {
            cm_fido_axip_fail('Validated-frame spool reached its file limit.');
        }
        if ($spool_usage['bytes'] >= CM_FIDO_AXIP_MAX_QUEUED_BYTES) {
            cm_fido_axip_fail('Validated-frame spool reached its storage limit.');
        }
        if ($spool_usage['bytes'] + $record_size > CM_FIDO_AXIP_MAX_QUEUED_BYTES) {
            cm_fido_axip_fail('Validated-frame spool has no available capacity.');
        }
    }
    if (!cm_fido_axip_atomic_write($path, $bytes . "\n")) {
        $spool_usage = cm_fido_axip_spool_usage($spool);
        cm_fido_axip_fail('Could not queue the validated AX.25 frame.');
    }
    $spool_usage['files']++;
    $spool_usage['bytes'] += $record_size;
    $spool_usage['pending_files']=(int)($spool_usage['pending_files'] ?? 0)+1;
    if ($spool_usage['pending_files']===1) $spool_usage['oldest']=time();
    return $id;
}

/** Return true only for frame classes the current worker fully handles. */
function cm_fido_axip_frame_is_handled(array $frame, bool $nodes_handled, string $local_call): bool
{
    $control = (int) ($frame['control'] ?? -1);
    $destination = strtoupper((string) ($frame['destination'] ?? ''));
    if ($nodes_handled) {
        return true;
    }

    // Station ID UI frames and local PID F0 beacons are informational, not
    // connected-mode packet-mail messages.
    if (($control & 0x03) === 0x03 && ($destination === 'ID'
        || cm_fido_axip_frame_is_local_ui_application($frame, $local_call))) {
        return true;
    }

    if (CM_FIDO_AXIP_Spool_Control::is_disposable((string) ($frame['frame'] ?? ''), $control, (int) ($frame['address_count'] ?? 0), $destination, $local_call)) {
        return true;
    }

    // Let the connected-link and FBB receiver classify I-frame application data.
    // Incomplete or potentially valid FBB data remains staged for recovery.
    if (($control & 0x01) === 0) {
        return false;
    }

    // The link engine handles connected-mode controls addressed to our node.
    if ($destination !== strtoupper($local_call)
        || (int) ($frame['address_count'] ?? 0) !== 2) {
        return false;
    }
    if (($control & 0x03) === 0x01) {
        return in_array($control & 0x0F, [0x01, 0x05, 0x09], true);
    }
    return ($control & 0x03) === 0x03 && in_array($control & 0xEF, [0x2F, 0x63, 0x43, 0x0F, 0x87], true);
}

/** Identify a local-call UI frame carrying PID F0 application text. */
function cm_fido_axip_frame_is_local_ui_application(array $frame, string $local_call): bool
{
    if (strtoupper((string) ($frame['destination'] ?? '')) !== strtoupper($local_call)
        || (int) ($frame['address_count'] ?? 0) < 2
        || (int) ($frame['address_count'] ?? 0) > 10) {
        return false;
    }
    $control = (int) ($frame['control'] ?? -1);
    $raw = (string) ($frame['frame'] ?? '');
    $control_offset = 7 * (int) $frame['address_count'];
    $pid_offset = $control_offset + 1;
    return ($control & 0xEF) === 0x03
        && strlen($raw) > $pid_offset
        && ord($raw[$control_offset]) === $control
        && ord($raw[$pid_offset]) === 0xF0;
}

/** Remove or time-limit a record after its handler completed successfully. */
function cm_fido_axip_finish_spool(string $spool, array &$spool_usage, string $id, bool $debug): bool
{
    if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D', $id)) {
        return false;
    }
    $path = $spool . '/' . $id . '.json';
    if (is_link($path) || !is_file($path)) return false;
    $bytes = @file_get_contents($path, false, null, 0, 65537);
    $record = is_string($bytes) && strlen($bytes) <= 65536 ? json_decode($bytes, true) : null;
    if (!is_array($record)) {
        return false;
    }
    $record['processed_at'] = gmdate('c');
    $record['processing_result'] = 'handled';
    $encoded = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded)) {
        return false;
    }
    $mtime=@filemtime($path);
    if (!cm_fido_axip_atomic_write($path, $encoded . "\n")) return false;
    $processed_size = strlen($encoded) + 1;
    $spool_usage['bytes'] += $processed_size - strlen($bytes);
    if ($debug) {
        // Both names count toward the spool quota.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically reclassify the spool record for debug retention.
        if (!@rename($path, $spool . '/' . $id . '.processed.json')) return false;
    } else {
        // Keep the processed marker if unlink fails; the periodic sweep removes it.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the exact processed spool record and keep it if deletion fails.
        if (!@unlink($path)) return false;
        $spool_usage['files']--;
        $spool_usage['bytes'] -= $processed_size;
    }
    $spool_usage['pending_files']=max(0,(int)($spool_usage['pending_files'] ?? 1)-1);
    if ($mtime===(int)($spool_usage['oldest'] ?? 0)) $spool_usage['oldest']=0;
    if ($spool_usage['files'] < 0 || $spool_usage['bytes'] < 0) {
        $spool_usage = cm_fido_axip_spool_usage($spool);
    }
    return true;
}

/** Identify old, recognized legacy records left by versions without cleanup. */
function cm_fido_axip_legacy_record_is_handled(array $record, string $local_call): bool
{
    $control = (int) ($record['control'] ?? -1);
    if ($control < 0 || $control > 255) {
        return false;
    }
    $destination = strtoupper((string) ($record['destination'] ?? ''));
    $raw = base64_decode((string) ($record['frame_base64'] ?? ''), true);
    $address_count = (int) ($record['address_count'] ?? (2 + count((array) ($record['digipeaters'] ?? []))));
    if (is_string($raw) && CM_FIDO_AXIP_Spool_Control::is_disposable($raw, $control, $address_count, $destination, $local_call)) {
        return true;
    }
    if (($control & 0x01) === 0) {
        return false;
    }
    if (($control & 0x03) === 0x03) {
        if ($destination === 'ID') {
            return true;
        }
        $digipeaters = (array) ($record['digipeaters'] ?? []);
        $addressCount = (int) ($record['address_count'] ?? (2 + count($digipeaters)));
        if ($destination === strtoupper($local_call) && $addressCount === 2
            && in_array($control & 0xEF, [0x2F, 0x63, 0x43, 0x0F, 0x87], true)) {
            return true;
        }
        if ($destination !== 'NODES') {
            return false;
        }
        $offset = (2 + count($digipeaters)) * 7;
        if (!is_string($raw) || strlen($raw) < $offset + 9 || ord($raw[$offset + 1]) !== 0xCF) {
            return false;
        }
        $payload = substr($raw, $offset + 2);
        return ord($payload[0]) === 0xFF && (strlen($payload) - 7) % 21 === 0;
    }
    if (($control & 0x03) === 0x01) {
        return in_array($control & 0x0F, [0x01, 0x05, 0x09], true);
    }
    return false;
}

/** Periodically clear temp files, old successful records, and handled legacy records. */
function cm_fido_axip_cleanup_spool(string $spool, string $local_call, int $now = 0, int $retention_days = 0): array
{
    $scan = cm_fido_axip_sweep($spool, $local_call, $now, $retention_days);
    foreach ($scan as $_) {}
    return $scan->getReturn();
}

function cm_fido_axip_sweep(string $spool, string $local_call, int $now, int $retention_days, array $protected = []): Generator
{
    $now = $now > 0 ? $now : time();
    $retention = $retention_days > 0 ? $retention_days * 86400 : 0;
    $removed = ['temporary' => 0, 'processed' => 0, 'legacy' => 0,
        'empty_fbb_sessions' => CM_FIDO_AX25_FBB_Receiver::cleanupEmptySessions($spool, $now)];
    foreach (glob($spool . '/*.tmp') ?: [] as $path) {
        yield;
        if (is_link($path) || !is_file($path) || isset($protected[explode('.',basename($path),2)[0]])) continue;
        $modified = @filemtime($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the eligible, non-symlink temporary spool record.
        if (!is_link($path) && $modified !== false && $now - $modified >= ($retention ?: 3600) && @unlink($path)) {
            $removed['temporary']++;
        }
    }
    foreach (glob($spool . '/*.processed.json') ?: [] as $path) {
        yield;
        if (is_link($path) || !is_file($path) || isset($protected[explode('.',basename($path),2)[0]])) continue;
        $bytes = @file_get_contents($path, false, null, 0, 65537);
        $record = is_string($bytes) ? json_decode($bytes, true) : null;
        $processedAt = is_array($record) ? strtotime((string) ($record['processed_at'] ?? '')) : false;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the exact processed spool record after its retention window.
        if ($processedAt !== false && $now - $processedAt >= ($retention ?: CM_FIDO_AXIP_DEBUG_RETENTION_SECONDS) && @unlink($path)) {
            $removed['processed']++;
        }
    }
    foreach (glob($spool . '/*.json') ?: [] as $path) {
        yield;
        if (is_link($path) || !is_file($path) || isset($protected[explode('.',basename($path),2)[0]])) continue;
        if (!preg_match('/^[0-9]{14}-[a-f0-9]{16}\.json$/D', basename($path))
            || is_link($path) || !is_file($path)) {
            continue;
        }
        $bytes = @file_get_contents($path, false, null, 0, 65537);
        if (!is_string($bytes) || strlen($bytes) > 65536) {
            continue;
        }
        $record = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_array($record)) {
            continue;
        }
        $processedAt = strtotime((string) ($record['processed_at'] ?? ''));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the exact processed spool record after its retention window.
        if ($processedAt !== false && $now - $processedAt >= ($retention ?: 3600) && @unlink($path)) {
            $removed['processed']++;
            continue;
        }
        $receivedAt = strtotime((string) ($record['received_at'] ?? ''));
        $frame = base64_decode((string) ($record['frame_base64'] ?? ''), true);
        $disposable = is_string($frame) && CM_FIDO_AXIP_Spool_Control::is_disposable(
            $frame,
            (int) ($record['control'] ?? -1),
            (int) ($record['address_count'] ?? (2 + count((array) ($record['digipeaters'] ?? [])))),
            (string) ($record['destination'] ?? ''),
            $local_call
        );
        $old = $receivedAt !== false && $now - $receivedAt >= ($retention ?: 86400);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the exact old spool record only after the existing eligibility checks.
        if ((($disposable && ($retention === 0 || $old)) || ($old && cm_fido_axip_legacy_record_is_handled($record, $local_call))) && @unlink($path)) {
            $removed['legacy']++;
        }
    }
    return $removed;
}

/** Keep outbound protocol and circuit state here. Only receiver bytes cross IPC. */
function cm_fido_axip_dispatch_fbb(CM_FIDO_AX25_FBB_Forwarder $forwarder,
    CM_FIDO_AX25_FBB_Receiver|CM_FIDO_AXIP_FBB_Service $receiver, string $peer, string $text,
    string $id, bool $netrom, array &$handled): void
{
    if ($text === '') return;
    // The forwarder may finish the reverse turn while inspecting this frame.
    $mode = $forwarder->reverseMode($peer);
    $signon = $forwarder->isWaitingForMailboxPrompt($peer);
    $deferred = $forwarder->applicationActive($peer);
    if ($forwarder->handleInformation($peer, $text, $id, $handled, $receiver instanceof CM_FIDO_AXIP_FBB_Service)) {
        if (!$deferred && !$signon && !$forwarder->applicationActive($peer) && preg_match('/[\r\n]$/D', $text)) $handled[] = $id;
        return;
    }
    $remaining=$forwarder->takeHandoff($peer);
    if ($remaining!==null) {
        $text=$remaining;
        $mode=$forwarder->reverseMode($peer);
    }
    if ($receiver instanceof CM_FIDO_AXIP_FBB_Service) {
        try {
            $receiver->handleInformation($peer, $text, $id, $mode, $netrom);
        } catch (Throwable $error) {
            $forwarder->failReverse($peer, 'handoff_failed');
            throw $error;
        }
    } else {
        $handled = array_merge($handled, $receiver->handleInformation($peer, $text, $id, $mode));
    }
}

/** Route PID F0 node-link input without crossing a mailbox or NET/ROM conversation. */
function cm_fido_axip_dispatch_node_fbb(CM_FIDO_AX25_FBB_Forwarder $forwarder,
    CM_FIDO_AX25_FBB_Receiver|CM_FIDO_AXIP_FBB_Service $receiver, string $peer, string $text,
    string $id, bool $mailboxOwned, array &$handled, callable $log): bool
{
    $netrom = $forwarder->usesNetrom($peer);
    if ($mailboxOwned || $netrom) {
        // Only retire a complete SID with an optional bare prompt. A shared
        // frame can also carry proposals, or bytes from a partial exchange.
        $signon = preg_match('/\A\[[A-Z0-9][A-Z0-9._+-]{0,89}-[A-Z0-9]{1,24}\$?\](?:\r\n?|\n)(?:[ \t]*>(?:\r\n?|\n)?)?\z/i', $text) === 1;
        $log(['event'=>$signon ? 'packet_fbb_overlapping_signon_ignored' : 'packet_fbb_overlapping_input_retained',
            'peer'=>$peer, 'queue_id'=>$id, 'owner'=>$netrom ? 'netrom' : 'mailbox']);
        return $signon;
    }
    if ($forwarder->handleBusyMailbox($peer, $text)) return true;
    cm_fido_axip_dispatch_fbb($forwarder, $receiver, $peer, $text, $id, false, $handled);
    return false;
}

/** Decline a competing application SABM on that address pair only. */
function cm_fido_axip_decline_mailbox_connect(array $frame, callable $send): bool
{
    $source = cm_fido_axip_encode_address($frame['destination'], true, true);
    $destination = cm_fido_axip_encode_address($frame['source'], false);
    if ($source === null || $destination === null || $frame['address_count'] !== 2
        || strlen($frame['frame']) !== 15 || ($frame['control'] & 0xEF) !== 0x2F) return false;
    $dm = $destination . $source . chr(0x0F | ($frame['control'] & 0x10));
    return $send($frame['source'], $dm . pack('v', (~cm_fido_axip_crc($dm)) & 0xFFFF));
}

function cm_fido_axip_run(array $options): int
{
    $wp_root = cm_fido_axip_load_wordpress($options['wp_path'], (string) $options['server_name']);
    $log_path = cm_fido_axip_prepare_path((string) $options['log'], $wp_root, false);
    $spool = cm_fido_axip_prepare_path((string) $options['spool'], $wp_root, true);
    $spool_lock = CM_FIDO_AXIP_Inventory::lock($spool); // Single parent owns live maintenance and writes.
    $status_path = cm_fido_axip_prepare_path((string) $options['status'], $wp_root, false);
    $config = cm_fido_axip_load_config();
    if (empty($config['enabled'])) {
        cm_fido_axip_log(['event' => 'listener_disabled', 'reason' => 'packet_mail_feature_disabled'], $log_path, $options['syslog']);
        return 0;
    }
    $spool_usage = cm_fido_axip_spool_usage($spool);
    $finishRecoveryFrame = static function (string $id) use ($spool, &$spool_usage, $options): bool {
        return cm_fido_axip_finish_spool($spool, $spool_usage, $id, (bool) $options['debug_spool']);
    };
    $recovery = [];
    if (!$options['once']) {
        $recovery = CM_FIDO_FBB_Recovery_DB::reconcile($spool, $finishRecoveryFrame);
        require_once __DIR__ . '/class-cm-fido-fbb-retire-receiver.php';
        CM_FIDO_FBB_Retire_Receiver::recoverConfiguredReceivers(array_keys($config['peers']), $spool, $finishRecoveryFrame,
            static function (array $event) use ($log_path, $options): void { cm_fido_axip_log($event, $log_path, $options['syslog']); });
        $recovery['outbound_repaired'] = CM_FIDO_AXIP_Outbound::recover();
        $legacyRoutes = [];
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $route) {
            $steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps($route['connect_script'] ?? '');
            if ($steps && $steps['port'] === 1 && isset($config['peers'][$steps['peer']]) && !empty($route['enabled'])) {
                $legacyRoutes[$route['callsign']] = $steps['peer'];
            }
        }
        $released = CM_FIDO_AXIP_Outbound::recoverOffers($legacyRoutes);
        foreach ($released as $event) cm_fido_axip_log($event, $log_path, $options['syslog']);
        $recovery['offers_released'] = count($released);
        if (!empty($config['retry_outbound_on_restart'])) {
            $recovery['outbound_retries_released'] = CM_FIDO_AXIP_Outbound::recoverInterrupted(array_keys($config['peers']), $legacyRoutes,
                static function (array $event) use ($log_path, $options): void {
                    cm_fido_axip_log($event, $log_path, $options['syslog']);
                });
        }
        $recovery['unclaimed'] = 0;
        $claims = CM_FIDO_FBB_Recovery_DB::frameInventory(false);
        $recovery['archived'] = 0;
        foreach (glob($spool . '/*.json', GLOB_NOSORT) ?: [] as $path) {
            $id = basename($path, '.json');
            if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D', $id) || isset($claims[$id])) continue;
            $row = is_link($path) ? null : json_decode((string) @file_get_contents($path,false,null,0,65537),true);
            $corrupt = empty($row['frame_base64']) || !is_string($row['frame_base64'])
                || base64_decode($row['frame_base64'],true) === false || !is_int($row['control'] ?? null);
            if (!$corrupt && (!empty($row['processed_at']) || cm_fido_axip_legacy_record_is_handled($row,$config['nodecall']))) continue;
            $claims[$id] = true;
            $peer = is_string($row['peer_callsign'] ?? null) ? $row['peer_callsign'] : 'UNKN';
            if (CM_FIDO_FBB_Recovery_DB::quarantine($spool,$id,$peer,$corrupt)) ++$recovery['archived'];
            else ++$recovery[$corrupt ? 'corrupt' : 'unclaimed'];
        }
        $recovery['inventory'] = CM_FIDO_AXIP_Inventory::reconcileLedger($spool,$spool_lock);
        if ($recovery['archived']) $spool_usage = cm_fido_axip_spool_usage($spool);
        unset($row);
        cm_fido_axip_log(['event'=>'axip_recovery_inventory'] + $recovery, $log_path, $options['syslog']);
    }
    $peers = $config['peers'];
    $learned = [];
    $heard = [];
    if ($peers === []) {
        cm_fido_axip_log(['event' => 'listener_no_maps'], $log_path, $options['syslog']);
    }
    $resolver = new CM_FIDO_AXIP_Async_Resolver(static function (array $event) use ($log_path, $options): void {
        cm_fido_axip_log($event, $log_path, $options['syslog']);
    });
    $resolver->schedule($peers, microtime(true));
    $sockets = cm_fido_axip_open_sockets($config['listeners']);
    $raw_listener = null;
    if (in_array(true, array_column($peers, 'raw'), true)) {
        try {
            $raw_listener = cm_fido_axip_open_raw_socket();
            $sockets[] = $raw_listener;
        } catch (RuntimeException $error) {
            if ($sockets === [] && !array_filter(array_column($peers, 'tcp_mode'))) {
                throw $error;
            }
            cm_fido_axip_log(['event' => 'raw_ip_listener_unavailable', 'reason' => $error->getMessage()], $log_path, $options['syslog']);
        }
    }
    $tcp = new CM_FIDO_AXIP_TCP($peers, CM_FIDO_AXIP_MAX_DATAGRAM, static function (array $event) use ($log_path, $options): void {
        cm_fido_axip_log($event, $log_path, $options['syslog']);
    });
    if ($sockets === [] && $tcp->listenerPorts() === [] && !in_array('master', array_column($peers, 'tcp_mode'), true)) {
        cm_fido_axip_fail('No AX/IP, UDP, or TCP transport could be opened.');
    }
    $monitor = new CM_FIDO_AXIP_Monitor(getenv('CM_FIDO_PORT1_MONITOR') ?: dirname($status_path) . '/ax25-monitor.json');
    $monitor->publish();
    $link_engine = new CM_FIDO_AX25_Link_Engine(
        (string) $config['nodecall'],
        1,
        $status_path,
        (bool) $config['allow_inp3'],
        (bool) $config['enable_inp3'],
        (string) $config['nodealias'],
        240,
        (bool) $config['auto_connect'],
        (int) $config['frack_ms'],
        (int) $config['retries'],
        (int) $config['reconnect_delay'],
        (array) $config['netrom_crosslink_peers']
    );
    // BPQ's reference defaults are OBSINIT=5 and NODESINTERVAL=15 minutes;
    // network-level tuning will be exposed separately if needed.
    $route_engine = new CM_FIDO_NETROM_Route_Engine(
        (string) $config['nodecall'],
        (int) $config['port_quality'],
        85,
        15,
        5,
        (string) $config['nodealias']
    );
    $port_stopped = false;
    $stopped_maps = [];
    $send_link_frame = static function (string $peer_call, string $frame, ?array &$diagnostics = null) use (&$peers, &$learned, &$port_stopped, &$stopped_maps, &$sockets, $tcp, $monitor, $log_path, $options): bool {
        $diagnostics = [
            'failure_reason' => null,
            'endpoint_address' => null,
            'endpoint_port' => null,
            'udp_listener_port' => null,
            'address_family' => null,
            'expected_datagram_bytes' => strlen($frame),
            'bytes_sent' => null,
        ];
        if ($port_stopped || isset($stopped_maps[$peer_call])) {
            $diagnostics['failure_reason'] = 'operator_stopped';
            return false;
        }
        $peer = $peers[$peer_call] ?? $learned[$peer_call] ?? null;
        if ($peer === null) {
            $diagnostics['failure_reason'] = 'peer_not_configured';
            return false;
        }
        if (!is_array($peer['endpoint'])) {
            $diagnostics['failure_reason'] = 'peer_endpoint_unavailable';
            return false;
        }
        $endpoint = $peer['endpoint'];
        $diagnostics['endpoint_address'] = (string) ($endpoint['address'] ?? '');
        $diagnostics['endpoint_port'] = (int) ($endpoint['port'] ?? 0);
        $ipv6 = filter_var($endpoint['address'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $diagnostics['address_family'] = $ipv6 ? 'IPv6' : 'IPv4';
        $raw = !empty($peer['raw']);
        $tcp_mode = $peer['tcp_mode'];
        $diagnostics['transport'] = $tcp_mode !== '' ? 'tcp' : ($raw ? 'raw_ip' : 'udp');
        if ($tcp_mode !== '') {
            if (!$tcp->send($peer_call, $frame)) {
                $diagnostics['failure_reason'] = 'tcp_stream_unavailable_or_backpressured';
                return false;
            }
            $diagnostics['bytes_sent'] = strlen($frame);
            try {
                $monitor->record(cm_fido_axip_inspect_frame($frame), true);
            } catch (RuntimeException $error) {
                // The frame has already been accepted by the TCP output queue.
            }
            return true;
        }
        $listener = null;
        // BPQ prefers the MAP source port, defaulting to the configured UDP destination port.
        // If that port is not bound on this family, use the first compatible UDP listener.
        $source_port = (int) $peer['source_port'] ?: (int) $peer['port'];
        foreach ($sockets as $candidate) {
            if (isset($candidate['raw_socket']) !== $raw || (bool) $candidate['ipv6'] !== $ipv6) {
                continue;
            }
            $listener = $listener ?? $candidate;
            if ($raw || (int) $candidate['port'] === $source_port) {
                $listener = $candidate;
                break;
            }
        }
        if ($listener === null) {
            $diagnostics['failure_reason'] = $raw ? 'raw_ip_listener_unavailable' : 'matching_udp_listener_unavailable';
            return false;
        }
        if ($raw) {
            $sent_bytes = @socket_sendto($listener['raw_socket'], $frame, strlen($frame), 0, $endpoint['address'], 0);
        } else {
            $diagnostics['udp_listener_port'] = (int) $listener['port'];
            $target = $ipv6 ? '[' . $endpoint['address'] . ']:' . $endpoint['port'] : $endpoint['address'] . ':' . $endpoint['port'];
            $sent_bytes = @stream_socket_sendto($listener['socket'], $frame, 0, $target);
        }
        $diagnostics['bytes_sent'] = is_int($sent_bytes) ? $sent_bytes : null;
        if ($raw && strlen($frame) >= 41 && (ord($frame[14]) & 1) === 0
            && ord($frame[15]) === 0xCF && (ord($frame[35]) & 0x0F) === 5) {
            // Recognize the SID and empty reverse turn, including a paired decline.
            $control_text = substr($frame, 36, -2);
            if (preg_match('/^(?:(?:;FW: ([A-Z0-9-]+)\r)?(\[(?:ANYGO|CMFIDO)-[A-Za-z0-9.]+-B[12]FHIM\$\]\r)(FF\r)?|(?:FS [-=]+\r)?(FF\r))$/D', $control_text, $match)) {
                cm_fido_axip_log([
                    'event' => 'packet_fbb_raw_netrom_control_send',
                    'peer' => $peer_call,
                    'calling_station' => ($match[1] ?? '') ?: null,
                    'sid' => !empty($match[2]) ? rtrim($match[2], "\r") : null,
                    'reverse_turn' => !empty($match[3]) || !empty($match[4]),
                    'netrom_tx' => ord($frame[33]),
                    'netrom_rx' => ord($frame[34]),
                    'socket_sent' => $sent_bytes === strlen($frame),
                ], $log_path, $options['syslog']);
            }
        }
        if ($sent_bytes === strlen($frame)) {
            try {
                $monitor->record(cm_fido_axip_inspect_frame($frame), true);
            } catch (RuntimeException $error) {
                // Monitoring must not change the outcome of an already-sent datagram.
            }
            return true;
        }
        $diagnostics['failure_reason'] = $diagnostics['transport'] . ($sent_bytes === false ? '_send_failed' : '_short_send');
        return false;
    };
    $gateway = null;
    $gateway_settings = get_option('cm_fido_settings', []);
    if (!$options['once'] && !empty($gateway_settings['ip_gateway_enabled'])) {
        require_once dirname(__DIR__) . '/includes/class-cm-fido-ip-gateway-settings.php';
        require_once __DIR__ . '/class-cm-fido-ip-gateway.php';
        $local_ip = (string) ($gateway_settings['ip_gateway_address'] ?? '');
        $neighbors = CM_FIDO_IP_Gateway_Settings::validate($local_ip, (string) ($gateway_settings['ip_gateway_neighbors'] ?? ''));
        try {
            if ($local_ip === '' || !$neighbors) {
                throw new RuntimeException('Configure the local IPv4 address and static neighbors.');
            }
            $gateway = new CM_FIDO_IP_Gateway($local_ip, $neighbors);
            $gateway->start();
            cm_fido_axip_log(['event' => 'ipv4_gateway_ready', 'address' => $local_ip], $log_path, $options['syslog']);
        } catch (Throwable $error) {
            $gateway = null;
            cm_fido_axip_log(['event' => 'ipv4_gateway_start_failed', 'reason' => $error->getMessage()], $log_path, $options['syslog']);
        }
    }
    $forwarding_status = get_option('cm_fido_packet_forwarding_status', []);
    $forwarding_history = array_intersect_key((array) ($forwarding_status['history'] ?? []), $peers);
    $forwarding_diagnostics = array_fill_keys(array_keys(array_filter($peers, static fn(array $peer): bool => !empty($peer['diagnostics']))), []);
    $storage_errors = 0;
    $transfers = [];
    $log_link_event = static function (array $event) use ($log_path, $options, &$forwarding_history, &$forwarding_diagnostics, &$peers, &$storage_errors, &$transfers): void {
        if (($event['event'] ?? '') === 'spool_processed_record_cleanup_failed' || ($event['reason'] ?? '') === 'cleanup_failed') ++$storage_errors;
        cm_fido_axip_log($event, $log_path, $options['syslog']);
        $peer = (string) ($event['peer'] ?? '');
        if (!isset($peers[$peer])) {
            return;
        }
        $forwarding_history[$peer] ??= [];
        if (CM_FIDO_FBB_Event::observe($forwarding_history[$peer],$event,!empty($peers[$peer]['persistent_link']),time())) {
            cm_fido_axip_log(['event'=>'packet_fbb_configuration_warning','peer'=>$peer,
                'reason'=>'persistent_link_repeated_poll_reconnect'], $log_path, $options['syslog']);
        }
        if (isset($forwarding_diagnostics[$peer])) {
            $name = (string) $event['event'];
            if (preg_match('/^(?:ax25_link_|packet_fbb_)[a-z_]+$/D', $name)) {
                $record = ['at' => time(), 'event' => $name];
                foreach (['reason', 'result', 'transport'] as $field) {
                    $value = (string) ($event[$field] ?? '');
                    if ($name !== 'packet_fbb_outbound_encode_failed' && preg_match('/^[a-z0-9_]{1,64}$/D', $value)) {
                        $record['detail'] = $value;
                        break;
                    }
                }
                // Only the forwarder's bounded protocol metadata; never mailbox text.
                if ($name === 'packet_fbb_outbound_session_failed') {
                    foreach (['phase', 'sid_reason', 'remote_sid', 'timeout_seconds', 'elapsed_seconds',
                        'remote_sid_received', 'payload_sent', 'allow_binary', 'use_b1', 'use_b2'] as $field) {
                        if (isset($event[$field]) && is_scalar($event[$field])) {
                            $record[$field] = $event[$field];
                        }
                    }
                }
                $forwarding_diagnostics[$peer][] = $record;
                if (count($forwarding_diagnostics[$peer]) > 32) {
                    array_shift($forwarding_diagnostics[$peer]);
                }
            }
        }
        if ($event['event'] === 'ax25_link_connected') {
            $forwarding_history[$peer]['connected_at'] = time();
        } elseif ($event['event'] === 'packet_fbb_inbound_message_committed'
            || ($event['event'] === 'packet_fbb_outbound_message_finished' && ($event['result'] ?? '') === 'forwarded')) {
            $transfers[$peer][$event['event'] === 'packet_fbb_inbound_message_committed' ? 'received' : 'sent'] = time();
            $forwarding_history[$peer]['transferred_at'] = time();
            $forwarding_history[$peer]['direction'] = $event['event'] === 'packet_fbb_inbound_message_committed' ? 'received' : 'sent';
        }
    };
    $aprs = new CM_FIDO_APRS_Receiver($log_link_event);
    $aprs_weather = CM_FIDO_APRS_Weather::configured((string) $config['nodecall']);
    $aprs_transmit = CM_FIDO_APRS_Transmit::configured((string) $config['nodecall']);
    $aprs_notice = new CM_FIDO_APRS_Mail_Notice(CM_FIDO_APRS_Transmit::call(
        CM_FIDO_APRS::settings()['callsign'] ?: (string) $config['nodecall']
    ));
    $aprs_messages = new CM_FIDO_APRS_Messenger();
    $send_aprs = static function (string $frame, string $mapPeer = '') use (&$peers, &$stopped_maps, &$port_stopped, $send_link_frame): bool {
        if ($port_stopped) {
            return false;
        }
        $datagram = $frame . pack('v', (~cm_fido_axip_crc($frame)) & 0xffff);
        $sent = false;
        foreach (array_diff_key($peers, $stopped_maps) as $peer => $map) {
            if (($mapPeer === '' && !empty($map['broadcast'])) || ($mapPeer !== '' && $peer === $mapPeer)) {
                $sent = $send_link_frame((string) $peer, $datagram) || $sent;
            }
        }
        return $sent;
    };
    $transit = !empty($config['netrom_transit']) ? new CM_FIDO_NETROM_Transit(
        (string) $config['nodecall'], (string) ($config['nodealias'] ?? ''), !empty($config['prefer_inp3_routes']), $log_link_event
    ) : null;
    $transit_peers = $transit === null ? [] : array_filter($peers, static fn(array $peer): bool => $peer['allow_transit']);
    $fbb_forwarder = null;
    $send_fbb_text = static function (string $peer_call, string $text) use ($link_engine, $log_link_event, &$fbb_forwarder): bool {
        if ($fbb_forwarder !== null && $fbb_forwarder->usesNetrom($peer_call)) {
            return $fbb_forwarder->queueNetromText($peer_call, $text);
        }
        $queued = $fbb_forwarder !== null
            ? $fbb_forwarder->queueDirectAxipText($peer_call, $text, $link_engine)
            : $link_engine->sendApplication($peer_call, $text);
        if (!$queued) {
            $log_link_event(['event' => 'packet_fbb_response_queued_failed', 'peer' => $peer_call]);
            return false;
        }
        return true;
    };
    // One-shot diagnostics have no event loop to pump child IPC.
    $fbb_service = null;
    if (!$options['once'] && getenv('CM_FIDO_AXIP_FBB_CHILDREN') !== '0') {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $required) {
            if (!function_exists($required)) cm_fido_axip_fail('Supervised FBB requires PHP ' . $required . '().');
        }
        $fbb_service = new CM_FIDO_AXIP_FBB_Service($wp_root, (string) $options['server_name'], $spool,
            (string) $config['nodecall'],
            static function (string $peer, string $bytes, bool $netrom) use (&$fbb_forwarder, $send_fbb_text, $link_engine): bool {
                if (!$link_engine->isConnected($peer) || $netrom !== $fbb_forwarder->usesNetrom($peer)) {
                    throw new RuntimeException('FBB transport closed.');
                }
                return $send_fbb_text($peer, $bytes);
            },
            static function (string $id) use ($spool, &$spool_usage, $options): bool {
                return cm_fido_axip_finish_spool($spool, $spool_usage, $id, (bool) $options['debug_spool']);
            }, $log_link_event, static function (string $peer) use (&$fbb_forwarder): void {
                $fbb_forwarder->completeReverse($peer);
            }, static function (string $peer, string $diagnostic) use (&$fbb_forwarder): void {
                $fbb_forwarder->failReverse($peer, $diagnostic);
            }, static function (string $peer) use (&$fbb_forwarder): void {
                $fbb_forwarder->reverseReceiverReady($peer);
            });
        register_shutdown_function([$fbb_service, 'shutdown']);
    }
    $fbb_receiver = $fbb_service ?? new CM_FIDO_AX25_FBB_Receiver((string) $config['nodecall'], $spool, $send_fbb_text,
        $log_link_event, '', null, true, bin2hex(random_bytes(16)), true,
        discardFailed: $options['once'] ? null : $finishRecoveryFrame);
    $bbs_call = explode('-', strtoupper((string) $config['nodecall']), 2)[0];
    $packet_config = (array) get_option('cm_fido_packet_mail_config', []);
    $login_station = [
        'mail_access_port' => 1,
        'node' => ($config['nodealias'] !== '' ? $config['nodealias'] . ':' : '') . $config['nodecall'],
        'bbs' => $bbs_call,
        'welcome' => (string) ($packet_config['ctext'] ?? ''),
        'info' => (string) ($packet_config['infomsg'] ?? ''),
        'port_id' => (string) ($packet_config['port2']['port_id'] ?? 'Telnet Server'),
        'port1_id' => (string) ($packet_config['port1']['port_id'] ?? ''),
        'mheard' => !empty($packet_config['port1']['mheard']),
        'port2_mheard' => !empty($packet_config['port2']['mheard']),
        'status_path' => $status_path,
        'version' => (string) CM_FIDO_VERSION,
        'close_on_disconnect' => false,
    ];
    $environment = $fbb_service ? [$wp_root,(string)$options['server_name']] : null;
    $interactive_login = new CM_FIDO_AXIP_Login((string) $config['nodecall'], $login_station, '', $environment);
    $chat_link = null;
    $chat_peers = [];
    $chat_call = (string) ($packet_config['chat_appl_call'] ?? '');
    if (CM_FIDO_Packet_Chat::enabled() && !empty($packet_config['chat_link_enabled']) && $chat_call !== '') {
        $chat_peers = CM_FIDO_Packet_Mail_Settings::chat_link_peers((string) ($packet_config['chat_link_peers'] ?? '')) ?? [];
        $available_chat_peers = [];
        foreach ($chat_peers as $peer => $route) {
            if (!isset($peers[$route['map']]) || $route['source'] === $chat_call) {
                cm_fido_axip_log(['event' => 'bpq_chat_peer_missing_map', 'peer' => $peer, 'map' => $route['map']],
                    $log_path, $options['syslog']);
                continue;
            }
            $available_chat_peers[$peer] = $route;
        }
        if ($available_chat_peers !== []) {
            $chat_link = new CM_FIDO_BPQ_Chat_Link($chat_call, (string) $packet_config['chat_link_alias'], $available_chat_peers,
                $send_link_frame, static function (array $event) use ($log_path, $options): void {
                    cm_fido_axip_log($event, $log_path, $options['syslog']);
                });
        }
    }
    $chat_status = static function () use ($chat_link, $chat_peers, &$peers, &$port_stopped, &$stopped_maps): array {
        $rows = $chat_link?->peerStatus() ?? [];
        $status = [];
        foreach ($chat_peers as $call => $route) {
            $mapCall = $route['map'];
            $map = $peers[$mapCall] ?? null;
            $status[$call] = ($rows[$call] ?? [
                'direction' => $route['direction'], 'stage' => 'Missing MAP', 'last_failure' => '', 'nodes' => [],
            ]) + ['transport' => $map === null ? '-' : ($map['raw'] ? 'Raw IP' : ($map['tcp_mode'] !== '' ? 'AX/TCP' : 'UDP'))];
            $status[$call]['via'] = $mapCall;
            if ($map !== null && ($port_stopped || isset($stopped_maps[$mapCall]))) {
                $status[$call]['stage'] = 'Stopped';
            }
        }
        return $status;
    };
    $map_reporter = new CM_FIDO_Packet_Map_Reporter(
        $packet_config + [
            'report_bpq_chat_map' => CM_FIDO_External_Service_Defaults::enabledByDefault(),
            'report_packet_nodes_map' => CM_FIDO_External_Service_Defaults::enabledByDefault(),
        ],
        (string) $config['nodecall'],
        CM_FIDO_Packet_Chat::enabled() ? $chat_call : '',
        static function (array $event) use ($log_path, $options): void {
            cm_fido_axip_log($event, $log_path, $options['syslog']);
        }
    );
    $netrom_inbound = new CM_FIDO_NETROM_Inbound_FBB((string) $config['nodecall'], (string) ($packet_config['bbs_appl_call'] ?? ''));
    $application_logins = [];
    foreach (['BBS' => 'bbs_appl_call', 'CHAT' => 'chat_appl_call'] as $application => $key) {
        $destination = (string) ($packet_config[$key] ?? '');
        if ($destination !== '' && $destination !== strtoupper((string) $config['nodecall'])
            && ($application !== 'CHAT' || CM_FIDO_Packet_Chat::enabled())) {
            $application_logins[$destination] = new CM_FIDO_AXIP_Login($destination, $login_station, $application, $environment);
        }
    }
    $winlink = CM_FIDO_Winlink::settings();
    $rms_application = (string) $winlink['rms_call'];
    if (!empty($winlink['gateway']) && $rms_application !== ''
        && $rms_application !== strtoupper((string) $config['nodecall'])
        && !isset($application_logins[$rms_application])) {
        require_once __DIR__ . '/class-cm-fido-winlink-gateway.php';
        $application_logins[$rms_application] = new CM_FIDO_AXIP_Login($rms_application, $login_station, 'RMS', $environment);
    } else {
        $rms_application = '';
    }
    $queued_retry_backoff = getenv('CM_FIDO_AXIP_QUEUED_RETRY_BACKOFF') !== '0';
    $fbb_forwarder = new CM_FIDO_AX25_FBB_Forwarder(
        $bbs_call,
        $send_fbb_text,
        $log_link_event,
        $fbb_service === null ? [$fbb_receiver, 'beginFbbConversation'] : null,
        $fbb_service === null ? [$fbb_receiver, 'onLinkConnected'] : [$fbb_service, 'stop'],
        (string) $config['nodecall'],
        $queued_retry_backoff, journal: true, environment:$environment,
        retireFrame:static function (string $id) use ($spool,&$spool_usage,$options,$log_link_event): void {
            if (!cm_fido_axip_finish_spool($spool,$spool_usage,$id,(bool)$options['debug_spool'])) {
                $log_link_event(['event'=>'spool_processed_record_cleanup_failed','queue_id'=>$id]);
            }
        },
        archiveBanner:static function (string $peer,string $id) use ($spool,&$spool_usage,$log_link_event): void {
            $size=CM_FIDO_AXIP_Inventory::abandon($spool,$id,$peer);
            if ($size>0) {
                --$spool_usage['files'];
                $spool_usage['bytes']-=$size;
                $log_link_event(['event'=>'axip_abandoned_banner_archived','peer'=>$peer,'queue_id'=>$id]);
            }
        },
        startReverseReceiver: $fbb_service === null ? null : Closure::fromCallable([$fbb_service, 'prepareReverse'])
    );
    $pressure = new CM_FIDO_AXIP_Pressure(fn()=>$link_engine->pendingBytes(),fn()=>$fbb_forwarder->pendingBytes());
    $link_engine->setPressure($pressure);
    $fbb_forwarder->setPressure($pressure);
    $worker_started = time();
    $forwarding_routes = class_exists('CM_FIDO_Packet_Mail_Settings')
        ? CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(
            CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners())
        : [];
    $peer_calls = array_keys($peers);
    $scheduled_peers = $fbb_forwarder->scheduledPeers($forwarding_routes, $peer_calls);

    $beacons = [];
    $eligible_routes = $environment ? CM_FIDO_AXIP_Inbound_FBB::eligibleMaps($peer_calls,$forwarding_routes) : [];
    $last_forwarder_tick = 0.0;
    $last_forwarding_status = 0;
    $terminal_path = getenv('CM_FIDO_PORT1_TERMINAL_SOCKET');
    $terminal_bridge = null;
    if (is_string($terminal_path) && $terminal_path !== '') {
        try {
            $terminal_bridge = new CM_FIDO_AX25_Terminal_Bridge($terminal_path);
        } catch (RuntimeException $error) {
            $log_link_event(['event' => 'terminal_bridge_unavailable', 'reason' => $error->getMessage()]);
        }
    }
    $listener_ports = array_column($config['listeners'], 'port');
    $link_engine->publish($peers, $listener_ports, [], $route_engine->nodeEntries(), [], $chat_status());
    $last_snapshot = time();
    $nodes_cycle_due = microtime(true) + 1.0;
    $nodes_next_fragment_at = 0.0;
    $nodes_cycle_active = false;
    $nodes_cycle_queue = [];
    $nodes_cycle_index = 0;
    $nodes_route_revision = $route_engine->revision();
    $batch_queue_lookup = getenv('CM_FIDO_AXIP_BATCH_QUEUE_LOOKUP') !== '0';
    $independent_nodes_pacing = getenv('CM_FIDO_AXIP_INDEPENDENT_NODES_PACING') !== '0';
    $nodes_pacer = $independent_nodes_pacing ? new CM_FIDO_NETROM_Nodes_Pacer($config['nodes_gap']) : null;
    $nodes_payloads = static function (string $peer) use ($route_engine, &$config, &$peers): array {
        return $route_engine->nodesBroadcastPayloads($peer, 11, $config['nodes_min_quality'],
            $config['nodes_min_lifetime'], time(), $peers);
    };

    $nodes_stats = new CM_FIDO_NETROM_Nodes_Stats();
    $send_nodes_fragment = static function (array $item, array $active_maps) use ($nodes_stats, &$config, $send_link_frame, $log_path, $options): bool {
        $peerCall = (string) ($item['peer'] ?? '');
        $frame = isset($item['payload'])
            ? cm_fido_axip_build_nodes_frame((string) $config['nodecall'], (string) $item['payload'])
            : null;
        $send_diagnostics = [];
        if ($peerCall === '') {
            $send_diagnostics['failure_reason'] = 'empty_peer';
            $sent = false;
        } elseif (!isset($active_maps[$peerCall])) {
            $send_diagnostics['failure_reason'] = 'operator_stopped';
            $sent = false;
        } elseif (!is_string($frame)) {
            $send_diagnostics['failure_reason'] = 'nodes_frame_build_failed';
            $sent = false;
        } else {
            $sent = $send_link_frame($peerCall, $frame, $send_diagnostics);
        }
        $log_event = [
            'event' => $sent ? 'netrom_nodes_broadcast_sent' : 'netrom_nodes_broadcast_failed',
            'peer' => $peerCall,
            'fragment' => (int) ($item['fragment'] ?? 0),
            'fragments' => (int) ($item['fragments'] ?? 0),
            'route_entries' => is_string($item['payload'] ?? null) ? max(0, intdiv(strlen((string) $item['payload']) - 7, 21)) : 0,
            'frame_bytes' => is_string($frame) ? strlen($frame) - 2 : 0,
        ];
        $nodes_stats->record($log_event, $sent, time());
        cm_fido_axip_log(array_merge($log_event, $send_diagnostics), $log_path, $options['syslog']);
        return $sent;
    };
    cm_fido_axip_log([
        'event' => 'listener_started',
        'source_admission' => $config['admission'],
        'udp_ports' => array_values(array_unique(array_column($config['listeners'], 'port'))),
        'enabled_udp_maps' => array_keys(array_filter($peers, static fn(array $peer): bool => !$peer['raw'] && $peer['tcp_mode'] === '')),
        'enabled_tcp_master_maps' => array_keys(array_filter($peers, static fn(array $peer): bool => $peer['tcp_mode'] === 'master')),
        'enabled_tcp_slave_maps' => array_keys(array_filter($peers, static fn(array $peer): bool => $peer['tcp_mode'] === 'slave')),
        'tcp_listener_ports' => $tcp->listenerPorts(),
        'enabled_raw_maps' => array_keys(array_filter($peers, static fn(array $peer): bool => $peer['raw'])),
        'raw_ip_listening' => $raw_listener !== null,
        'batch_queue_lookup' => $batch_queue_lookup,
        'queued_retry_backoff' => $queued_retry_backoff,
        'supervised_fbb' => $fbb_service !== null,
        'independent_nodes_pacing' => $independent_nodes_pacing,
        'nodes_gap' => $nodes_pacer ? $config['nodes_gap'] : 10,
        'nodes_min_quality' => $config['nodes_min_quality'],
        'nodes_min_lifetime' => $config['nodes_min_lifetime'],
        'queue' => $spool,
    ], $log_path, $options['syslog']);

    $restart_enabled = !$options['once'] && getenv('CM_FIDO_AXIP_SELF_RESTART') === '1' && getenv('INVOCATION_ID') !== false;
    $restart_requested = false;
    if ($restart_enabled && ($completed = CM_FIDO_Packet_Sysop::completeAxipRestart(time())) !== null) {
        $log_link_event(['event' => 'packet_sysop_axip_restart_completed', 'user_id' => $completed['user']]);
    }

    $last_resolution = time();
    $sweep = null;
    $last_spool_cleanup = time() - CM_FIDO_AXIP_SPOOL_CLEANUP_INTERVAL;
    $next_log_cleanup = 0;
    $last_maintenance_tick = intdiv(time(), 10);
    $mail_for_interval = min(1440, max(0, (int) ($packet_config['beacon_mail_interval'] ?? 10))) * 60;
    $next_mail_for = time();
    $nts_alert_cursor = 0;
    $maintenance = null;
    $recipients = null;
    $maintenance_errors = 0;
    $next_nodes_poll_reply = 0;
    $terminate = false;
    if (!$options['once'] && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        $request_stop = static function () use (&$terminate): void { $terminate = true; };
        pcntl_signal(SIGTERM, $request_stop);
        pcntl_signal(SIGINT, $request_stop);
    }
    $startup = CM_FIDO_AXIP_Refresh::startup();
    $selection = $fbb_service ? new CM_FIDO_AXIP_Selection($wp_root, (string) $options['server_name'], $log_link_event) : null;
    $refresh = new CM_FIDO_AXIP_Refresh([PHP_BINARY, __DIR__ . '/cm-fido-axip-refresh.php',
        $wp_root, (string) $options['server_name'], $batch_queue_lookup ? '1' : '0', $spool]);
    $publisher = $fbb_service ? new CM_FIDO_AXIP_Refresh([PHP_BINARY,__DIR__.'/cm-fido-axip-refresh.php',
        $wp_root,(string)$options['server_name'],'status','-'],publisher:true) : null;
    $action_waiting = false;
    $publisher_errors = 0;
    $config_state = 'applied';
    $queue_snapshot = null;
    $draining = $pending = [];
    $loop_peak = 0;
    $space = false;
    $previous_tick = hrtime(true);
    while (!$terminate) {
        $tick_start = hrtime(true);
        $loop_peak = max($loop_peak, (int) (($tick_start - $previous_tick) / 1000000));
        $previous_tick = $tick_start;
        $selection?->tick($tick_start / 1e9);
        $resolver->tick($peers, microtime(true));
        $active_tcp_maps = $port_stopped ? [] : array_diff_key($peers, $stopped_maps);
        $tcp->connectDue($active_tcp_maps, microtime(true));
        $read = array_column($sockets, 'socket');
        $write = [];
        $tcp->addSelectStreams($read, $write);
        if ($gateway !== null) {
            $read[] = $gateway->stream();
        }
        $except = null;
        CM_FIDO_AXIP_Application::reap();
        $wait_us = ($fbb_service?->hasWork() || CM_FIDO_AXIP_Application::busy()) ? 10000 : 250000;
        if ($read === [] && $write === []) {
            usleep($wait_us);
            $selected = 0;
        } else {
            $selected = @stream_select($read, $write, $except, 0, $wait_us);
        }
        if ($terminate) break;
        if ($selected === false) {
            cm_fido_axip_log(['event' => 'socket_select_error'], $log_path, $options['syslog']);
            usleep(100000);
            $read = $write = [];
        }
        if ($gateway !== null && in_array($gateway->stream(), $read, true)) {
            try {
                $outbound = $gateway->outbound((string) $config['nodecall']);
            } catch (Throwable $error) {
                $gateway->close();
                $gateway = null;
                $outbound = null;
                cm_fido_axip_log(['event' => 'ipv4_gateway_tun_closed', 'reason' => $error->getMessage()], $log_path, $options['syslog']);
            }
            if ($outbound !== null && !empty($peers[$outbound[0]]['raw'])
                && empty($peers[$outbound[0]]['tcp_mode'])) {
                $send_link_frame($outbound[0], $outbound[1]);
            }
        }
        $frames = $tcp->service($read, $write, $active_tcp_maps, microtime(true));
        foreach ($tcp->takeClosed() as $peer_call) {
            if ($chat_link !== null) {
                $chat_link->transportClosed($peer_call);
            }
            foreach ($application_logins as $application_login) {
                $application_login->transportClosed('tcp:' . $peer_call);
            }
            $link_engine->transportClosed($peer_call, $log_link_event);
            if ($transit !== null) {
                $transit->resetPeer($peer_call);
            }
            $netrom_inbound->reset($peer_call);
            if ($fbb_service) $fbb_service->stop($peer_call);
            else $fbb_receiver->disconnectFallback($peer_call);
            $fbb_forwarder->onLinkDisconnected($peer_call, 'link_disconnected');
        }
        foreach ($sockets as $listener) {
            if (!in_array($listener['socket'], $read, true)) {
                continue;
            }
            $remote_string = '';
            if (isset($listener['raw_socket'])) {
                $received = cm_fido_axip_receive_raw($listener);
                if ($received === null) {
                    continue;
                }
                [$datagram, $remote_address] = $received;
                $remote_port = 0;
            } else {
                $datagram = @stream_socket_recvfrom($listener['socket'], CM_FIDO_AXIP_MAX_DATAGRAM + 1, 0, $remote_string);
                if (!is_string($datagram)) {
                    continue;
                }
                [$remote_address, $remote_port] = cm_fido_axip_endpoint($remote_string);
            }
            $frames[] = compact('listener', 'datagram', 'remote_address', 'remote_port', 'remote_string');
        }
        foreach ($port_stopped ? [] : $frames as $received) {
            $listener = $received['listener'];
            $raw = isset($listener['raw_socket']);
            $tcp_peer = $received['tcp_peer'] ?? null;
            $transport = $tcp_peer !== null ? 'tcp' : ($raw ? 'raw_ip' : 'udp');
            $datagram = $received['datagram'];
            $remote_address = $received['remote_address'];
            $remote_port = $received['remote_port'];
            $remote_string = $received['remote_string'] ?? '';
            $base_event = [
                'event' => 'frame_rejected',
                'transport' => $transport,
                'listener_port' => $listener['port'],
                'remote_address' => $remote_address,
                'remote_port' => $remote_port,
                'datagram_bytes' => strlen($datagram),
            ];
            if ($transport === 'udp' && strncmp($datagram, 'Keepalive', 9) === 0) {
                $matched_peer = null;
                foreach ($peers as $callsign => $peer_entry) {
                    if (!$peer_entry['raw'] && $peer_entry['tcp_mode'] === '' && is_array($peer_entry['endpoint']) && $peer_entry['endpoint']['address'] === $remote_address) {
                        $matched_peer = $callsign;
                        break;
                    }
                }
                $event = [
                    'event' => 'keepalive_received',
                    'listener_port' => $listener['port'],
                    'remote_address' => $remote_address,
                    'remote_port' => $remote_port,
                ];
                if ($matched_peer !== null) {
                    $event['peer'] = $matched_peer;
                }
                cm_fido_axip_log($event, $log_path, $options['syslog']);
                if ($options['once']) {
                    break 2;
                }
                continue;
            }
            try {
                $frame = cm_fido_axip_inspect_frame($datagram);
                $source_call = (string) $frame['source'];
                $base_event['source_callsign'] = $source_call;
                $callsign = $tcp_peer ?? cm_fido_axip_match_map_peer($peers, $source_call, $remote_address, $remote_port, $raw);
                if (isset($stopped_maps[$source_call]) || ($callsign !== null && isset($stopped_maps[$callsign]))) {
                    continue;
                }
                if ($gateway !== null && CM_FIDO_IP_Gateway::isDatagram($frame)) {
                    if ($raw && !$port_stopped && $callsign !== null
                        && $gateway->receive($frame, (string) $config['nodecall'], $callsign)) {
                        $monitor->record($frame, false);
                    }
                    continue;
                }
                $announced = CM_FIDO_Mail_For::recipients($frame);
                if ($announced !== []) {
                    $verified = static function (string $peer) use (&$peers, &$stopped_maps, $tcp_peer, $raw, $remote_address, $remote_port): bool {
                        if (isset($stopped_maps[$peer])) {
                            return false;
                        }
                        if ($tcp_peer !== null) {
                            return $peer === $tcp_peer;
                        }
                        $map = $peers[$peer];
                        return $map['tcp_mode'] === '' && (bool) $map['raw'] === $raw
                            && in_array($remote_address, (array) $map['resolved'], true)
                            && ($raw || (int) $map['port'] === $remote_port
                                || (is_array($map['endpoint']) && $map['endpoint']['address'] === $remote_address
                                    && (int) $map['endpoint']['port'] === $remote_port));
                    };
                    $node = (string)$config['nodecall'];
                    $bbs = (string)($packet_config['bbs_appl_call'] ?? '');
                    // Verify the endpoint before starting SQL and again before reserving a poll.
                    $fbb_forwarder->requestBeaconPoll($source_call,$forwarding_routes,$peer_calls,$verified,
                        static function () use ($environment,&$beacons,$source_call,$verified,$announced,$node,$bbs): bool {
                            if (!$environment) return CM_FIDO_Mail_For::forStation($announced,$node,$bbs);
                            if (count($beacons)<4 && !isset($beacons[$source_call])) {
                                $job = new CM_FIDO_AXIP_Application($environment,
                                    ['role'=>'beacon','recipients'=>$announced,'node'=>$node,'bbs'=>$bbs]);
                                $beacons[$source_call] = [$job,$verified];
                            }
                            return false;
                        });
                    if ($options['once']) {
                        break 2;
                    }
                    continue;
                }
                $chat_peer = $chat_link?->receivePeer($frame);
                if ($chat_peer !== null) {
                    $map_call = $chat_link->receiveMap($chat_peer);
                    $map = $peers[$map_call];
                    if ($port_stopped || isset($stopped_maps[$map_call])) {
                        continue;
                    }
                    if ($tcp_peer !== null ? $tcp_peer !== $map_call
                        : ($map['tcp_mode'] !== '' || (bool) $map['raw'] !== $raw
                            || !in_array($remote_address, (array) $map['resolved'], true))) {
                        cm_fido_axip_fail('BPQ Chat peer did not match its configured MAP endpoint.');
                    }
                    $chat_link->handle($frame, $chat_peer);
                    if ($options['once']) {
                        $chat_link->tick($stopped_maps);
                        break 2;
                    }
                    continue;
                }
                if ($tcp_peer !== null && $source_call !== $tcp_peer && $source_call !== explode('-', $tcp_peer, 2)[0]) {
                    cm_fido_axip_fail('AX/TCP source callsign did not match the stream’s MAP peer.');
                }
                $application_login = $application_logins[$frame['destination']] ?? null;
                if ($application_login !== null) {
                    $verified_map = $callsign !== null && ($tcp_peer !== null
                        || in_array($remote_address, (array) $peers[$callsign]['resolved'], true));
                    if (($callsign !== null || $raw) && !$verified_map) {
                        cm_fido_axip_fail('Application connection did not match the configured MAP endpoint.');
                    }
                    $reply = null;
                    $remote = $remote_string;
                    if ($tcp_peer !== null) {
                        $remote = 'tcp:' . $tcp_peer;
                        $reply = static function (string $peer, string $data) use ($tcp, $tcp_peer): bool {
                            return $tcp->send($tcp_peer, $data);
                        };
                    } elseif ($raw) {
                        $remote = 'raw:' . $remote_address;
                        $reply = static function (string $peer, string $data) use ($listener, $remote_address): bool {
                            return @socket_sendto($listener['raw_socket'], $data, strlen($data), 0, $remote_address, 0) === strlen($data);
                        };
                    }
                    $open_forwarding = null;
                    if ($frame['destination'] === $rms_application) {
                        if (!$verified_map) {
                            cm_fido_axip_fail('RMS requires a configured and verified MAP endpoint.');
                        }
                        if (!$environment) $open_forwarding = static fn(): CM_FIDO_Winlink_AX25 => new CM_FIDO_Winlink_AX25($source_call);
                    }
                    $bbs_connect = $frame['destination'] === ($packet_config['bbs_appl_call'] ?? '')
                        && (((int) $frame['control'] & 0xEF) === 0x2F);
                    if ($bbs_connect) {
                        $base_event['peer'] = $callsign ?? $source_call;
                        $base_event['destination'] = $frame['destination'];
                    }
                    if ($verified_map && $bbs_connect) {
                        $route = $environment ? ($eligible_routes[$callsign] ?? null) : CM_FIDO_AXIP_Inbound_FBB::eligibleRoute($callsign, $forwarding_routes);
                        if ($route !== null) {
                            $existing_source = $application_login->forwardingPeers()[$callsign] ?? $source_call;
                            if (isset($fbb_forwarder->activePeers()[$callsign])
                                || $fbb_receiver->hasActiveConversation($callsign) || isset($netrom_inbound->peers()[$callsign])
                                || $existing_source !== $source_call) {
                                $send_dm = $reply ?? static function (string $peer, string $data) use ($listener, $remote): bool {
                                    return @stream_socket_sendto($listener['socket'], $data, 0, $remote) === strlen($data);
                                };
                                $log_link_event(['event'=>'packet_fbb_overlapping_mailbox_declined','peer'=>$callsign,
                                    'source_callsign'=>$source_call,'destination'=>$frame['destination'],
                                    'dm_sent'=>cm_fido_axip_decline_mailbox_connect($frame, $send_dm)]);
                                if ($options['once']) break 2;
                                continue;
                            }
                            $map = $peers[$callsign];
                            $open_forwarding = static function () use ($callsign, $source_call, $frame, $route, $spool, &$spool_usage, $map, $remote_address, $remote_port, $listener, $options, $log_link_event, $fbb_service, $pressure, $environment): CM_FIDO_AXIP_Inbound_FBB {
                                return new CM_FIDO_AXIP_Inbound_FBB(
                                    $callsign, (string) $frame['destination'], $route, $spool,
                                    static function (array $incoming) use ($spool, &$spool_usage, $map, $remote_address, $remote_port, $listener): string {
                                        return cm_fido_axip_spool($spool, $spool_usage, $incoming, $map, [$remote_address, $remote_port], (string) $listener['port']);
                                    },
                                    static function (string $id) use ($spool, &$spool_usage, $options, $log_link_event): bool {
                                        $finished = cm_fido_axip_finish_spool($spool, $spool_usage, $id, (bool) $options['debug_spool']);
                                        if (!$finished) {
                                            $log_link_event(['event' => 'spool_processed_record_cleanup_failed', 'queue_id' => $id]);
                                        }
                                        return $finished;
                                    },
                                    $log_link_event,
                                    $source_call, 'inbound-application:', $fbb_service, $pressure, $environment,
                                    durableFallback: !$options['once'] && $fbb_service === null
                                );
                            };
                        }
                    }
                    $accepted = $application_login->handle($frame, $verified_map ? [] : $peers, $listener['socket'] ?? null,
                        $remote, $remote_address, false, $reply, $open_forwarding);
                    if ($bbs_connect) {
                        $log_link_event([
                            'event' => 'packet_bbs_inbound_dispatch',
                            'peer' => $callsign ?? $source_call,
                            'source_callsign' => $source_call,
                            'destination' => $frame['destination'],
                            'transport' => $transport,
                            'verified_map' => $verified_map,
                            'handler' => $open_forwarding !== null ? 'fbb' : 'interactive',
                            'accepted' => $accepted,
                        ]);
                    }
                    if ($options['once']) {
                        $application_login->tick();
                        break 2;
                    }
                    continue;
                }
                // Configured applications had first refusal. Never reset the node
                // sequence space for another local SSID or spool its empty SABM.
                if (CM_FIDO_AXIP_Spool_Control::unassignedConnect($frame,$config['nodecall'])) {
                    $log_link_event(['event'=>'axip_unassigned_application','destination'=>$frame['destination'],'peer'=>$source_call]);
                    if ($options['once']) break 2;
                    continue;
                }
                if ($callsign === null && $config['admission'] !== 'static' && $tcp_peer === null
                    && !isset($peers[$source_call]) && $source_call !== strtoupper((string) $config['nodecall'])) {
                    $endpoint = ['address' => $remote_address, 'port' => $remote_port];
                    if (filter_var($remote_address, FILTER_VALIDATE_IP) === false || (!$raw && $remote_port < 1)) {
                        cm_fido_axip_fail('Unconfigured AX/IP source has no usable endpoint.');
                    }

                    $existing = $learned[$source_call] ?? null;
                    if ($existing !== null && ($existing['endpoint'] !== $endpoint || $existing['raw'] !== $raw)) {
                        cm_fido_axip_fail('Unconfigured AX/IP source conflicts with an active temporary MAP.');
                    }
                    if ($config['admission'] !== 'observe' && $existing === null && count($learned) < 32) {
                        $same_address = array_filter($learned, static fn(array $entry): bool => $entry['endpoint']['address'] === $remote_address);
                        if (count($same_address) < 4) {
                            $learned[$source_call] = [
                                'endpoint' => $endpoint,
                                'raw' => $raw,
                                'tcp_mode' => '',
                                'port' => $remote_port,
                                'source_port' => $listener['port'],
                                'broadcast' => $config['admission'] === 'broadcast',
                                'expires' => time() + 900,
                            ];
                            $log_link_event([
                                'event' => 'axip_temporary_map_learned',
                                'peer' => $source_call,
                                'transport' => $transport,
                                'listener_port' => $listener['port'],
                                'remote_address' => $remote_address,
                                'remote_port' => $raw ? null : $remote_port,
                                'mode' => $config['admission'] === 'broadcast' ? 'AUTOADDMAP' : 'AUTOADDQUIET',
                                'nodes_broadcast' => $learned[$source_call]['broadcast'],
                                'expires_at' => gmdate('c', $learned[$source_call]['expires']),
                            ]);
                        }
                    }
                    if (isset($learned[$source_call])) {
                        $learned[$source_call]['expires'] = time() + 900;
                    }
                    if (!empty($login_station['mheard'])) {
                        unset($heard[$source_call]);
                        $heard[$source_call] = ['callsign' => $source_call, 'last_heard' => gmdate('c')];
                        if (count($heard) > 128) {
                            array_shift($heard);
                        }
                    }

                    // Dynamic stations never enter configured-peer forwarding, routing, or mail spool handlers.
                    $monitor->record($frame, false);
                    if (isset($learned[$source_call]) && $terminal_bridge !== null && $terminal_bridge->owns($source_call)) {
                        $was_connected = $link_engine->isConnected($source_call);
                        $link_engine->handle($frame, $source_call, $send_link_frame, $log_link_event,
                            static function (string $peer, string $bytes) use ($terminal_bridge): void {
                                $terminal_bridge->information($peer, $bytes);
                            }
                        );
                        $connected = $link_engine->isConnected($source_call);
                        if ($connected !== $was_connected) {
                            $terminal_bridge->linkChanged($source_call, $connected);
                        }
                    } else {
                        $reply = $raw ? static function (string $peer, string $data) use ($listener, $remote_address): bool {
                            return @socket_sendto($listener['raw_socket'], $data, strlen($data), 0, $remote_address, 0) === strlen($data);
                        } : null;
                        $interactive_login->handle($frame, $peers, $listener['socket'],
                            $raw ? 'raw:' . $remote_address : $remote_string, $remote_address, false, $reply);
                    }
                    if ($options['once']) {
                        $interactive_login->tick();
                        break 2;
                    }
                    continue;
                }
                if ($raw && $callsign === null) {
                    cm_fido_axip_fail('Raw AX/IP source did not match an enabled MAP callsign and IPv4 address.');
                }
                // LinBPQ can initiate a user circuit with its base callsign
                // while its configured node SSID keeps a separate AX.25 link.
                $verified_base_alias = $tcp_peer === null && $callsign !== null && $source_call !== $callsign
                    && explode('-', $source_call, 2)[0] === explode('-', $callsign, 2)[0]
                    && $frame['destination'] === strtoupper((string) $config['nodecall'])
                    && (int) $frame['address_count'] === 2;
                if ($verified_base_alias || $callsign === null || !isset($peers[$callsign])) {
                    $alias_reply = $raw && $verified_base_alias
                        ? static fn(string $peer,string $data): bool => @socket_sendto($listener['raw_socket'],$data,strlen($data),0,$remote_address,0)===strlen($data)
                        : null;
                    if ($interactive_login->handle($frame, $peers, $listener['socket'], $raw ? 'raw:'.$remote_address : $remote_string,
                        $remote_address, $verified_base_alias,$alias_reply)) {
                        if ($options['once']) {
                            $interactive_login->tick();
                            break 2;
                        }
                        continue;
                    }
                    if ($verified_base_alias) {
                        // A stray base-callsign control frame must not change the node link.
                        continue;
                    }
                    cm_fido_axip_fail('AX.25 source call did not match an enabled UDP MAP peer or a unique endpoint-verified basecall alias.');
                }
                if (isset($transit_peers[$callsign]) && $transport === 'udp'
                    && !in_array($remote_address, $peers[$callsign]['resolved'], true)) {
                    cm_fido_axip_fail('NET/ROM transit MAP source did not match its configured endpoint.');
                }
                $monitor->record($frame, false);
                $peer = &$peers[$callsign];
                $previous = $peer['endpoint'];
                if ($tcp_peer === null && !$peer['no_update']) {
                    $peer['endpoint'] = ['address' => $remote_address, 'port' => $remote_port];
                    $peer['learned_endpoint'] = !$raw;
                }
                $terminal_data = $terminal_bridge !== null && $terminal_bridge->owns($callsign)
                    && ($frame['destination'] ?? '') === strtoupper((string) $config['nodecall'])
                    && (int) ($frame['address_count'] ?? 0) === 2
                    && (((int) ($frame['control'] ?? -1) & 1) === 0)
                    && substr((string) $frame['frame'], 15, 1) === "\xF0";
                $netrom_circuit = $terminal_bridge !== null
                    && $frame['destination'] === strtoupper((string) $config['nodecall'])
                    && (int) $frame['address_count'] === 2 && (((int) $frame['control'] & 1) === 0)
                    && substr((string) $frame['frame'], 15, 1) === "\xCF"
                    ? $terminal_bridge->netromCircuit($callsign, substr((string) $frame['frame'], 16))
                    : null;
                $terminal_data = $terminal_data || $netrom_circuit !== null;
                $queue_id = $terminal_data ? '' : cm_fido_axip_spool($spool, $spool_usage, $frame, $peer, [$remote_address, $remote_port], (string) $listener['port']);
                $peer['last_seen'] = time();
                $peer['accepted_frames_received'] = (int) ($peer['accepted_frames_received'] ?? 0) + 1;
                $event = [
                    'event' => $terminal_data ? 'terminal_frame_validated' : 'frame_validated_queued',
                    'transport' => $transport,
                    'listener_port' => $listener['port'],
                    'peer' => $callsign,
                    'source_callsign' => $source_call,
                    'remote_address' => $remote_address,
                    'remote_port' => $remote_port,
                    'destination' => $frame['destination'],
                    'frame_bytes' => $frame['frame_bytes'],
                    'address_count' => $frame['address_count'],
                    'digipeater_count' => count($frame['digipeaters']),
                    'queue_id' => $queue_id,
                ];
                if ($peer['endpoint'] !== $previous) {
                    $event['map_endpoint_updated'] = true;
                }
                cm_fido_axip_log($event, $log_path, $options['syslog']);
                $aprs_handled = $aprs_messages->receive(1, $frame, (string) $callsign) || $aprs->receive(1, $frame);
                $nodes_offset = (int) $frame['address_count'] * 7;
                $nodes_poll = $frame['destination'] === 'NODES'
                    && strlen($frame['frame'] ?? '') === $nodes_offset + 9
                    && (ord($frame['frame'][$nodes_offset]) & 0xEF) === 0x03
                    && substr($frame['frame'], $nodes_offset + 1, 2) === "\xCF\xFE";
                if ($nodes_poll && !empty($peer['broadcast']) && (int) $config['port_quality'] > 0
                    && ($nodes_pacer !== null || (!$nodes_cycle_active && time() >= $next_nodes_poll_reply))) {
                    $nodes_cycle_due = microtime(true);
                    if ($nodes_pacer !== null) {
                        $nodes_pacer->request($nodes_cycle_due, $callsign);
                    }
                    $next_nodes_poll_reply = time() + 60;
                }
                $nodes_handled = $route_engine->handle($frame, $callsign);
                if ($nodes_handled) {
                    cm_fido_axip_log([
                        'event' => 'netrom_nodes_received',
                        'peer' => $callsign,
                        'listener_port' => $listener['port'],
                    ], $log_path, $options['syslog']);
                    // A newly learned table can now be shared with other
                    // MAP rows that have their BPQ B/broadcast option set.
                    if ($nodes_pacer === null && $route_engine->revision() !== $nodes_route_revision) {
                        $nodes_route_revision = $route_engine->revision();
                        $nodes_cycle_active = false;
                        $nodes_stats->interrupt();
                        $nodes_cycle_queue = [];
                        $nodes_cycle_index = 0;
                        $nodes_cycle_due = microtime(true) + 5.0;
                    }
                }
                $fbb_handled_ids = [];
                $node_control_handled = false;
                $bbs_login = $application_logins[$packet_config['bbs_appl_call'] ?? ''] ?? null;
                $on_information = static function (string $peer_call, string $information) use ($fbb_receiver, $fbb_service, $fbb_forwarder,
                    $terminal_bridge, $queue_id, $bbs_login, $netrom_inbound, $log_link_event, &$fbb_handled_ids, &$node_control_handled): void {
                    if ($terminal_bridge !== null && $terminal_bridge->information($peer_call, $information)) {
                        return;
                    }
                    $mailbox_owned = ($fbb_service?->ownsMailbox($peer_call) ?? false)
                        || isset($bbs_login?->forwardingPeers()[$peer_call]) || isset($netrom_inbound->peers()[$peer_call]);
                    $node_control_handled = cm_fido_axip_dispatch_node_fbb($fbb_forwarder, $fbb_receiver, $peer_call, $information,
                        $queue_id, $mailbox_owned, $fbb_handled_ids, $log_link_event);
                };
                $was_connected = $link_engine->isConnected($callsign);
                $is_inbound_sabm = (((int) ($frame['control'] ?? -1) & 0xEF) === 0x2F);
                $netrom_control_handled = false;
                $unowned_netrom = false;
                $on_netrom = null;
                $local_netrom = $frame['destination'] === strtoupper((string) $config['nodecall'])
                    && (int) $frame['address_count'] === 2 && (((int) $frame['control'] & 1) === 0)
                    && substr((string) $frame['frame'], 15, 1) === "\xCF";
                if ($netrom_circuit !== null) {
                    $on_netrom = static function (string $peer_call, string $information) use ($netrom_circuit): void {
                        $netrom_circuit->receive($information);
                    };
                } elseif ($local_netrom && $fbb_forwarder->matchesNetrom($callsign, substr((string) $frame['frame'], 16))) {
                    $on_netrom = static function (string $peer_call, string $information) use ($fbb_forwarder, $fbb_receiver, $queue_id, &$fbb_handled_ids, $raw, $log_link_event): void {
                        if ($raw && ($fbb_forwarder->reverseMode($peer_call) !== null || $fbb_forwarder->isAwaitingReverseSidAck($peer_call))) {
                            $opcode = ord($information[19]) & 0x0F;
                            if (in_array($opcode, [3, 4, 5, 6], true)) {
                                $log_link_event([
                                    'event' => 'packet_fbb_raw_netrom_reverse_reply',
                                    'peer' => $peer_call,
                                    'opcode' => $opcode,
                                    'netrom_tx' => ord($information[17]),
                                    'netrom_rx' => ord($information[18]),
                                    'information_bytes' => strlen($information) - 20,
                                ]);
                            }
                        }
                        $text = $fbb_forwarder->receiveNetrom($peer_call, $information);
                        cm_fido_axip_dispatch_fbb($fbb_forwarder, $fbb_receiver, $peer_call, $text, $queue_id, true, $fbb_handled_ids);
                    };
                } elseif ($local_netrom) {
                    $verified_source = $tcp_peer !== null || in_array($remote_address, (array) $peer['resolved'], true)
                        ? $source_call : '';
                    $open_mailbox = static function (string $destination, string $source) use (
                        $callsign, $terminal_bridge, $fbb_forwarder, $fbb_receiver, $application_logins,
                        $forwarding_routes, $spool, &$spool_usage, $options, $log_link_event, $packet_config, $config, $fbb_service, $pressure, $environment, $eligible_routes
                    ): ?CM_FIDO_AXIP_Inbound_FBB {
                        $direct = $application_logins[$packet_config['bbs_appl_call'] ?? ''] ?? null;
                        if (($terminal_bridge !== null && isset($terminal_bridge->reservedPeers()[$callsign]))
                            || isset($fbb_forwarder->activePeers()[$callsign]) || $fbb_forwarder->usesNetrom($callsign)
                            || $fbb_receiver->hasActiveConversation($callsign)
                            || ($direct !== null && isset($direct->forwardingPeers()[$callsign]))) {
                            return null;
                        }
                        $route = $environment ? ($eligible_routes[$callsign] ?? null) : CM_FIDO_AXIP_Inbound_FBB::eligibleRoute($callsign, $forwarding_routes);
                        if ($route === null || ($destination === $config['nodecall'] && empty($route['netrom_mailbox']))) {
                            return null;
                        }
                        return new CM_FIDO_AXIP_Inbound_FBB(
                            $callsign, $destination, $route, $spool,
                            static fn(array $record): string => $record['queue_id'],
                            static function (string $id) use ($spool, &$spool_usage, $options, $log_link_event): bool {
                                $finished = cm_fido_axip_finish_spool($spool, $spool_usage, $id, (bool) $options['debug_spool']);
                                if (!$finished) {
                                    $log_link_event(['event' => 'spool_processed_record_cleanup_failed', 'queue_id' => $id]);
                                }
                                return $finished;
                            },
                            static fn(array $event) => $log_link_event($event + ['transport' => 'netrom']),
                            $source, 'inbound-netrom:', $fbb_service, $pressure, $environment,
                            durableFallback: !$options['once'] && $fbb_service === null
                        );
                    };
                    $on_netrom = static function (string $peer_call, string $information) use (
                        $netrom_inbound, $link_engine, $verified_source, $queue_id, $open_mailbox,
                        $transit, $transit_peers, $terminal_bridge, $fbb_forwarder, $fbb_receiver, &$netrom_control_handled, &$unowned_netrom
                    ): void {
                        $handled = $netrom_inbound->receive($link_engine, $peer_call, $verified_source, $information, $queue_id, $open_mailbox);
                        if ($handled !== null) {
                            $netrom_control_handled = $handled;
                        } elseif (isset($transit_peers[$peer_call])) {
                            $busy = isset($fbb_forwarder->activePeers()[$peer_call]) || $fbb_receiver->hasActiveConversation($peer_call)
                                || ($terminal_bridge !== null && $terminal_bridge->owns($peer_call));
                            $netrom_control_handled = $transit->receive($peer_call, $information, $busy);
                        } else {
                            $unowned_netrom=true;
                        }
                    };
                }
                $link_engine->handle($frame, $callsign, $send_link_frame, $log_link_event, $on_information, $on_netrom);
                if ($local_netrom && !$netrom_control_handled && $queue_id!=='' && !$fbb_handled_ids) {
                    $reason = CM_FIDO_AXIP_Spool_Control::unusualControl($frame['frame']);
                    if ($unowned_netrom && $reason===null && strlen($frame['frame'])>=36 && (ord($frame['frame'][35])&15)===5) {
                        // Unmatched circuits cannot grant access to Chat or a terminal.
                        // Keep the bytes staged for review, without logging their contents.
                        $kind=CM_FIDO_AXIP_Inventory::classify($frame+['frame_base64'=>base64_encode($frame['frame'])])[0];
                        $log_link_event(['event'=>'axip_unowned_netrom','peer'=>$callsign,'queue_id'=>$queue_id,'kind'=>$kind]);
                    }
                    if ($reason!==null) {
                        $log_link_event(['event'=>'axip_netrom_control_retained','peer'=>$callsign,'queue_id'=>$queue_id,'reason'=>$reason]);
                    }
                }
                $is_connected = $link_engine->isConnected($callsign);
                if ($is_inbound_sabm || ($was_connected && !$is_connected)) {
                    $netrom_inbound->reset($callsign);
                }
                if (isset($transit_peers[$callsign]) && ($is_inbound_sabm || $was_connected && !$is_connected)) {
                    $transit->resetPeer($callsign);
                }
                if ($terminal_bridge !== null && ($was_connected !== $is_connected || ($is_inbound_sabm && $is_connected))) {
                    $terminal_bridge->linkChanged($callsign, $is_connected, $is_inbound_sabm);
                }
                if ($is_inbound_sabm && $is_connected) {
                    // SABM resets the AX.25 sequence state even when the
                    // peer was already connected outbound or simultaneously.
                    // Treat every inbound SABM as a fresh application session
                    // so the caller receives IDMSG before sending BBS.
                    $fbb_receiver->onLinkConnected($callsign);
                    $fbb_forwarder->onLinkConnected($callsign);
                    $idmsg = preg_replace('/\\r\\n?|\\n/', "\\r", (string) ($config['idmsg'] ?? ''));
                    $idmsg = is_string($idmsg) ? $idmsg : '';
                    if (trim($idmsg, "\\r") !== '') {
                        $idmsg = rtrim($idmsg, "\\r") . "\\r";
                        if ($link_engine->sendApplication($callsign, $idmsg)) {
                            $log_link_event(['event' => 'ax25_idmsg_queued', 'peer' => $callsign, 'bytes' => strlen($idmsg)]);
                        } else {
                            $log_link_event(['event' => 'ax25_idmsg_queue_failed', 'peer' => $callsign, 'bytes' => strlen($idmsg)]);
                        }
                    } else {
                        $log_link_event(['event' => 'ax25_idmsg_not_configured', 'peer' => $callsign]);
                    }
                } elseif (!$was_connected && $is_connected) {
                    if ($terminal_bridge === null || !$terminal_bridge->owns($callsign)) {
                        $fbb_receiver->onLinkConnected($callsign);
                        $fbb_forwarder->onLinkConnected($callsign);
                    }
                } elseif ($was_connected && !$is_connected) {
                    if ($fbb_service) $fbb_service->stop($callsign);
                    else $fbb_receiver->disconnectFallback($callsign);
                    $fbb_forwarder->onLinkDisconnected($callsign, 'link_disconnected');
                }
                if ($link_engine->isConnected($callsign)) {
                    $route_engine->handleTraffic($frame);
                }
                if (cm_fido_axip_frame_is_local_ui_application($frame, (string) $config['nodecall'])) {
                    cm_fido_axip_log([
                        'event' => 'axip_ui_pid_f0_application_discarded',
                        'peer' => $callsign,
                        'source' => $frame['source'],
                        'destination' => $frame['destination'],
                        'listener_port' => $listener['port'],
                        'queue_id' => $queue_id,
                        'payload_bytes' => max(0, strlen((string) ($frame['frame'] ?? '')) - (7 * (int) ($frame['address_count'] ?? 2)) - 2),
                    ], $log_path, $options['syslog']);
                }
                if ($queue_id !== '' && ($node_control_handled || $netrom_control_handled || $nodes_poll || $aprs_handled
                    || cm_fido_axip_frame_is_handled($frame, $nodes_handled, (string) $config['nodecall']))) {
                    if (!cm_fido_axip_finish_spool($spool, $spool_usage, $queue_id, (bool) $options['debug_spool'])) {
                        $log_link_event(['event'=>'spool_processed_record_cleanup_failed','queue_id'=>$queue_id]);
                    }
                }
                foreach (array_unique($fbb_handled_ids) as $handled_id) {
                    if (($fbb_service === null && !$fbb_receiver->prepareCleanup((string) $handled_id, $spool))
                        || !cm_fido_axip_finish_spool($spool, $spool_usage, (string) $handled_id, (bool) $options['debug_spool'])) {
                        $log_link_event(['event' => 'spool_processed_record_cleanup_failed', 'queue_id' => (string) $handled_id]);
                    } else {
                        // Only release a claim after the checkpoint/message outcome is durable
                        // and the original staged record has actually been removed.
                        if ($fbb_service === null) $fbb_receiver->completeFrameClaim((string) $handled_id);
                    }
                }
                unset($peer);
            } catch (Throwable $error) {
                if (str_contains($error->getMessage(), 'spool') || str_contains($error->getMessage(), 'queue the validated')) ++$storage_errors;
                $base_event['reason'] = $error->getMessage();
                cm_fido_axip_log_rejection($base_event, $log_path, $options['syslog']);
            }
            if ($options['once']) {
                break 2;
            }
        }

        $now = time();
        $monotonic_now = microtime(true);
        $published = $publisher?->tick($tick_start/1e9);
        if (isset($published['error'])) ++$publisher_errors;
        if (!empty($published['requested'])) $action_waiting = true;
        $snapshot = $options['once'] ? null : $refresh->tick($tick_start / 1e9);
        if ($snapshot !== null) {
            $prior_state = $config_state;
            if (isset($snapshot['error'])) {
                $eligible_routes = [];
                $recipients = null;
                $config_state = $snapshot['error'];
                $queue_snapshot = null;
            } else {
                $draining = [];
                $recipients = $snapshot['recipients'] ?? null;
                $reader_ms = $snapshot['reader_ms'] ?? 0;
                $pending = $snapshot['pending'];
                $space = $snapshot['space'];
                $reserved = $fbb_forwarder->activePeers() + $netrom_inbound->peers()
                    + ($terminal_bridge?->reservedPeers() ?? []);
                foreach ($peer_calls as $call) {
                    if ($fbb_receiver->hasActiveConversation($call)) $reserved[$call] = true;
                }
                foreach ($application_logins as $login) {
                    $reserved += $login->forwardingPeers();
                    if ($login->busy()) $reserved['login'] = true;
                }
                if ($interactive_login->busy()) $reserved['login'] = true;
                if ($fbb_service?->busy() || $transit?->busy() || $tcp->hasPendingOutput()) $reserved['sessions'] = true;
                $reserved += $fbb_forwarder->autoConnectReservations();
                foreach ($chat_link?->peerStatus() ?? [] as $chatPeer => $state) {
                    if ($state['stage'] === 'Linked') $reserved[$chat_peers[$chatPeer]['map'] ?? $chatPeer] = true;
                }
                $disconnected = static function (string $call) use ($link_engine, $send_link_frame, $log_link_event, &$draining): bool {
                    if ($link_engine->isConnected($call)) {
                        if ($link_engine->transitWindowReady($call)) {
                            $link_engine->disconnectPeer($call, $send_link_frame, $log_link_event, true);
                        }
                    } elseif (!$link_engine->isConnecting($call) && !$link_engine->isDisconnecting($call)) {
                        return true;
                    }
                    $draining[$call] = true;
                    return false;
                };
                $changed = static function (string $call) use (&$peers, &$learned, $link_engine, $resolver): void {
                    unset($learned[$call]);
                    $link_engine->forgetTemporaryPeer($call);
                    if (isset($peers[$call])) $resolver->schedule($peers, microtime(true), [$call=>true]);
                };
                $chat_maps = array_fill_keys(array_column($chat_peers,'map'), true) + $chat_peers;
                $config_state = CM_FIDO_AXIP_Refresh::apply($config, $peers, $sockets, $snapshot['config'],
                    $reserved, $chat_maps, $startup !== $snapshot['startup'], $restart_enabled, $disconnected, $changed);
                if (in_array($config_state, ['restart_ready','disabled'],true)) {
                    $stopping = $config_state === 'disabled';
                    foreach ($peer_calls as $call) {
                        if (!$disconnected($call)) $config_state = $stopping ? 'disabled_pending_stop' : 'draining';
                    }
                }
                if (in_array($config_state, ['draining','disabled_pending_stop'], true)) {
                    $draining += array_fill_keys($peer_calls, true);
                }
                $listener_ports = array_column($config['listeners'], 'port');
                $peer_calls = array_keys($peers);
                $diagnostic_maps = array_filter($peers, static fn($map) => !empty($map['diagnostics']));
                $forwarding_diagnostics = array_intersect_key($forwarding_diagnostics, $diagnostic_maps)
                    + array_fill_keys(array_keys($diagnostic_maps), []);
                // Never authorize a new session against a MAP that failed to apply.
                $eligible_routes = [];
                if ($config_state === 'applied') {
                    $eligible_routes = $snapshot['eligible'] ?? [];
                    $forwarding_routes = $snapshot['routes'];
                    $queue_snapshot = $snapshot['queued'];
                } else {
                    $queue_snapshot = null;
                }
                $scheduled_peers = $fbb_forwarder->scheduledPeers($forwarding_routes, $peer_calls);
            }
            if ($prior_state !== $config_state) $log_link_event(['event'=>'axip_configuration','state'=>$config_state]);
            if (in_array($config_state, ['restart_ready','disabled'], true)) {
                $publisher?->close();
                $restart_requested = $config_state === 'restart_ready';
                $status = (array) get_option('cm_fido_packet_forwarding_status', []);
                $status['axip']['configuration'] = $config_state;
                $status['published_at'] = 0;
                update_option('cm_fido_packet_forwarding_status', $status, false);
                break;
            }
            $last_forwarding_status = 0;
        }
        foreach ($beacons as $source=>[$job,$verified]) {
            try {
                $answer = $job->poll();
                if ($answer === null) continue;
                if (!$port_stopped && ($answer['local'] ?? false) === true) {
                    $fbb_forwarder->requestBeaconPoll((string)$source,$forwarding_routes,$peer_calls,$verified,static fn()=>true);
                }
            } catch (Throwable $error) {
                $log_link_event(['event'=>'axip_mail_for_lookup_failed']);
            }
            $job->close();
            unset($beacons[$source]);
        }
        $fbb_forwarder->pumpApplications($link_engine,
            static function (string $peer,string $bytes,string $id,bool $netrom) use ($fbb_forwarder,$fbb_receiver): void {
                $handled = [];
                cm_fido_axip_dispatch_fbb($fbb_forwarder,$fbb_receiver,$peer,$bytes,$id,$netrom,$handled);
            });
        $fbb_service?->tick();
        $interactive_login->tick();
        if (!$port_stopped && $chat_link !== null) {
            $chat_link->tick($stopped_maps);
        }
        if (!$port_stopped && !$options['once']) {
            $map_reporter->tick($now, $chat_link);
        }
        foreach ($application_logins as $application_login) {
            $application_login->tick();
        }
        $monitor->publish();
        foreach ($learned as $call => $entry) {
            if ($entry['expires'] <= $now && ($terminal_bridge === null || !$terminal_bridge->owns((string) $call))) {
                unset($learned[$call]);
                $link_engine->forgetTemporaryPeer((string) $call);
                $log_link_event(['event' => 'axip_temporary_map_expired', 'peer' => (string) $call]);
            }
        }
        $netrom_inbound->tick($link_engine);
        $active_maps = $port_stopped ? [] : array_diff_key($peers + $learned, $stopped_maps);
        if ($terminal_bridge !== null) {
            $terminal_bridge->tick($link_engine, $active_maps, $scheduled_peers + $fbb_forwarder->activePeers(), $send_link_frame, $log_link_event, [$route_engine, 'nodeEntries'], strtoupper((string) $config['nodecall']));
        }
        $unavailable_tcp = array_fill_keys(array_diff(array_keys($peers), array_keys($active_maps)), true);
        foreach ($peers as $call => $peer_config) {
            if ($peer_config['tcp_mode'] !== '' && !$tcp->isReady($call)) {
                $unavailable_tcp[$call] = true;
            }
        }
        $fbb_forwarder->tickNetrom($link_engine, (string) $config['nodecall']);
        $direct_forwarding_peers = array_filter(
            $fbb_forwarder->activePeers(),
            static fn(array $session): bool => empty($session['partner']['netrom_mailbox'])
        );
        $connected_direct_peers = array_filter(array_keys($direct_forwarding_peers), [$link_engine, 'isConnected']);
        $terminal_reservations = $terminal_bridge !== null ? $terminal_bridge->reservedPeers() : [];
        [$persistent_peers, $auto_connect_exclusions] = CM_FIDO_AXIP_Persistence_Policy::select(
            !empty($config['auto_connect']), $active_maps, $unavailable_tcp, $scheduled_peers,
            $fbb_forwarder->autoConnectReservations(), $terminal_reservations
        );
        $persistent_peers = array_diff_key($persistent_peers, $draining);
        $link_engine->tick($send_link_frame, $log_link_event, $peer_calls, $auto_connect_exclusions + $draining,
            $direct_forwarding_peers, $persistent_peers, $terminal_reservations, $unavailable_tcp);
        foreach ($connected_direct_peers as $peer_call) {
            if (!$link_engine->isConnected($peer_call)) {
                if ($fbb_service) $fbb_service->stop($peer_call);
                else $fbb_receiver->disconnectFallback($peer_call);
                $fbb_forwarder->onLinkDisconnected($peer_call, 'link_disconnected');
            }
        }
        if ($monotonic_now - $last_forwarder_tick >= 5.0) {
            $last_forwarder_tick = $monotonic_now;
            $inbound_forwarding = [];
            foreach ($application_logins as $application_login) {
                $inbound_forwarding += $application_login->forwardingPeers();
            }
            $fbb_forwarder->tick(
                $forwarding_routes,
                $link_engine,
                $peer_calls,
                $send_link_frame,
                ($terminal_bridge !== null ? $terminal_bridge->reservedPeers() : []) + $unavailable_tcp + $inbound_forwarding + $netrom_inbound->peers(),
                [$fbb_receiver, 'hasActiveConversation'],
                $batch_queue_lookup && (!$selection || $queue_snapshot !== null), $queue_snapshot, $selection ? [$selection, 'select'] : null, $draining
            );
        }
        if ($transit !== null) {
            $busy = $fbb_forwarder->activePeers() + $unavailable_tcp;
            if ($terminal_bridge !== null) {
                $busy += $terminal_bridge->reservedPeers();
            }
            foreach ($transit_peers as $call => $peer_config) {
                if ($fbb_receiver->hasActiveConversation($call)) {
                    $busy[$call] = true;
                }
            }
            $transit->tick($route_engine, $link_engine, $transit_peers, $busy, $scheduled_peers, $send_link_frame);
        }
        if ($now - $last_forwarding_status >= 10) {
            CM_FIDO_DB_Diagnostics::flush();
            $monitor->capture(CM_FIDO_Radio_Link_Options::configured(1, true), [(string) $config['nodecall'], ...array_keys($application_logins)]);
            $stations = [];
            foreach ($peer_calls as $call) {
                $stations[$call] = $link_engine->diagnostics($call) + $fbb_forwarder->diagnostics($call);
                $stations[$call]['suspended'] = isset($stopped_maps[$call]);
            }
            $health = [
                'published_at' => $now,
                'axip'=>cm_fido_axip_resources($sockets) + ['stations'=>$stations,'uptime'=>$now-$worker_started,'memory'=>memory_get_usage(true),
                    'applications'=>CM_FIDO_AXIP_Application::count(),'maintenance_errors'=>$maintenance_errors,'publisher_errors'=>$publisher_errors,'reader_ms'=>$reader_ms ?? null,'pressure'=>$pressure->refused(),'version'=>CM_FIDO_VERSION,'configuration'=>$config_state,'transfers'=>$transfers,'selection_errors'=>$selection?->errors() ?? 0,'spool'=>$spool_usage,'free_bytes'=>$space,
                    'storage_errors'=>$storage_errors,'loop_peak_ms'=>$loop_peak,'dns'=>$resolver->health($peers),
                    'receiver'=>$fbb_service?->health(),'pending'=>$pending,'recovery'=>$recovery],
                'history' => $forwarding_history,
                'diagnostics' => $forwarding_diagnostics,
                'partners' => $fbb_forwarder->partnerStatus($forwarding_routes, $peer_calls, $link_engine, $fbb_receiver, $now),
            ];
            if (!$publisher) update_option('cm_fido_packet_forwarding_status',$health,false);
            elseif (!$publisher->publish($health + ['runtime'=>$fbb_forwarder->runtimeSnapshot()])) ++$publisher_errors;
            $last_forwarding_status = $now;
        }
        if ($nodes_pacer !== null) {
            // Route churn is reflected at the next scheduled start. Never restart a table mid-flight.
            $broadcast_maps = (int) $config['port_quality'] === 0
                ? [] : array_filter($active_maps, static fn(array $map): bool => !empty($map['broadcast']));
            $nodes_stats->interrupt($broadcast_maps);
            $nodes_pacer->tick(
                $monotonic_now,
                $broadcast_maps,
                $nodes_payloads,
                static fn(array $item): bool => $send_nodes_fragment($item, $active_maps),
                $terminal_reservations || $fbb_service?->busy() || $tcp->hasPendingOutput()
                    || $fbb_forwarder->activePeers() || array_sum($link_engine->pendingBytes()) > 0
            );
        } else {
            if ($route_engine->revision() !== $nodes_route_revision) {
                $nodes_route_revision = $route_engine->revision();
                $nodes_cycle_active = false;
                $nodes_stats->interrupt();
                $nodes_cycle_queue = [];
                $nodes_cycle_index = 0;
                $nodes_cycle_due = $monotonic_now + 5.0;
            }
            if (!$nodes_cycle_active && $monotonic_now >= $nodes_cycle_due) {
                $nodes_cycle_queue = [];
                foreach ($active_maps as $callsign => $peer) {
                    if (empty($peer['broadcast']) || (int) $config['port_quality'] === 0) {
                        continue;
                    }
                    $fragments = $nodes_payloads((string) $callsign);
                    foreach ($fragments as $index => $payload) {
                        $nodes_cycle_queue[] = [
                            'peer' => (string) $callsign,
                            'payload' => (string) $payload,
                            'fragment' => $index + 1,
                            'fragments' => count($fragments),
                        ];
                    }
                }
                $nodes_cycle_index = 0;
                $nodes_cycle_active = $nodes_cycle_queue !== [];
                $nodes_next_fragment_at = $monotonic_now;
                if (!$nodes_cycle_active) {
                    $nodes_cycle_due = $monotonic_now + 900.0;
                }
            }
            if ($nodes_cycle_active && $monotonic_now >= $nodes_next_fragment_at) {
                $item = $nodes_cycle_queue[$nodes_cycle_index] ?? null;
                $peerCall = (string) ($item['peer'] ?? '');
                $sent = $send_nodes_fragment($item ?? [], $active_maps);
                if ($sent || !isset($peers[$peerCall], $active_maps[$peerCall])) {
                    $nodes_cycle_index++;
                }
                if ($nodes_cycle_index >= count($nodes_cycle_queue)) {
                    $nodes_cycle_active = false;
                    $nodes_cycle_due = $monotonic_now + 900.0;
                } else {
                    $nodes_next_fragment_at = $monotonic_now + ($sent ? 10.0 : 60.0);
                }
            }
        }
        if ($now - $last_snapshot >= 2) {
            if (is_file($spool.'/.maintenance/current')) {
                try {
                    $maintenanceQueue = new CM_FIDO_AXIP_Maintenance($spool);
                    $job = $maintenanceQueue->status();
                    if (in_array($job['state'], ['approved','waiting'], true) && $job['mode']==='idle') {
                        $occupied = $fbb_forwarder->activePeers() + $netrom_inbound->peers();
                        foreach ($application_logins as $login) {
                            $occupied += $login->forwardingPeers();
                            if ($login->busy()) $occupied['login']=true;
                        }
                        foreach ($peer_calls as $call) {
                            if ($fbb_receiver->hasActiveConversation((string)$call)) $occupied[$call]=true;
                        }
                        $busy = $occupied || $fbb_service?->busy() || $transit?->busy() || $tcp->hasPendingOutput()
                            || $interactive_login->busy() || $terminal_bridge?->reservedPeers() || CM_FIDO_AXIP_Application::busy();
                        $maintenanceQueue->tick($spool_lock,$busy,$spool_usage);
                    }
                } catch (Throwable $error) {
                    ++$maintenance_errors;
                }
            }
            $request = !$publisher || $action_waiting ? CM_FIDO_Packet_Sysop::pendingNodeAction() : null;
            $action_waiting = false;
            if (is_array($request)) {
                $actor = (int) ($request['user'] ?? 0);
                $action = (string) ($request['action'] ?? '');
                $peer = (string) ($request['peer'] ?? '');
                $result = $action === 'restart_axip'
                    ? 'AX/IP restart request expired before forwarding was idle or sysop access was revoked.'
                    : 'Port 1 action expired or sysop access was revoked.';
                if ($now - (int) ($request['time'] ?? 0) <= 30 && CM_FIDO_Packet_Terminal_Data::isSysop($actor)) {
                    if ($action === 'retry_chat') {
                        if ($port_stopped || $chat_link === null) {
                            $result = 'Outbound Chat retry unavailable.';
                        } else {
                            $chat_link->retryOutbound($stopped_maps);
                            $result = 'Eligible outbound Chat links scheduled for retry.';
                        }
                    } elseif ($action === 'restart_axip') {
                        if (!$restart_enabled) {
                            $result = 'AX/IP self-restart is disabled in the worker service.';
                        } elseif (!CM_FIDO_Packet_Sysop::axipRestartAllowed()) {
                            $result = 'AX/IP terminal restart is disabled in Port 1 settings.';
                        } else {
                            $busy = $fbb_forwarder->activePeers() + $netrom_inbound->peers();
                            foreach ($application_logins as $application_login) {
                                $busy += $application_login->forwardingPeers();
                            }
                            foreach ($peer_calls as $call) {
                                if ($fbb_receiver->hasActiveConversation((string) $call)) {
                                    $busy[(string) $call] = true;
                                }
                            }
                            if ($busy || $fbb_service?->busy() || $transit?->busy() || $tcp->hasPendingOutput()
                                || $interactive_login->busy() || $terminal_bridge?->reservedPeers() || $now - (int) $request['time'] < 2) {
                                // Leave the one-shot request queued until idle or expiry.
                                $request = null;
                            } elseif (CM_FIDO_Packet_Sysop::beginAxipRestart($request, $now)) {
                                $log_link_event(['event' => 'packet_sysop_axip_restart_started', 'user_id' => $actor]);
                                $restart_requested = true;
                                break;
                            } else {
                                $result = 'Could not save restart status. The worker was left running.';
                            }
                        }
                    } elseif ($action === 'refresh_dns' && isset($peers[$peer])) {
                        $failed = $resolver->schedule($peers,microtime(true),[$peer=>true]);
                        $result = $failed ? 'Resolver unavailable.' : "DNS refresh requested for $peer.";
                    } elseif ($action === 'recycle_receiver' && isset($peers[$peer])) {
                        $result = $fbb_service?->recycleIdle($peer) ? 'Idle receiver retiring.' : 'Receiver busy or unavailable.';
                    } elseif ($action === 'connect_idle' && isset($peers[$peer])) {
                        $result = !$port_stopped && !isset($stopped_maps[$peer]) && !isset($draining[$peer])
                            && !isset($unavailable_tcp[$peer]) && !isset($terminal_bridge?->reservedPeers()[$peer])
                            && !isset($fbb_forwarder->autoConnectReservations()[$peer]) && !$fbb_receiver->hasActiveConversation($peer)
                            && !isset($fbb_forwarder->activePeers()[$peer]) && !$link_engine->isConnected($peer)
                            && !$link_engine->isDisconnecting($peer) && !$link_engine->isConnecting($peer)
                            && $link_engine->connectPeer($peer,$send_link_frame,$log_link_event)
                            ? "Connect requested for $peer." : 'MAP unavailable or busy.';
                    } elseif ($action === 'reset' || $action === 'disconnect_idle') {
                        $busy = $fbb_forwarder->activePeers() + $netrom_inbound->peers() + $unavailable_tcp;
                        if ($terminal_bridge !== null) {
                            $busy += $terminal_bridge->reservedPeers();
                        }
                        foreach ($application_logins as $application_login) {
                            $busy += $application_login->forwardingPeers();
                        }
                        $reset = 0;
                        $skipped = 0;
                        foreach ($peer_calls as $call) {
                            if ($action === 'disconnect_idle' && ($call !== $peer || $interactive_login->busy()
                                || $transit?->busy() || isset($chat_maps[$call]))) continue;
                            if (!$link_engine->isConnected($call)) {
                                continue;
                            }
                            if (isset($busy[$call]) || $fbb_forwarder->usesNetrom($call) || $fbb_receiver->hasActiveConversation($call)
                                || !$link_engine->disconnectPeer($call, $send_link_frame, $log_link_event, true)) {
                                ++$skipped;
                            } else {
                                ++$reset;
                            }
                        }
                        $result = "Disconnect requested on $reset idle Port 1 links. Skipped $skipped busy or unavailable links.";
                    } elseif ($action === 'forward_now' || $action === 'reverse_poll') {
                        if (!$environment) {
                            $forwarding_routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(
                                CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners());
                        }
                        $scheduled_peers = $fbb_forwarder->scheduledPeers($forwarding_routes, $peer_calls);
                        $queue_snapshot = null;
                        $reverse_poll = $action === 'reverse_poll';
                        $result = $fbb_forwarder->requestPoll($peer, $forwarding_routes, $peer_calls,
                            $reverse_poll ? $unavailable_tcp + $draining : $unavailable_tcp, $reverse_poll);
                    } elseif (in_array($action, ['startport', 'stopport', 'startroute', 'stoproute'], true)) {
                        $wholePort = $action === 'startport' || $action === 'stopport';
                        $stop = $action === 'stopport' || $action === 'stoproute';
                        if (!$wholePort && !isset($peers[$peer])) {
                            $result = 'An enabled Port 1 MAP neighbour is required.';
                        } else {
                            $affected = $wholePort ? array_keys($peers + $learned) : [$peer];
                            if ($stop) {
                                foreach ($affected as $call) {
                                    $link_engine->disconnectPeer((string) $call, $send_link_frame, $log_link_event);
                                    if ($chat_link !== null) {
                                        $chat_link->transportClosed((string) $call);
                                    }
                                }
                            }
                            if ($wholePort) {
                                $port_stopped = $stop;
                            } elseif ($stop) {
                                $stopped_maps[$peer] = true;
                            } else {
                                unset($stopped_maps[$peer]);
                            }
                            foreach ($affected as $call) {
                                $route_engine->setNeighbourStopped((string) $call, $port_stopped || isset($stopped_maps[$call]));
                                if ($stop) {
                                    $tcp->stopPeer((string) $call, $monotonic_now);
                                    $link_engine->transportClosed((string) $call, $log_link_event, 'operator_stopped');
                                    $netrom_inbound->reset((string) $call);
                                    if ($transit !== null) {
                                        $transit->resetPeer((string) $call);
                                    }
                                    $fbb_service?->stop((string) $call);
                                    $fbb_forwarder->onLinkDisconnected((string) $call, 'operator_stopped');
                                }
                            }
                            if ($stop) {
                                $interactive_login->closeSource($wholePort ? null : $peer);
                                foreach ($application_logins as $application_login) {
                                    $application_login->closeSource($wholePort ? null : $peer);
                                }
                            }
                            $target = $wholePort ? 'Port 1' : "Port 1 MAP $peer";
                            $result = $target . ($stop ? ' stopped.' : ($port_stopped ? ' enabled; Port 1 is still stopped.' : ' started.'));
                            $nodes_route_revision = $route_engine->revision();
                            $nodes_cycle_active = false;
                            $nodes_cycle_due = $monotonic_now;
                            // Independent timers reconcile stopped and newly enabled peers on tick.
                            if ($nodes_pacer === null) {
                                $nodes_stats->interrupt();
                            }
                        }
                    } elseif (in_array($action, ['pollnodes', 'sendnodes'], true)) {
                        if ($port_stopped || (int) $config['port_quality'] === 0) {
                            $result = 'NODES requires an active Port 1 with nonzero QUALITY.';
                        } elseif ($action === 'sendnodes') {
                            $nodes_cycle_active = false;
                            $nodes_cycle_due = $monotonic_now;
                            if ($nodes_pacer !== null) {
                                $nodes_pacer->request($monotonic_now);
                            } else {
                                $nodes_stats->interrupt();
                            }
                            $result = 'Port 1 NODES broadcast scheduled.';
                        } else {
                            $payload = "\xFE" . str_pad(substr(strtoupper((string) $config['nodealias']), 0, 6), 6);
                            $sent = 0;
                            $eligible = 0;
                            foreach ($active_maps as $call => $map) {
                                if (empty($map['broadcast'])) {
                                    continue;
                                }
                                ++$eligible;
                                $frame = cm_fido_axip_build_nodes_frame((string) $config['nodecall'], $payload);
                                if ($frame !== null && $send_link_frame((string) $call, $frame)) {
                                    ++$sent;
                                }
                            }
                            $result = "NODES poll sent to $sent of $eligible active broadcast MAPs.";
                        }
                    } elseif (in_array($action, ['frack', 'retries', 'quality'], true)) {
                        $value = (int) $request['value'];
                        if ($action === 'quality') {
                            $config['port_quality'] = $value;
                            $route_engine->setPortQuality($value);
                        } else {
                            $config[$action === 'frack' ? 'frack_ms' : 'retries'] = $value;
                            $link_engine->tunePort1((int) $config['frack_ms'], (int) $config['retries']);
                        }
                        $result = 'Port 1 ' . strtoupper($action) . " set to $value until worker restart.";
                    } elseif ($action === 'delete') {
                        $call = (string) $request['call'];
                        $removed = $route_engine->deleteNode($call);
                        $removedInp3 = $transit !== null && $transit->deleteNode($call);
                        $result = $removed || $removedInp3 ? 'Node removed.' : 'Node was not present.';
                    } elseif (isset($peers[$peer]) && $action === 'add') {
                        $result = $route_engine->addManualNode((string) $request['call'], (string) $request['alias'], $peer, (int) $request['quality'])
                            ? 'Manual node added.' : 'Could not add the node.';
                    } elseif (isset($peers[$peer]) && $action === 'quality' && (int) $request['quality'] >= 0 && (int) $request['quality'] <= 255) {
                        $route_engine->setNeighbourQuality($peer, (int) $request['quality']);
                        $result = "Port 1 route quality updated for $peer.";
                    } else {
                        $result = 'An enabled Port 1 MAP neighbour is required.';
                    }
                }
                if ($request !== null) {
                    CM_FIDO_Packet_Sysop::finishNodeAction($request, $result, $now);
                    $log_link_event(['event' => 'packet_sysop_node_action', 'action' => $action, 'user_id' => $actor, 'result' => $result]);
                }
            }
            $route_engine->expire($now);
            $nodes_tx = $nodes_stats->snapshot(
                $peers, $port_stopped ? [] : array_diff_key($peers, $stopped_maps),
                (int) $config['port_quality'], $nodes_pacer, $nodes_cycle_active, $nodes_cycle_due,
                $nodes_next_fragment_at, $nodes_cycle_queue[$nodes_cycle_index]['peer'] ?? null
            );
            $nodes = $route_engine->nodeEntries();
            foreach ($nodes_stats->history($nodes_tx,$nodes,$now) as $event) {
                cm_fido_axip_log($event,$log_path,$options['syslog']);
            }
            $link_engine->publish($peers, $listener_ports, $route_engine->peerMetrics($peers), $nodes, array_values($heard), $chat_status(), $nodes_tx);
            $last_snapshot = $now;
        }
        if ($now - $last_resolution >= 900) {
            $resolver->schedule($peers, microtime(true));
            $last_resolution = $now;
        }
        if ($sweep === null && $now - $last_spool_cleanup >= CM_FIDO_AXIP_SPOOL_CLEANUP_INTERVAL) {
            $retention = CM_FIDO_File_Retention::policy();
            $sweep = cm_fido_axip_sweep($spool, (string) $config['nodecall'], $now, (int) ($retention['spool_retention_days'] ?? 0), $claims ?? []);
            if ($now >= $next_log_cleanup) {
                $next_log_cleanup = $now + 3600;
                if (!CM_FIDO_File_Retention::prune_log($log_path, (int) ($retention['log_retention_days'] ?? 0), ['time'], $now)) {
                    $log_link_event(['event' => 'log_retention_failed']);
                }
            }
        }
        if ($sweep !== null) {
            $budget = hrtime(true) + 2000000;
            for ($i = 0; $i < 32 && $sweep->valid() && hrtime(true) < $budget; ++$i) $sweep->next();
        }
        if ($sweep !== null && !$sweep->valid()) {
            $cleanup = $sweep->getReturn();
            $sweep = null;
            if (array_sum($cleanup) > 0) {
                cm_fido_axip_log([
                    'event' => 'spool_cleanup_completed',
                    'temporary_removed' => $cleanup['temporary'],
                    'processed_removed' => $cleanup['processed'],
                    'legacy_removed' => $cleanup['legacy'],
                    'empty_fbb_sessions_removed' => $cleanup['empty_fbb_sessions'],
                ], $log_path, $options['syslog']);
            }
            $spool_usage = cm_fido_axip_spool_usage($spool);
            $last_spool_cleanup = $now;
        }
        if ((!$fbb_service || is_array($recipients)) && !$port_stopped && !empty($packet_config['beacon_mail_port1']) && $mail_for_interval > 0 && $now >= $next_mail_for) {
            $next_mail_for = $now + $mail_for_interval;
            $targets = array_filter(array_diff_key($peers, $stopped_maps), static fn(array $map): bool => !empty($map['broadcast']));
            $sent = 0;
            if ($targets) {
                foreach (CM_FIDO_Mail_For::frames((string) $config['nodecall'], $recipients ?? CM_FIDO_Mail_For::pendingRecipients()) as $frame) {
                    $datagram = $frame . pack('v', (~cm_fido_axip_crc($frame)) & 0xffff);
                    foreach (array_keys($targets) as $peer) {
                        $sent += (int) $send_link_frame((string) $peer, $datagram);
                    }
                }
            }
            if ($sent) {
                $log_link_event(['event' => 'packet_mail_for_beacon_sent', 'port' => 1, 'frames' => $sent]);
            }
        }
        if (!$port_stopped) {
            $weather_frame = $aprs_weather->frame(1, 240, $now);
            if ($weather_frame !== null && $send_aprs($weather_frame)) {
                $log_link_event(['event' => 'packet_aprs_weather_sent', 'port' => 1]);
            }
            $beacon = $aprs_transmit->beacon(1, 240, $now);
            if ($beacon !== null && $send_aprs($beacon)) {
                $log_link_event(['event' => 'packet_aprs_beacon_sent', 'port' => 1]);
            }
            $aprs_messages->tick(1, 240, $send_aprs, $now);
            if ($aprs_notice->tick(1, 240, $send_aprs, $now)) {
                $log_link_event(['event' => 'packet_aprs_mail_notice_sent', 'port' => 1]);
            }
        }
        $batch = $maintenance?->tick($tick_start/1e9);
        if ($batch !== null) {
            $maintenance = null;
            if (!is_int($batch['cursor'] ?? null) || !is_array($batch['alerts'] ?? null)) {
                ++$maintenance_errors;
            } else {
                $nts_alert_cursor = $batch['cursor'];
                foreach ($batch['alerts'] as $alert) $log_link_event($alert);
            }
        }
        $tick = intdiv($now, 10);
        if ($tick > $last_maintenance_tick) {
            $last_maintenance_tick = $tick;
            if (!$fbb_service) {
                CM_FIDO_Packet_NTS_Operations::alertBatch($nts_alert_cursor, $now, $log_link_event);
            } elseif (!$maintenance) {
                $maintenance = new CM_FIDO_AXIP_Refresh([PHP_BINARY,__DIR__.'/cm-fido-axip-refresh.php',
                    $wp_root,(string)$options['server_name'],'maintenance',(string)$nts_alert_cursor],true);
            }
            foreach ($peers as $callsign => &$peer) {
                if ($port_stopped || isset($stopped_maps[$callsign]) || $peer['keepalive'] < 1 || $peer['endpoint'] === null || $now - $peer['last_keepalive'] < $peer['keepalive']) {
                    continue;
                }
                $is_ipv6 = filter_var($peer['endpoint']['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
                $listener_socket = null;
                foreach ($sockets as $candidate) {
                    if (!isset($candidate['raw_socket']) && $candidate['ipv6'] === $is_ipv6) {
                        $listener_socket = $candidate['socket'];
                        break;
                    }
                }
                $target = $is_ipv6 ? '[' . $peer['endpoint']['address'] . ']:' . $peer['endpoint']['port'] : $peer['endpoint']['address'] . ':' . $peer['endpoint']['port'];
                $sent = is_resource($listener_socket) ? @stream_socket_sendto($listener_socket, 'Keepalive', 0, $target) : false;
                if ($sent === 9) {
                    $peer['last_keepalive'] = $now;
                    cm_fido_axip_log(['event' => 'keepalive_sent', 'peer' => $callsign, 'remote_address' => $peer['endpoint']['address'], 'remote_port' => $peer['endpoint']['port']], $log_path, $options['syslog']);
                } else {
                    cm_fido_axip_log(['event' => 'keepalive_failed', 'peer' => $callsign], $log_path, $options['syslog']);
                    $peer['last_keepalive'] = $now;
                }
            }
            unset($peer);
        }
        if ($options['once']) {
            break;
        }
    }

    $interactive_login->closeSource(null);
    foreach ($application_logins as $login) $login->closeSource(null);
    foreach ($netrom_inbound->peers() as $call=>$_) $netrom_inbound->reset((string)$call);
    foreach (array_keys($fbb_forwarder->activePeers()) as $call) $fbb_forwarder->onLinkDisconnected((string)$call,'operator_stopped');
    foreach ($beacons as [$job]) $job->close();
    CM_FIDO_AXIP_Application::reap(true);
    $maintenance?->close();
    $selection?->close();
    $publisher?->close();
    $refresh->close();
    $fbb_service?->shutdown();
    $route_engine->expire();
    $link_engine->publish($peers, $listener_ports, $route_engine->peerMetrics($peers), $route_engine->nodeEntries(), array_values($heard), $chat_status());
    foreach ($sockets as $listener) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the UDP listener stream during shutdown.
        fclose($listener['socket']);
    }
    $tcp->close();
    $resolver->close();
    cm_fido_axip_log(['event' => 'listener_stopped'], $log_path, $options['syslog']);
    return $restart_requested ? CM_FIDO_Packet_Sysop::AXIP_RESTART_EXIT : 0;
}

// Loading the worker's protocol functions for offline tests must not open listeners.
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Before WordPress bootstrap the CLI script path is unslashed and checked by realpath against this file.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

try {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $options = cm_fido_axip_options($argv ?? []);
    if ($options['help']) {
        cm_fido_axip_usage();
        exit(0);
    }
    exit((int) cm_fido_axip_run($options));
} catch (Throwable $error) {
    fprintf(STDERR, "AX/IP worker error: %s\n", $error->getMessage());
    exit(1);
}
