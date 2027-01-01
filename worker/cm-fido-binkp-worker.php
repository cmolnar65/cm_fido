<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/**
 * BinkP listener with bounded packet receipt and queued-netmail delivery.
 *
 * This listener authenticates configured peers with BinkP CRAM-MD5, optionally
 * accepts unverified private netmail, and receives raw packets and ZIP bundles
 * into private storage. Eligible netmail and echomail are tossed separately.
 */

require_once __DIR__ . '/cm-fido-binkp-packet-lifecycle.php';
require_once __DIR__ . '/class-cm-fido-file-retention.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packed-message.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-ftn-networks.php';

const CM_FIDO_BINKP_NUL = 0;
const CM_FIDO_BINKP_ADR = 1;
const CM_FIDO_BINKP_PWD = 2;
const CM_FIDO_BINKP_FILE = 3;
const CM_FIDO_BINKP_OK = 4;
const CM_FIDO_BINKP_EOB = 5;
const CM_FIDO_BINKP_GOT = 6;
const CM_FIDO_BINKP_ERR = 7;
const CM_FIDO_BINKP_BSY = 8;
const CM_FIDO_BINKP_GET = 9;
const CM_FIDO_BINKP_SKIP = 10;
const CM_FIDO_BINKP_COMMAND_BIT = 0x8000;
const CM_FIDO_BINKP_MAX_FRAME = 32767;
const CM_FIDO_BINKP_MAX_INBOUND_FILE = 10485760;
const CM_FIDO_BINKP_MAX_SESSION_BYTES = 26214400;
const CM_FIDO_BINKP_MAX_PACKET_MESSAGES = 2000;
const CM_FIDO_BINKP_MAX_BUNDLE_PACKETS = 100;
const CM_FIDO_BINKP_MAX_SESSION_EXPANDED_BYTES = 104857600;

if (PHP_SAPI !== 'cli' && !defined('CM_FIDO_BINKP_LIBRARY_ONLY')) {
    fprintf(STDERR, '%s', "This worker can only run from the command line.\n");
    exit(1);
}

/** Print usage. */
function cm_fido_binkp_usage(): void
{
    $text = <<<'TXT'
Anything Goes BBS BinkP listener (inbound and queued packet exchange)

Usage:
  php worker/cm-fido-binkp-worker.php [options]

Options:
  --wp-path=PATH       WordPress root containing wp-load.php (or set WP_ROOT)
  --server-name=HOST   Set SERVER_NAME/HTTP_HOST while loading WordPress
                       (or set WP_SERVER_NAME; useful for domain-mapping plugins)
  --listen=ADDRESS     Bind address (default: 127.0.0.1)
  --port=NUMBER        TCP port (default: saved BinkP port, usually 24554)
  --timeout=SECONDS    Per-read timeout (default: 15, maximum: 120)
  --log=PATH           JSON Lines event log (default: /var/lib/cm-fido/handshakes.jsonl)
  --syslog             Send summaries to Linux Syslog (enabled by default)
  --no-syslog          Disable Linux Syslog summaries
  --once               Handle one connection, then exit
  --help               Show this help

Configured peers with a BinkP session password must authenticate with
CRAM-MD5 unless the administrator enables unverified netmail. With that option,
missing BinkP and/or packet passwords may be accepted for private netmail to a
resolved WordPress user; messages are marked unverified and echomail is not
imported. A supplied incorrect password is still rejected. Successfully
processed authenticated packets are deleted; unverified packets remain staged.
Credentials and challenge responses are never logged.
When a peer polls, the listener offers queued netmail for its announced AKAs.
Without successful authentication, it offers only messages whose final FTN
destination exactly matches one of those AKAs.
TXT;
    fprintf(STDOUT, '%s', $text . "\n");
}

