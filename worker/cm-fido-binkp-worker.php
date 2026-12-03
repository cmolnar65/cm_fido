#!/usr/bin/env php
<?php
/**
 * Handshake-only BinkP answering-side listener for Fido For WordPress.
 *
 * This proof-of-concept authenticates configured peers with BinkP CRAM-MD5,
 * permits no-password probes for unconfigured peers, then closes before any
 * packet/file transfer begins.
 */

declare(strict_types=1);

const CM_FIDO_BINKP_NUL = 0;
const CM_FIDO_BINKP_ADR = 1;
const CM_FIDO_BINKP_PWD = 2;
const CM_FIDO_BINKP_OK = 4;
const CM_FIDO_BINKP_ERR = 7;
const CM_FIDO_BINKP_BSY = 8;
const CM_FIDO_BINKP_COMMAND_BIT = 0x8000;
const CM_FIDO_BINKP_MAX_FRAME = 32767;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This worker can only run from the command line.\n");
    exit(1);
}

/** Print usage. */
function cm_fido_binkp_usage(): void
{
    $text = <<<'TXT'
Fido For WordPress BinkP handshake listener (handshake-only PoC)

Usage:
  php worker/cm-fido-binkp-worker.php [options]

Options:
  --wp-path=PATH       WordPress root containing wp-load.php (or set WP_ROOT)
  --server-name=HOST   Set SERVER_NAME/HTTP_HOST while loading WordPress
                       (or set WP_SERVER_NAME; useful for domain-mapping plugins)
  --listen=ADDRESS     Bind address (default: 127.0.0.1)
  --port=NUMBER        TCP port (default: saved BinkP port, usually 24554)
  --timeout=SECONDS    Handshake timeout (default: 15, maximum: 120)
  --log=PATH           JSON Lines event log (default: /var/lib/cm-fido/handshakes.jsonl)
  --syslog             Also send a summary to Linux syslog when PHP supports it
  --once               Handle one connection, then exit
  --help               Show this help

Configured peers with a BinkP session password must authenticate with
CRAM-MD5. No-password probes remain available for unconfigured peers.
Credentials and challenge responses are never logged. This worker does not
accept or save packet files; it closes immediately after M_OK.
TXT;
    fwrite(STDOUT, $text . "\n");
}

/** Throw a safe worker error. */
function cm_fido_binkp_fail(string $message): void
{
    throw new RuntimeException($message);
}

/** Parse command-line options. */
function cm_fido_binkp_options(array $argv): array
{
    $options = [
        'wp_path' => getenv('WP_ROOT') ?: null,
        'server_name' => getenv('WP_SERVER_NAME') ?: null,
        'listen' => '127.0.0.1',
        'port' => null,
        'timeout' => 15,
        'log' => '/var/lib/cm-fido/handshakes.jsonl',
        'syslog' => false,
        'once' => false,
        'help' => false,
    ];
    $value_options = ['wp-path' => 'wp_path', 'server-name' => 'server_name', 'listen' => 'listen', 'port' => 'port', 'timeout' => 'timeout', 'log' => 'log'];
    $arguments = array_slice($argv, 1);
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if ($argument === '--syslog') {
            $options['syslog'] = true;
            continue;
        }
        if ($argument === '--once') {
            $options['once'] = true;
            continue;
        }
        $matched = false;
        foreach ($value_options as $cli_name => $option_name) {
            $prefix = '--' . $cli_name . '=';
            if (strpos($argument, $prefix) === 0) {
                $options[$option_name] = substr($argument, strlen($prefix));
                $matched = true;
                break;
            }
            if ($argument === '--' . $cli_name) {
                if (!isset($arguments[$index + 1]) || strpos($arguments[$index + 1], '--') === 0) {
                    cm_fido_binkp_fail('--' . $cli_name . ' requires a value.');
                }
                $options[$option_name] = $arguments[++$index];
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            cm_fido_binkp_fail('Unknown option: ' . $argument . ' (use --help for usage).');
        }
    }
    return $options;
}

