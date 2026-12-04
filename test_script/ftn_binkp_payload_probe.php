#!/usr/bin/env php
<?php
/**
 * Send a synthetic private or echomail Type-2 packet to a BinkP host for receive-path tests.
 *
 * This probe does not read or send arbitrary files. It creates a synthetic
 * packet, performs the BinkP handshake, and reports the M_GOT acknowledgement.
 */

declare(strict_types=1);

const PAYLOAD_PROBE_M_NUL = 0;
const PAYLOAD_PROBE_M_ADR = 1;
const PAYLOAD_PROBE_M_PWD = 2;
const PAYLOAD_PROBE_M_FILE = 3;
const PAYLOAD_PROBE_M_OK = 4;
const PAYLOAD_PROBE_M_EOB = 5;
const PAYLOAD_PROBE_M_GOT = 6;
const PAYLOAD_PROBE_M_ERR = 7;
const PAYLOAD_PROBE_M_BSY = 8;
const PAYLOAD_PROBE_M_GET = 9;
const PAYLOAD_PROBE_M_SKIP = 10;
const PAYLOAD_PROBE_COMMAND_BIT = 0x8000;
const PAYLOAD_PROBE_MAX_FRAME = 32767;

function payload_probe_fail(string $message): void
{
    throw new RuntimeException($message);
}

function payload_probe_usage(): void
{
    $text = <<<'TXT'
BinkP synthetic packet sender (receive-path test)

Usage:
  php test_script/ftn_binkp_payload_probe.php <hostname-or-IP> [options]

Options:
  --port=NUMBER                TCP port (default: 24554)
  --from=FTN-ADDRESS           Sender AKA (default: 1:999/998@fidonet)
  --to=FTN-ADDRESS             Local destination AKA (default: 1:999/999@fidonet)
  --expect=FTN-ADDRESS          Require this AKA in the remote M_ADR list
  --password-env=NAME           Read the BinkP session password from this variable
  --packet-password-env=NAME    Read the FTN packet password from this variable
  --subject=TEXT                Synthetic private-message subject
  --message=TEXT                Synthetic private-message body
  --echo-area=TAG               Generate public echomail for this area tag
  --count=NUMBER                Echomail count (1–10, default: 10)
  --batch-id=TEXT               Stable echomail MSGID batch token for dedupe retries
  --save-packet=PATH            Save the generated packet before sending it
  --timeout=SECONDS             Connect/read timeout (default: 15, max: 120)
  --help                        Show this help

By default the script generates and sends a Type-2 packet containing one
private message to Sysop. With --echo-area it generates public echomail
messages with AREA, MSGID, REPLY, origin, SEEN-BY, and PATH data. It never
reads or transmits an arbitrary local file.
Passwords are read from environment variables and are never printed.
TXT;
    fwrite(STDOUT, $text . "\n");
}

function payload_probe_options(array $argv): array
{
    $options = [
        'host' => null,
        'port' => 24554,
        'from' => '1:999/998@fidonet',
        'to' => '1:999/999@fidonet',
        'expect' => '1:999/999@fidonet',
        'password_env' => null,
        'packet_password_env' => null,
        'subject' => 'cm_fido receive-path test',
        'message' => 'Synthetic private test message. No real user data is included.',
        'echo_area' => null,
        'count' => 10,
        'batch_id' => null,
        'save_packet' => null,
        'timeout' => 15,
        'help' => false,
    ];
    $value_options = [
        '--port=' => 'port',
        '--from=' => 'from',
        '--to=' => 'to',
        '--expect=' => 'expect',
        '--password-env=' => 'password_env',
        '--packet-password-env=' => 'packet_password_env',
        '--subject=' => 'subject',
        '--message=' => 'message',
        '--echo-area=' => 'echo_area',
        '--count=' => 'count',
        '--batch-id=' => 'batch_id',
        '--save-packet=' => 'save_packet',
        '--timeout=' => 'timeout',
    ];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        $matched = false;
        foreach ($value_options as $prefix => $key) {
            if (strpos($argument, $prefix) === 0) {
                $value = substr($argument, strlen($prefix));
                $options[$key] = in_array($key, ['port', 'timeout', 'count'], true) ? (int) $value : $value;
                $matched = true;
                break;
            }
        }
        if ($matched) {
            continue;
        }
        if (strpos($argument, '-') === 0) {
            payload_probe_fail('Unknown option: ' . $argument . ' (use --help for usage).');
        }
        if ($options['host'] !== null) {
            payload_probe_fail('Supply one host name or IP address.');
        }
        $options['host'] = $argument;
    }
    return $options;
}