/** Throw a safe worker error. */
function cm_fido_binkp_fail(string $message): void
{
    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostic text is handled by the worker or its caller.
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
        'syslog' => true,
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
        if ($argument === '--no-syslog') {
            $options['syslog'] = false;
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

/** Create and verify a private receive directory outside the WordPress web root. */
function cm_fido_binkp_prepare_receive_directory(string $configured, string $wp_root): string
{
    $configured = trim(str_replace('\\', '/', $configured));
    if ($configured === '' || $configured[0] !== '/' || preg_match('#(^|/)\.\.?(/|$)#', $configured)) {
        cm_fido_binkp_fail('The configured inbound packet directory must be an absolute path without dot segments.');
    }
    if (is_link($configured)) {
        cm_fido_binkp_fail('The configured inbound packet directory may not be a symbolic link.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Preserve native protocol streams and private local packet staging.
    if (!is_dir($configured) && !@mkdir($configured, 0750, true) && !is_dir($configured)) {
        cm_fido_binkp_fail('Could not create the configured inbound packet directory; check the service account permissions.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve native protocol streams and private local packet staging.
    @chmod($configured, 0750);
    $real_directory = realpath($configured);
    $real_wp_root = realpath($wp_root);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Preserve native protocol streams and private local packet staging.
    if ($real_directory === false || !is_dir($real_directory) || !is_writable($real_directory)) {
        cm_fido_binkp_fail('The configured inbound packet directory is not a writable directory for the BinkP service account.');
    }
    if ($real_wp_root !== false) {
        $real_wp_root = rtrim(str_replace('\\', '/', $real_wp_root), '/');
        $normalized_directory = rtrim(str_replace('\\', '/', $real_directory), '/');
        if ($normalized_directory === $real_wp_root || strpos($normalized_directory, $real_wp_root . '/') === 0) {
            cm_fido_binkp_fail('The inbound packet directory must be outside the WordPress web root.');
        }
    }
    return $real_directory;
}

/** Read WordPress settings and construct local BinkP greeting data. */
function cm_fido_binkp_load_system(array $options): array
{
    $wordpress_loaded = function_exists('get_option');
    $wp_root = $wordpress_loaded ? (defined('ABSPATH') ? ABSPATH : null) : cm_fido_binkp_find_wp_root($options['wp_path']);
    if ($wp_root === null) {
        cm_fido_binkp_fail('Could not find wp-load.php; pass --wp-path or set WP_ROOT.');
    }

    if (!$wordpress_loaded) {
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
        require_once __DIR__ . '/wordpress-bootstrap-guard.php';
        $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
        try {
            require_once $wp_root . DIRECTORY_SEPARATOR . 'wp-load.php';
        } finally {
            $finishBootstrap();
        }
    }
    if (!function_exists('get_option')) {
        cm_fido_binkp_fail('WordPress did not load its Options API.');
    }

    require_once dirname(__DIR__) . '/includes/class-cm-fido-settings.php';
    $settings = get_option(CM_FIDO_Settings::OPTION_NAME, []);
    if (!is_array($settings)) {
        $settings = [];
    }
    $zones = CM_FIDO_FTN_Networks::configured($settings);
    $primary = trim((string) ($settings['primary_aka'] ?? ''));
    $akas = [];
    foreach (array_merge([$primary], preg_split('/\r\n|\n|\r/', (string) ($settings['additional_akas'] ?? ''))) as $aka) {
        $aka = trim((string) $aka);
        if ($aka === '') {
            continue;
        }
        if (!preg_match('/^\d{1,5}:\d{1,5}\/\d{1,5}(?:\.\d{1,5})?(?:@[A-Za-z0-9._-]{1,64})?$/', $aka)) {
            cm_fido_binkp_fail('A configured local AKA is malformed. Correct it in the Anything Goes BBS settings.');
        }
        if (strpos($aka, '@') === false) {
            $aka .= '@fidonet';
        }
        if (!in_array($aka, $akas, true)) {
            $akas[] = $aka;
        }
    }
    if ($akas === []) {
        cm_fido_binkp_fail('Set a primary FTN address in the Anything Goes BBS settings before starting the listener.');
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
        $address = CM_FIDO_FTN_Networks::link_aka((string) $node['address'], $zones);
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
            'packet_password' => strtoupper(trim((string) ($node['packet_password'] ?? ''))),
            'auto_add_echo_areas' => !empty($node['auto_add_echo_areas']),
        ];
    }

    $location_parts = [];
    foreach (['location_city', 'location_state', 'location_country'] as $key) {
        $value = cm_fido_binkp_clean_text((string) ($settings[$key] ?? ''), 100);
        if ($value !== '') {
            $location_parts[] = $value;
        }
    }

    $version = defined('CM_FIDO_VERSION') ? CM_FIDO_VERSION : '0.1.1';
    $port = $options['port'] !== null ? (int) $options['port'] : (int) ($settings['binkp_port'] ?? 24554);
    if ($port < 1 || $port > 65535) {
        cm_fido_binkp_fail('Port must be between 1 and 65535.');
    }
    $receive_directory = cm_fido_binkp_prepare_receive_directory(
        (string) ($settings['receive_directory'] ?? '/var/lib/cm-fido/inbound'),
        $wp_root
    );

    return [
        'bbs_name' => cm_fido_binkp_clean_text((string) ($settings['bbs_name'] ?? ''), 200) ?: 'Anything Goes BBS',
        'sysop_name' => cm_fido_binkp_clean_text((string) ($settings['sysop_name'] ?? ''), 200) ?: 'Sysop',
        'location' => $location_parts ? implode(', ', $location_parts) : 'Unknown',
        'akas' => $akas,
        'isolated_ftn_zones' => $zones,
        'peers' => $peers,
        'receive_directory' => $receive_directory,
        'accept_unauthenticated_netmail' => !empty($settings['accept_unauthenticated_netmail']),
        'ndl' => cm_fido_binkp_clean_text((string) ($settings['ndl_capabilities'] ?? '115200,TCP,BINKP'), 120),
        'phn' => cm_fido_binkp_clean_text((string) ($settings['binkp_phn'] ?? ''), 120),
        'port' => $port,
        'session_files' => CM_FIDO_Settings::validate_binkp_session_files($settings['binkp_session_files'] ?? null)
            ?: CM_FIDO_Settings::DEFAULT_BINKP_SESSION_FILES,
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
function cm_fido_binkp_match_peers(array $remote_akas, array $peers, array $zones = []): array
{
    $matches = [];
    foreach ($remote_akas as $aka) {
        $canonical = CM_FIDO_FTN_Networks::link_aka((string) $aka, $zones);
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
    if (function_exists('wp_strip_all_tags')) {
        $text = wp_strip_all_tags($text);
    } else {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- The standalone CLI worker can report errors before WordPress loads.
        $text = strip_tags($text);
    }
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
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve native protocol streams and private local packet staging.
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
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Preserve native protocol streams and private local packet staging.
        $chunk = @fread($stream, $length - strlen($result));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) {
                cm_fido_binkp_fail('Connection timed out while reading a BinkP session.');
            }
            if (feof($stream)) {
                cm_fido_binkp_fail('Remote system closed the BinkP connection unexpectedly.');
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

/** Read an unsigned little-endian 16-bit integer from a packet string. */
function cm_fido_binkp_u16le(string $bytes, int $offset): int
{
    if ($offset < 0 || strlen($bytes) < $offset + 2) {
        cm_fido_binkp_fail('The packet ended inside a 16-bit field.');
    }
    return (int) unpack('vvalue', substr($bytes, $offset, 2))['value'];
}

/** Read a NUL-padded fixed-width string from a packed message header. */
function cm_fido_binkp_fixed_string(string $bytes, int $offset, int $length): string
{
    $value = substr($bytes, $offset, $length);
    $nul = strpos($value, "\0");
    if ($nul !== false) {
        $value = substr($value, 0, $nul);
    }
    return trim($value);
}

/** Build a canonical 4D address from packet-header components. */
function cm_fido_binkp_packet_address(int $zone, int $net, int $node, int $point): ?string
{
    if ($zone < 1 || $net < 0 || $node < 0 || $point < 0 || $zone > 65535 || $net > 65535 || $node > 65535 || $point > 65535) {
        return null;
    }
    $address = $zone . ':' . $net . '/' . $node;
    if ($point > 0) {
        $address .= '.' . $point;
    }
    return cm_fido_binkp_canonical_address($address);
}

/** Validate plain Type-2/Type-2+ packet framing, addresses, and packet password. */
function cm_fido_binkp_inspect_packet(string $path, array $system, array $remote_akas, array $peer, bool $authenticated, bool $accept_unauthenticated_netmail = false): array
{
    $size = @filesize($path);
    if ($size === false || $size < 60 || $size > CM_FIDO_BINKP_MAX_INBOUND_FILE) {
        return ['status' => 'quarantined_malformed', 'reason' => 'Packet file size is outside the accepted range.'];
    }
    $bytes = @file_get_contents($path);
    if (!is_string($bytes) || strlen($bytes) !== $size) {
        return ['status' => 'quarantined_malformed', 'reason' => 'Could not read the complete staged packet.'];
    }

    try {
        if (cm_fido_binkp_u16le($bytes, 18) !== 2) {
            cm_fido_binkp_fail('Only Type-2/Type-2+ packet headers are accepted.');
        }
        $orig_zone = cm_fido_binkp_u16le($bytes, 46);
        if ($orig_zone === 0) {
            $orig_zone = cm_fido_binkp_u16le($bytes, 34);
        }
        $dest_zone = cm_fido_binkp_u16le($bytes, 48);
        if ($dest_zone === 0) {
            $dest_zone = cm_fido_binkp_u16le($bytes, 36);
        }
        $orig_net = cm_fido_binkp_u16le($bytes, 20);
        $orig_point = cm_fido_binkp_u16le($bytes, 50);
        $capabilities = cm_fido_binkp_u16le($bytes, 44);
        $validation = cm_fido_binkp_u16le($bytes, 40);
        if ($orig_net === 0xffff && $orig_point !== 0 && ($capabilities & 1) !== 0
            && $validation === (($capabilities & 0xff) << 8 | ($capabilities >> 8))) {
            $orig_net = cm_fido_binkp_u16le($bytes, 38);
        }
        $source = cm_fido_binkp_packet_address(
            $orig_zone,
            $orig_net,
            cm_fido_binkp_u16le($bytes, 0),
            $orig_point
        );
        $destination = cm_fido_binkp_packet_address(
            $dest_zone,
            cm_fido_binkp_u16le($bytes, 22),
            cm_fido_binkp_u16le($bytes, 2),
            cm_fido_binkp_u16le($bytes, 52)
        );
        if ($source === null || $destination === null) {
            cm_fido_binkp_fail('Packet source or destination address is invalid.');
        }

        $password = strtoupper(rtrim(substr($bytes, 26, 8), "\0 \t"));
        $expected_packet_password = strtoupper(trim((string) ($peer['packet_password'] ?? '')));
        $packet_password_matches = $expected_packet_password === '' || hash_equals($expected_packet_password, $password);
        $packet_password_missing = $expected_packet_password !== '' && $password === '';
        $zones = $system['isolated_ftn_zones'] ?? [];
        $remote_addresses = [];
        foreach ($remote_akas as $aka) {
            $canonical = CM_FIDO_FTN_Networks::link_aka((string) $aka, $zones);
            if ($canonical !== null) {
                $remote_addresses[] = $canonical;
            }
        }
        $source_matches_peer = in_array($source, $remote_addresses, true);
        $local_addresses = [];
        foreach ($system['akas'] as $aka) {
            $canonical = cm_fido_binkp_canonical_address((string) $aka);
            if ($canonical !== null) {
                $local_addresses[] = $canonical;
            }
        }
        $destination_is_local = in_array($destination, $local_addresses, true);
        $peer_address = cm_fido_binkp_canonical_address((string) ($peer['address'] ?? '')) ?? '';
        $zone = CM_FIDO_FTN_Networks::scope($peer_address, $zones);
        $source_zone = CM_FIDO_FTN_Networks::scope($source, $zones);
        $destination_zone = CM_FIDO_FTN_Networks::scope($destination, $zones);
        $isolated = $zone !== 0 || $source_zone !== 0 || $destination_zone !== 0;
        if ($isolated) {
            // Type-2+ headers carry numeric addresses. Resolve their domains from this authenticated link.
            $local = $zones[$zone] ?? '';
            $source_matches_peer = $authenticated && !empty($peer['enabled']) && $zone === $source_zone
                && in_array($peer_address, $remote_addresses, true)
                && CM_FIDO_FTN_Networks::numeric($source) === CM_FIDO_FTN_Networks::numeric($peer_address);
            $destination_is_local = $local !== '' && $zone === $destination_zone && in_array($local, $local_addresses, true)
                && CM_FIDO_FTN_Networks::numeric($destination) === CM_FIDO_FTN_Networks::numeric($local);
            if ($source_matches_peer && $destination_is_local) {
                $source = $peer_address;
                $destination = $local;
            }
        }

        $position = 58;
        $message_count = 0;
        $echo_count = 0;
        $sysop_candidate_count = 0;
        $terminated = false;
        $length = strlen($bytes);
        while ($position + 2 <= $length) {
            $message_type = cm_fido_binkp_u16le($bytes, $position);
            if ($message_type === 0) {
                $terminated = $position === $length - 2;
                break;
            }
            $packed = CM_FIDO_Packed_Message::read($bytes, $position, 1048576);
            $message_header = $packed['header'];
            $attributes = cm_fido_binkp_u16le($message_header, 10);
            $to = cm_fido_binkp_fixed_string($message_header, 34, 36);
            $body = $packed['body'];
            $has_area = (bool) preg_match('/(?:^|\r)\x01?AREA:[^\r\n]*/i', $body);
            if ($has_area) {
                $echo_count++;
            }
            if (!$authenticated && !$has_area && ($attributes & 0x0001) !== 0 && strcasecmp($to, 'Sysop') === 0) {
                $sysop_candidate_count++;
            }
            $message_count++;
            if ($message_count > CM_FIDO_BINKP_MAX_PACKET_MESSAGES) {
                cm_fido_binkp_fail('Packet contains more than 2,000 messages.');
            }
            $position = $packed['next'];
        }
        if (!$terminated) {
            cm_fido_binkp_fail('Packet terminator is missing or has trailing data.');
        }

        $status = 'validated_pending_toss';
        $reason = '';
        if (!$destination_is_local) {
            $status = 'quarantined_wrong_destination';
            $reason = 'Packet destination is not one of this system’s configured AKAs.';
        } elseif (!$source_matches_peer) {
            $status = 'quarantined_source_mismatch';
            $reason = 'Packet source does not match an AKA announced by the connected peer.';
        } elseif (!$packet_password_matches && !(!$isolated && $accept_unauthenticated_netmail && $packet_password_missing)) {
            $status = 'quarantined_packet_password';
            $reason = 'Packet password does not match the configured remote-node packet password.';
        } elseif (!$authenticated || !$packet_password_matches) {
            $status = 'quarantined_unverified';
            if (!$authenticated && !$packet_password_matches) {
                $reason = 'BinkP session was not authenticated and the configured FTN packet password was missing.';
            } elseif (!$authenticated) {
                $reason = 'BinkP session was not authenticated.';
            } else {
                $reason = 'BinkP session was authenticated, but the configured FTN packet password was missing.';
            }
            $reason .= ' Only eligible private netmail may be imported as unverified.';
        }

        return [
            'status' => $status,
            'reason' => $reason,
            'packet_source' => $source,
            'packet_destination' => $destination,
            'network_zone' => $zone,
            'source_matches_peer' => $source_matches_peer,
            'destination_is_local' => $destination_is_local,
            'packet_password_matches' => $packet_password_matches,
            'message_count' => $message_count,
            'echo_message_count' => $echo_count,
            'unverified_sysop_netmail_candidates' => $sysop_candidate_count,
        ];
    } catch (Throwable $error) {
        return [
            'status' => 'quarantined_malformed',
            'reason' => cm_fido_binkp_clean_text($error->getMessage(), 200),
        ];
    }
}

/** Parse the metadata from an incoming M_FILE offer without using its path. */
function cm_fido_binkp_parse_file_offer(string $argument): array
{
    if (!preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]{0,127})\s+(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})$/D', trim($argument), $matches)) {
        cm_fido_binkp_fail('Remote offered a malformed M_FILE entry.');
    }
    return [
        'name' => $matches[1],
        'size' => (int) $matches[2],
        'mtime' => (int) $matches[3],
        'offset' => (int) $matches[4],
    ];
}

/** Resolve an explicitly enabled file feed from the authenticated configured peer. */
function cm_fido_binkp_file_feed(array $system, array $event, array $peer, bool $authenticated): array
{
    if (!$authenticated || empty($peer['enabled']) || empty($peer['binkp_password']) || empty($peer['address'])
        || !class_exists('CM_FIDO_Files') || !class_exists('CM_FIDO_TIC') || !CM_FIDO_Files::enabled()) {
        return [];
    }
    $matches = [];
    foreach ($event['remote_akas'] as $aka) {
        $address = cm_fido_binkp_canonical_address($aka);
        if (isset($system['peers'][$address])) {
            $matches[$address] = true;
        }
    }
    // A session that claims more than one configured link may still exchange mail.
    if (count($matches) !== 1 || !isset($matches[$peer['address']])) {
        return [];
    }
    $feed = CM_FIDO_Files::tic_feed($peer['address']);
    $downstream = CM_FIDO_Files::downstream($peer['address']);
    $inbound = !empty($feed['enabled']) && (!empty($feed['areas']) || !empty($feed['auto_create']));
    if (!$inbound && !$downstream && empty($feed['filefix_enabled'])) { return []; }
    if (!$inbound) { $feed['areas'] = []; $feed['auto_create'] = false; }
    $feed['inbound'] = $inbound;
    $feed['downstream_active'] = $downstream;
    $address = $peer['address'];
    return $feed + [
        'link' => 'binkp-' . substr(hash('sha256', $address), 0, 24),
        'peer' => $address,
        'from' => [$address],
        'to' => $system['akas'],
        'domain' => substr(strrchr($address, '@'), 1),
    ];
}

function cm_fido_binkp_file_echo_kind(string $name, string $extension, bool $bundle, array $feed): string
{
    if (!$feed || $extension === 'pkt' || ($bundle && $extension !== 'zip')) {
        return '';
    }
    if ($extension === 'tic') {
        return 'tic';
    }
    if ($extension !== 'zip') {
        return 'payload';
    }
    foreach ($feed['zip_prefixes'] as $prefix) {
        if (str_starts_with(strtolower($name), $prefix)) {
            return 'payload';
        }
    }
    return '';
}

function cm_fido_binkp_stage_file_echo($stream, array $offer, string $path, array $feed, string $kind): array
{
    $reply = $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime'];
    $record = [
        'remote_filename' => $offer['name'],
        'size' => $offer['size'],
        'kind' => 'file_echo_' . $kind,
        'remote_mtime' => $offer['mtime'],
    ];
    $receipt_written = false;
    try {
        $receipt = CM_FIDO_TIC::stage($feed, $offer['name'], $path, static function () use ($stream, $reply, &$receipt_written): void {
            $receipt_written = true;
            cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_GOT, $reply);
        });
        return $record + [
            'status' => 'staged_file_echo',
            'receipt_id' => $receipt['id'],
            'file_echo_status' => $receipt['status'],
            'duplicate_offer' => $receipt['duplicate_offer'],
            'processing_error' => $receipt['processing_error'] ?? '',
        ];
    } catch (Throwable $error) {
        if ($receipt_written) {
            throw $error;
        }
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_SKIP, $reply);
        return $record + ['status' => 'skipped', 'reason' => 'Private file echo staging unavailable or full.'];
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Discard the private BinkP staging file after it is persisted or rejected.
        @unlink($path);
    }
}

/** Stage a complete transfer before acknowledging receipt and processing its contents. */
function cm_fido_binkp_receive_file($stream, array $offer, bool $bundle, array $system, array &$event, array $peer, bool $authenticated, int &$session_bytes, int &$expanded_bytes, array $feed = [], string $file_echo_kind = ''): array
{
    $receive_directory = $system['receive_directory'];
    $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $temporary_path = $receive_directory . DIRECTORY_SEPARATOR . '.cm-fido-' . $id . '.part';
    $final_name = 'inbound-' . $id . ($bundle ? '.bundle' : '.pkt');
    $final_path = $receive_directory . DIRECTORY_SEPARATOR . $final_name;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve native protocol streams and private local packet staging.
    $handle = @fopen($temporary_path, 'x+b');
    if ($handle === false) {
        cm_fido_binkp_fail('Could not create an inbound staging file.');
    }
    flock($handle, LOCK_EX);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve native protocol streams and private local packet staging.
    @chmod($temporary_path, $file_echo_kind === '' ? 0640 : 0600);
    $received = 0;
    try {
        while ($received < $offer['size']) {
            $frame = cm_fido_binkp_read_frame($stream);
            if ($frame['type'] === 'command') {
                if ($frame['id'] === CM_FIDO_BINKP_NUL) {
                    cm_fido_binkp_record_nul($event, $frame['argument']);
                    continue;
                }
                if ($frame['id'] === CM_FIDO_BINKP_ERR || $frame['id'] === CM_FIDO_BINKP_BSY) {
                    cm_fido_binkp_fail('Remote aborted the packet transfer.');
                }
                cm_fido_binkp_fail('Remote sent a command before the offered packet was complete.');
            }
            $chunk = $frame['argument'];
            if ($chunk === '' || $received + strlen($chunk) > $offer['size']) {
                cm_fido_binkp_fail('Packet data exceeded the announced file size.');
            }
            $offset = 0;
            while ($offset < strlen($chunk)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve native protocol streams and private local packet staging.
                $written = @fwrite($handle, substr($chunk, $offset));
                if ($written === false || $written === 0) {
                    cm_fido_binkp_fail('Could not write received packet data to disk.');
                }
                $offset += $written;
            }
            $received += strlen($chunk);
        }
        if (!fflush($handle)) {
            cm_fido_binkp_fail('Could not flush the completed packet to disk.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
        fclose($handle);
        $handle = null;
        if ($file_echo_kind !== '') {
            $session_bytes += $received;
            return cm_fido_binkp_stage_file_echo($stream, $offer, $temporary_path, $feed, $file_echo_kind);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Preserve native protocol streams and private local packet staging.
        if (!@rename($temporary_path, $final_path)) {
            cm_fido_binkp_fail('Could not finalize the staged packet file.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve native protocol streams and private local packet staging.
        @chmod($final_path, 0640);
        $session_bytes += $received;

        // M_GOT acknowledges completed receipt, not successful tossing. Send
        // it as soon as the full packet is safely staged so database imports
        // cannot hold the peer's BinkP transfer open or trigger a retry.
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_GOT, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime']);

        if ($bundle) {
            return cm_fido_binkp_process_bundle($final_path, $offer, $system, $event, $peer, $expanded_bytes);
        }
        return cm_fido_binkp_process_staged_packet($final_path, $offer, $system, $event, $peer, $authenticated);
    } catch (Throwable $error) {
        if (is_resource($handle)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
            fclose($handle);
        }
        if (is_file($temporary_path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve native protocol streams and private local packet staging.
            @unlink($temporary_path);
        }
        throw $error;
    }
}

/** Use the same validation and tossing rules for standalone and bundled packets. */
function cm_fido_binkp_process_staged_packet(string $final_path, array $offer, array $system, array $event, array $peer, bool $authenticated): array
{
    $final_name = basename($final_path);
    $accept_unauthenticated_netmail = !empty($system['accept_unauthenticated_netmail']);
    $inspection = cm_fido_binkp_inspect_packet($final_path, $system, $event['remote_akas'], $peer, $authenticated, $accept_unauthenticated_netmail);
    // FileFix requires the exact authenticated configured peer, not a routed origin.
    $fix_feed = cm_fido_binkp_file_feed($system, $event, $peer, $authenticated);
    if ($fix_feed && !empty($fix_feed['filefix_enabled'])) {
        $inspection['filefix_peer'] = $fix_feed['peer'];
    }
    $echomail_received_by_area = [];
    if (class_exists('CM_FIDO_EchoMail') && method_exists('CM_FIDO_EchoMail', 'count_packet_areas')) {
        $echomail_received_by_area = CM_FIDO_EchoMail::count_packet_areas($final_path);
    }
    $netmail_import = ['status' => 'not_eligible', 'imported' => 0];
    if (class_exists('CM_FIDO_Messages') && in_array($inspection['status'] ?? '', ['validated_pending_toss', 'quarantined_unverified'], true)) {
        try {
            $netmail_import = CM_FIDO_Messages::import_packet($final_path, $inspection, $authenticated, $accept_unauthenticated_netmail);
        } catch (Throwable $error) {
            $netmail_import = ['status' => 'error', 'imported' => 0, 'reason' => cm_fido_binkp_clean_text($error->getMessage(), 200)];
        }
    }
    $echomail_import = ['status' => 'not_eligible', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'area_counts' => []];
    if (class_exists('CM_FIDO_EchoMail') && ($inspection['status'] ?? '') === 'validated_pending_toss') {
        try {
            $auto_add_uplink = !empty($peer['enabled']) && !empty($peer['auto_add_echo_areas'])
                ? (string) $peer['address'] : '';
            $echomail_import = CM_FIDO_EchoMail::import_packet($final_path, $inspection, $authenticated, $auto_add_uplink);
        } catch (Throwable $error) {
            $echomail_import = ['status' => 'error', 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'area_counts' => [], 'reason' => cm_fido_binkp_clean_text($error->getMessage(), 200)];
        }
    }
    $packet_sha256 = hash_file('sha256', $final_path);
    $processing_complete = cm_fido_binkp_packet_processing_complete($inspection, $netmail_import, $echomail_import) && is_string($packet_sha256);
    $packet_cleanup = cm_fido_binkp_delete_processed_packet($final_path, $processing_complete);
    $record = array_merge([
        'remote_filename' => $offer['name'],
        'stored_filename' => $final_name,
        'size' => $offer['size'],
        'sha256' => $packet_sha256,
        'remote_mtime' => $offer['mtime'],
        'authenticated_session' => $authenticated,
    ], $inspection, [
        'netmail_import' => $netmail_import,
        'echomail_import' => $echomail_import,
        'echomail_received_by_area' => $echomail_received_by_area,
        'processing_status' => $processing_complete ? 'complete' : 'incomplete',
        'packet_deleted' => $packet_cleanup['deleted'],
        'packet_delete_reason' => $packet_cleanup['reason'],
    ]);
    return $record;
}

/** Extract a single bounded packet under a generated name and verify its CRC. */
function cm_fido_binkp_extract_bundle_packet(ZipArchive $zip, array $entry, string $directory): string
{
    $source = $zip->getStream($entry['name']);
    if ($source === false) {
        cm_fido_binkp_fail('Could not open a packet inside the ZIP bundle.');
    }
    $path = $directory . DIRECTORY_SEPARATOR . 'inbound-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
    $temporary = $path . '.part';
    $target = null;
    try {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve native protocol streams and private local packet staging.
        $target = @fopen($temporary, 'x+b');
        if ($target === false) {
            cm_fido_binkp_fail('Could not create a staging file for a bundled packet.');
        }
        flock($target, LOCK_EX);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve native protocol streams and private local packet staging.
        @chmod($temporary, 0640);
        $size = (int) $entry['size'];
        if (@stream_copy_to_stream($source, $target, $size + 1) !== $size || !fflush($target)) {
            cm_fido_binkp_fail('Bundled packet size does not match its ZIP entry.');
        }
        if (hash_file('crc32b', $temporary) !== sprintf('%08x', $entry['crc'] & 0xffffffff)) {
            cm_fido_binkp_fail('Bundled packet failed its ZIP CRC check.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Preserve native protocol streams and private local packet staging.
        if (!@rename($temporary, $path . '.pkt')) {
            cm_fido_binkp_fail('Could not finalize a staged bundled packet.');
        }
        return $path . '.pkt';
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
        fclose($source);
        if (is_resource($target)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
            fclose($target);
        }
        if (is_file($temporary)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve native protocol streams and private local packet staging.
            @unlink($temporary);
        }
    }
}

/** Keep the original bundle whenever a member cannot be extracted or fully processed. */
function cm_fido_binkp_process_bundle(string $path, array $offer, array $system, array $event, array $peer, int &$expanded_bytes): array
{
    $record = [
        'remote_filename' => $offer['name'],
        'stored_filename' => basename($path),
        'size' => $offer['size'],
        'sha256' => hash_file('sha256', $path),
        'remote_mtime' => $offer['mtime'],
        'authenticated_session' => true,
        'status' => 'staged_bundle',
        'processing_status' => 'incomplete',
        'bundle_deleted' => false,
        'bundle_packets' => [],
    ];
    $zip = new ZipArchive();
    if (@$zip->open($path, ZipArchive::CHECKCONS) !== true) {
        $record['reason'] = 'Could not open the bundle as a supported ZIP archive.';
        return $record;
    }
    try {
        if ($zip->numFiles < 1 || $zip->numFiles > CM_FIDO_BINKP_MAX_BUNDLE_PACKETS) {
            cm_fido_binkp_fail('ZIP bundle has an invalid packet count.');
        }
        $entries = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,123}\\.pkt$/iD', $entry['name'])) {
                cm_fido_binkp_fail('ZIP bundle contains an entry other than a top-level packet.');
            }
            $key = strtolower($entry['name']);
            if (isset($entries[$key]) || $entry['size'] < 60 || $entry['size'] > CM_FIDO_BINKP_MAX_INBOUND_FILE) {
                cm_fido_binkp_fail('ZIP bundle contains a duplicate name or an out-of-range packet size.');
            }
            $entries[$key] = $entry;
            $total += $entry['size'];
        }
        if ($expanded_bytes + $total > CM_FIDO_BINKP_MAX_SESSION_EXPANDED_BYTES) {
            cm_fido_binkp_fail('ZIP bundles exceeded the session expansion limit.');
        }
        $expanded_bytes += $total;

        $complete = is_string($record['sha256']);
        foreach ($entries as $entry) {
            try {
                $packet_path = cm_fido_binkp_extract_bundle_packet($zip, $entry, dirname($path));
                $packet = cm_fido_binkp_process_staged_packet($packet_path, [
                    'name' => $entry['name'],
                    'size' => $entry['size'],
                    'mtime' => $offer['mtime'],
                ], $system, $event, $peer, true);
                $record['bundle_packets'][] = $packet;
                $complete = $complete && $packet['processing_status'] === 'complete';
            } catch (Throwable $error) {
                $record['bundle_packets'][] = [
                    'remote_filename' => $entry['name'],
                    'processing_status' => 'incomplete',
                    'reason' => 'Could not extract or process this bundled packet.',
                ];
                $complete = false;
            }
        }
        $record['processing_status'] = $complete ? 'complete' : 'incomplete';
    } catch (Throwable $error) {
        $record['reason'] = cm_fido_binkp_clean_text($error->getMessage(), 200);
    } finally {
        $zip->close();
    }
    $cleanup = cm_fido_binkp_delete_processed_packet($path, $record['processing_status'] === 'complete');
    $record['bundle_deleted'] = $cleanup['deleted'];
    $record['bundle_delete_reason'] = $cleanup['reason'];
    return $record;
}

/** Send data frames without exceeding the BinkP frame limit. */
function cm_fido_binkp_send_data_bytes($stream, string $bytes): void
{
    $offset = 0;
    $length = strlen($bytes);
    while ($offset < $length) {
        $chunk = substr($bytes, $offset, CM_FIDO_BINKP_MAX_FRAME);
        cm_fido_binkp_write_all($stream, pack('n', strlen($chunk)) . $chunk);
        $offset += strlen($chunk);
    }
}

/** Atomically claim queued netmail addressed to this BinkP peer and build packets. */
function cm_fido_binkp_claim_outbound_packets(array $remote_akas, array $system, array $peer, bool $authenticated): array
{
    global $wpdb;
    if (!class_exists('CM_FIDO_BinkP_Client') || !class_exists('CM_FIDO_Messages')) {
        return [];
    }
    $zones = $system['isolated_ftn_zones'] ?? [];
    $canonical_akas = [];
    foreach ($remote_akas as $aka) {
        $canonical = CM_FIDO_FTN_Networks::link_aka((string) $aka, $zones);
        if ($canonical !== null) {
            $canonical_akas[$canonical] = true;
        }
    }
    if ($canonical_akas === []) {
        return [];
    }

    $table = $wpdb->prefix . 'cm_fido_outbox';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE status IN ('queued','awaiting_zmh') ORDER BY id ASC LIMIT 500", $table
    ));
    if (!$rows) {
        return [];
    }
    $groups = [];
    $peer_address = cm_fido_binkp_canonical_address((string) ($peer['address'] ?? '')) ?? '';
    $session_zone = CM_FIDO_FTN_Networks::scope($peer_address, $zones);
    foreach ($rows as $row) {
        $recipient = cm_fido_binkp_canonical_address((string) ($row->recipient_address ?? ''));
        $next_hop = cm_fido_binkp_canonical_address((string) (($row->next_hop_address ?? '') ?: ($row->remote_address ?? '')));
        // An unauthenticated caller may retrieve only mail whose final FTN
        // destination is one of its explicitly announced node numbers/AKAs.
        // Authenticated configured peers may also act as a configured next hop.
        $transport = $authenticated && $next_hop !== null && isset($canonical_akas[$next_hop])
            ? $next_hop
            : (!$authenticated && $recipient !== null && isset($canonical_akas[$recipient]) ? $recipient : null);
        if ($transport === null || ((string) ($row->route_id ?? '') === 'filefix-direct' && (!$authenticated || $recipient !== $transport || CM_FIDO_Files::feed_key($peer['address'] ?? '') !== CM_FIDO_Files::feed_key($transport)))) {
            continue;
        }
        if (CM_FIDO_FTN_Networks::scope($transport, $zones) !== $session_zone
            || ($session_zone !== 0 && (!$authenticated || $transport !== $peer_address
                || !isset($canonical_akas[$peer_address])))
            || !CM_FIDO_FTN_Networks::allows_delivery($recipient ?? $transport, $transport,
                (string) ($row->message_address ?? ''), (string) ($row->origin_aka ?? ''), $zones)) {
            continue;
        }
        $groups[$transport][] = $row;
    }

    if (!$groups) return [];
    // Long-running listeners may predate a packaging or timed debug change.
    // Read only the delivery choices here. Session credentials stay fixed.
    $delivery = [];
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass stale listener option cache.
    $raw_nodes = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
        $wpdb->options, CM_FIDO_Settings::NODES_OPTION_NAME));
    if ($wpdb->last_error !== '') return [];
    foreach ((array) maybe_unserialize($raw_nodes) as $node) {
        if (!is_array($node) || empty($node['enabled'])) continue;
        $link = CM_FIDO_FTN_Networks::link_aka((string) ($node['address'] ?? ''), $zones);
        if ($link !== null) $delivery[$link] = CM_FIDO_BinkP_Client::delivery_options($node);
    }
    $packets = [];
    $local_aka = (string) ($system['akas'][0] ?? '');
    if ($local_aka === '') {
        return [];
    }
    $packet_system = [
        'primary_aka' => $local_aka,
        'bbs_name' => (string) ($system['bbs_name'] ?? 'Anything Goes BBS'),
        'sysop_name' => (string) ($system['sysop_name'] ?? 'Sysop'),
        'timezone' => (string) ($system['timezone'] ?? 'UTC'),
    ];
    if ($session_zone !== 0) {
        $packet_origin = $zones[$session_zone];
        $announced = array_map('cm_fido_binkp_canonical_address', $system['akas']);
        if (!in_array($packet_origin, $announced, true)) {
            return [];
        }
        $packet_system['packet_origin_aka'] = $packet_origin;
    }
    foreach ($groups as $transport => $group_rows) {
        if (count($packets) >= $system['session_files']) {
            break;
        }
        $messages = [];
        $sendable_rows = [];
        foreach ($group_rows as $row) {
            if (!CM_FIDO_Messages::mailbox_owner((int) $row->sender_user_id, (int) ($row->sender_packet_id ?? 0))) {
                continue;
            }
            $recipient = cm_fido_binkp_canonical_address((string) $row->recipient_address);
            $subject = CM_FIDO_Messages::outgoing_wire_subject(
                (string) $row->subject,
                (string) $row->recipient_address,
                $authenticated && $recipient === $transport
            );
            if ($subject === null) {
                continue;
            }
            $sendable_rows[] = $row;
            $messages[] = [
                'recipient_address' => (string) $row->recipient_address,
                'message_address' => (string) ($row->message_address ?? ''),
                'to_name' => (string) $row->to_name,
                'from_name' => (string) $row->from_name,
                'subject' => $subject,
                'body' => (string) $row->body,
                'msgid' => (string) $row->msgid,
                'reply_msgid' => (string) ($row->reply_msgid ?? ''),
                'crash_direct' => (string) ($row->delivery_mode ?? 'normal') === 'crash_direct',
            ];
            if (count($sendable_rows) === 100) {
                break;
            }
        }
        if ($sendable_rows === []) {
            continue;
        }
        $group_rows = $sendable_rows;
        try {
            $packet = CM_FIDO_BinkP_Client::build_packet([
                'address' => $transport,
                'packet_password' => (string) ($peer['packet_password'] ?? ''),
            ], $packet_system, $messages);
            $options = $delivery[$transport] ?? [];
            $offer = CM_FIDO_BinkP_Client::outbound_offer($options, $packet);
        } catch (Throwable $error) {
            continue;
        }
        $claimed = [];
        foreach ($group_rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='sending',attempts=attempts+1,updated_at=%s WHERE id=%d AND status IN ('queued','awaiting_zmh')",
                $table, current_time('mysql', true),
                (int) $row->id
            ));
            if ($updated === 1) {
                $claimed[] = (int) $row->id;
            }
        }
        if (count($claimed) !== count($group_rows)) {
            foreach ($claimed as $claimed_id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
                $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET status='queued',updated_at=%s WHERE id=%d AND status='sending'",
                    $table, current_time('mysql', true),
                    $claimed_id
                ));
            }
            continue;
        }
        $recipient_addresses = [];
        foreach ($group_rows as $row) {
            $recipient_address = cm_fido_binkp_canonical_address((string) ($row->recipient_address ?? ''));
            if ($recipient_address !== null) {
                $recipient_addresses[$recipient_address] = true;
            }
        }
        $recipient_addresses = array_keys($recipient_addresses);
        sort($recipient_addresses);
        $packets[] = $offer + [
            'delivery' => $options,
            'address' => $transport,
            'message_count' => count($claimed),
            'recipient_addresses' => $recipient_addresses,
            'row_ids' => $claimed,
            'sha256' => hash('sha256', $offer['bytes']),
            'acknowledged' => false,
            'status' => 'sending',
            'resume_requests' => 0,
        ];
    }
    return $packets;
}

/** Persist the outcome for rows represented by one offered packet. */
function cm_fido_binkp_finish_outbound_packet(array $packet, string $status, string $error = ''): void
{
    global $wpdb;
    $table = $wpdb->prefix . 'cm_fido_outbox';
    foreach ($packet['row_ids'] as $id) {
        $values = [
            'status' => $status,
            'last_error' => $error,
            'updated_at' => current_time('mysql', true),
        ];
        $formats = ['%s', '%s', '%s'];
        if ($status === 'sent') {
            $values['packet_filename'] = (string) $packet['filename'];
            $values['packet_sha256'] = (string) $packet['sha256'];
            $values['packet_bytes'] = strlen((string) $packet['bytes']);
            $values['sent_at'] = current_time('mysql', true);
            $formats = ['%s', '%s', '%s', '%s', '%s', '%s'];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $wpdb->update($table, $values, ['id' => (int) $id, 'status' => 'sending'], $formats, ['%d', '%s']);
    }
}

/** Offer packets, receive any peer offers, and complete both sides of a BinkP batch. */
function cm_fido_binkp_receive_files($stream, array &$event, array $system, array $options, array $peer, bool $authenticated): array
{
    $event['received_files'] = [];
    $files = &$event['received_files'];
    $session_bytes = 0;
    $expanded_bytes = 0;
    $skipped_bytes = 0;
    $skipped_remaining = 0;
    $event['file_exchange'] = true;
    $feed = cm_fido_binkp_file_feed($system, $event, $peer, $authenticated);
    $outbound = cm_fido_binkp_claim_outbound_packets($event['remote_akas'], $system, $peer, $authenticated);
    $outbound_by_name = [];
    $traces = [];
    $remote_eob = false;
    try {
    if ($feed && class_exists('CM_FIDO_File_Hatch')) {
        CM_FIDO_Files::flush_forwarding();
        $hatches = CM_FIDO_File_Hatch::claim(
            CM_FIDO_Files::feed_key($peer['address']),
            $feed['areas'],
            max(0, $system['session_files'] - count($outbound)),
            $feed['downstream_active'] ?? []
        );
        $outbound = array_merge($outbound, $hatches);
    }
    foreach ($outbound as $index => $packet) {
        if (!isset($packet['hatch_id'])) {
            // The listener may have started before debug was switched on or off.
            if (!isset($debug_system)) {
                $debug_system = $system;
                try {
                    global $wpdb;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Refresh the option from the database in the long-running worker.
                    $option = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name=%s",
                        $wpdb->options, CM_FIDO_Settings::OPTION_NAME));
                    $current = maybe_unserialize($option);
                    $debug_system['binkp_debug_until'] = (int) ($current['binkp_debug_until'] ?? 0);
                } catch (Throwable $ignored) {
                    $debug_system['binkp_debug_until'] = 0;
                }
            }
            $traces[$index] = CM_FIDO_BinkP_Client::debug_outbound($debug_system, $packet['delivery'],
                $packet['address'], $packet);
        }
        $size = strlen((string) $packet['bytes']);
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_FILE, $packet['filename'] . ' ' . $size . ' ' . $packet['mtime'] . ' 0');
        cm_fido_binkp_send_data_bytes($stream, (string) $packet['bytes']);
        $outbound_by_name[$packet['filename']] = $index;
    }
    $event['sent_files'] = [];
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_EOB);

    while (true) {
        if ($remote_eob && !array_filter($outbound, static fn(array $file): bool => empty($file['acknowledged']))) {
            return $files;
        }
        $frame = cm_fido_binkp_read_frame($stream);
        if ($frame['type'] !== 'command') {
            $length = strlen($frame['argument']);
            if ($length === 0 || $length > $skipped_remaining || $skipped_bytes + $length > CM_FIDO_BINKP_MAX_SESSION_BYTES) {
                cm_fido_binkp_fail('Unexpected data frame outside an active M_FILE transfer.');
            }
            $skipped_remaining -= $length;
            $skipped_bytes += $length;
            continue;
        }
        $id = $frame['id'];
        $argument = $frame['argument'];
        if ($id === CM_FIDO_BINKP_NUL) {
            cm_fido_binkp_record_nul($event, $argument);
            continue;
        }
        if ($id === CM_FIDO_BINKP_FILE) {
            $skipped_remaining = 0;
            $offer = cm_fido_binkp_parse_file_offer($argument);
            $extension = strtolower(pathinfo($offer['name'], PATHINFO_EXTENSION));
            $bundle = $extension === 'zip' || preg_match('/^(?:mo|tu|we|th|fr|sa|su)[a-z0-9]$/D', $extension) === 1;
            $file_echo_kind = cm_fido_binkp_file_echo_kind($offer['name'], $extension, $bundle, !empty($feed['inbound']) ? $feed : []);
            $reason = '';
            if ($file_echo_kind !== '' && ($offer['size'] < 1 || $offer['size'] > ($file_echo_kind === 'tic' ? 65536 : CM_FIDO_BINKP_MAX_INBOUND_FILE))) {
                $reason = 'File echo object is empty or over its receive limit.';
            } elseif ($file_echo_kind === '' && $bundle && (!$authenticated || !class_exists('ZipArchive'))) {
                $reason = 'ZIP bundles require an authenticated session and the PHP zip extension.';
            } elseif ($file_echo_kind === '' && !$bundle && $extension !== 'pkt') {
                $reason = 'Only .pkt files and ZIP echomail bundles are accepted.';
            } elseif ($offer['offset'] !== 0) {
                $reason = 'Resumed or partial packet transfers are not supported.';
            } elseif ($file_echo_kind === '' && ($offer['size'] < 60 || $offer['size'] > CM_FIDO_BINKP_MAX_INBOUND_FILE)) {
                $reason = 'Packet file is empty, too short, or over the 10 MiB per-file limit.';
            } elseif (count($files) >= $system['session_files']) {
                $reason = sprintf('The %d-file per-session limit has been reached.', $system['session_files']);
            } elseif ($session_bytes + $offer['size'] > CM_FIDO_BINKP_MAX_SESSION_BYTES) {
                $reason = 'The 25 MiB per-session receive limit has been reached.';
            }
            if ($reason !== '') {
                // The sender may already have put file data on the wire before seeing M_SKIP.
                $skipped_remaining = max(0, $offer['size'] - $offer['offset']);
                cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_SKIP, $offer['name'] . ' ' . $offer['size'] . ' ' . $offer['mtime']);
                $files[] = [
                    'remote_filename' => $offer['name'],
                    'size' => $offer['size'],
                    'status' => 'skipped',
                    'reason' => $reason,
                ] + ($file_echo_kind !== '' ? ['kind' => 'file_echo_' . $file_echo_kind] : []);
                continue;
            }
            $files[] = cm_fido_binkp_receive_file(
                $stream,
                $offer,
                $bundle,
                $system,
                $event,
                $peer,
                $authenticated,
                $session_bytes,
                $expanded_bytes,
                $feed,
                $file_echo_kind
            );
            continue;
        }
        if ($id === CM_FIDO_BINKP_EOB) {
            foreach ($traces as $trace) CM_FIDO_BinkP_Client::debug_event($trace, 'M_EOB');
            $skipped_remaining = 0;
            $remote_eob = true;
            continue;
        }
        if ($id === CM_FIDO_BINKP_GOT || $id === CM_FIDO_BINKP_GET || $id === CM_FIDO_BINKP_SKIP) {
            if (!preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]{0,127})\s+(\d{1,12})\s+(\d{1,12})(?:\s+(\d{1,12}))?$/D', trim($argument), $reply) || !isset($outbound_by_name[$reply[1]])) {
                cm_fido_binkp_fail('Remote replied to an unknown outbound packet offer.');
            }
            $packet_index = $outbound_by_name[$reply[1]];
            $packet = &$outbound[$packet_index];
            $packet_size = strlen((string) $packet['bytes']);
            if ((int) $reply[2] !== $packet_size || (int) $reply[3] !== (int) $packet['mtime']) {
                cm_fido_binkp_fail('Remote packet reply did not match the offered file metadata.');
            }
            if (!empty($packet['acknowledged'])) {
                unset($packet);
                continue;
            }
            if ($id === CM_FIDO_BINKP_GOT) {
                if (isset($packet['hatch_id'])) {
                    CM_FIDO_File_Hatch::acknowledge($packet);
                } else {
                    CM_FIDO_BinkP_Client::debug_event($traces[$packet_index] ?? null, 'M_GOT',
                        ['filename'=>$packet['filename'], 'bytes'=>$packet_size, 'mtime'=>$packet['mtime']]);
                    cm_fido_binkp_finish_outbound_packet($packet, 'sent');
                }
                $packet['acknowledged'] = true;
                $packet['status'] = 'sent';
            } elseif ($id === CM_FIDO_BINKP_SKIP) {
                $packet['acknowledged'] = true;
                if (isset($packet['hatch_id'])) {
                    $packet['status'] = 'deferred';
                } else {
                    $packet['status'] = 'failed';
                    cm_fido_binkp_finish_outbound_packet($packet, 'failed', 'Remote skipped this queued packet.');
                }
            } else {
                $offset = isset($reply[4]) ? (int) $reply[4] : 0;
                // Offset zero is the file already sent in this offer.
                if ($offset === 0) {
                    unset($packet);
                    continue;
                }
                if ($offset > $packet_size || ++$packet['resume_requests'] > 3) {
                    cm_fido_binkp_fail('Remote requested an invalid or repeated packet resume.');
                }
                cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_FILE, $packet['filename'] . ' ' . $packet_size . ' ' . $packet['mtime'] . ' ' . $offset);
                cm_fido_binkp_send_data_bytes($stream, substr((string) $packet['bytes'], $offset));
                cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_EOB);
            }
            unset($packet);
            continue;
        }
        if ($id === CM_FIDO_BINKP_ERR || $id === CM_FIDO_BINKP_BSY) {
            cm_fido_binkp_fail('Remote ended the file-transfer batch with a status frame.');
        }
        cm_fido_binkp_fail('Unexpected command during the inbound file-transfer batch.');
    }
    } catch (Throwable $error) {
        foreach ($outbound as $index => $packet) {
            if (empty($packet['acknowledged'])) {
                $outbound[$index]['status'] = isset($packet['hatch_id']) ? 'deferred' : 'failed';
                if (!isset($packet['hatch_id'])) {
                    cm_fido_binkp_finish_outbound_packet($packet, 'failed', 'BinkP delivery ended before M_GOT: ' . cm_fido_binkp_clean_text($error->getMessage(), 180));
                }
            }
        }
        throw $error;
    } finally {
        $event['sent_files'] = [];
        $claimed_hatch = null;
        $hatch_error = '';
        foreach ($outbound as $packet) {
            $entry = [
                'remote_filename' => $packet['filename'],
                'size' => strlen((string) $packet['bytes']),
                'status' => (string) $packet['status'],
                'peer_address' => (string) ($packet['address'] ?? ''),
                'message_count' => (int) ($packet['message_count'] ?? 0),
                'recipient_addresses' => (array) ($packet['recipient_addresses'] ?? []),
            ];
            if (isset($packet['hatch_id'])) {
                $claimed_hatch = $packet;
                $entry['kind'] = $packet['kind'];
                $entry['hatch_id'] = $packet['hatch_id'];
                if ($packet['status'] !== 'sent') {
                    $hatch_error = 'BinkP deferred an unacknowledged file echo object.';
                }
            }
            $event['sent_files'][] = $entry;
        }
        if ($claimed_hatch !== null) {
            CM_FIDO_File_Hatch::release($claimed_hatch['hatch_id'], $claimed_hatch['claim'], $hatch_error);
        }
    }
}