/** Return a candidate WordPress root if it contains wp-load.php. */
function cm_fido_binkp_find_wp_root(?string $requested): ?string
{
    if ($requested !== null && $requested !== '') {
        $root = realpath($requested);
        if ($root === false || !is_file($root . DIRECTORY_SEPARATOR . 'wp-load.php')) {
            cm_fido_binkp_fail('WordPress path does not contain wp-load.php.');
        }
        return $root;
    }

    $starts = [getcwd() ?: '.', __DIR__];
    foreach ($starts as $start) {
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

/** Read WordPress settings and construct local BinkP greeting data. */
function cm_fido_binkp_load_system(array $options): array
{
    $wp_root = cm_fido_binkp_find_wp_root($options['wp_path']);
    if ($wp_root === null) {
        cm_fido_binkp_fail('Could not find wp-load.php; pass --wp-path or set WP_ROOT.');
    }

    $server_name = trim((string) ($options['server_name'] ?? ''));
    if ($server_name === '') {
        $server_name = 'localhost';
    }
    $_SERVER['SERVER_NAME'] = $server_name;
    $_SERVER['HTTP_HOST'] = $server_name;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTPS'] = 'on';

    require_once $wp_root . DIRECTORY_SEPARATOR . 'wp-load.php';
    if (!function_exists('get_option')) {
        cm_fido_binkp_fail('WordPress did not load its Options API.');
    }

    $settings = get_option('cm_fido_settings', []);
    if (!is_array($settings)) {
        $settings = [];
    }
    $primary = trim((string) ($settings['primary_aka'] ?? ''));
    $akas = [];
    foreach (array_merge([$primary], preg_split('/\r\n|\n|\r/', (string) ($settings['additional_akas'] ?? ''))) as $aka) {
        $aka = trim((string) $aka);
        if ($aka === '') {
            continue;
        }
        if (!preg_match('/^\d{1,5}:\d{1,5}\/\d{1,5}(?:\.\d{1,5})?(?:@[A-Za-z0-9._-]{1,64})?$/', $aka)) {
            cm_fido_binkp_fail('A configured local AKA is malformed. Correct it in the Fido For WordPress settings.');
        }
        if (strpos($aka, '@') === false) {
            $aka .= '@fidonet';
        }
        if (!in_array($aka, $akas, true)) {
            $akas[] = $aka;
        }
    }
    if ($akas === []) {
        cm_fido_binkp_fail('Set a primary FTN address in the Fido For WordPress settings before starting the listener.');
    }

    $peer_nodes = get_option('cm_fido_nodes', []);
    if (!is_array($peer_nodes)) {
        $peer_nodes = [];
    }
    $peers = [];
    foreach ($peer_nodes as $node) {
        if (!is_array($node) || !isset($node['address'])) {
            continue;
        }
        $address = cm_fido_binkp_canonical_address((string) $node['address']);
        if ($address === null) {
            continue;
        }
        $password = (string) ($node['binkp_password'] ?? '');
        if (strlen($password) > 255 || preg_match('/[^\x20-\x7E]/', $password)) {
            cm_fido_binkp_fail('A saved BinkP session password is malformed. Correct the remote-node credentials.');
        }
        $peers[$address] = [
            'address' => $address,
            'enabled' => isset($node['enabled']) && (string) $node['enabled'] === '1',
            'binkp_password' => $password,
        ];
    }

    $location_parts = [];
    foreach (['location_city', 'location_state', 'location_country'] as $key) {
        $value = cm_fido_binkp_clean_text((string) ($settings[$key] ?? ''), 100);
        if ($value !== '') {
            $location_parts[] = $value;
        }
    }

    $version = defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : '0.1.0';
    $port = $options['port'] !== null ? (int) $options['port'] : (int) ($settings['binkp_port'] ?? 24554);
    if ($port < 1 || $port > 65535) {
        cm_fido_binkp_fail('Port must be between 1 and 65535.');
    }

    return [
        'bbs_name' => cm_fido_binkp_clean_text((string) ($settings['bbs_name'] ?? ''), 200) ?: 'Fido For WordPress',
        'sysop_name' => cm_fido_binkp_clean_text((string) ($settings['sysop_name'] ?? ''), 200) ?: 'Sysop',
        'location' => $location_parts ? implode(', ', $location_parts) : 'Unknown',
        'akas' => $akas,
        'peers' => $peers,
        'ndl' => cm_fido_binkp_clean_text((string) ($settings['ndl_capabilities'] ?? '115200,TCP,BINKP'), 120),
        'phn' => cm_fido_binkp_clean_text((string) ($settings['binkp_phn'] ?? ''), 120),
        'port' => $port,
        'version' => $version,
        'timezone' => function_exists('wp_timezone_string') ? (string) wp_timezone_string() : 'UTC',
    ];
}

/** Normalize an FTN address for safe matching, defaulting an omitted domain. */
function cm_fido_binkp_canonical_address(string $address): ?string
{
    if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $matches)) {
        return null;
    }
    foreach ([1, 2, 3, 4] as $index) {
        if (isset($matches[$index]) && $matches[$index] !== '' && (int) $matches[$index] > 65535) {
            return null;
        }
    }
    $canonical = (int) $matches[1] . ':' . (int) $matches[2] . '/' . (int) $matches[3];
    if (isset($matches[4]) && $matches[4] !== '') {
        $canonical .= '.' . (int) $matches[4];
    }
    $canonical .= '@' . strtolower((string) ($matches[5] ?? 'fidonet'));
    return $canonical;
}

