#!/usr/bin/env php
<?php
/**
 * Connect directly to a BinkP host name for a handshake-only proof of concept.
 *
 * Unlike the nodelist-based probe, this script takes a host name/IP address
 * as its target and does not resolve a remote FTN node number.
 *
 * Usage:
 *   php test_script/ftn_binkp_host_probe.php cmolnar.com
 *   php test_script/ftn_binkp_host_probe.php cmolnar.com --expect=1:999/999
 *   php test_script/ftn_binkp_host_probe.php cmolnar.com --port=24554 --from=1:999/998
 */

declare(strict_types=1);

const HOST_PROBE_M_NUL = 0;
const HOST_PROBE_M_ADR = 1;
const HOST_PROBE_M_PWD = 2;
const HOST_PROBE_M_OK = 4;
const HOST_PROBE_M_ERR = 7;
const HOST_PROBE_M_BSY = 8;
const HOST_PROBE_COMMAND_BIT = 0x8000;
const HOST_PROBE_MAX_FRAME = 32767;

/** Show CLI help. */
function host_probe_usage(): void
{
    $help = <<<'TXT'
BinkP host handshake probe (no packet transfer)

Usage:
  php test_script/ftn_binkp_host_probe.php <hostname-or-IP> [options]

Options:
  --port=NUMBER       TCP port (default: 24554)
  --from=FTN-ADDRESS  Local AKA (default: 1:999/999@fidonet)
  --expect=FTN-ADDRESS
                      Require this AKA in the remote M_ADR response
  --password-env=NAME  Read the BinkP secret from this environment variable
                       and answer a CRAM-MD5 challenge
  --timeout=SECONDS   Connect/read timeout (default: 15, max: 120)
  --help              Show this help

Without --password-env the probe sends M_PWD "-". With --password-env it
uses the named environment variable to answer CRAM-MD5. No packet files are
exchanged.
TXT;
    fwrite(STDOUT, $help . "\n");
}

/** Throw a command-line or protocol error. */
function host_probe_fail(string $message): void
{
    throw new RuntimeException($message);
}

/** Parse the command-line arguments. */
function host_probe_options(array $argv): array
{
    $options = [
        'host' => null,
        'port' => 24554,
        'from' => '1:999/999@fidonet',
        'expect' => null,
        'password_env' => null,
        'timeout' => 15,
        'help' => false,
    ];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif (strpos($argument, '--port=') === 0) {
            $options['port'] = (int) substr($argument, 7);
        } elseif (strpos($argument, '--from=') === 0) {
            $options['from'] = substr($argument, 7);
        } elseif (strpos($argument, '--expect=') === 0) {
            $options['expect'] = substr($argument, 9);
        } elseif (strpos($argument, '--password-env=') === 0) {
            $options['password_env'] = substr($argument, 15);
        } elseif (strpos($argument, '--timeout=') === 0) {
            $options['timeout'] = (int) substr($argument, 10);
        } elseif (strpos($argument, '-') === 0) {
            host_probe_fail('Unknown option: ' . $argument . ' (use --help for usage).');
        } elseif ($options['host'] === null) {
            $options['host'] = $argument;
        } else {
            host_probe_fail('Supply one host name or IP address.');
        }
    }
    return $options;
}

/** Validate and normalize an FTN address. */
function host_probe_address(string $address): ?string
{
    $address = trim($address);
    if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', $address, $m)) {
        return null;
    }
    foreach ([1, 2, 3, 4] as $index) {
        if (isset($m[$index]) && $m[$index] !== '' && (int) $m[$index] > 65535) {
            return null;
        }
    }
    $normalized = (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3];
    if (isset($m[4]) && $m[4] !== '') {
        $normalized .= '.' . (int) $m[4];
    }
    $normalized .= '@' . (isset($m[5]) && $m[5] !== '' ? strtolower($m[5]) : 'fidonet');
    return $normalized;
}

/** Compare two FTN addresses while allowing the remote to omit its domain. */
function host_probe_addresses_match(string $expected, string $actual): bool
{
    $expected = host_probe_address($expected);
    $actual = host_probe_address($actual);
    if ($expected === null || $actual === null) {
        return false;
    }
    $expected_parts = explode('@', $expected, 2);
    $actual_parts = explode('@', $actual, 2);
    return $expected_parts[0] === $actual_parts[0] &&
        ($actual_parts[1] === 'fidonet' || $actual_parts[1] === $expected_parts[1]);
}