/** Send the initiating system's greeting without asking the peer to authenticate to us. */
function cm_fido_binkp_send_poll_greeting($stream, array $system): void
{
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'SYS ' . $system['bbs_name']);
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'ZYZ ' . $system['sysop_name']);
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'LOC ' . $system['location']);
    if ($system['ndl'] !== '') {
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'NDL ' . $system['ndl']);
    }
    if ($system['phn'] !== '') {
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'PHN ' . $system['phn']);
    }
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'VER Anything Goes BBS/' . $system['version'] . ' binkp/1.0');
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'TIME ' . gmdate('D, d M Y H:i:s') . ' +0000');
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_ADR, implode(' ', $system['akas']));
}

/** Poll one exact active nodelist node using its advertised IPv4 BinkP endpoint. */
function cm_fido_binkp_poll_nodelist_node(string $address, bool $scheduled = false): array
{
    if (!class_exists('CM_FIDO_Nodelist') || !class_exists('CM_FIDO_BinkP_Client')) {
        cm_fido_binkp_fail('The Anything Goes BBS plugin classes are not loaded.');
    }
    $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
    $zones = CM_FIDO_FTN_Networks::configured($settings);
    $canonical = CM_FIDO_FTN_Networks::link_aka($address, $zones);
    if ($canonical === null) {
        cm_fido_binkp_fail('Enter a valid FTN node address in Zone:Net/Node format.');
    }
    $zone = CM_FIDO_FTN_Networks::scope($canonical, $zones);
    if ($zone !== 0 && $canonical !== CM_FIDO_FTN_Networks::link_aka(CM_FIDO_FTN_Networks::numeric($canonical), $zones)) {
        cm_fido_binkp_fail('The requested peer domain differs from the local AKA domain for this isolated zone.');
    }
    CM_FIDO_BinkP_Client::assert_contact_allowed($canonical);
    $entry = CM_FIDO_Nodelist::find_by_address($canonical);
    if (!$scheduled && (!is_array($entry)
        || !in_array((string) ($entry['entry_type'] ?? ''), ['node', 'hub', 'host', 'zone', 'region'], true)
        || strtolower((string) ($entry['status'] ?? '')) !== '')) {
        cm_fido_binkp_fail('That exact node is not active in the current nodelist.');
    }
    $details = CM_FIDO_Nodelist::connection_details((array) $entry);
    if (!$scheduled && (empty($details['binkp']) || trim((string) ($details['host'] ?? '')) === '')) {
        cm_fido_binkp_fail('The active nodelist entry does not advertise both IBN and INA.');
    }
    $options = [
        'wp_path' => defined('ABSPATH') ? ABSPATH : null,
        'server_name' => '',
        'listen' => '127.0.0.1',
        'port' => null,
        'timeout' => 20,
        'log' => '/var/lib/cm-fido/handshakes.jsonl',
        'syslog' => false,
        'once' => true,
        'help' => false,
    ];
    $system = cm_fido_binkp_load_system($options);
    if ($zone !== 0) {
        $system['akas'] = [CM_FIDO_FTN_Networks::configured($settings, '')[$zone]];
    }
    $options['timeout'] = 20;
    $peer = $system['peers'][$canonical] ?? [
        'address' => $canonical,
        'enabled' => true,
        'binkp_password' => '',
        'packet_password' => '',
    ];
    if (isset($system['peers'][$canonical]) && empty($peer['enabled'])) {
        cm_fido_binkp_fail('This node is disabled in the saved peer settings.');
    }
    $peer['address'] = $canonical;
    if ($scheduled) {
        if (!isset($system['peers'][$canonical])) {
            cm_fido_binkp_fail('Scheduled polling requires an enabled saved peer.');
        }
        foreach ((array) get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []) as $configured) {
            if (is_array($configured) && CM_FIDO_FTN_Networks::link_aka((string) ($configured['address'] ?? ''), $zones) === $canonical) {
                $details = CM_FIDO_BinkP_Client::resolve_endpoint($configured, $canonical);
                break;
            }
        }
        if (empty($details['host'])) {
            cm_fido_binkp_fail('The configured node has no usable BinkP endpoint.');
        }
    }
    $endpoint_host = trim((string) $details['host']);
    $poll_event_id = bin2hex(random_bytes(8));
    $poll_endpoint = $endpoint_host . ':' . (int) ($details['port'] ?? 24554);
    CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_attempt', [
        'event_id' => $poll_event_id,
        'peer_address' => $canonical,
        'endpoint' => $poll_endpoint,
        'result' => 'connecting',
    ]);
    if (filter_var($endpoint_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_failed', [
            'event_id' => $poll_event_id,
            'peer_address' => $canonical,
            'endpoint' => $poll_endpoint,
            'result' => 'failed',
            'stage' => 'endpoint_resolution',
        ], defined('LOG_WARNING') ? LOG_WARNING : 4);
        cm_fido_binkp_fail('The nodelist endpoint is IPv6; outbound BinkP is IPv4-only.');
    }
    $ipv4_addresses = filter_var($endpoint_host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ? [$endpoint_host]
        : (gethostbynamel($endpoint_host) ?: []);
    $ipv4_addresses = array_values(array_unique(array_filter($ipv4_addresses, static function ($ip): bool {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    })));
    if ($ipv4_addresses === []) {
        CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_failed', [
            'event_id' => $poll_event_id,
            'peer_address' => $canonical,
            'endpoint' => $poll_endpoint,
            'result' => 'failed',
            'stage' => 'endpoint_resolution',
        ], defined('LOG_WARNING') ? LOG_WARNING : 4);
        cm_fido_binkp_fail('The nodelist INA hostname has no IPv4 A record.');
    }

    $stream = false;
    $connected_ip = '';
    $connect_errors = [];
    foreach ($ipv4_addresses as $ip) {
        $errno = 0;
        $errstr = '';
        CM_FIDO_BinkP_Client::assert_contact_allowed($canonical);
        $candidate = @stream_socket_client('tcp://' . $ip . ':' . (int) $details['port'], $errno, $errstr, 20, STREAM_CLIENT_CONNECT);
        if ($candidate !== false) {
            $stream = $candidate;
            $connected_ip = $ip;
            break;
        }
        $connect_errors[] = $ip . ': ' . $errstr . ' (' . $errno . ')';
    }
    if ($stream === false) {
        CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_failed', [
            'event_id' => $poll_event_id,
            'peer_address' => $canonical,
            'endpoint' => $poll_endpoint,
            'result' => 'failed',
            'stage' => 'connect',
        ], defined('LOG_WARNING') ? LOG_WARNING : 4);
        cm_fido_binkp_fail('Could not connect over IPv4 (' . implode('; ', $connect_errors) . ').');
    }
    stream_set_timeout($stream, 20);
    stream_set_blocking($stream, true);
    $event = [
        'event' => $scheduled ? 'binkp_scheduled_poll' : 'binkp_manual_poll',
        'event_id' => $poll_event_id,
        'started_at' => gmdate('c'),
        'source_ip' => $connected_ip,
        'local_akas' => $system['akas'],
        'remote_akas' => [],
        'remote_info' => [],
        'authentication' => 'not-received',
        'remote_node' => $canonical,
        'authenticated' => false,
        'identity_verified' => false,
        'file_exchange' => false,
        'result' => 'incomplete',
        'reason' => '',
    ];
    try {
        cm_fido_binkp_send_poll_greeting($stream, $system);
        $challenge_hex = '';
        while ($event['remote_akas'] === [] || (!empty($peer['binkp_password']) && $challenge_hex === '')) {
            $frame = cm_fido_binkp_read_frame($stream);
            if ($frame['type'] !== 'command') {
                cm_fido_binkp_fail('The remote sent packet data before finishing the handshake.');
            }
            if ($frame['id'] === CM_FIDO_BINKP_NUL) {
                cm_fido_binkp_record_nul($event, $frame['argument']);
                if (preg_match('/(?:^|\s)CRAM-MD5-([a-f0-9]{32})(?=$|\s)/i', $frame['argument'], $match)) {
                    $challenge_hex = strtolower($match[1]);
                }
                continue;
            }
            if ($frame['id'] === CM_FIDO_BINKP_ADR) {
                $event['remote_akas'] = cm_fido_binkp_parse_addresses($frame['argument']);
                continue;
            }
            if ($frame['id'] === CM_FIDO_BINKP_EOB) {
                continue;
            }
            if ($frame['id'] === CM_FIDO_BINKP_ERR || $frame['id'] === CM_FIDO_BINKP_BSY) {
                cm_fido_binkp_fail('The remote rejected the BinkP handshake: ' . cm_fido_binkp_clean_text($frame['argument'], 180));
            }
            cm_fido_binkp_fail('The remote sent an unexpected handshake command.');
        }
        $remote_match = false;
        foreach ($event['remote_akas'] as $remote_aka) {
            if (CM_FIDO_FTN_Networks::link_aka((string) $remote_aka, $zones) === $canonical) {
                $remote_match = true;
                break;
            }
        }
        if (!$remote_match) {
            cm_fido_binkp_fail('The remote did not announce the exact nodelist node being polled. Expected ' . $canonical
                . '; received ' . implode(', ', array_slice($event['remote_akas'], 0, 3)) . '.');
        }
        if (!empty($peer['binkp_password'])) {
            if ($challenge_hex === '' || strlen((string) $peer['binkp_password']) > 255) {
                cm_fido_binkp_fail('A valid remote CRAM-MD5 challenge was not received.');
            }
            $challenge = hex2bin($challenge_hex);
            if ($challenge === false) {
                cm_fido_binkp_fail('The remote BinkP challenge was invalid.');
            }
            $password = 'CRAM-MD5-' . hash_hmac('md5', $challenge, (string) $peer['binkp_password']);
            $event['authentication'] = 'cram-md5';
        } else {
            $password = '-';
            $event['authentication'] = 'no-password';
        }
        cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_PWD, $password);
        unset($password, $challenge);
        $secure = null;
        while ($secure === null) {
            $frame = cm_fido_binkp_read_frame($stream);
            if ($frame['type'] !== 'command') {
                cm_fido_binkp_fail('The remote sent packet data before M_OK.');
            }
            if ($frame['id'] === CM_FIDO_BINKP_NUL || $frame['id'] === CM_FIDO_BINKP_ADR || $frame['id'] === CM_FIDO_BINKP_EOB) {
                continue;
            }
            if ($frame['id'] === CM_FIDO_BINKP_OK) {
                $secure = strtolower(trim($frame['argument'])) === 'secure';
                continue;
            }
            if ($frame['id'] === CM_FIDO_BINKP_ERR || $frame['id'] === CM_FIDO_BINKP_BSY) {
                cm_fido_binkp_fail('The remote rejected BinkP authentication: ' . cm_fido_binkp_clean_text($frame['argument'], 180));
            }
            cm_fido_binkp_fail('The remote sent an unexpected command before M_OK.');
        }
        if (!empty($peer['binkp_password']) && !$secure) {
            cm_fido_binkp_fail('The remote did not confirm an authenticated BinkP session.');
        }
        $authenticated = !empty($peer['binkp_password']) && $secure;
        $event['authenticated'] = $authenticated;
        $event['identity_verified'] = $authenticated;
        $event['result'] = $authenticated ? 'poll_complete_authenticated' : 'poll_complete_unsecured';
        $event['reason'] = 'BinkP poll completed.';
        $event['received_files'] = cm_fido_binkp_receive_files($stream, $event, $system, $options, $peer, $authenticated);
        $event['completed_at'] = gmdate('c');
        $event['duration_ms'] = (int) round((microtime(true) - strtotime($event['started_at'])) * 1000);
        cm_fido_binkp_append_log($options['log'], $event);
        $sent_netmail_count = 0;
        $sent_recipients = [];
        foreach (($event['sent_files'] ?? []) as $sent_file) {
            if (!is_array($sent_file) || isset($sent_file['hatch_id']) || (string) ($sent_file['status'] ?? '') !== 'sent') {
                continue;
            }
            $sent_netmail_count += (int) ($sent_file['message_count'] ?? 0);
            foreach (($sent_file['recipient_addresses'] ?? []) as $recipient) {
                $sent_recipients[(string) $recipient] = true;
            }
        }
        $sent_recipients = array_keys($sent_recipients);
        sort($sent_recipients);
        CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_complete', [
            'event_id' => $poll_event_id,
            'peer_address' => $canonical,
            'endpoint' => $poll_endpoint,
            'connected_ip' => $connected_ip,
            'remote_akas' => $event['remote_akas'],
            'authentication' => $event['authentication'],
            'result' => $event['result'],
            'received_packet_count' => count(array_filter($event['received_files'], static fn(array $file): bool => !isset($file['kind']))),
            'received_file_echo_count' => count(array_filter($event['received_files'], static fn(array $file): bool => ($file['status'] ?? '') === 'staged_file_echo')),
            'netmail_sent_count' => $sent_netmail_count,
            'netmail_recipient_addresses' => $sent_recipients,
        ]);
        return [
            'remote_akas' => $event['remote_akas'],
            'authenticated' => $authenticated,
            'received_files' => $event['received_files'],
            'sent_files' => $event['sent_files'] ?? [],
            'connected_ip' => $connected_ip,
        ];
    } catch (Throwable $error) {
        $event['result'] = 'error';
        $event['reason'] = cm_fido_binkp_clean_text($error->getMessage(), 240);
        $event['completed_at'] = gmdate('c');
        cm_fido_binkp_append_log($options['log'], $event);
        CM_FIDO_BinkP_Client::log_syslog_event('binkp_outbound_poll_failed', [
            'event_id' => $poll_event_id,
            'peer_address' => $canonical,
            'endpoint' => $poll_endpoint,
            'connected_ip' => $connected_ip,
            'remote_akas' => $event['remote_akas'],
            'authentication' => $event['authentication'],
            'result' => 'failed',
            'stage' => 'session',
        ], defined('LOG_WARNING') ? LOG_WARNING : 4);
        throw $error;
    } finally {
        if (is_resource($stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
            fclose($stream);
        }
    }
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
    if (class_exists('CM_FIDO_Report_History', false)) {
        CM_FIDO_Report_History::record_binkp_session($event);
    }
    $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        fprintf(STDERR, '%s', "Could not encode handshake event for the JSONL log.\n");
        return;
    }
    if (!CM_FIDO_File_Retention::append($path, $json . "\n")) {
        fprintf(STDERR, '%s', 'Could not append to the handshake log: ' . $path . "\n");
    }
}