/** Find configured peer records matching any address announced by the caller. */
function cm_fido_binkp_match_peers(array $remote_akas, array $peers): array
{
    $matches = [];
    foreach ($remote_akas as $aka) {
        $canonical = cm_fido_binkp_canonical_address((string) $aka);
        if ($canonical !== null && isset($peers[$canonical])) {
            $matches[$canonical] = $peers[$canonical];
        }
    }
    if (count($matches) > 1) {
        $first = reset($matches);
        foreach ($matches as $match) {
            if ($match['enabled'] !== $first['enabled'] || $match['binkp_password'] !== $first['binkp_password']) {
                cm_fido_binkp_fail('The remote announced multiple configured nodes with conflicting authentication settings.');
            }
        }
    }
    return $matches ? reset($matches) : [];
}

/** Verify a BinkP CRAM-MD5 response against a per-node session password. */
function cm_fido_binkp_verify_cram_md5(string $response, string $challenge_hex, string $password): bool
{
    if (!preg_match('/^CRAM-MD5-([a-f0-9]{32})$/i', $response, $matches) || !preg_match('/^[a-f0-9]{32}$/i', $challenge_hex)) {
        return false;
    }
    $challenge = hex2bin($challenge_hex);
    if ($challenge === false) {
        return false;
    }
    $expected = hash_hmac('md5', $challenge, $password);
    return hash_equals(strtolower($expected), strtolower($matches[1]));
}

/** Remove protocol control characters and cap untrusted/display text. */
function cm_fido_binkp_clean_text(string $text, int $max_length): string
{
    $text = strip_tags($text);
    $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if (strlen($text) > $max_length) {
        $text = substr($text, 0, $max_length);
    }
    return $text;
}

/** Write all bytes to a stream. */
function cm_fido_binkp_write_all($stream, string $bytes): void
{
    $offset = 0;
    $length = strlen($bytes);
    while ($offset < $length) {
        $written = @fwrite($stream, substr($bytes, $offset));
        if ($written === false || $written === 0) {
            cm_fido_binkp_fail('Socket write failed.');
        }
        $offset += $written;
    }
}

/** Send a BinkP command frame. */
function cm_fido_binkp_send_command($stream, int $command, string $argument = ''): void
{
    $payload = chr($command) . $argument;
    $length = strlen($payload);
    if ($length < 1 || $length > CM_FIDO_BINKP_MAX_FRAME) {
        cm_fido_binkp_fail('Attempted to send a BinkP frame with an invalid length.');
    }
    cm_fido_binkp_write_all($stream, pack('n', CM_FIDO_BINKP_COMMAND_BIT | $length) . $payload);
}

