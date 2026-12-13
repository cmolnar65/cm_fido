#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/class-cm-fido-aprs-receiver.php';
require_once __DIR__ . '/class-cm-fido-aprs-igate.php';
require_once __DIR__ . '/class-cm-fido-aprs-weather.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = getopt('', ['wp-path:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php worker/cm-fido-aprs-is-worker.php --wp-path=/path/to/wordpress\n";
    exit;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$root = $options['wp-path'] ?? getenv('WP_ROOT');
if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/wp-load.php')) {
    fprintf(STDERR, '%s', "Set WP_ROOT or pass an existing WordPress directory with --wp-path.\n");
    exit(1);
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$host = getenv('WP_SERVER_NAME') ?: 'localhost';
$_SERVER += ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_METHOD' => 'GET',
    'REQUEST_URI' => '/', 'SERVER_PORT' => '443', 'HTTPS' => 'on'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress reads this bootstrap constant before loading themes.
define('WP_USE_THEMES', false);
require rtrim($root, '/') . '/wp-load.php';
if (!class_exists('CM_FIDO_APRS')) {
    fprintf(STDERR, '%s', "Fido For WordPress is unavailable.\n");
    exit(1);
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$settings = CM_FIDO_APRS::settings();
$status = static function (string $state): void {
    update_option('cm_fido_aprs_is_status', ['state' => $state, 'time' => time()], false);
};
if (!CM_FIDO_APRS::enabled() || empty($settings['is_enabled'])) {
    $status('Disabled');
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$call = CM_FIDO_APRS_Transmit::call($settings['callsign'] ?: (string) ($packet['nodecall'] ?? ''));
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$pass = getenv('APRS_IS_PASSCODE') ?: '-1';
if ($call === '' || !preg_match('/^(?:-1|[0-9]{1,5})$/D', $pass)) {
    $status('Invalid callsign or passcode format');
    exit(1);
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$receiver = new CM_FIDO_APRS_Receiver(static fn(array $event) => fprintf(STDERR, '%s', wp_json_encode($event) . "\n"));
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$gateway = new CM_FIDO_APRS_IGate($settings);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$server = $settings['is_host'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$port = $settings['is_port'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$login = 'user ' . $call . ' pass ' . $pass . ' vers CMFido 0.2'
    . ($settings['is_filter'] !== '' ? ' filter ' . $settings['is_filter'] : '') . "\r\n";

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$beacon = CM_FIDO_APRS_Transmit::internetBeacon($call, $settings);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$beaconInterval = min(1440, max(5, (int) $settings['is_beacon_interval'])) * 60;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$nextBeacon = 0;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$weather = new CM_FIDO_APRS_Weather($call, $settings, []);

while (true) {
    $status('Connecting');
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $addresses = [$server];
    if (!empty($settings['is_ipv4_only']) && !filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        // Refresh the IPv4 DNS answers on each reconnect so rotating hosts can change servers.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $addresses = gethostbynamel($server) ?: [];
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $socket = false;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($addresses as $address) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $socket = @stream_socket_client('tcp://' . $address . ':' . $port, $code, $error, 5);
        if ($socket !== false) {
            break;
        }
    }
    if (!$socket) {
        $status('Connection unavailable');
        sleep(15);
        continue;
    }
    stream_set_timeout($socket, 3);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
    if (@fwrite($socket, $login) !== strlen($login)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
        fclose($socket);
        $status('Login write failed');
        sleep(15);
        continue;
    }
    stream_set_blocking($socket, false);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $buffer = '';
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $authenticated = false;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $verified = false;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $connected = true;
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $opened = $lastData = time();
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $nextStatus = $opened;
    while ($connected && !feof($socket)) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $read = [$socket];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $write = $except = [];
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $ready = @stream_select($read, $write, $except, 0, 200000);
        if ($ready === false) {
            break;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $now = time();
        if ($ready > 0) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O. This variable belongs to the standalone CLI entry point.
            $data = @fread($socket, 4096);
            if ($data === false) {
                break;
            }
            if ($data !== '') {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $lastData = $now;
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $buffer .= $data;
            }
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        while (($end = strpos($buffer, "\n")) !== false) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $line = rtrim(substr($buffer, 0, $end), "\r");
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $buffer = substr($buffer, $end + 1);
            if (preg_match('/^# logresp ([A-Z0-9-]+) (verified|unverified)(?:,|$)/i', $line, $match)
                && strcasecmp($match[1], $call) === 0) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $authenticated = true;
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $verified = strtolower($match[2]) === 'verified' && $pass !== '-1';
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
                $nextStatus = $now;
                continue;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            if (!$authenticated || ($incoming = CM_FIDO_APRS_IGate::parse($line)) === null) {
                continue;
            }
            $receiver->internet($incoming);
            if ($verified) {
                $gateway->fromInternet($incoming, $call, $now);
            }
        }
        if (strlen($buffer) > 510 || (!$authenticated && $now - $opened > 15) || $now - $lastData > 120) {
            break;
        }
        if ($verified && $beacon !== null && $now >= $nextBeacon) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
            if (@fwrite($socket, $beacon) !== strlen($beacon)) {
                break;
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $nextBeacon = $now + $beaconInterval;
            fprintf(STDERR, '%s', wp_json_encode(['event' => 'aprs_is_station_beacon_sent', 'callsign' => $call]) . "\n");
        }
        if ($verified) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $report = $weather->internetBeacon($now);
            if ($report !== null) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
                if (@fwrite($socket, $report) !== strlen($report)) {
                    break;
                }
                fprintf(STDERR, '%s', wp_json_encode(['event' => 'aprs_is_weather_sent', 'callsign' => $call]) . "\n");
            }
            $gateway->tickInternet($now, static function (array $packet) use ($socket, $call, &$connected): void {
                $path = implode(',', $packet['digipeaters']);
                $line = $packet['source'] . '>' . $packet['destination'] . ($path === '' ? '' : ',' . $path)
                    . ',qAR,' . $call . ':' . $packet['payload'] . "\r\n";
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
                if (strlen($line) <= 512 && @fwrite($socket, $line) !== strlen($line)) {
                    $connected = false;
                }
            });
        }
        if ($now >= $nextStatus) {
            $status($verified ? 'Verified' : ($authenticated ? 'Receive only' : 'Awaiting login'));
            CM_FIDO_APRS_IGate::cleanup($now);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
            $nextStatus = $now + 30;
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live APRS-IS socket; WP_Filesystem cannot perform protocol I/O.
    fclose($socket);
    $status('Disconnected');
    sleep(5);
}