/** Send a short, non-sensitive event summary to syslog when available. */
function cm_fido_binkp_syslog_event(array $event, bool $enabled): void
{
    if (!$enabled || !class_exists('CM_FIDO_BinkP_Client')) {
        return;
    }
    $netmail_count = 0;
    $echomail_by_area = [];
    $packets = [];
    foreach (($event['received_files'] ?? []) as $file) {
        foreach (($file['bundle_packets'] ?? [$file]) as $packet) {
            $packets[] = $packet;
        }
    }
    foreach ($packets as $file) {
        if (!is_array($file)) {
            continue;
        }
        $netmail_count += (int) ($file['netmail_import']['imported'] ?? 0);
        $area_counts = $file['echomail_import']['area_counts'] ?? [];
        if (!is_array($area_counts) || $area_counts === []) {
            $area_counts = [];
            foreach (($file['echomail_received_by_area'] ?? []) as $area => $received) {
                $area_counts[$area] = ['received' => (int) $received];
            }
        }
        foreach ($area_counts as $area => $counts) {
            if (!is_array($counts)) {
                continue;
            }
            if (!isset($echomail_by_area[$area])) {
                $echomail_by_area[$area] = ['received' => 0, 'imported' => 0, 'duplicates' => 0, 'quarantined' => 0, 'errors' => 0];
            }
            foreach (['received', 'imported', 'duplicates', 'quarantined', 'errors'] as $key) {
                $echomail_by_area[$area][$key] += (int) ($counts[$key] ?? 0);
            }
        }
    }
    ksort($echomail_by_area);

    $outbound_netmail_by_node = [];
    foreach (($event['sent_files'] ?? []) as $file) {
        if (!is_array($file) || isset($file['hatch_id']) || (string) ($file['status'] ?? '') !== 'sent') {
            continue;
        }
        $node = trim((string) ($file['peer_address'] ?? ''));
        if ($node === '') {
            $node = trim((string) ($event['remote_node'] ?? ''));
        }
        if ($node === '') {
            $node = 'unknown';
        }
        if (!isset($outbound_netmail_by_node[$node])) {
            $outbound_netmail_by_node[$node] = ['message_count' => 0, 'recipient_addresses' => []];
        }
        $outbound_netmail_by_node[$node]['message_count'] += (int) ($file['message_count'] ?? 0);
        foreach (($file['recipient_addresses'] ?? []) as $recipient) {
            $recipient = (string) $recipient;
            if ($recipient !== '') {
                $outbound_netmail_by_node[$node]['recipient_addresses'][$recipient] = true;
            }
        }
    }
    foreach ($outbound_netmail_by_node as $node => $details) {
        $recipients = array_keys($details['recipient_addresses']);
        sort($recipients);
        $outbound_netmail_by_node[$node]['recipient_addresses'] = $recipients;
    }
    ksort($outbound_netmail_by_node);

    $summary = [
        'direction' => 'inbound',
        'session_event' => (string) ($event['event'] ?? 'binkp_receive_session'),
        'result' => (string) ($event['result'] ?? 'unknown'),
        'source_ip' => (string) ($event['source_ip'] ?? ''),
        'remote_node' => (string) ($event['remote_node'] ?? ''),
        'remote_akas' => (array) ($event['remote_akas'] ?? []),
        'remote_sys' => (string) ($event['remote_info']['SYS'] ?? ''),
        'authentication' => (string) ($event['authentication'] ?? 'unknown'),
        'received_file_count' => count($event['received_files'] ?? []),
        'received_file_echo_count' => count(array_filter($event['received_files'] ?? [], static fn(array $file): bool => ($file['status'] ?? '') === 'staged_file_echo')),
        'staged_file_count' => count(array_filter($event['received_files'] ?? [], static function ($file): bool {
            return is_array($file) && isset($file['stored_filename']) && empty($file['packet_deleted']);
        })),
        'deleted_packet_count' => count(array_filter($event['received_files'] ?? [], static function ($file): bool {
            return is_array($file) && !empty($file['packet_deleted']);
        })),
        'netmail_import_count' => $netmail_count,
        'echomail_by_area' => $echomail_by_area,
        'outbound_netmail_by_node' => $outbound_netmail_by_node,
    ];
    $priority = in_array($summary['result'], ['receive_batch_complete_authenticated', 'receive_batch_complete_unsecured', 'poll_complete_authenticated', 'poll_complete_unsecured'], true)
        ? (defined('LOG_INFO') ? LOG_INFO : 6)
        : (defined('LOG_WARNING') ? LOG_WARNING : 4);
    CM_FIDO_BinkP_Client::log_syslog_event('binkp_inbound_session', $summary, $priority);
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
    cm_fido_binkp_send_command($stream, CM_FIDO_BINKP_NUL, 'VER Anything Goes BBS/' . $system['version'] . ' binkp/1.0');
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
        'event' => 'binkp_receive_session',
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
                cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Unexpected command during session setup');
                return;
            }

            if ($address_seen && $password_seen) {
                $peer = cm_fido_binkp_match_peers($event['remote_akas'], $system['peers'], $system['isolated_ftn_zones'] ?? []);
                $event['remote_node'] = $peer['address'] ?? '';
                if ($peer && !$peer['enabled']) {
                    $event['result'] = 'rejected';
                    $event['reason'] = 'The matching remote node is disabled.';
                    cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Remote node is disabled');
                    return;
                }

                $authenticated = false;
                if ($peer && $peer['binkp_password'] !== '') {
                    if ($password_argument === '-' && !empty($system['accept_unauthenticated_netmail'])) {
                        $authenticated = false;
                    } elseif (!cm_fido_binkp_verify_cram_md5($password_argument, $challenge_hex, $peer['binkp_password'])) {
                        $event['result'] = 'rejected';
                        $event['reason'] = 'The configured node requires a valid BinkP CRAM-MD5 password response.';
                        cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'Authentication failed');
                        return;
                    } else {
                        $authenticated = true;
                    }
                } elseif ($password_argument !== '-') {
                    $event['result'] = 'rejected';
                    $event['reason'] = 'No BinkP session password is configured for this remote node.';
                    cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'No password is configured for this node');
                    return;
                }

                cm_fido_binkp_send_command($client, CM_FIDO_BINKP_OK, $authenticated ? 'secure' : 'non-secure');
                $event['authenticated'] = $authenticated;
                $event['identity_verified'] = $authenticated;
                $event['result'] = $authenticated ? 'receive_batch_complete_authenticated' : 'receive_batch_complete_unsecured';
                $event['reason'] = $authenticated
                    ? 'Authenticated BinkP session completed. See per-file delivery and processing results.'
                    : 'Unauthenticated BinkP session completed; eligible private netmail was imported as unverified.';
                $event['received_files'] = cm_fido_binkp_receive_files($client, $event, $system, $options, $peer, $authenticated);
                return;
            }
        }
    } catch (Throwable $error) {
        $event['result'] = 'error';
        $event['reason'] = cm_fido_binkp_clean_text($error->getMessage(), 240);
        try {
            cm_fido_binkp_send_command($client, CM_FIDO_BINKP_ERR, 'BinkP session failed');
        } catch (Throwable $ignored) {
            // The peer may already have closed the socket.
        }
    } finally {
        $event['completed_at'] = gmdate('c');
        $event['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
        cm_fido_binkp_append_log($options['log'], $event);
        cm_fido_binkp_syslog_event($event, (bool) $options['syslog']);
        if (is_resource($client)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
            fclose($client);
        }
    }
}