function payload_probe_address(string $address): ?array
{
    if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $m)) {
        return null;
    }
    foreach ([1, 2, 3, 4] as $index) {
        if (isset($m[$index]) && $m[$index] !== '' && (int) $m[$index] > 65535) {
            return null;
        }
    }
    return [
        'zone' => (int) $m[1],
        'net' => (int) $m[2],
        'node' => (int) $m[3],
        'point' => isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0,
        'domain' => isset($m[5]) && $m[5] !== '' ? strtolower($m[5]) : 'fidonet',
    ];
}

function payload_probe_format_address(array $address): string
{
    return $address['zone'] . ':' . $address['net'] . '/' . $address['node'] .
        ($address['point'] ? '.' . $address['point'] : '') . '@' . $address['domain'];
}

function payload_probe_address_matches(string $expected, string $actual): bool
{
    $expected_address = payload_probe_address($expected);
    $actual_address = payload_probe_address($actual);
    if ($expected_address === null || $actual_address === null) {
        return false;
    }
    return $expected_address['zone'] === $actual_address['zone'] &&
        $expected_address['net'] === $actual_address['net'] &&
        $expected_address['node'] === $actual_address['node'] &&
        $expected_address['point'] === $actual_address['point'] &&
        ($actual_address['domain'] === 'fidonet' || $actual_address['domain'] === $expected_address['domain']);
}

function payload_probe_validate_host(string $host): string
{
    $host = trim($host);
    if ($host === '' || strlen($host) > 253 || strpos($host, '://') !== false || strpos($host, '/') !== false) {
        payload_probe_fail('Target must be a host name or IP address without a URL scheme or path.');
    }
    if (preg_match('/^\[(.+)\]$/', $host, $match) && filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return $match[1];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return $host;
    }
    if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        payload_probe_fail('Target is not a valid DNS name or IP address.');
    }
    return strtolower($host);
}

function payload_probe_clean_text(string $text): string
{
    $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
    return trim(preg_replace('/\s+/', ' ', $text) ?? '');
}

function payload_probe_write_all($stream, string $bytes): void
{
    $offset = 0;
    $length = strlen($bytes);
    while ($offset < $length) {
        $written = @fwrite($stream, substr($bytes, $offset));
        if ($written === false || $written === 0) {
            payload_probe_fail('Socket write failed.');
        }
        $offset += $written;
    }
}

function payload_probe_send_command($stream, int $id, string $argument = ''): void
{
    $payload = chr($id) . $argument;
    $length = strlen($payload);
    if ($length < 1 || $length > PAYLOAD_PROBE_MAX_FRAME) {
        payload_probe_fail('BinkP command frame length is invalid.');
    }
    payload_probe_write_all($stream, pack('n', PAYLOAD_PROBE_COMMAND_BIT | $length) . $payload);
}

function payload_probe_send_data($stream, string $bytes): void
{
    $offset = 0;
    while ($offset < strlen($bytes)) {
        $chunk = substr($bytes, $offset, PAYLOAD_PROBE_MAX_FRAME);
        payload_probe_write_all($stream, pack('n', strlen($chunk)) . $chunk);
        $offset += strlen($chunk);
    }
}

function payload_probe_read_exact($stream, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = @fread($stream, $length - strlen($result));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) {
                payload_probe_fail('BinkP session timed out.');
            }
            if (feof($stream)) {
                payload_probe_fail('Remote closed the connection unexpectedly.');
            }
            continue;
        }
        $result .= $chunk;
    }
    return $result;
}

function payload_probe_read_frame($stream): array
{
    $word = unpack('nvalue', payload_probe_read_exact($stream, 2))['value'];
    $is_command = ($word & PAYLOAD_PROBE_COMMAND_BIT) !== 0;
    $length = $word & 0x7fff;
    if ($length < 1 || $length > PAYLOAD_PROBE_MAX_FRAME) {
        payload_probe_fail('Remote sent an invalid BinkP frame length.');
    }
    $payload = payload_probe_read_exact($stream, $length);
    return $is_command
        ? ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)]
        : ['type' => 'data', 'id' => null, 'argument' => $payload];
}

function payload_probe_u16le(string $packet, int $offset): int
{
    return unpack('vvalue', substr($packet, $offset, 2))['value'];
}