/** Read exactly the requested number of bytes. */
function cm_fido_binkp_read_exact($stream, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = @fread($stream, $length - strlen($result));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) {
                cm_fido_binkp_fail('Connection timed out during the BinkP handshake.');
            }
            if (feof($stream)) {
                cm_fido_binkp_fail('Remote system closed the connection during the handshake.');
            }
            continue;
        }
        $result .= $chunk;
    }
    return $result;
}

/** Read one BinkP command or data frame. */
function cm_fido_binkp_read_frame($stream): array
{
    $header = cm_fido_binkp_read_exact($stream, 2);
    $word = unpack('nvalue', $header)['value'];
    $is_command = ($word & CM_FIDO_BINKP_COMMAND_BIT) !== 0;
    $length = $word & 0x7fff;
    if ($length < 1 || $length > CM_FIDO_BINKP_MAX_FRAME) {
        cm_fido_binkp_fail('Remote sent an invalid BinkP frame length.');
    }
    $payload = cm_fido_binkp_read_exact($stream, $length);
    if (!$is_command) {
        return ['type' => 'data', 'id' => null, 'argument' => $payload];
    }
    return ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)];
}

/** Parse and validate a remote address list without trusting its identity. */
function cm_fido_binkp_parse_addresses(string $value): array
{
    $addresses = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
    if (!$addresses || count($addresses) > 32) {
        cm_fido_binkp_fail('Remote supplied an empty or oversized AKA list.');
    }
    $valid = [];
    foreach ($addresses as $address) {
        if (!preg_match('/^\d{1,5}:\d{1,5}\/\d{1,5}(?:\.\d{1,5})?(?:@[A-Za-z0-9._-]{1,64})?$/', $address)) {
            cm_fido_binkp_fail('Remote supplied a malformed FTN address.');
        }
        $valid[] = $address;
    }
    return $valid;
}

/** Extract the peer's advertised M_NUL fields, limiting stored input. */
function cm_fido_binkp_record_nul(array &$event, string $argument): void
{
    $argument = cm_fido_binkp_clean_text($argument, 512);
    if ($argument === '') {
        return;
    }
    $parts = preg_split('/\s+/', $argument, 2);
    $key = strtoupper((string) ($parts[0] ?? ''));
    $value = (string) ($parts[1] ?? '');
    $allowed = ['SYS', 'ZYZ', 'LOC', 'NDL', 'TIME', 'VER', 'OPT', 'PHN', 'TRF', 'OPM'];
    if (in_array($key, $allowed, true)) {
        if ($key === 'OPT') {
            $value = preg_replace('/CRAM-(?:MD5|SHA1)-[a-f0-9]+/i', 'CRAM-[challenge-redacted]', $value) ?? $value;
        }
        $event['remote_info'][$key] = cm_fido_binkp_clean_text($value, 256);
    }
}

/** Append one event to the private JSONL log. */
function cm_fido_binkp_append_log(string $path, array $event): void
{
    $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        fwrite(STDERR, "Could not encode handshake event for the JSONL log.\n");
        return;
    }
    $handle = @fopen($path, 'ab');
    if ($handle === false) {
        fwrite(STDERR, 'Could not open handshake log for append: ' . $path . "\n");
        return;
    }
    if (flock($handle, LOCK_EX)) {
        fwrite($handle, $json . "\n");
        fflush($handle);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
}

/** Send a short, non-sensitive event summary to syslog when available. */
function cm_fido_binkp_syslog_event(array $event, bool $enabled): void
{
    if (!$enabled || !function_exists('syslog')) {
        return;
    }
    $summary = [
        'result' => $event['result'],
        'source_ip' => $event['source_ip'],
        'remote_akas' => $event['remote_akas'],
        'remote_sys' => $event['remote_info']['SYS'] ?? '',
        'authentication' => $event['authentication'],
    ];
    $message = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($message !== false) {
        syslog(in_array($event['result'], ['handshake_complete_authenticated', 'handshake_complete_unsecured'], true) ? LOG_INFO : LOG_WARNING, 'BinkP handshake ' . $message);
    }
}

