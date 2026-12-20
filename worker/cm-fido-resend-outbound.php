#!/usr/bin/env php
<?php
/**
 * Retry one queued Crash / Direct netmail message from the command line.
 *
 * @package CM_FIDO
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

function cm_fido_retry_fail(string $message, int $exit_code = 1): void
{
    fprintf(STDERR, '%s', 'cm-fido resend: ' . $message . "\n");
    exit((int) $exit_code);
}

function cm_fido_retry_usage(): void
{
    fprintf(STDOUT, '%s', <<<'TXT'
Retry one outbound Crash / Direct netmail row using the WordPress BinkP client.

Usage:
  php worker/cm-fido-resend-outbound.php --id=OUTBOX_ID --save-packet=/secure/path/message.pkt --yes
  php worker/cm-fido-resend-outbound.php --id=OUTBOX_ID --packet-file=/secure/path/message.pkt --yes

Options:
  --id=NUMBER             Outbox row ID to retry (required).
  --wp-load=PATH          WordPress wp-load.php path (auto-detected by default).
  --save-packet=PATH      Build from the current outbox row, save privately, then send it.
  --packet-file=PATH      Resend a packet previously saved by this script byte-for-byte.
  --yes                   Confirm the real outbound send; required for non-interactive use.
  --help                  Show this help.

The first mode rebuilds the packet from the queued message and retains its stored
MSGID, recipient, names, subject, body, and Crash flag. It cannot recover bytes
from an earlier failed attempt because the plugin did not retain those packet
files. The saved packet and its .json manifest let later retries send the exact
same packet bytes. Store them outside the web root; packet files contain private
netmail. A retry may duplicate a message if the remote accepted it but its M_GOT
acknowledgement did not reach this server.

Only the selected row is sent. This script accepts Crash / Direct rows with an
exact active nodelist endpoint. DNS is resolved to IPv4 A records only.
TXT
    );
}

function cm_fido_retry_options(array $argv): array
{
    $options = ['id' => null, 'wp_load' => null, 'save_packet' => null, 'packet_file' => null, 'yes' => false, 'help' => false];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if ($argument === '--yes') {
            $options['yes'] = true;
            continue;
        }
        $matched = false;
        foreach (['--id=' => 'id', '--wp-load=' => 'wp_load', '--save-packet=' => 'save_packet', '--packet-file=' => 'packet_file'] as $prefix => $key) {
            if (strpos($argument, $prefix) === 0) {
                $options[$key] = substr($argument, strlen($prefix));
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            cm_fido_retry_fail('unknown argument: ' . $argument . ' (use --help).');
        }
    }
    return $options;
}

function cm_fido_retry_canonical_aka(string $address): ?string
{
    if (!preg_match('/^(\d{1,5}):(\d{1,5})\/(\d{1,5})(?:\.(\d{1,5}))?(?:@([A-Za-z0-9._-]{1,64}))?$/', trim($address), $matches)) {
        return null;
    }
    foreach ([1, 2, 3, 4] as $index) {
        if (isset($matches[$index]) && $matches[$index] !== '' && (int) $matches[$index] > 65535) {
            return null;
        }
    }
    return (int) $matches[1] . ':' . (int) $matches[2] . '/' . (int) $matches[3]
        . (isset($matches[4]) && $matches[4] !== '' ? '.' . (int) $matches[4] : '')
        . '@' . strtolower(isset($matches[5]) && $matches[5] !== '' ? $matches[5] : 'fidonet');
}

function cm_fido_retry_private_path(string $path): string
{
    if ($path === '' || $path[0] !== '/') {
        cm_fido_retry_fail('packet paths must be absolute.');
    }
    $directory = realpath(dirname($path));
    $site_root = realpath(ABSPATH);
    if ($directory === false || $site_root === false) {
        cm_fido_retry_fail('the packet directory or WordPress root could not be resolved.');
    }
    $full_path = $directory . DIRECTORY_SEPARATOR . basename($path);
    $site_prefix = rtrim($site_root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos($full_path, $site_prefix) === 0) {
        cm_fido_retry_fail('packet files must be stored outside the WordPress web root.');
    }
    return $full_path;
}

function cm_fido_retry_write_private_file(string $path, string $contents): void
{
    $previous_umask = umask(0077);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
    $handle = @fopen($path, 'xb');
    umask($previous_umask);
    if ($handle === false) {
        cm_fido_retry_fail('could not create ' . $path . '; check directory permissions and ensure the path does not already exist.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
    if (!@chmod($path, 0600)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        fclose($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        @unlink($path);
        cm_fido_retry_fail('could not set private permissions on ' . $path . '.');
    }
    try {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
            $written = fwrite($handle, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('could not write the complete packet archive.');
            }
            $offset += $written;
        }
        fflush($handle);
    } catch (Throwable $error) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        fclose($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        @unlink($path);
        throw $error;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
    fclose($handle);
}

function cm_fido_retry_save_packet(string $path, string $packet, int $row_id, string $recipient, string $msgid): void
{
    $path = cm_fido_retry_private_path($path);
    $manifest_path = $path . '.json';
    if (file_exists($path) || file_exists($manifest_path)) {
        cm_fido_retry_fail('the packet or its manifest already exists; choose a new path.');
    }
    cm_fido_retry_write_private_file($path, $packet);
    $manifest = wp_json_encode([
        'schema' => 1,
        'outbox_id' => $row_id,
        'recipient_address' => $recipient,
        'msgid' => $msgid,
        'sha256' => hash('sha256', $packet),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($manifest)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        @unlink($path);
        cm_fido_retry_fail('could not encode the packet manifest.');
    }
    try {
        cm_fido_retry_write_private_file($manifest_path, $manifest . "\n");
    } catch (Throwable $error) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the local, exclusive private packet stream and preserve short-write checks and cleanup.
        @unlink($path);
        throw $error;
    }
}

function cm_fido_retry_read_packet(string $path, int $row_id, string $recipient, string $msgid): string
{
    $path = cm_fido_retry_private_path($path);
    if (!is_file($path) || is_link($path)) {
        cm_fido_retry_fail('the packet file does not exist or is a symbolic link.');
    }
    $size = filesize($path);
    if ($size === false || $size < 60 || $size > 10485760) {
        cm_fido_retry_fail('the packet file must be between 60 bytes and 10 MiB.');
    }
    $packet = file_get_contents($path);
    if (is_link($path . '.json')) {
        cm_fido_retry_fail('the packet manifest must not be a symbolic link.');
    }
    if (!is_file($path . '.json')) {
        cm_fido_retry_fail('the packet integrity manifest is missing.');
    }
    $manifest_json = file_get_contents($path . '.json');
    $manifest = is_string($manifest_json) ? json_decode($manifest_json, true) : null;
    if (!is_string($packet) || !is_array($manifest)
        || (int) ($manifest['schema'] ?? 0) !== 1
        || (int) ($manifest['outbox_id'] ?? 0) !== $row_id
        || (string) ($manifest['recipient_address'] ?? '') !== $recipient
        || (string) ($manifest['msgid'] ?? '') !== $msgid
        || !hash_equals((string) ($manifest['sha256'] ?? ''), hash('sha256', $packet))) {
        cm_fido_retry_fail('the packet file does not match this outbox row or its integrity manifest.');
    }
    return $packet;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$options = cm_fido_retry_options($argv);
if ($options['help']) {
    cm_fido_retry_usage();
    exit(0);
}
if ($options['id'] === null || !ctype_digit((string) $options['id']) || (int) $options['id'] < 1) {
    cm_fido_retry_fail('--id must be a positive outbox row ID.');
}
if (!$options['yes']) {
    cm_fido_retry_fail('sending real netmail requires --yes.');
}
if (($options['save_packet'] === null) === ($options['packet_file'] === null)) {
    cm_fido_retry_fail('specify exactly one of --save-packet or --packet-file.');
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
require_once __DIR__ . '/wordpress-bootstrap-guard.php';
$root = cm_fido_worker_wp_root((string) (getenv('WP_ROOT') ?: ''));
$wp_load = $options['wp_load'] !== null ? (string) $options['wp_load'] : ($root === null ? '' : $root . '/wp-load.php');
if ($wp_load === '' || !is_file($wp_load) || !is_readable($wp_load)) {
    cm_fido_retry_fail('WordPress bootstrap not found at ' . $wp_load . '; pass --wp-load=/path/to/wp-load.php.');
}
$finishBootstrap = cm_fido_guard_wordpress_bootstrap();
try {
    require_once $wp_load;
} finally {
    $finishBootstrap();
}

if (!class_exists('CM_FIDO_BinkP_Client') || !class_exists('CM_FIDO_Nodelist') || !class_exists('CM_FIDO_Settings')) {
    cm_fido_retry_fail('Anything Goes BBS is not loaded by this WordPress installation.');
}

global $wpdb;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$row_id = (int) $options['id'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$table = $wpdb->prefix . 'cm_fido_outbox';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Read or change current plugin state without caching across requests or workers. This variable belongs to the standalone CLI entry point.
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", $table, $row_id));
if (!$row) {
    cm_fido_retry_fail('outbox row ' . $row_id . ' was not found.');
}
if ((string) ($row->delivery_mode ?? 'normal') !== 'crash_direct') {
    cm_fido_retry_fail('outbox row ' . $row_id . ' is not marked Crash / Direct.');
}
if (!in_array((string) $row->status, ['queued', 'failed', 'awaiting_direct'], true)) {
    cm_fido_retry_fail('outbox row status is ' . (string) $row->status . '; only queued, failed, or awaiting_direct rows can be retried.');
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$recipient = cm_fido_retry_canonical_aka((string) $row->recipient_address);
if ($recipient === null) {
    cm_fido_retry_fail('the outbox recipient address is invalid.');
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$entry = CM_FIDO_Nodelist::find_by_address($recipient);
if (!is_array($entry)
    || !in_array((string) ($entry['entry_type'] ?? ''), ['node', 'hub', 'host', 'zone', 'region'], true)
    || strtolower((string) ($entry['status'] ?? '')) !== '') {
    cm_fido_retry_fail('the exact recipient does not have an active nodelist entry.');
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$connection = CM_FIDO_Nodelist::connection_details($entry);
if (empty($connection['binkp']) || trim((string) ($connection['host'] ?? '')) === '') {
    cm_fido_retry_fail('the exact recipient nodelist entry has no complete IBN/INA BinkP endpoint.');
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$node = [
    'address' => $recipient,
    'enabled' => true,
    'binkp_password' => '',
    'packet_password' => '',
    'endpoint_host' => (string) $connection['host'],
    'endpoint_port' => (int) $connection['port'],
];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$configured_nodes = get_option(CM_FIDO_Settings::NODES_OPTION_NAME, []);
if (is_array($configured_nodes)) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    foreach ($configured_nodes as $configured_node) {
        if (!is_array($configured_node)
            || cm_fido_retry_canonical_aka((string) ($configured_node['address'] ?? '')) !== $recipient
            || empty($configured_node['enabled'])) {
            continue;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $node['binkp_password'] = (string) ($configured_node['binkp_password'] ?? '');
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
        $node['packet_password'] = (string) ($configured_node['packet_password'] ?? '');
        break;
    }
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$system = array_merge(CM_FIDO_Settings::defaults(), (array) get_option(CM_FIDO_Settings::OPTION_NAME, []));
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
$message = [
    'recipient_address' => $recipient,
    'message_address' => '',
    'to_name' => (string) $row->to_name,
    'from_name' => (string) $row->from_name,
    'subject' => (string) $row->subject,
    'body' => (string) $row->body,
    'msgid' => (string) $row->msgid,
    'reply_msgid' => (string) ($row->reply_msgid ?? ''),
    'crash_direct' => true,
];

try {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $packet = $options['packet_file'] !== null
        ? cm_fido_retry_read_packet((string) $options['packet_file'], $row_id, $recipient, (string) $row->msgid)
        : CM_FIDO_BinkP_Client::build_packet($node, $system, [$message]);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $packet_sha = hash('sha256', $packet);
    if ($options['save_packet'] !== null) {
        cm_fido_retry_save_packet((string) $options['save_packet'], $packet, $row_id, $recipient, (string) $row->msgid);
    }
} catch (Throwable $error) {
    cm_fido_retry_fail($error->getMessage());
}

fprintf(STDOUT, '%s', 'Row #' . $row_id . ' — ' . $recipient . ' — ' . (string) $row->subject . "\n");
fprintf(STDOUT, '%s', 'Endpoint: ' . (string) $connection['host'] . ':' . (int) $connection['port'] . " (IPv4 only)\n");
fprintf(STDOUT, '%s', 'Packet: ' . strlen($packet) . ' bytes, SHA-256 ' . $packet_sha . ', MSGID ' . (string) $row->msgid . "\n");
if ($options['save_packet'] !== null) {
    fprintf(STDOUT, '%s', 'Saved private packet and manifest: ' . (string) $options['save_packet'] . "\n");
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Read or change current plugin state without caching across requests or workers. This variable belongs to the standalone CLI entry point.
$claimed = $wpdb->query($wpdb->prepare(
    "UPDATE %i SET status='sending',attempts=attempts+1,last_error='',updated_at=%s WHERE id=%d AND status=%s",
    $table, current_time('mysql', true),
    $row_id,
    (string) $row->status
));
if ($claimed !== 1) {
    cm_fido_retry_fail('the outbox row changed while preparing the retry; no send was started.');
}

try {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $result = CM_FIDO_BinkP_Client::send_batch($node, $system, [$message], $packet);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change. This variable belongs to the standalone CLI entry point.
    $updated = $wpdb->update($table, [
        'status' => 'sent',
        'last_error' => '',
        'packet_filename' => (string) $result['packet_filename'],
        'packet_sha256' => (string) $result['packet_sha256'],
        'packet_bytes' => (int) $result['packet_bytes'],
        'sent_at' => current_time('mysql', true),
        'updated_at' => current_time('mysql', true),
    ], ['id' => $row_id, 'status' => 'sending']);
    if ($updated === false) {
        cm_fido_retry_fail('remote returned M_GOT, but the outbox row could not be marked sent: ' . $wpdb->last_error);
    }
    fprintf(STDOUT, '%s', 'Remote acknowledged packet with M_GOT. Connected IPv4: ' . $result['connected_ip'] . "; BinkP name: " . $result['endpoint'] . "\n");
    fprintf(STDOUT, '%s', 'Packet SHA-256: ' . $result['packet_sha256'] . '; bytes: ' . $result['packet_bytes'] . "\n");
} catch (Throwable $error) {
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $reason = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $error->getMessage()) ?? 'Outbound retry failed.';
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $reason = substr(trim($reason), 0, 500);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
    $wpdb->update($table, [
        'status' => 'failed',
        'last_error' => $reason,
        'updated_at' => current_time('mysql', true),
    ], ['id' => $row_id, 'status' => 'sending']);
    cm_fido_retry_fail($reason);
}