function payload_probe_put_u16le(string &$packet, int $offset, int $value): void
{
    $packet = substr_replace($packet, pack('v', $value), $offset, 2);
}

function payload_probe_fixed(string $value, int $length): string
{
    if (strlen($value) > $length) {
        payload_probe_fail('Packet field is too long.');
    }
    return str_pad($value, $length, "\0");
}

function payload_probe_make_packet_header(array $from, array $to, string $packet_password, int $now): string
{
    $packet = str_repeat("\0", 58);
    payload_probe_put_u16le($packet, 0, $from['node']);
    payload_probe_put_u16le($packet, 2, $to['node']);
    payload_probe_put_u16le($packet, 4, (int) gmdate('Y', $now));
    payload_probe_put_u16le($packet, 6, (int) gmdate('n', $now) - 1);
    payload_probe_put_u16le($packet, 8, (int) gmdate('j', $now));
    payload_probe_put_u16le($packet, 10, (int) gmdate('G', $now));
    payload_probe_put_u16le($packet, 12, (int) gmdate('i', $now));
    payload_probe_put_u16le($packet, 14, (int) gmdate('s', $now));
    payload_probe_put_u16le($packet, 18, 2);
    payload_probe_put_u16le($packet, 20, $from['net']);
    payload_probe_put_u16le($packet, 22, $to['net']);
    $packet = substr_replace($packet, payload_probe_fixed($packet_password, 8), 26, 8);
    payload_probe_put_u16le($packet, 34, $from['zone']);
    payload_probe_put_u16le($packet, 36, $to['zone']);
    payload_probe_put_u16le($packet, 46, $from['zone']);
    payload_probe_put_u16le($packet, 48, $to['zone']);
    payload_probe_put_u16le($packet, 50, $from['point']);
    payload_probe_put_u16le($packet, 52, $to['point']);
    return $packet;
}

function payload_probe_make_packet(array $from, array $to, string $packet_password, string $subject, string $message): string
{
    $now = time();
    $packet = payload_probe_make_packet_header($from, $to, $packet_password, $now);

    $date = gmdate('d M y  H:i:s', $now);
    $origin_name = 'Fido WP test';
    $recipient = 'Sysop';
    $attributes = 0x0001; // Private netmail.
    $message_header = pack('v7', 2, $from['node'], $to['node'], $from['net'], $to['net'], $attributes, 0);
    $message_header .= payload_probe_fixed($date, 20);
    $message_header .= payload_probe_fixed($recipient, 36);
    $message_header .= payload_probe_fixed($origin_name, 36);
    $message_header .= payload_probe_fixed($subject, 72);

    $from_text = $from['zone'] . ':' . $from['net'] . '/' . $from['node'] . ($from['point'] ? '.' . $from['point'] : '');
    $to_text = $to['zone'] . ':' . $to['net'] . '/' . $to['node'] . ($to['point'] ? '.' . $to['point'] : '');
    $control = "\x01INTL {$to_text} {$from_text}\r";
    if ($from['point'] > 0 || $to['point'] > 0) {
        $control .= "\x01TOPT {$to['point']}\r\x01FMPT {$from['point']}\r";
    }
    $control .= "\x01MSGID: {$from_text} " . gmdate('YmdHis', $now) . '.' . bin2hex(random_bytes(4)) . "\r";
    $body = $control . rtrim(str_replace(["\0", "\r"], ['', ''], $message)) . "\r";

    // The message body has its own NUL terminator, followed by the two-byte
    // zero packet terminator.
    return $packet . $message_header . $body . "\0\0\0";
}