/** Send the answering system's greeting and local address list. */
function cm_fido_binkp_send_greeting($stream, array $system, string $challenge_hex): void
{
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'OPT CRAM-MD5-' . $challenge_hex);
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'SYS ' . $system['bbs_name']);
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'ZYZ ' . $system['sysop_name']);
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'LOC ' . $system['location']);
    if ($system['ndl'] !== '') {
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'NDL ' . $system['ndl']);
    }
    if ($system['phn'] !== '') {
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'PHN ' . $system['phn']);
    }
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'VER Fido For WordPress/' . $system['version'] . ' binkp/1.0');
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_ADR, implode(' ', $system['akas']));
}

/** Handle one connection and persist a redacted event record. */
function cm_fido_binkp_handle_client($client, array $system, array $options): void
{
    $started = microtime(true);
    $remote = (string) @stream_socket_get_name($client, true);
    $source_ip = $remote;
    if (preg_match('/^\[(.*)\]:\d+$/', $remote, $match)) {
        $source_ip = $match[1];
    } elseif (preg_match('/^(.+):\d+$/', $remote, $match)) {
        $source_ip = $match[1];
    }
    $event = [
        'event' => 'binkp_handshake',
        'event_id' => bin2hex(random_bytes(8)),
        'started_at' => gmdate('c'),
        'source_ip' => cm_fido_binkp_clean_text($source_ip, 64),
        'local_akas' => $system['akas'],
        'remote_akas' => [],
        'remote_info' => [],
        'authentication' => 'not-received',
        'remote_node' => '',
        'authenticated' => false,
        'identity_verified' => false,
        'file_exchange' => false,
        'result' => 'incomplete',
        'reason' => '',
    ];
    stream_set_timeout($client, (int) $options['timeout']);
    stream_set_blocking($client, true);
    $password_seen = false;
    $address_seen = false;
    $password_argument = '';
    $challenge_hex = bin2hex(random_bytes(16));

    try {
        cm_fido_binkp_send_greeting($client, $system, $challenge_hex);
        while (true) {
            $frame = cm_fido_binkp_read_frame($client);
            if ($frame['type'] !== 'command') {
                cm_fido_binkp_fail('Unexpected data frame before authentication.');
            }
            $id = $frame['id'];
            $argument = $frame['argument'];

            if ($id === CM_FIDO_BINKP_NUL) {
                cm_fido_binkp_record_nul($event, $argument);
                continue;
            }
            if ($id === CM_FIDO_BINKP_ADR) {
                $event['remote_akas'] = cm_fido_binkp_parse_addresses($argument);
                $address_seen = true;
            } elseif ($id === CM_FIDO_BINKP_PWD) {
                if ($password_seen) {
                    cm_fido_binkp_fail('Remote sent more than one password frame.');
                }
                $password_seen = true;
                $password_argument = $argument;
                $event['authentication'] = $argument === '-' ? 'no-password' : (stripos($argument, 'CRAM-') === 0 ? 'cram-md5' : 'password-provided');
            } elseif ($id === CM_FIDO_BINKP_ERR || $id === CM_FIDO_BINKP_BSY) {
                $event['result'] = $id === CM_FIDO_BINKP_BSY ? 'remote_busy' : 'remote_error';
                $event['reason'] = 'Remote ended the handshake with a status frame.';
                return;
            } else {
                $event['result'] = 'rejected';
                $event['reason'] = 'Unexpected protocol command during session setup.';
                cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Unexpected command during handshake-only session');
                return;
            }

            if ($address_seen && $password_seen) {
                $peer = cm_fido_binkp_match_peers($event['remote_akas'], $system['peers']);
                $event['remote_node'] = $peer['address'] ?? '';
                if ($peer && !$peer['enabled']) {
                    $event['result'] = 'rejected';
                    $event['reason'] = 'The matching remote node is disabled.';
                    cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Remote node is disabled');
                    return;
                }

                $authenticated = false;
                if ($peer && $peer['binkp_password'] !== '') {
                    if (!cm_fido_binkp_verify_cram_md5($password_argument, $challenge_hex, $peer['binkp_password'])) {
                        $event['result'] = 'rejected';
                        $event['reason'] = 'The configured node requires a valid BinkP CRAM-MD5 password response.';
                        cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Authentication failed');
                        return;
                    }
                    $authenticated = true;
                } elseif ($password_argument !== '-') {
                    $event['result'] = 'rejected';
                    $event['reason'] = 'No BinkP session password is configured for this remote node.';
                    cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'No password is configured for this node');
                    return;
                }

                cm_fido_binkp_send_command($client, CM_FIDO_BINKP_OK, $authenticated ? 'secure' : 'non-secure');
                $event['authenticated'] = $authenticated;
                $event['identity_verified'] = $authenticated;
                $event['result'] = $authenticated ? 'handshake_complete_authenticated' : 'handshake_complete_unsecured';
                $event['reason'] = $authenticated
                    ? 'M_OK secure sent; connection closed before file transfer.'
                    : 'M_OK non-secure sent; connection closed before file transfer.';
                return;
            }
        }
    } catch (Throwable $error) {
        $event['result'] = 'error';
        $event['reason'] = cm_fido_binkp_clean_text($error->getMessage(), 240);
        try {
            cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Handshake failed');
        } catch (Throwable $ignored) {
            // The peer may already have closed the socket.
        }
    } finally {
        $event['completed_at'] = gmdate('c');
        $event['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
        cm_fido_binkp_append_log($options['log'], $event);
        cm_fido_binkp_syslog_event($event, (bool) $options['syslog']);
        if (is_resource($client)) {
            fclose($client);
        }
    }
}