/** Validate a DNS name or IP address. */
function host_probe_validate_host(string $host): string
{
    $host = trim($host);
    if (strlen($host) > 253 || $host === '' || strpos($host, '://') !== false || strpos($host, '/') !== false) {
        host_probe_fail('Target must be a host name or IP address without a URL scheme or path.');
    }
    if (preg_match('/^\[(.+)\]$/', $host, $ipv6_match) && filter_var($ipv6_match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return $ipv6_match[1];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return $host;
    }
    if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        host_probe_fail('Target is not a valid DNS name or IP address.');
    }
    return strtolower($host);
}

/** Write all bytes to a stream. */
function host_probe_write_all($stream, string $bytes): void
{
    $offset = 0;
    while ($offset < strlen($bytes)) {
        $written = @fwrite($stream, substr($bytes, $offset));
        if ($written === false || $written === 0) {
            host_probe_fail('Socket write failed.');
        }
        $offset += $written;
    }
}

/** Send one BinkP command frame. */
function host_probe_send_command($stream, int $id, string $argument = ''): void
{
    $payload = chr($id) . $argument;
    $length = strlen($payload);
    if ($length < 1 || $length > HOST_PROBE_MAX_FRAME) {
        host_probe_fail('Attempted to send a BinkP frame with an invalid length.');
    }
    host_probe_write_all($stream, pack('n', HOST_PROBE_COMMAND_BIT | $length) . $payload);
}

/** Read exactly the requested byte count. */
function host_probe_read_exact($stream, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = @fread($stream, $length - strlen($result));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) {
                host_probe_fail('BinkP handshake timed out.');
            }
            if (feof($stream)) {
                host_probe_fail('Remote closed the connection during the handshake.');
            }
            continue;
        }
        $result .= $chunk;
    }
    return $result;
}

/** Read one BinkP frame. */
function host_probe_read_frame($stream): array
{
    $header = host_probe_read_exact($stream, 2);
    $word = unpack('nvalue', $header)['value'];
    $is_command = ($word & HOST_PROBE_COMMAND_BIT) !== 0;
    $length = $word & 0x7fff;
    if ($length < 1 || $length > HOST_PROBE_MAX_FRAME) {
        host_probe_fail('Remote sent an invalid BinkP frame length.');
    }
    $payload = host_probe_read_exact($stream, $length);
    if (!$is_command) {
        return ['type' => 'data', 'id' => null, 'argument' => $payload];
    }
    return ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)];
}

/** Make remote greeting text safe and readable in terminal output. */
function host_probe_clean_text(string $text): string
{
    $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
    return trim(preg_replace('/\s+/', ' ', $text) ?? '');
}

