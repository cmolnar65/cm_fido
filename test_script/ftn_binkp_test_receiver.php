#!/usr/bin/env php
<?php
/**
 * Standalone, receive-only BinkP sink for controlled outbound tests.
 *
 * It requires CRAM-MD5, accepts packets from one configured test AKA,
 * validates Type-2 packet addressing/password/framing, stores every complete
 * transfer outside the web root, and writes redacted JSON Lines events.
 * It does not require WordPress and does not toss messages into a mailbox.
 */

declare(strict_types=1);

const CM_FIDO_TEST_M_NUL = 0;
const CM_FIDO_TEST_M_ADR = 1;
const CM_FIDO_TEST_M_PWD = 2;
const CM_FIDO_TEST_M_FILE = 3;
const CM_FIDO_TEST_M_OK = 4;
const CM_FIDO_TEST_M_EOB = 5;
const CM_FIDO_TEST_M_GOT = 6;
const CM_FIDO_TEST_M_ERR = 7;
const CM_FIDO_TEST_M_BSY = 8;
const CM_FIDO_TEST_M_GET = 9;
const CM_FIDO_TEST_M_SKIP = 10;
const CM_FIDO_TEST_COMMAND_BIT = 0x8000;
const CM_FIDO_TEST_MAX_FRAME = 32767;
const CM_FIDO_TEST_MAX_FILE = 10485760;
const CM_FIDO_TEST_MAX_BATCH_BYTES = 26214400;
const CM_FIDO_TEST_MAX_BATCH_FILES = 10;
const CM_FIDO_TEST_MAX_MESSAGES = 2000;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This test receiver can only run from the command line.\n");
    exit(1);
}

function cm_fido_test_fail(string $message): void
{
    throw new RuntimeException($message);
}

function cm_fido_test_usage(): void
{
    $text = <<<'TXT'
Standalone BinkP receive-only test sink (no WordPress required)

Usage:
  php test_script/ftn_binkp_test_receiver.php --peer=FTN-ADDRESS --password-env=NAME [options]

Options:
  --listen=ADDRESS              Bind address (default: 127.0.0.1)
  --port=NUMBER                  TCP port (default: 24554)
  --local=FTN-ADDRESS            Receiver AKA (default: 1:999/998@fidonet)
  --peer=FTN-ADDRESS             Only accepted sender AKA (required)
  --password-env=NAME            Required BinkP CRAM-MD5 secret environment variable
  --packet-password-env=NAME     Optional FTN packet-password environment variable
  --inbound=ABSOLUTE-PATH        Packet storage (default: /var/lib/cm-fido-test/inbound)
  --log=ABSOLUTE-PATH            JSONL log (default: /var/lib/cm-fido-test/receiver.jsonl)
  --timeout=SECONDS              Read timeout (default: 20, maximum: 120)
  --once                         Handle one connection, then exit
  --syslog                       Also write a summary to system syslog when available
  --help                         Show this help

The receiver requires CRAM-MD5. It validates and stores complete uncompressed
Type-2/Type-2+ .pkt files, then acknowledges the stored file with M_GOT.
It never logs passwords or message bodies and does not toss messages.
TXT;
    fwrite(STDOUT, $text . "\n");
}

function cm_fido_test_options(array $argv): array
{
    $options = [
        'listen' => '127.0.0.1',
        'port' => 24554,
        'local' => '1:999/998@fidonet',
        'peer' => '',
        'password_env' => '',
        'packet_password_env' => '',
        'inbound' => '/var/lib/cm-fido-test/inbound',
        'log' => '/var/lib/cm-fido-test/receiver.jsonl',
        'timeout' => 20,
        'once' => false,
        'syslog' => false,
        'help' => false,
    ];
    $values = [
        'listen' => 'listen', 'port' => 'port', 'local' => 'local', 'peer' => 'peer',
        'password-env' => 'password_env', 'packet-password-env' => 'packet_password_env',
        'inbound' => 'inbound', 'log' => 'log', 'timeout' => 'timeout',
    ];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') { $options['help'] = true; continue; }
        if ($argument === '--once') { $options['once'] = true; continue; }
        if ($argument === '--syslog') { $options['syslog'] = true; continue; }
        if (strpos($argument, '--') !== 0) { cm_fido_test_fail('Unexpected argument: ' . $argument); }
        $separator = strpos($argument, '=');
        if ($separator === false) { cm_fido_test_fail('Options must use --name=value syntax.'); }
        $name = substr($argument, 2, $separator - 2);
        if (!isset($values[$name])) { cm_fido_test_fail('Unknown option: --' . $name . ' (use --help).'); }
        $value = substr($argument, $separator + 1);
        if ($value === '') { cm_fido_test_fail('--' . $name . ' requires a value.'); }
        $key = $values[$name];
        $options[$key] = in_array($key, ['port', 'timeout'], true) ? (int) $value : $value;
    }
    return $options;
}