if (!defined('CM_FIDO_BINKP_LIBRARY_ONLY')) {
try {
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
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
    fprintf(STDERR, '%s', "Warning: PHP syslog functions are unavailable; JSONL logging remains enabled.\n");
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $options['syslog'] = false;
} elseif ($options['syslog']) {
    openlog('cm-fido-binkp', LOG_PID, LOG_DAEMON);
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$system = cm_fido_binkp_load_system($options);
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options['timeout'] = (int) $options['timeout'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$port = $system['port'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$listen = (string) $options['listen'];
if ($listen !== 'localhost' && !filter_var($listen, FILTER_VALIDATE_IP)) {
    cm_fido_binkp_fail('--listen must be localhost, an IP address, 0.0.0.0, or ::.');
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$bind_host = strpos($listen, ':') !== false ? '[' . $listen . ']' : $listen;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$errno = 0;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$errstr = '';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$server = @stream_socket_server('tcp://' . $bind_host . ':' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if ($server === false) {
    cm_fido_binkp_fail('Could not listen on ' . $listen . ':' . $port . ': ' . $errstr . ' (' . $errno . ').');
}
stream_set_blocking($server, true);
@umask(0027);
fprintf(STDOUT, '%s', sprintf("BinkP receive listener on %s:%d; inbound=%s; log=%s; syslog=%s\n", $listen, $port, $system['receive_directory'], $options['log'], $options['syslog'] ? 'on' : 'off'));
fprintf(STDOUT, '%s', "Configured node passwords use CRAM-MD5; validated private netmail and echomail are imported separately. Successfully processed packets are deleted from staging.\n");

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$next_retention = 0;
while (true) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $now = time();
    if ($now >= $next_retention) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $next_retention = $now + 3600;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $retention = CM_FIDO_File_Retention::policy();
        if (!CM_FIDO_File_Retention::prune_log($options['log'], (int) ($retention['log_retention_days'] ?? 0), ['finished_at', 'started_at', 'time'], $now)) {
            fprintf(STDERR, '%s', "Could not prune the BinkP handshake log.\n");
        }
        CM_FIDO_File_Retention::prune_binkp_partials($system['receive_directory'], (int) ($retention['spool_retention_days'] ?? 0), $now);
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $client = @stream_socket_accept($server, 1);
    if ($client === false) {
        continue;
    }
    cm_fido_binkp_handle_client($client, $system, $options);
    if ($options['once']) {
        break;
    }
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve native protocol streams and private local packet staging.
fclose($server);
if ($options['syslog'] && function_exists('closelog')) {
    closelog();
}

} catch (Throwable $error) {
    fprintf(STDERR, '%s', 'Error: ' . cm_fido_binkp_clean_text($error->getMessage(), 300) . "\n");
    exit(1);
}
}