try {
$options = cm_fido_binkp_options($argv);
if ($options['help']) {
    cm_fido_binkp_usage();
    exit(0);
}
if ((int) $options['timeout'] < 1 || (int) $options['timeout'] > 120) {
    cm_fido_binkp_fail('--timeout must be between 1 and 120 seconds.');
}
if (!is_string($options['log']) || $options['log'] === '') {
    cm_fido_binkp_fail('--log must name a writable log file.');
}
if ($options['syslog'] && (!function_exists('openlog') || !function_exists('syslog'))) {
    fwrite(STDERR, "Warning: PHP syslog functions are unavailable; JSONL logging remains enabled.\n");
    $options['syslog'] = false;
} elseif ($options['syslog']) {
    openlog('cm-fido-binkp', LOG_PID, LOG_DAEMON);
}

$system = cm_fido_binkp_load_system($options);
$options['timeout'] = (int) $options['timeout'];
$port = $system['port'];
$listen = (string) $options['listen'];
if ($listen !== 'localhost' && !filter_var($listen, FILTER_VALIDATE_IP)) {
    cm_fido_binkp_fail('--listen must be localhost, an IP address, 0.0.0.0, or ::.');
}
$bind_host = strpos($listen, ':') !== false ? '[' . $listen . ']' : $listen;
$errno = 0;
$errstr = '';
$server = @stream_socket_server('tcp://' . $bind_host . ':' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if ($server === false) {
    cm_fido_binkp_fail('Could not listen on ' . $listen . ':' . $port . ': ' . $errstr . ' (' . $errno . ').');
}
stream_set_blocking($server, true);
@umask(0027);
fwrite(STDOUT, sprintf("BinkP handshake-only listener on %s:%d; log=%s; syslog=%s\n", $listen, $port, $options['log'], $options['syslog'] ? 'on' : 'off'));
fwrite(STDOUT, "Configured node passwords use CRAM-MD5; no packet files are accepted.\n");

while (true) {
    $client = @stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }
    cm_fido_binkp_handle_client($client, $system, $options);
    if ($options['once']) {
        break;
    }
}

fclose($server);
if ($options['syslog'] && function_exists('closelog')) {
    closelog();
}

} catch (Throwable $error) {
    fwrite(STDERR, 'Error: ' . cm_fido_binkp_clean_text($error->getMessage(), 300) . "\n");
    exit(1);
}