/** Normalize an FTN address and supply the Fidonet domain when omitted. */
function cm_fido_test_address(string $address): ?string
{
    if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $m)) {
        return null;
    }
    foreach ([1, 2, 3, 4] as $index) {
        if (isset($m[$index]) && $m[$index] !== '' && (int) $m[$index] > 65535) { return null; }
    }
    return (int) $m[1] . ':' . (int) $m[2] . '/' . (int) $m[3] .
        (isset($m[4]) && $m[4] !== '' ? '.' . (int) $m[4] : '') .
        '@' . strtolower(isset($m[5]) && $m[5] !== '' ? $m[5] : 'fidonet');
}

function cm_fido_test_clean(string $text, int $limit = 240): string
{
    $text = strip_tags($text);
    $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    return strlen($text) > $limit ? substr($text, 0, $limit) : $text;
}

function cm_fido_test_prepare_paths(array $options): array
{
    foreach (['inbound', 'log'] as $key) {
        if ($options[$key] === '' || $options[$key][0] !== '/' || preg_match('#(^|/)\.\.?(/|$)#', $options[$key])) {
            cm_fido_test_fail('--' . $key . ' must be an absolute path without dot segments.');
        }
    }
    if (is_link($options['inbound'])) { cm_fido_test_fail('The inbound directory may not be a symbolic link.'); }
    if (!is_dir($options['inbound']) && !@mkdir($options['inbound'], 0750, true) && !is_dir($options['inbound'])) {
        cm_fido_test_fail('Could not create the inbound directory; check its parent permissions.');
    }
    $inbound = realpath($options['inbound']);
    if ($inbound === false || !is_dir($inbound) || !is_writable($inbound)) {
        cm_fido_test_fail('The inbound path is not a writable directory.');
    }
    $log_parent = dirname($options['log']);
    if (!is_dir($log_parent) && !@mkdir($log_parent, 0750, true) && !is_dir($log_parent)) {
        cm_fido_test_fail('Could not create the log directory; check its parent permissions.');
    }
    if (is_link($options['log']) || !is_writable($log_parent)) {
        cm_fido_test_fail('The JSONL log path is not writable or is a symbolic link.');
    }
    return [$inbound, $options['log']];
}

function cm_fido_test_write_all($stream, string $bytes): void
{
    $offset = 0;
    while ($offset < strlen($bytes)) {
        $written = @fwrite($stream, substr($bytes, $offset));
        if ($written === false || $written === 0) { cm_fido_test_fail('Socket write failed.'); }
        $offset += $written;
    }
}

function cm_fido_test_send_command($stream, int $id, string $argument = ''): void
{
    $payload = chr($id) . $argument;
    $length = strlen($payload);
    if ($length < 1 || $length > CM_FIDO_TEST_MAX_FRAME) { cm_fido_test_fail('Outgoing BinkP frame length is invalid.'); }
    cm_fido_test_write_all($stream, pack('n', CM_FIDO_TEST_COMMAND_BIT | $length) . $payload);
}

function cm_fido_test_read_exact($stream, int $length): string
{
    $bytes = '';
    while (strlen($bytes) < $length) {
        $chunk = @fread($stream, $length - strlen($bytes));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) { cm_fido_test_fail('BinkP session timed out.'); }
            if (feof($stream)) { cm_fido_test_fail('Remote closed the BinkP connection unexpectedly.'); }
            continue;
        }
        $bytes .= $chunk;
    }
    return $bytes;
}