$stream = null;
try {
    $options = host_probe_options($argv);
    if ($options['help']) {
        host_probe_usage();
        exit(0);
    }
    if ($options['host'] === null) {
        host_probe_usage();
        exit(2);
    }
    $host = host_probe_validate_host($options['host']);
    $local_aka = host_probe_address($options['from']);
    if ($local_aka === null) {
        host_probe_fail('--from must be a valid FTN address.');
    }
    if ($options['expect'] !== null && host_probe_address($options['expect']) === null) {
        host_probe_fail('--expect must be a valid FTN address.');
    }
    if ($options['port'] < 1 || $options['port'] > 65535) {
        host_probe_fail('--port must be between 1 and 65535.');
    }
    if ($options['timeout'] < 1 || $options['timeout'] > 120) {
        host_probe_fail('--timeout must be between 1 and 120 seconds.');
    }
    if ($options['password_env'] !== null && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $options['password_env'])) {
        host_probe_fail('--password-env must be a valid environment variable name.');
    }

    $connect_host = strpos($host, ':') !== false ? '[' . $host . ']' : $host;
    $errno = 0;
    $errstr = '';
    $stream = @stream_socket_client(
        'tcp://' . $connect_host . ':' . $options['port'],
        $errno,
        $errstr,
        $options['timeout'],
        STREAM_CLIENT_CONNECT
    );
    if ($stream === false) {
        host_probe_fail('Could not connect to ' . $host . ':' . $options['port'] . ': ' . $errstr . ' (' . $errno . ').');
    }
    stream_set_timeout($stream, $options['timeout']);
    stream_set_blocking($stream, true);

    fwrite(STDOUT, 'Connected to ' . $host . ':' . $options['port'] . "\n");
    fwrite(STDOUT, 'Local AKA: ' . $local_aka . "\n");

    host_probe_send_command($stream, HOST_PROBE_M_NUL, 'SYS Fido For WordPress laptop handshake probe');
    host_probe_send_command($stream, HOST_PROBE_M_NUL, 'ZYZ Test caller');
    host_probe_send_command($stream, HOST_PROBE_M_NUL, 'LOC Command line test');
    host_probe_send_command($stream, HOST_PROBE_M_NUL, 'VER Fido-Host-Probe/0.1 binkp/1.0');
    host_probe_send_command($stream, HOST_PROBE_M_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
    host_probe_send_command($stream, HOST_PROBE_M_ADR, $local_aka);

    $remote_addresses = [];
    $remote_info = [];
    $challenge_hex = null;
    while ($remote_addresses === []) {
        $frame = host_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            host_probe_fail('Received a data frame during the handshake.');
        }
        if ($frame['id'] === HOST_PROBE_M_NUL) {
            $info = host_probe_clean_text($frame['argument']);
            if (preg_match('/(?:^|\s)CRAM-MD5-([a-f0-9]{32})(?=$|\s)/i', $info, $challenge_match)) {
                $challenge_hex = strtolower($challenge_match[1]);
                $info = preg_replace('/CRAM-MD5-[a-f0-9]{32}/i', 'CRAM-MD5-[challenge]', $info) ?? $info;
            }
            $remote_info[] = $info;
            continue;
        }
        if ($frame['id'] === HOST_PROBE_M_ADR) {
            $announced = preg_split('/\s+/', trim($frame['argument']), -1, PREG_SPLIT_NO_EMPTY);
            if (!$announced || count($announced) > 32) {
                host_probe_fail('Remote sent an empty or oversized M_ADR address list.');
            }
            foreach ($announced as $address) {
                $normalized = host_probe_address($address);
                if ($normalized === null) {
                    host_probe_fail('Remote sent a malformed FTN address in M_ADR.');
                }
                $remote_addresses[] = $normalized;
            }
            continue;
        }
        if ($frame['id'] === HOST_PROBE_M_ERR || $frame['id'] === HOST_PROBE_M_BSY) {
            host_probe_fail('Remote rejected the handshake: ' . host_probe_clean_text($frame['argument']));
        }
    }

    fwrite(STDOUT, 'Remote announced AKA(s): ' . implode(' ', $remote_addresses) . "\n");
    if ($remote_info !== []) {
        fwrite(STDOUT, 'Remote preamble: ' . implode(' | ', $remote_info) . "\n");
    }
    if ($options['expect'] !== null) {
        $match = false;
        foreach ($remote_addresses as $address) {
            if (host_probe_addresses_match($options['expect'], $address)) {
                $match = true;
                break;
            }
        }
        if (!$match) {
            host_probe_send_command($stream, HOST_PROBE_M_ERR, 'Remote AKA did not match --expect');
            host_probe_fail('Remote did not announce expected AKA ' . $options['expect'] . '.');
        }
        fwrite(STDOUT, 'Expected remote AKA matched: ' . $options['expect'] . "\n");
    }

    if ($options['password_env'] !== null) {
        $password = getenv($options['password_env']);
        if (!is_string($password) || $password === '') {
            host_probe_fail('Environment variable ' . $options['password_env'] . ' is empty or unset.');
        }
        if ($challenge_hex === null) {
            host_probe_fail('Remote did not advertise a CRAM-MD5 challenge.');
        }
        $challenge = hex2bin($challenge_hex);
        if ($challenge === false) {
            host_probe_fail('Remote sent an invalid CRAM-MD5 challenge.');
        }
        $response = 'CRAM-MD5-' . hash_hmac('md5', $challenge, $password);
        host_probe_send_command($stream, HOST_PROBE_M_PWD, $response);
        unset($password, $response);
        fwrite(STDOUT, 'Sent a CRAM-MD5 response. Waiting for M_OK.' . PHP_EOL);
    } else {
        host_probe_send_command($stream, HOST_PROBE_M_PWD, '-');
        fwrite(STDOUT, 'Sent the no-password marker. Waiting for M_OK.' . PHP_EOL);
    }

    while (true) {
        $frame = host_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            host_probe_fail('Received a data frame before handshake completion.');
        }
        if ($frame['id'] === HOST_PROBE_M_NUL || $frame['id'] === HOST_PROBE_M_ADR) {
            continue;
        }
        if ($frame['id'] === HOST_PROBE_M_OK) {
            $security = host_probe_clean_text($frame['argument']);
            fwrite(STDOUT, 'BinkP handshake succeeded: M_OK ' . $security . "\n");
            fwrite(STDOUT, "Handshake probe complete; no packet files were exchanged.\n");
            break;
        }
        if ($frame['id'] === HOST_PROBE_M_ERR || $frame['id'] === HOST_PROBE_M_BSY) {
            host_probe_fail('Remote rejected the handshake: ' . host_probe_clean_text($frame['argument']));
        }
        host_probe_fail('Unexpected BinkP command during handshake.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . host_probe_clean_text($error->getMessage()) . "\n");
    exit(1);
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
}