function payload_probe_make_echo_packet(array $from, array $to, string $packet_password, string $area, int $count, string $batch_id): string
{
    $now = time();
    $packet = payload_probe_make_packet_header($from, $to, $packet_password, $now);
    $from_text = $from['zone'] . ':' . $from['net'] . '/' . $from['node'] . ($from['point'] ? '.' . $from['point'] : '');
    $area = strtoupper($area);
    $from_name = 'Test Caller';
    $previous_msgid = '';
    $seen_by = $from['net'] . '/' . $from['node'] . ' ' . $to['net'] . '/' . $to['node'];

    for ($index = 1; $index <= $count; $index++) {
        $message_time = $now + $index;
        $subject = sprintf('%s test message %02d/%02d', $area, $index, $count);
        $date = gmdate('d M y  H:i:s', $message_time);
        $message_header = pack('v7', 2, $from['node'], $to['node'], $from['net'], $to['net'], 0, 0);
        $message_header .= payload_probe_fixed($date, 20);
        $message_header .= payload_probe_fixed('All', 36);
        $message_header .= payload_probe_fixed($from_name, 36);
        $message_header .= payload_probe_fixed($subject, 72);

        $msgid = $from_text . ' CMFIDO-' . $batch_id . '-' . sprintf('%02d', $index);
        $body = 'AREA:' . $area . "\r\x01MSGID: " . $msgid . "\r";
        if ($previous_msgid !== '') {
            $body .= "\x01REPLY: " . $previous_msgid . "\r";
        }
        $body .= "\x01CHRS: UTF-8 4\r";
        $body .= sprintf("Synthetic local echomail test message %02d of %02d. No personal data is included.\r", $index, $count);
        $body .= "--- Fido For WordPress echomail test\r";
        $body .= ' * Origin: cm_fido Echomail Test (' . $from_text . ")\r";
        $body .= 'SEEN-BY: ' . $seen_by . "\r";
        $body .= "\x01PATH: " . $from['net'] . '/' . $from['node'] . "\r";
        $packet .= $message_header . $body . "\0";
        $previous_msgid = $msgid;
    }

    return $packet . "\0\0";
}

function payload_probe_parse_offer(string $text): array
{
    if (!preg_match('/^([^\s]+)\s+(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})$/D', trim($text), $m)) {
        payload_probe_fail('Remote sent a malformed file command.');
    }
    return ['name' => $m[1], 'size' => (int) $m[2], 'mtime' => (int) $m[3], 'offset' => (int) $m[4]];
}

function payload_probe_send_packet($stream, string $filename, string $packet, int $mtime): void
{
    $size = strlen($packet);
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_FILE, $filename . ' ' . $size . ' ' . $mtime . ' 0');
    $remote_eob = false;
    $requested = false;
    while (!$requested) {
        $frame = payload_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            payload_probe_fail('Received packet data before the remote requested the file.');
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_NUL) {
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_EOB) {
            $remote_eob = true;
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_GET) {
            $offer = payload_probe_parse_offer($frame['argument']);
            if ($offer['name'] !== $filename || $offer['size'] !== $size || $offer['mtime'] !== $mtime || $offer['offset'] !== 0) {
                payload_probe_fail('Remote M_GET did not match the test packet offer.');
            }
            $requested = true;
            break;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_ERR || $frame['id'] === PAYLOAD_PROBE_M_BSY) {
            payload_probe_fail('Remote rejected the transfer: ' . payload_probe_clean_text($frame['argument']));
        }
        payload_probe_fail('Unexpected BinkP command while waiting for M_GET.');
    }

    payload_probe_send_data($stream, $packet);
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_EOB);
    $got = false;
    while (!$got || !$remote_eob) {
        $frame = payload_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            payload_probe_fail('Received unexpected file data after sending the test packet.');
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_NUL) {
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_EOB) {
            $remote_eob = true;
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_GOT) {
            $ack = preg_split('/\s+/', trim($frame['argument']));
            if (count($ack) < 3 || $ack[0] !== $filename || (int) $ack[1] !== $size || (int) $ack[2] !== $mtime) {
                payload_probe_fail('Remote M_GOT acknowledgement did not match the test packet.');
            }
            $got = true;
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_ERR || $frame['id'] === PAYLOAD_PROBE_M_BSY) {
            payload_probe_fail('Remote rejected the transfer: ' . payload_probe_clean_text($frame['argument']));
        }
        payload_probe_fail('Unexpected BinkP command after the packet was sent.');
    }
}