function cm_fido_test_read_frame($stream): array
{
    $word = unpack('nvalue', cm_fido_test_read_exact($stream, 2))['value'];
    $command = ($word & CM_FIDO_TEST_COMMAND_BIT) !== 0;
    $length = $word & 0x7fff;
    if ($length < 1 || $length > CM_FIDO_TEST_MAX_FRAME) { cm_fido_test_fail('Remote sent an invalid BinkP frame length.'); }
    $payload = cm_fido_test_read_exact($stream, $length);
    return $command
        ? ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)]
        : ['type' => 'data', 'id' => null, 'argument' => $payload];
}

function cm_fido_test_parse_address_list(string $text): array
{
    $raw = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    if (!$raw || count($raw) > 32) { cm_fido_test_fail('Remote supplied an empty or oversized M_ADR list.'); }
    $addresses = [];
    foreach ($raw as $item) {
        $address = cm_fido_test_address($item);
        if ($address === null) { cm_fido_test_fail('Remote supplied a malformed FTN AKA.'); }
        $addresses[] = $address;
    }
    return array_values(array_unique($addresses));
}

function cm_fido_test_log(string $path, array $event, bool $use_syslog = false): void
{
    $event['completed_at'] = gmdate('c');
    $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) { fwrite(STDERR, "Could not encode receiver event.\n"); return; }
    $handle = @fopen($path, 'ab');
    if ($handle === false) { fwrite(STDERR, "Could not append receiver JSONL log.\n"); return; }
    @chmod($path, 0640);
    if (flock($handle, LOCK_EX)) {
        fwrite($handle, $json . "\n");
        fflush($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
    if ($use_syslog && function_exists('syslog')) {
        syslog(LOG_INFO, $json);
    }
}

function cm_fido_test_greeting($stream, array $options, string $challenge): void
{
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'OPT CRAM-MD5-' . $challenge);
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'SYS cm_fido standalone test receiver');
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'ZYZ Test receiver');
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'LOC Controlled outbound test');
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'VER cm_fido-test-receiver/0.1 binkp/1.0');
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
    cm_fido_test_send_command($stream, CM_FIDO_TEST_M_ADR, $options['local']);
}

function cm_fido_test_parse_offer(string $argument): array
{
    if (!preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]{0,127})\s+(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})$/D', trim($argument), $m)) {
        cm_fido_test_fail('Remote offered a malformed M_FILE command.');
    }
    foreach ([2, 3, 4] as $index) {
        if (strlen($m[$index]) > 10 || (float) $m[$index] > PHP_INT_MAX) { cm_fido_test_fail('Remote M_FILE numeric field is out of range.'); }
    }
    return ['name' => $m[1], 'size' => (int) $m[2], 'mtime' => (int) $m[3], 'offset' => (int) $m[4]];
}

function cm_fido_test_u16le(string $bytes, int $offset): int
{
    if ($offset < 0 || strlen($bytes) < $offset + 2) { cm_fido_test_fail('Packet is truncated inside a 16-bit field.'); }
    return (int) unpack('vvalue', substr($bytes, $offset, 2))['value'];
}

function cm_fido_test_packet_address(int $zone, int $net, int $node, int $point): ?string
{
    if ($zone < 1 || $zone > 65535 || $net > 65535 || $node > 65535 || $point > 65535) { return null; }
    return $zone . ':' . $net . '/' . $node . ($point > 0 ? '.' . $point : '') . '@fidonet';
}

function cm_fido_test_core_address(string $address): string
{
    $canonical = cm_fido_test_address($address);
    return $canonical === null ? '' : (string) preg_replace('/@[^@]+$/', '', $canonical);
}

/** Validate packet framing and route metadata without logging message bodies. */
function cm_fido_test_inspect_packet(string $path, array $options, array $remote_akas): array
{
    $bytes = @file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) < 60 || strlen($bytes) > CM_FIDO_TEST_MAX_FILE) {
        return ['status' => 'quarantined_malformed', 'reason' => 'Packet size is outside the accepted range.'];
    }
    try {
        if (cm_fido_test_u16le($bytes, 18) !== 2) { cm_fido_test_fail('Only Type-2/Type-2+ packet headers are accepted.'); }
        $orig_zone = cm_fido_test_u16le($bytes, 46) ?: cm_fido_test_u16le($bytes, 34);
        $dest_zone = cm_fido_test_u16le($bytes, 48) ?: cm_fido_test_u16le($bytes, 36);
        $source = cm_fido_test_packet_address($orig_zone, cm_fido_test_u16le($bytes, 20), cm_fido_test_u16le($bytes, 0), cm_fido_test_u16le($bytes, 50));
        $destination = cm_fido_test_packet_address($dest_zone, cm_fido_test_u16le($bytes, 22), cm_fido_test_u16le($bytes, 2), cm_fido_test_u16le($bytes, 52));
        $remote_core = cm_fido_test_core_address($options['peer']);
        $local_core = cm_fido_test_core_address($options['local']);
        $source_core = $source !== null ? cm_fido_test_core_address($source) : '';
        $destination_core = $destination !== null ? cm_fido_test_core_address($destination) : '';
        if ($source === null || $destination === null) { cm_fido_test_fail('Packet source or destination address is invalid.'); }

        $packet_password = strtoupper(rtrim(substr($bytes, 26, 8), "\0 \t"));
        $expected_packet_password = $options['packet_password'];
        $packet_password_matches = $expected_packet_password === null ? null : hash_equals($expected_packet_password, $packet_password);
        $position = 58;
        $count = 0;
        $private_count = 0;
        $echo_count = 0;
        $terminated = false;
        while ($position + 2 <= strlen($bytes)) {
            $type = cm_fido_test_u16le($bytes, $position);
            if ($type === 0) { $terminated = ($position === strlen($bytes) - 2); break; }
            if ($type !== 2 || $position + 178 > strlen($bytes)) { cm_fido_test_fail('Packed message header is invalid or truncated.'); }
            $header = substr($bytes, $position, 178);
            $body_start = $position + 178;
            $body_end = strpos($bytes, "\0", $body_start);
            if ($body_end === false || $body_end - $body_start > 1048576) { cm_fido_test_fail('Message body terminator is missing or body exceeds 1 MiB.'); }
            $body = substr($bytes, $body_start, $body_end - $body_start);
            $is_echo = (bool) preg_match('/(?:^|\r)\x01?AREA:/i', $body);
            $attributes = cm_fido_test_u16le($header, 10);
            if (($attributes & 1) !== 0) { $private_count++; }
            if ($is_echo) { $echo_count++; }
            $count++;
            if ($count > CM_FIDO_TEST_MAX_MESSAGES) { cm_fido_test_fail('Packet exceeds the 2,000-message test limit.'); }
            $position = $body_end + 1;
        }
        if (!$terminated) { cm_fido_test_fail('Packet terminator is missing or packet has trailing data.'); }
        $status = 'accepted';
        $reason = '';
        if (!in_array($options['peer'], $remote_akas, true) || $source_core !== $remote_core) {
            $status = 'quarantined_source_mismatch';
            $reason = 'Packet source does not match the configured test peer.';
        } elseif ($destination_core !== $local_core) {
            $status = 'quarantined_wrong_destination';
            $reason = 'Packet destination does not match the test receiver AKA.';
        } elseif ($packet_password_matches === false) {
            $status = 'quarantined_packet_password';
            $reason = 'Packet password does not match the configured test packet password.';
        }
        return [
            'status' => $status,
            'reason' => $reason,
            'packet_source' => $source,
            'packet_destination' => $destination,
            'packet_password_matches' => $packet_password_matches,
            'message_count' => $count,
            'private_message_count' => $private_count,
            'echo_message_count' => $echo_count,
        ];
    } catch (Throwable $error) {
        return ['status' => 'quarantined_malformed', 'reason' => cm_fido_test_clean($error->getMessage())];
    }
}