$stream = null;
try {
    $options = payload_probe_options($argv);
    if ($options['help']) {
        payload_probe_usage();
        exit(0);
    }
    if ($options['host'] === null) {
        payload_probe_usage();
        exit(2);
    }
    $host = payload_probe_validate_host($options['host']);
    $from = payload_probe_address($options['from']);
    $to = payload_probe_address($options['to']);
    if ($from === null || $to === null) {
        payload_probe_fail('--from and --to must be valid FTN addresses.');
    }
    if ($options['expect'] !== null && payload_probe_address($options['expect']) === null) {
        payload_probe_fail('--expect must be a valid FTN address.');
    }
    if ($options['port'] < 1 || $options['port'] > 65535 || $options['timeout'] < 1 || $options['timeout'] > 120) {
        payload_probe_fail('--port must be 1–65535 and --timeout must be 1–120 seconds.');
    }
    foreach (['password_env', 'packet_password_env'] as $key) {
        if ($options[$key] !== null && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $options[$key])) {
            payload_probe_fail('Password environment variable names must be valid shell identifiers.');
        }
    }
    $subject = payload_probe_clean_text((string) $options['subject']);
    $message = payload_probe_clean_text((string) $options['message']);
    if ($subject === '' || strlen($subject) > 72 || $message === '' || strlen($message) > 800) {
        payload_probe_fail('--subject must be 1–72 characters and --message must be 1–800 characters.');
    }
    $echo_area = null;
    if ($options['echo_area'] !== null) {
        $echo_area = strtoupper(trim((string) $options['echo_area']));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $echo_area)) {
            payload_probe_fail('--echo-area must be 1–64 letters, numbers, dots, underscores, or hyphens and cannot start with + or -.');
        }
        if ($options['count'] < 1 || $options['count'] > 10) {
            payload_probe_fail('--count must be between 1 and 10.');
        }
    }
    $batch_id = $options['batch_id'] !== null ? strtoupper(trim((string) $options['batch_id'])) : strtoupper(bin2hex(random_bytes(6)));
    if ($echo_area !== null && !preg_match('/^[A-Z0-9_-]{1,24}$/D', $batch_id)) {
        payload_probe_fail('--batch-id must contain 1–24 letters, numbers, underscores, or hyphens.');
    }
    if ($options['save_packet'] !== null && (trim((string) $options['save_packet']) === '' || strpos((string) $options['save_packet'], "\0") !== false)) {
        payload_probe_fail('--save-packet must contain a valid output path.');
    }
    $session_password = $options['password_env'] !== null ? getenv($options['password_env']) : false;
    if ($options['password_env'] !== null && (!is_string($session_password) || $session_password === '')) {
        payload_probe_fail('BinkP password environment variable is empty or unset.');
    }
    $packet_password = $options['packet_password_env'] !== null ? getenv($options['packet_password_env']) : false;
    if ($options['packet_password_env'] !== null && !is_string($packet_password)) {
        payload_probe_fail('FTN packet password environment variable is unset.');
    }
    $packet_password = strtoupper((string) $packet_password);
    if (strlen($packet_password) > 8 || !preg_match('/^[A-Z0-9]*$/', $packet_password)) {
        payload_probe_fail('FTN packet password must contain at most eight letters or digits.');
    }
    $packet = $echo_area !== null
        ? payload_probe_make_echo_packet($from, $to, $packet_password, $echo_area, $options['count'], $batch_id)
        : payload_probe_make_packet($from, $to, $packet_password, $subject, $message);
    if (strlen($packet) > 10485760) {
        payload_probe_fail('Generated packet exceeds the listener per-file limit.');
    }
    if ($options['save_packet'] !== null) {
        $packet_handle = @fopen((string) $options['save_packet'], 'xb');
        if ($packet_handle === false) {
            payload_probe_fail('Could not create packet output file; check the directory and choose a path that does not already exist.');
        }
        try {
            payload_probe_write_all($packet_handle, $packet);
        } finally {
            fclose($packet_handle);
        }
        fwrite(STDOUT, 'Saved generated packet to ' . (string) $options['save_packet'] . "\n");
    }

    $connect_host = strpos($host, ':') !== false ? '[' . $host . ']' : $host;
    $errno = 0;
    $errstr = '';
    $stream = @stream_socket_client('tcp://' . $connect_host . ':' . $options['port'], $errno, $errstr, $options['timeout'], STREAM_CLIENT_CONNECT);
    if ($stream === false) {
        payload_probe_fail('Could not connect to ' . $host . ':' . $options['port'] . ': ' . $errstr . ' (' . $errno . ').');
    }
    stream_set_timeout($stream, $options['timeout']);
    stream_set_blocking($stream, true);

    $from_text = payload_probe_format_address($from);
    $to_text = payload_probe_format_address($to);
    fwrite(STDOUT, 'Connected to ' . $host . ':' . $options['port'] . "\n");
    if ($echo_area !== null) {
        fwrite(STDOUT, 'Test packet: ' . $from_text . ' -> ' . $to_text . ' (' . $options['count'] . ' echomail messages in ' . $echo_area . ")\n");
        fwrite(STDOUT, 'Batch ID: ' . $batch_id . " (reuse with --batch-id to test duplicate handling)\n");
    } else {
        fwrite(STDOUT, 'Test packet: ' . $from_text . ' -> ' . $to_text . " (private message to Sysop)\n");
    }

    payload_probe_send_command($stream, PAYLOAD_PROBE_M_NUL, 'SYS Fido For WordPress synthetic payload probe');
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_NUL, 'ZYZ Test caller');
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_NUL, 'LOC Command line test');
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_NUL, 'VER Fido-Payload-Probe/0.1 binkp/1.0');
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
    payload_probe_send_command($stream, PAYLOAD_PROBE_M_ADR, $from_text);

    $remote_addresses = [];
    $challenge_hex = null;
    while ($remote_addresses === []) {
        $frame = payload_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            payload_probe_fail('Received a data frame during session setup.');
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_NUL) {
            if (preg_match('/(?:^|\s)CRAM-MD5-([a-f0-9]{32})(?=$|\s)/i', $frame['argument'], $match)) {
                $challenge_hex = strtolower($match[1]);
            }
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_ADR) {
            foreach (preg_split('/\s+/', trim($frame['argument']), -1, PREG_SPLIT_NO_EMPTY) as $address) {
                if (payload_probe_address($address) === null) {
                    payload_probe_fail('Remote announced a malformed FTN address.');
                }
                $remote_addresses[] = $address;
            }
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_ERR || $frame['id'] === PAYLOAD_PROBE_M_BSY) {
            payload_probe_fail('Remote rejected session setup: ' . payload_probe_clean_text($frame['argument']));
        }
    }
    fwrite(STDOUT, 'Remote AKA(s): ' . implode(' ', $remote_addresses) . "\n");
    if ($options['expect'] !== null) {
        $matched = false;
        foreach ($remote_addresses as $address) {
            if (payload_probe_address_matches($options['expect'], $address)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            payload_probe_send_command($stream, PAYLOAD_PROBE_M_ERR, 'Remote AKA did not match --expect');
            payload_probe_fail('Remote did not announce expected AKA ' . $options['expect'] . '.');
        }
    }

    if (is_string($session_password)) {
        if ($challenge_hex === null) {
            payload_probe_fail('Remote did not advertise a CRAM-MD5 challenge.');
        }
        $challenge = hex2bin($challenge_hex);
        if ($challenge === false) {
            payload_probe_fail('Remote CRAM-MD5 challenge was invalid.');
        }
        $response = 'CRAM-MD5-' . hash_hmac('md5', $challenge, $session_password);
        payload_probe_send_command($stream, PAYLOAD_PROBE_M_PWD, $response);
        unset($session_password, $response);
        fwrite(STDOUT, "Sent CRAM-MD5 response; waiting for M_OK.\n");
    } else {
        payload_probe_send_command($stream, PAYLOAD_PROBE_M_PWD, '-');
        fwrite(STDOUT, "Sent no-password marker; waiting for M_OK.\n");
    }

    while (true) {
        $frame = payload_probe_read_frame($stream);
        if ($frame['type'] !== 'command') {
            payload_probe_fail('Received data before handshake completion.');
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_NUL || $frame['id'] === PAYLOAD_PROBE_M_ADR) {
            continue;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_OK) {
            fwrite(STDOUT, 'BinkP handshake succeeded: M_OK ' . payload_probe_clean_text($frame['argument']) . "\n");
            break;
        }
        if ($frame['id'] === PAYLOAD_PROBE_M_ERR || $frame['id'] === PAYLOAD_PROBE_M_BSY) {
            payload_probe_fail('Remote rejected authentication: ' . payload_probe_clean_text($frame['argument']));
        }
        payload_probe_fail('Unexpected BinkP command during authentication.');
    }

    $mtime = time();
    $filename_prefix = $echo_area !== null ? 'cmfido-echo-' . strtolower($echo_area) . '-' : 'cmfido-test-';
    $filename = $filename_prefix . gmdate('Ymd-His', $mtime) . '-' . bin2hex(random_bytes(3)) . '.pkt';
    payload_probe_send_packet($stream, $filename, $packet, $mtime);
    fwrite(STDOUT, 'Remote acknowledged the synthetic packet with M_GOT: ' . $filename . ' (' . strlen($packet) . " bytes)\n");
    fwrite(STDOUT, "Receive-path probe complete. Check the listener JSONL log and inbound directory for validation status and toss results.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . payload_probe_clean_text($error->getMessage()) . "\n");
    exit(1);
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
}