function cm_fido_test_receive_offered_file($stream, array $offer, string $inbound, array $options, array $remote_akas, array &$event, int &$batch_bytes): array
{
    // Explicit loopback fixture only. Leave the standalone probe packet-only by default.
    $bundle = getenv('CM_FIDO_TEST_EXPECT_ZIP') === '1' && $options['listen'] === '127.0.0.1'
        && preg_match('/^[a-f0-9]{8}\.(?:zip|(?:mo|tu|we|th|fr|sa|su)0)$/D', $offer['name']);
    if ((!$bundle && strtolower(pathinfo($offer['name'], PATHINFO_EXTENSION)) !== 'pkt') || $offer['offset'] !== 0 || $offer['size'] < 60 || $offer['size'] > CM_FIDO_TEST_MAX_FILE) {
        cm_fido_test_send_command($stream, CM_FIDO_TEST_M_SKIP, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime']);
        return ['remote_filename' => $offer['name'], 'size' => $offer['size'], 'status' => 'skipped', 'reason' => 'Only full, uncompressed .pkt files up to 10 MiB are accepted.'];
    }
    if ($batch_bytes + $offer['size'] > CM_FIDO_TEST_MAX_BATCH_BYTES || count($event['received_files']) >= CM_FIDO_TEST_MAX_BATCH_FILES) {
        cm_fido_test_send_command($stream, CM_FIDO_TEST_M_SKIP, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime']);
        return ['remote_filename' => $offer['name'], 'size' => $offer['size'], 'status' => 'skipped', 'reason' => 'The batch file or byte limit was reached.'];
    }

    $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $temporary = $inbound . DIRECTORY_SEPARATOR . '.cm-fido-test-' . $id . '.part';
    $stored_name = 'received-' . $id . ($bundle ? '.zip' : '.pkt');
    $stored_path = $inbound . DIRECTORY_SEPARATOR . $stored_name;
    $handle = @fopen($temporary, 'x+b');
    if ($handle === false) { cm_fido_test_fail('Could not create a temporary packet file.'); }
    @chmod($temporary, 0640);
    $received = 0;
    try {
        cm_fido_test_send_command($stream, CM_FIDO_TEST_M_GET, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime'] . ' 0');
        while ($received < $offer['size']) {
            $frame = cm_fido_test_read_frame($stream);
            if ($frame['type'] === 'command') {
                if ($frame['id'] === CM_FIDO_TEST_M_NUL) { continue; }
                if ($frame['id'] === CM_FIDO_TEST_M_ERR || $frame['id'] === CM_FIDO_TEST_M_BSY) { cm_fido_test_fail('Remote aborted the packet transfer.'); }
                cm_fido_test_fail('Unexpected BinkP command before the offered file completed.');
            }
            $chunk = $frame['argument'];
            if ($chunk === '' || $received + strlen($chunk) > $offer['size']) { cm_fido_test_fail('Received packet data exceeded its announced size.'); }
            $offset = 0;
            while ($offset < strlen($chunk)) {
                $written = @fwrite($handle, substr($chunk, $offset));
                if ($written === false || $written === 0) { cm_fido_test_fail('Could not write packet data.'); }
                $offset += $written;
            }
            $received += strlen($chunk);
        }
        if (!fflush($handle)) { cm_fido_test_fail('Could not flush the received packet to disk.'); }
        if (function_exists('fsync')) { @fsync($handle); }
        fclose($handle);
        $handle = null;
        if (!@rename($temporary, $stored_path)) { cm_fido_test_fail('Could not finalize the received packet file.'); }
        @chmod($stored_path, 0640);
        $batch_bytes += $received;
        $inspection = $bundle ? ['status'=>'stored_bundle'] : cm_fido_test_inspect_packet($stored_path, $options, $remote_akas);
        $record = array_merge([
            'remote_filename' => $offer['name'],
            'stored_filename' => $stored_name,
            'size' => $received,
            'sha256' => hash_file('sha256', $stored_path),
            'remote_mtime' => $offer['mtime'],
            'authenticated_session' => true,
        ], $inspection);
        // M_GOT means the file is durably saved, even when the saved packet
        // needs inspection because its metadata failed the test checks.
        cm_fido_test_send_command($stream, CM_FIDO_TEST_M_GOT, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime']);
        return $record;
    } catch (Throwable $error) {
        if (is_resource($handle)) { fclose($handle); }
        if (is_file($temporary)) { @unlink($temporary); }
        throw $error;
    }
}

function cm_fido_test_handle_client($client, array $options, string $inbound, string $log_path): void
{
    $remote_socket = (string) @stream_socket_get_name($client, true);
    $event = [
        'event' => 'cm_fido_binkp_test_receive',
        'started_at' => gmdate('c'),
        'source_socket' => cm_fido_test_clean($remote_socket, 96),
        'local_aka' => $options['local'],
        'expected_peer' => $options['peer'],
        'remote_akas' => [],
        'remote_info' => [],
        'authentication' => 'not-received',
        'result' => 'incomplete',
        'received_files' => [],
    ];
    stream_set_timeout($client, $options['timeout']);
    stream_set_blocking($client, true);
    $challenge = bin2hex(random_bytes(16));
    $password_seen = false;
    $address_seen = false;
    $password_response = '';
    try {
        cm_fido_test_greeting($client, $options, $challenge);
        while (!$password_seen || !$address_seen) {
            $frame = cm_fido_test_read_frame($client);
            if ($frame['type'] !== 'command') { cm_fido_test_fail('Received data before BinkP authentication completed.'); }
            if ($frame['id'] === CM_FIDO_TEST_M_NUL) {
                $parts = preg_split('/\s+/', trim($frame['argument']), 2);
                $key = strtoupper((string) ($parts[0] ?? ''));
                if (in_array($key, ['SYS', 'ZYZ', 'LOC', 'NDL', 'TIME', 'VER'], true)) {
                    $event['remote_info'][$key] = cm_fido_test_clean((string) ($parts[1] ?? ''), 160);
                }
                continue;
            }
            if ($frame['id'] === CM_FIDO_TEST_M_ADR) {
                if ($address_seen) { cm_fido_test_fail('Remote sent more than one M_ADR list.'); }
                $event['remote_akas'] = cm_fido_test_parse_address_list($frame['argument']);
                $address_seen = true;
                continue;
            }
            if ($frame['id'] === CM_FIDO_TEST_M_PWD) {
                if ($password_seen) { cm_fido_test_fail('Remote sent more than one M_PWD command.'); }
                $password_response = $frame['argument'];
                $event['authentication'] = 'cram-md5';
                $password_seen = true;
                continue;
            }
            if ($frame['id'] === CM_FIDO_TEST_M_ERR || $frame['id'] === CM_FIDO_TEST_M_BSY) {
                cm_fido_test_fail('Remote ended the handshake before authentication.');
            }
            cm_fido_test_fail('Unexpected command during BinkP handshake.');
        }

        if (!in_array($options['peer'], $event['remote_akas'], true)) {
            $event['result'] = 'rejected_address';
            cm_fido_test_send_command($client, CM_FIDO_TEST_M_ERR, 'Bad address');
            cm_fido_test_fail('Remote did not announce the configured peer AKA.');
        }
        if (!preg_match('/^CRAM-MD5-([a-f0-9]{32})$/i', $password_response, $match)) {
            $event['result'] = 'rejected_authentication';
            cm_fido_test_send_command($client, CM_FIDO_TEST_M_ERR, 'Incorrect password');
            cm_fido_test_fail('Test receiver requires a CRAM-MD5 password response.');
        }
        $expected = hash_hmac('md5', hex2bin($challenge), $options['password']);
        if (!hash_equals(strtolower($expected), strtolower($match[1]))) {
            $event['result'] = 'rejected_authentication';
            cm_fido_test_send_command($client, CM_FIDO_TEST_M_ERR, 'Incorrect password');
            cm_fido_test_fail('BinkP CRAM-MD5 authentication failed.');
        }
        $event['authentication'] = 'cram-md5';
        $event['authenticated'] = true;
        cm_fido_test_send_command($client, CM_FIDO_TEST_M_OK, 'secure');
        // This sink has no outbound queue, but announces the end of its own
        // offer list before accepting files offered by the calling system.
        cm_fido_test_send_command($client, CM_FIDO_TEST_M_EOB);

        $batch_bytes = 0;
        while (true) {
            $frame = cm_fido_test_read_frame($client);
            if ($frame['type'] !== 'command') { cm_fido_test_fail('Received file data without a preceding M_FILE offer.'); }
            if ($frame['id'] === CM_FIDO_TEST_M_NUL) { continue; }
            if ($frame['id'] === CM_FIDO_TEST_M_FILE) {
                $offer = cm_fido_test_parse_offer($frame['argument']);
                $event['received_files'][] = cm_fido_test_receive_offered_file($client, $offer, $inbound, $options, $event['remote_akas'], $event, $batch_bytes);
                continue;
            }
            if ($frame['id'] === CM_FIDO_TEST_M_EOB) { break; }
            if ($frame['id'] === CM_FIDO_TEST_M_ERR || $frame['id'] === CM_FIDO_TEST_M_BSY) {
                cm_fido_test_fail('Remote ended the file-transfer batch with a status command.');
            }
            if (in_array($frame['id'], [CM_FIDO_TEST_M_GOT, CM_FIDO_TEST_M_GET, CM_FIDO_TEST_M_SKIP], true)) { continue; }
            cm_fido_test_fail('Unexpected command during the file-transfer batch.');
        }
        $event['result'] = 'batch_complete_authenticated';
        $event['batch_bytes'] = $batch_bytes;
    } catch (Throwable $error) {
        if ($event['result'] === 'incomplete') { $event['result'] = 'error'; }
        $event['reason'] = cm_fido_test_clean($error->getMessage());
        try { cm_fido_test_send_command($client, CM_FIDO_TEST_M_ERR, 'Test receiver session failed'); } catch (Throwable $ignored) { }
    } finally {
        cm_fido_test_log($log_path, $event, $options['syslog']);
        if (is_resource($client)) { fclose($client); }
    }
}

try {
    $options = cm_fido_test_options($argv);
    if ($options['help']) { cm_fido_test_usage(); exit(0); }
    if ($options['peer'] === '' || $options['password_env'] === '') { cm_fido_test_fail('--peer and --password-env are required.'); }
    foreach (['password_env', 'packet_password_env'] as $key) {
        if ($options[$key] !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $options[$key])) { cm_fido_test_fail('Password environment variable names must be valid shell identifiers.'); }
    }
    $options['local'] = cm_fido_test_address($options['local']) ?? '';
    $options['peer'] = cm_fido_test_address($options['peer']) ?? '';
    if ($options['local'] === '' || $options['peer'] === '' || $options['local'] === $options['peer']) { cm_fido_test_fail('--local and --peer must be distinct valid FTN addresses.'); }
    if ($options['port'] < 1 || $options['port'] > 65535 || $options['timeout'] < 1 || $options['timeout'] > 120) { cm_fido_test_fail('--port must be 1–65535 and --timeout 1–120 seconds.'); }
    if (!filter_var($options['listen'], FILTER_VALIDATE_IP) && $options['listen'] !== 'localhost') { cm_fido_test_fail('--listen must be an IP address or localhost.'); }
    $options['password'] = getenv($options['password_env']);
    if (!is_string($options['password']) || $options['password'] === '' || strlen($options['password']) > 255 || preg_match('/[^\x20-\x7E]/', $options['password'])) {
        cm_fido_test_fail('The BinkP password environment variable is empty or invalid.');
    }
    $options['packet_password'] = null;
    if ($options['packet_password_env'] !== '') {
        $packet_password = getenv($options['packet_password_env']);
        if (!is_string($packet_password) || strlen($packet_password) > 8 || !preg_match('/^[A-Za-z0-9]*$/', $packet_password)) {
            cm_fido_test_fail('The FTN packet password environment variable must contain 0–8 letters or digits.');
        }
        $options['packet_password'] = strtoupper($packet_password);
    }
    umask(0027);
    [$inbound, $log_path] = cm_fido_test_prepare_paths($options);
    if ($options['syslog'] && function_exists('openlog')) { openlog('cm-fido-test-binkp', LOG_PID, LOG_DAEMON); }
    $address = strpos($options['listen'], ':') !== false ? '[' . $options['listen'] . ']' : $options['listen'];
    $errno = 0;
    $errstr = '';
    $server = @stream_socket_server('tcp://' . $address . ':' . $options['port'], $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    if ($server === false) { cm_fido_test_fail('Could not bind BinkP test receiver: ' . $errstr . ' (' . $errno . ').'); }
    stream_set_blocking($server, true);
    fwrite(STDOUT, 'BinkP test receiver listening on ' . $options['listen'] . ':' . $options['port'] . '; local=' . $options['local'] . '; peer=' . $options['peer'] . "\n");
    fwrite(STDOUT, 'Inbound=' . $inbound . '; log=' . $log_path . '; authentication=CRAM-MD5 required' . "\n");
    while (true) {
        $client = @stream_socket_accept($server, -1, $peer_name);
        if ($client === false) { continue; }
        fwrite(STDOUT, 'Accepted BinkP connection from ' . cm_fido_test_clean((string) $peer_name, 96) . "\n");
        cm_fido_test_handle_client($client, $options, $inbound, $log_path);
        if ($options['once']) { break; }
    }
    fclose($server);
    if ($options['syslog'] && function_exists('closelog')) { closelog(); }
} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . cm_fido_test_clean($error->getMessage()) . "\n");
    exit(1);
}
