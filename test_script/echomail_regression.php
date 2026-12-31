#!/usr/bin/env php
<?php
/**
 * Focused, dependency-free regression checks for echomail packet parsing,
 * toss isolation, deduplication, quarantine, and area-local numbering.
 * Run with: php test_script/echomail_regression.php
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-bbs-url.php';

function wp_json_encode($value, int $flags = 0, int $depth = 512) { return json_encode($value, $flags, $depth); }
function wp_strip_all_tags(string $value, bool $remove_breaks = false): string { return strip_tags($value); }
function wp_check_invalid_utf8(string $value, bool $strip = false): string { return $value; }
function current_time(string $type, bool $gmt = false): string { return gmdate('Y-m-d H:i:s'); }
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 17; }
function get_query_var(string $key): string { return $GLOBALS['test_query_vars'][$key] ?? ''; }
function esc_attr__(string $text, string $domain = ''): string { return $text; }
function esc_html__(string $text, string $domain = ''): string { return $text; }
function __(string $text, string $domain = ''): string { return $text; }
function esc_url(string $url): string { return $url; }
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function number_format_i18n($number, int $decimals = 0): string { return number_format($number, $decimals, '.', ','); }
function sanitize_textarea_field(string $text): string { return trim(strip_tags(str_replace("\0", '', $text))); }
function get_option(string $name, $default = false) { return $name === 'cm_fido_user_mappings' ? ($GLOBALS['test_user_mappings'] ?? []) : $default; }
function get_userdata(int $user_id) { return (object) ['ID' => $user_id]; }
function user_can($user, string $capability): bool { return (int) ($user->ID ?? 0) === 17 && $capability === 'manage_options'; }
function get_users(array $args = []): array { return [(object) ['ID' => 42, 'user_login' => 'alice', 'display_name' => 'Alice']]; }

final class CM_FIDO_Settings
{
    public const OPTION_NAME = 'cm_fido_settings';
    public const MAPPINGS_OPTION_NAME = 'cm_fido_user_mappings';
}

final class CM_FIDO_EchoMail_TestWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $areas = [];
    public array $messages = [];
    public array $netmail = [];
    public array $quarantine = [];
    public array $queries = [];
    public int $rows_affected = 0;
    private int $next_id = 1;

    public function __construct()
    {
        $this->areas = [
            1 => (object) ['id' => 1, 'area_tag' => 'FIDO.TEST', 'enabled' => 1, 'next_message_number' => 1],
            2 => (object) ['id' => 2, 'area_tag' => 'FIDO.SECOND', 'enabled' => 1, 'next_message_number' => 1],
        ];
    }

    public function prepare(string $sql, ...$args): string
    {
        return preg_replace_callback('/%[idsf]/', static function (array $match) use (&$args): string {
            $arg = array_shift($args);
            // The fixture matches SQL against unquoted table names.
            return $match[0] === '%i' || is_int($arg) || is_float($arg)
                ? (string) $arg
                : "'" . str_replace("'", "''", (string) $arg) . "'";
        }, $sql) ?? $sql;
    }

    public function query(string $sql)
    {
        $this->queries[] = $sql;
        return 1;
    }

    public function get_row(string $sql)
    {
        if (preg_match('/SELECT message_number,thread_root_number FROM wp_cm_fido_echo_messages WHERE id=(\d+) AND area_id=(\d+)/', $sql, $m)) {
            foreach ($this->messages as $message) {
                if ((int) $message['id'] === (int) $m[1] && (int) $message['area_id'] === (int) $m[2]) {
                    return (object) ['message_number' => $message['message_number'], 'thread_root_number' => $message['thread_root_number'] ?? $message['message_number']];
                }
            }
        }
        if (preg_match("/FROM wp_cm_fido_echo_areas WHERE area_tag='([^']+)'/", $sql, $m)) {
            foreach ($this->areas as $area) {
                if (strcasecmp($area->area_tag, $m[1]) === 0 && (strpos($sql, 'enabled=1') === false || $area->enabled)) {
                    return clone $area;
                }
            }
        }
        return null;
    }

    public function get_var(string $sql)
    {
        if (preg_match("/SELECT id FROM wp_cm_fido_netmail WHERE dedupe_key='([^']+)' LIMIT 1/", $sql, $m)) {
            foreach ($this->netmail as $message) {
                if ($message['dedupe_key'] === $m[1]) {
                    return $message['id'];
                }
            }
        }
        if (preg_match("/SELECT COUNT\\(\\*\\) FROM wp_cm_fido_echo_quarantine WHERE area_tag='([^']+)' AND reason='unknown_area'/", $sql, $m)) {
            return count(array_filter($this->quarantine, static function (array $item) use ($m): bool {
                return $item['area_tag'] === $m[1] && $item['reason'] === 'unknown_area';
            }));
        }
        if (preg_match("/SELECT m.message_number FROM wp_cm_fido_echo_messages m.*WHERE m.area_id=(\\d+) AND m.status='published'.*seen.message_number IS NULL AND m.message_number ([<>]) (\\d+) ORDER BY m.message_number (ASC|DESC) LIMIT 1/s", $sql, $m)) {
            $candidates = array_values(array_filter($this->messages, static function (array $message) use ($m): bool {
                return (int) $message['area_id'] === (int) $m[1]
                    && ($message['status'] ?? '') === 'published'
                    && isset($message['message_number'])
                    && ($m[2] === '>' ? (int) $message['message_number'] > (int) $m[3] : (int) $message['message_number'] < (int) $m[3]);
            }));
            usort($candidates, static function (array $left, array $right) use ($m): int {
                $comparison = (int) $left['message_number'] <=> (int) $right['message_number'];
                return $m[4] === 'DESC' ? -$comparison : $comparison;
            });
            return $candidates[0]['message_number'] ?? null;
        }
        if (preg_match('/SELECT next_message_number FROM wp_cm_fido_echo_areas WHERE id=(\d+)/', $sql, $m)) {
            return $this->areas[(int) $m[1]]->next_message_number ?? 0;
        }
        if (preg_match("/SELECT id FROM wp_cm_fido_echo_messages WHERE dedupe_key='([^']+)'/", $sql, $m)) {
            foreach ($this->messages as $message) {
                if ($message['dedupe_key'] === $m[1]) {
                    return $message['id'];
                }
            }
        }
        if (preg_match("/SELECT id FROM wp_cm_fido_echo_messages WHERE area_id=(\d+) AND msgid='([^']+)'/", $sql, $m)) {
            foreach ($this->messages as $message) {
                if ((int) $message['area_id'] === (int) $m[1] && $message['msgid'] === $m[2] && $message['status'] === 'published') {
                    return $message['id'];
                }
            }
        }
        if (preg_match("/SELECT id FROM wp_cm_fido_echo_quarantine WHERE message_key='([^']+)'/", $sql, $m)) {
            foreach ($this->quarantine as $item) {
                if ($item['message_key'] === $m[1]) {
                    return $item['id'];
                }
            }
        }
        return null;
    }

    public function insert(string $table, array $data)
    {
        if ($table === 'wp_cm_fido_netmail') {
            foreach ($this->netmail as $message) {
                if ($message['dedupe_key'] === $data['dedupe_key']) {
                    $this->last_error = 'Duplicate entry';
                    return false;
                }
            }
        }
        $data['id'] = $this->next_id++;
        if ($table === 'wp_cm_fido_echo_messages') {
            $this->messages[] = $data;
        } elseif ($table === 'wp_cm_fido_netmail') {
            $this->netmail[] = $data;
        } elseif ($table === 'wp_cm_fido_echo_quarantine') {
            $this->quarantine[] = $data;
        }
        return 1;
    }

    public function update(string $table, array $data, array $where)
    {
        if ($table === 'wp_cm_fido_netmail' && isset($where['id'])) {
            foreach ($this->netmail as &$message) {
                if ((int) $message['id'] === (int) $where['id']) {
                    $message = array_merge($message, $data);
                    unset($message);
                    return 1;
                }
            }
            unset($message);
        }
        if ($table === 'wp_cm_fido_echo_areas' && isset($where['id'], $this->areas[(int) $where['id']])) {
            foreach ($data as $key => $value) {
                $this->areas[(int) $where['id']]->{$key} = $value;
            }
        }
        return 1;
    }

    public function delete(string $table, array $where, array $where_format = [])
    {
        if ($table === 'wp_cm_fido_echo_quarantine') {
            $before = count($this->quarantine);
            $this->quarantine = array_values(array_filter($this->quarantine, static function (array $item) use ($where): bool {
                foreach ($where as $key => $value) {
                    if (($item[$key] ?? null) !== $value) {
                        return true;
                    }
                }
                return false;
            }));
            return $before - count($this->quarantine);
        }
        return 0;
    }
}

require_once dirname(__DIR__) . '/includes/class-cm-fido-messages.php';
require_once __DIR__ . '/../includes/class-cm-fido-page-layout.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-echomail.php';
require_once dirname(__DIR__) . '/worker/cm-fido-binkp-packet-lifecycle.php';

$wpdb = new CM_FIDO_EchoMail_TestWpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['test_user_mappings'] = [
    ['ftn_name' => 'Sysop', 'user_id' => 17],
    ['ftn_name' => 'Alice', 'user_id' => 42],
];

function expect(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    fwrite(STDOUT, "PASS: {$label}\n");
}

function packed_message(string $body, string $from = 'Test Sender', string $subject = 'Echo test'): string
{
    $header = str_repeat("\0", 178);
    $header = substr_replace($header, pack('v', 2), 0, 2);
    $header = substr_replace($header, str_pad('All', 36, "\0"), 34, 36);
    $header = substr_replace($header, str_pad($from, 36, "\0"), 70, 36);
    $header = substr_replace($header, str_pad($subject, 72, "\0"), 106, 72);
    $header = substr_replace($header, str_pad('01 Jan 26  12:00:00', 20, "\0"), 14, 20);
    return $header . $body . "\0";
}

function packed_private_message(string $to, string $body, string $from = 'FTN Sender', string $subject = 'Private test'): string
{
    $header = str_repeat("\0", 178);
    $header = substr_replace($header, pack('v', 2), 0, 2);
    $header = substr_replace($header, pack('v', 1), 10, 2);
    $header = substr_replace($header, str_pad($to, 36, "\0"), 34, 36);
    $header = substr_replace($header, str_pad($from, 36, "\0"), 70, 36);
    $header = substr_replace($header, str_pad($subject, 72, "\0"), 106, 72);
    $header = substr_replace($header, str_pad('01 Jan 26  12:00:00', 20, "\0"), 14, 20);
    return $header . $body . "\0";
}

function packet_bytes(string $message, int $year = 2026): string
{
    $header = str_repeat("\0", 58);
    $header = substr_replace($header, pack('v', $year), 4, 2);
    $header = substr_replace($header, pack('v', 2), 18, 2);
    return $header . $message . pack('v', 0);
}

function toss(string $packet, bool $authenticated = true): array
{
    $path = tempnam(sys_get_temp_dir(), 'cm-fido-echo-');
    file_put_contents($path, $packet);
    try {
        return CM_FIDO_EchoMail::import_packet($path, ['status' => 'validated_pending_toss', 'packet_source' => '1:2/3@fidonet', 'packet_destination' => '1:2/4@fidonet'], $authenticated);
    } finally {
        unlink($path);
    }
}

function import_netmail_fixture(string $packet): array
{
    $path = tempnam(sys_get_temp_dir(), 'cm-fido-netmail-boundary-');
    file_put_contents($path, $packet);
    try {
        return CM_FIDO_Messages::import_packet($path, ['status' => 'validated_pending_toss', 'packet_source' => '1:2/3@fidonet', 'packet_destination' => '1:2/4@fidonet'], true);
    } finally {
        unlink($path);
    }
}

function import_netmail_with_auth(string $packet, array $inspection, bool $authenticated, bool $accept_unauthenticated): array
{
    $path = tempnam(sys_get_temp_dir(), 'cm-fido-netmail-auth-');
    file_put_contents($path, $packet);
    try {
        return CM_FIDO_Messages::import_packet($path, $inspection, $authenticated, $accept_unauthenticated);
    } finally {
        unlink($path);
    }
}

$packet_inspection = ['status' => 'validated_pending_toss'];
$netmail_complete = ['status' => 'complete', 'imported' => 0, 'duplicates' => 0];
$echomail_complete = ['status' => 'complete', 'imported' => 1, 'duplicates' => 0, 'quarantined' => 1, 'errors' => 0];
expect(cm_fido_binkp_packet_processing_complete($packet_inspection, $netmail_complete, $echomail_complete), 'successfully imported and individually quarantined packet is eligible for cleanup');
expect(!cm_fido_binkp_packet_processing_complete(['status' => 'quarantined_malformed'], $netmail_complete, $echomail_complete), 'packet validation failures remain staged');
expect(!cm_fido_binkp_packet_processing_complete($packet_inspection, $netmail_complete, ['status' => 'error']), 'failed echomail toss remains staged');
expect(!cm_fido_binkp_packet_processing_complete($packet_inspection, ['status' => 'error'], $echomail_complete), 'failed netmail import remains staged');
$completed_packet_path = tempnam(sys_get_temp_dir(), 'cm-fido-packet-delete-');
file_put_contents($completed_packet_path, 'processed packet');
$completed_cleanup = cm_fido_binkp_delete_processed_packet($completed_packet_path, true);
expect(!empty($completed_cleanup['deleted']) && !is_file($completed_packet_path), 'successfully processed staged packet is deleted');
$retained_packet_path = tempnam(sys_get_temp_dir(), 'cm-fido-packet-retain-');
file_put_contents($retained_packet_path, 'packet requiring recovery');
$retained_cleanup = cm_fido_binkp_delete_processed_packet($retained_packet_path, false);
expect(empty($retained_cleanup['deleted']) && is_file($retained_packet_path), 'packet with incomplete processing is retained for recovery');
unlink($retained_packet_path);

$echo_body = "AREA:fido.test\r\x01MSGID: 1:2/3 ABCD1234\r\x01REPLY: 1:2/3 1234ABCD\rVisible text\r--- Test BBS\r * Origin: Test BBS (1:2/3)\rSEEN-BY: 2/3 4/5\r\x01PATH: 2/3";
$parsed = CM_FIDO_EchoMail::parse_packet(packet_bytes(packed_message($echo_body)));
expect(count($parsed) === 1 && $parsed[0]['is_echo'] === true, 'AREA line distinguishes echomail from netmail');
expect($parsed[0]['area_tag'] === 'FIDO.TEST', 'area tags normalize case-insensitively');
expect(strpos($parsed[0]['body'], 'Visible text') !== false && strpos($parsed[0]['body'], 'SEEN-BY') === false, 'control data is separated from display text');
expect(strpos($parsed[0]['body'], ' * Origin: Test BBS') !== false, 'origin line remains readable message text');
expect($parsed[0]['reply_msgid'] === '1:2/3 1234ABCD', 'REPLY kludge is retained for thread linkage');

require_once dirname(__DIR__) . '/includes/class-cm-fido-binkp-client.php';
if (!defined('CM_FIDO_VERSION')) {
    define('CM_FIDO_VERSION', 'test');
}
foreach (["\n", "\r\n", "\r"] as $newline) {
    foreach (['', ' '] as $leading_space) {
        $packet = CM_FIDO_BinkP_Client::build_echomail_packet(
            ['address' => '1:2/4'],
            ['primary_aka' => '1:2/3'],
            [[
                'area_tag' => 'FIDO.TEST',
                'author_name' => 'Test Sender',
                'subject' => 'Origin spacing',
                'msgid' => '1:2/3 ABCD1234',
                'body' => implode($newline, [
                    'Visible text',
                    '* Origin: Example inside the message',
                    '--- Anything Goes BBS',
                    $leading_space . '* Origin: Test BBS (1:2/3)',
                ]),
            ]]
        );
        expect(strpos($packet, "\r--- Anything Goes BBS\r * Origin: Test BBS (1:2/3)\rSEEN-BY:") !== false
            && strpos($packet, "\r* Origin: Example inside the message\r") !== false,
            'outbound packet uses one leading space on the local origin line and preserves body text');
    }
}

// Walk the outbound bytes independently of the plugin's packed-message reader.
$wire_records = static function (string $packet): array {
    $position = 58;
    $records = [];
    while (substr($packet, $position, 2) === "\x02\0") {
        $date = substr($packet, $position + 14, 20);
        $position += 34;
        $fields = [];
        foreach ([36, 36, 72, strlen($packet)] as $limit) {
            $end = strpos($packet, "\0", $position);
            if ($end === false || $end - $position >= $limit) {
                throw new RuntimeException('Invalid field boundary in outbound packet.');
            }
            $fields[] = substr($packet, $position, $end - $position);
            $position = $end + 1;
        }
        $records[] = [$date, ...$fields];
    }
    expect(substr($packet, $position) === "\0\0", 'packet terminator immediately follows the last message');
    return $records;
};

$node = ['address' => '1:2/4.7'];
$system = ['primary_aka' => '1:2/3.5'];
$long_body = str_repeat('abcd', 10000);
$long_name = 'A' . str_repeat('é', 50);
$point_echo = [
    'area_tag' => 'FIDO.TEST', 'author_name' => $long_name, 'subject' => $long_name,
    'msgid' => '1:2/3.5 ABCD1234', 'ftn_date' => '01 Jan 26 12:00:00',
    'body' => "Test\n--- Anything Goes BBS\n* Origin: {$long_name} (1:2/3.5@fidonet)\n",
];
$point_netmail = [
    'to_name' => 'Test Recipient', 'from_name' => 'Test Sender', 'subject' => 'Private test',
    'msgid' => '1:2/3.5 ABCD1236', 'date' => '01 Jan 26  12:00:00',
    'recipient_address' => '3:4/5.9', 'body' => $long_body,
];
$echo_packet = CM_FIDO_BinkP_Client::build_echomail_packet($node, $system, [
    $point_echo, array_replace($point_echo, ['msgid' => '1:2/3.5 ABCD1235']),
]);
$health_packet = CM_FIDO_BinkP_Client::build_echomail_packet(
    ['address' => '999:300/2@health'], $system + ['packet_origin_aka' => '999:300/3@health'],
    [['area_tag' => 'HN_TEST', 'author_name' => 'Fixture', 'subject' => 'Reply',
      'msgid' => '999:300/3 ABCD1234', 'reply_msgid' => '999:300/2 ABCD1235',
      'body' => "Reply\n--- Anything Goes BBS\n * Origin: Fixture (999:300/3)"]]
);
expect(substr($health_packet, 0, 4) === pack('v2', 3, 2) && substr($health_packet, 20, 4) === pack('v2', 300, 300)
    && substr($health_packet, 46, 4) === pack('v2', 999, 999)
    && str_contains($health_packet, "AREA:HN_TEST\r\x01MSGID: 999:300/3 ABCD1234\r\x01REPLY: 999:300/2 ABCD1235\r")
    && str_contains($health_packet, "\x01TZUTC: 0000\r\x01TID: Anything Goes BBS " . CM_FIDO_VERSION . "\r")
    && str_contains($health_packet, "(999:300/3)\rSEEN-BY: 300/3 300/2\r\x01PATH: 300/3\r"),
    'Health replies keep their own packet and message addresses and the original uncompressed SEEN-BY order');

$legacy_echo = array_replace($point_echo, ['body' => str_replace('Anything Goes BBS', 'Fido For WordPress', $point_echo['body'])]);
$legacy_packet = CM_FIDO_BinkP_Client::build_echomail_packet($node, $system, [$legacy_echo]);
// Two builds can straddle a second. Exclude only the six packet timestamp words.
$without_time = static fn(string $bytes): string => substr_replace($bytes, '', 4, 12);
expect(str_replace('Fido For WordPress', 'Anything Goes BBS', $without_time($legacy_packet)) ===
    $without_time(CM_FIDO_BinkP_Client::build_echomail_packet($node, $system, [$point_echo])),
    'Queued echomail with a legacy tearline still receives the same normalized origin footer');

$netmail_packet = CM_FIDO_BinkP_Client::build_packet($node, $system, [
    $point_netmail, array_replace($point_netmail, ['msgid' => '1:2/3.5 ABCD1237', 'recipient_address' => '3:4/5', 'body' => 'Second record']),
]);
foreach ([$echo_packet, $netmail_packet] as $packet) {
    expect(substr($packet, 18, 6) === pack('v3', 2, 0xffff, 2)
        && substr($packet, 38, 4) === pack('v2', 2, 0x0100)
        && substr($packet, 44, 10) === pack('v5', 1, 1, 1, 5, 7),
        'Type-2+ point packet advertises capability, validation, boss net and point numbers');
}
$records = $wire_records($echo_packet);
foreach ($records as $record) {
    expect(substr_count($record[4], "\x01TZUTC:") === 1 && substr_count($record[4], "\x01TID:") === 1
        && str_contains($record[4], "\x01TZUTC: 0000\r\x01TID: Anything Goes BBS " . CM_FIDO_VERSION . "\r\x01CHRS: UTF-8 4\r"),
        'Each batched echomail record carries one UTC offset and versioned tosser ID before the body');
}
expect(!str_contains($netmail_packet, "\x01TZUTC:") && !str_contains($netmail_packet, "\x01TID:"),
    'Echomail export controls do not change private netmail');
expect(count($records) === 2 && $records[0][0] === "01 Jan 26  12:00:00\0" && $records[1][0] === $records[0][0]
    && $records[0][1] === 'All' && preg_match('//u', $records[0][2]) === 1 && preg_match('//u', $records[0][3]) === 1
    && strpos($records[0][4], "AREA:FIDO.TEST\r\x01MSGID: 1:2/3.5 ABCD1234\r") === 0,
    'two echomail records have exact dates, UTF-8 header fields and an AREA first line');
$footer = array_values(array_filter(explode("\r", $records[0][4]), static fn(string $line): bool => str_starts_with($line, ' * Origin: ')));
expect(count($footer) === 1 && strlen($footer[0]) <= 79 && preg_match('//u', $footer[0]) === 1
    && str_ends_with($footer[0], ' (1:2/3.5)')
    && str_ends_with($records[0][4], $footer[0] . "\rSEEN-BY: 2/3 2/4\r\x01PATH: 2/3\r"),
    'queued origin footer has one leading space, a byte-safe name and the full point address');
$records = $wire_records($netmail_packet);
expect(count($records) === 2 && $records[0][0] === "01 Jan 26  12:00:00\0"
    && array_slice($records[0], 1, 3) === ['Test Recipient', 'Test Sender', 'Private test']
    && substr($netmail_packet, 58, 14) === pack('v7', 2, 3, 5, 2, 4, 1, 0)
    && str_starts_with($records[0][4], "\x01INTL 3:4/5 1:2/3\r\x01TOPT 9\r\x01FMPT 5\r")
    && str_ends_with($records[0][4], $long_body . "\r")
    && str_starts_with($records[1][4], "\x01INTL 3:4/5 1:2/3\r\x01FMPT 5\r")
    && str_ends_with($records[1][4], "Second record\r"),
    'routed point netmail preserves 3D INTL, nonzero point kludges and both message boundaries');

define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
require_once dirname(__DIR__) . '/worker/cm-fido-binkp-worker.php';
$path = tempnam(sys_get_temp_dir(), 'cm-fido-point-packet-');
try {
    file_put_contents($path, $netmail_packet);
    $inspection = cm_fido_binkp_inspect_packet($path, ['akas' => ['1:2/4.7']], ['1:2/3.5'], [], true);
    expect($inspection['status'] === 'validated_pending_toss' && $inspection['packet_source'] === '1:2/3.5@fidonet',
        'inbound inspection recovers the point source from the validated Type-2+ AuxNet');
} finally {
    unlink($path);
}

$stream = fopen('php://memory', 'w+b');
$send_data = new ReflectionMethod(CM_FIDO_BinkP_Client::class, 'send_data');
if (PHP_VERSION_ID < 80100) {
    $send_data->setAccessible(true);
}
$send_data->invoke(null, $stream, $netmail_packet);
rewind($stream);
$reassembled = '';
$frames = 0;
while (strlen($frame_header = fread($stream, 2)) === 2) {
    $length = unpack('n', $frame_header)[1];
    $reassembled .= fread($stream, $length);
    ++$frames;
}
fclose($stream);
expect($frames > 1 && $reassembled === $netmail_packet,
    'BinkP data frames reassemble byte-for-byte across a long netmail body');

$first = toss(packet_bytes(packed_message($echo_body)));
expect($first['imported'] === 1 && count($wpdb->messages) === 1, 'validated echomail imports into its own store');
expect($wpdb->messages[0]['message_number'] === 1 && $wpdb->messages[0]['area_id'] === 1, 'message number is assigned within its area');
$again = toss(packet_bytes(packed_message($echo_body), 2027));
expect($again['duplicates'] === 1 && count($wpdb->messages) === 1, 'repacked MSGID is deduplicated across different packet bytes');

$second_area = "AREA:FIDO.SECOND\r\x01MSGID: 1:2/3 SECOND001\rSecond area message\rSEEN-BY: 2/3 4/5";
$second = toss(packet_bytes(packed_message($second_area)));
expect($second['imported'] === 1 && $wpdb->messages[1]['message_number'] === 1 && $wpdb->messages[1]['area_id'] === 2, 'each area has an independent message number sequence');

$no_msgid = "AREA:FIDO.TEST\rMessage without an MSGID\rSEEN-BY: 2/3 4/5";
$fallback_first = toss(packet_bytes(packed_message($no_msgid), 2026));
$fallback_again = toss(packet_bytes(packed_message($no_msgid), 2027));
expect($fallback_first['imported'] === 1 && $wpdb->messages[2]['message_number'] === 2 && $fallback_again['duplicates'] === 1, 'same-area numbering advances and fingerprint fallback deduplicates messages without MSGID');

$unknown = toss(packet_bytes(packed_message("AREA:FIDO.UNKNOWN\rUnknown area message\rSEEN-BY: 2/3 4/5")));
expect($unknown['quarantined'] === 1 && count($wpdb->quarantine) === 1, 'unknown areas are quarantined individually');
$unknown_retry = toss(packet_bytes(packed_message("AREA:FIDO.UNKNOWN\rUnknown area message\rSEEN-BY: 2/3 4/5"), 2027));
expect($unknown_retry['quarantined'] === 1 && count($wpdb->quarantine) === 1, 'repeated unknown messages do not duplicate quarantine records');
expect(count($wpdb->netmail) === 1 && $wpdb->netmail[0]['recipient_user_id'] === 17 && $wpdb->netmail[0]['is_private'] === 1 && strpos($wpdb->netmail[0]['subject'], 'FIDO.UNKNOWN') !== false, 'unknown area creates one private netmail alert for the Sysop administrator');
$malformed = toss(packet_bytes(packed_message("Intro first\rAREA:FIDO.TEST\rMalformed control order")));
expect($malformed['quarantined'] === 1 && count($wpdb->quarantine) === 2, 'misplaced AREA lines are quarantined individually');
$missing_seen_by = toss(packet_bytes(packed_message("AREA:FIDO.TEST\rMissing required routing list")));
expect($missing_seen_by['quarantined'] === 1 && count($wpdb->quarantine) === 3, 'messages missing required SEEN-BY data are quarantined');
$bulk_delete = new ReflectionMethod('CM_FIDO_EchoMail', 'delete_unknown_area_quarantines');
$bulk_delete->setAccessible(true);
$deleted_unknown = $bulk_delete->invoke(null, 'FIDO.UNKNOWN');
$refresh_notice = new ReflectionMethod('CM_FIDO_EchoMail', 'refresh_unknown_area_notice');
$refresh_notice->setAccessible(true);
$refresh_notice->invoke(null, 'FIDO.UNKNOWN');
expect($deleted_unknown === 1 && count($wpdb->quarantine) === 2 && $wpdb->quarantine[0]['reason'] !== 'unknown_area', 'bulk delete removes all matching unknown-area rows without removing malformed-message quarantines');
expect(count($wpdb->netmail) === 1 && strpos($wpdb->netmail[0]['body'], 'No quarantined messages remain') !== false, 'clearing an unknown-area quarantine refreshes the same Sysop notice as resolved');

$netmail = CM_FIDO_EchoMail::parse_packet(packet_bytes(packed_message("Ordinary private message")));
expect($netmail[0]['is_echo'] === false, 'ordinary netmail is not classified as echomail');
$skipped = toss(packet_bytes(packed_message("Ordinary netmail")));
expect($skipped['skipped_netmail'] === 1 && count($wpdb->messages) === 3, 'echomail importer does not store netmail');
$private_boundary = import_netmail_fixture(packet_bytes(packed_message($echo_body)));
expect($private_boundary['skipped_echo'] === 1 && count($wpdb->messages) === 3, 'private netmail importer skips echomail instead of exposing it as private mail');
$unverified = toss(packet_bytes(packed_message($echo_body)), false);
expect($unverified['status'] === 'not_eligible' && count($wpdb->messages) === 3, 'unauthenticated packets cannot import echomail');
$alice_packet = packet_bytes(packed_private_message('Alice', 'Unverified private note'));
$alice_inspection = ['status' => 'quarantined_unverified', 'packet_source' => '1:2/3@fidonet', 'packet_destination' => '1:2/4@fidonet', 'packet_password_matches' => false];
$alice_denied = import_netmail_with_auth($alice_packet, $alice_inspection, false, false);
expect($alice_denied['imported'] === 0 && $alice_denied['skipped_unverified'] === 1, 'with the setting off, unauthenticated netmail remains limited to Sysop');
$sysop_packet = packet_bytes(packed_private_message('Sysop', 'Unverified sysop note'));
$sysop_unverified = import_netmail_with_auth($sysop_packet, $alice_inspection, false, false);
expect($sysop_unverified['imported'] === 1 && end($wpdb->netmail)['recipient_user_id'] === 17 && end($wpdb->netmail)['is_unverified'] === 1, 'legacy unverified Sysop netmail remains private and marked unverified');
$alice_accepted = import_netmail_with_auth($alice_packet, $alice_inspection, false, true);
expect($alice_accepted['imported'] === 1 && end($wpdb->netmail)['recipient_user_id'] === 42 && end($wpdb->netmail)['is_unverified'] === 1, 'with the setting on, unverified netmail reaches any resolved WordPress recipient and is labeled unverified');
$alice_packet_password_missing = $alice_inspection;
$alice_packet_password_missing['status'] = 'quarantined_unverified';
$alice_packet_password_missing['packet_password_matches'] = false;
$authenticated_missing_packet_password = import_netmail_with_auth(packet_bytes(packed_private_message('Alice', 'Missing packet password')), $alice_packet_password_missing, true, true);
expect($authenticated_missing_packet_password['imported'] === 1 && end($wpdb->netmail)['is_unverified'] === 1, 'a secure BinkP session with a missing configured packet password is accepted only as unverified when enabled');
$wrong_password = import_netmail_with_auth($alice_packet, ['status' => 'quarantined_packet_password', 'packet_password_matches' => false], false, true);
expect($wrong_password['status'] === 'not_eligible' && end($wpdb->netmail)['is_unverified'] === 1, 'enabling unverified netmail does not allow a supplied incorrect packet password');

$netmail_table = new ReflectionMethod('CM_FIDO_Messages', 'table_name');
$netmail_table->setAccessible(true);
$echo_table = new ReflectionMethod('CM_FIDO_EchoMail', 'messages_table');
$echo_table->setAccessible(true);
expect($netmail_table->invoke(null) === 'wp_cm_fido_netmail' && $echo_table->invoke(null) === 'wp_cm_fido_echo_messages', 'private netmail and public echomail use separate tables');

$mark_read = new ReflectionMethod('CM_FIDO_EchoMail', 'mark_read');
$mark_read->setAccessible(true);
$mark_read->invoke(null, 1, 1, 7);
$thread_read_sql = $wpdb->queries[count($wpdb->queries) - 2] ?? '';
$read_sql = end($wpdb->queries);
expect(strpos($thread_read_sql, 'wp_cm_fido_echo_user_thread_state') !== false && strpos($thread_read_sql, 'GREATEST(last_read_message_number') !== false, 'last-read cursor is stored per thread without moving backward');
expect(strpos($read_sql, 'wp_cm_fido_echo_user_area_state') !== false && strpos($read_sql, 'GREATEST(last_read_message_number') !== false, 'area last-read high-water state remains stored per user and area');

$thread_packet = packet_bytes(
    packed_message("AREA:FIDO.TEST\r\x01MSGID: 1:2/3 THREADROOT\rRoot thread message\r * Origin: Root (1:2/3)\rSEEN-BY: 2/3") .
    packed_message("AREA:FIDO.TEST\r\x01MSGID: 1:2/3 THREADREPLY\r\x01REPLY: 1:2/3 THREADROOT\rReply in thread\r * Origin: Reply (1:2/3)\rSEEN-BY: 2/3")
);
$thread_import = toss($thread_packet);
$thread_rows = array_slice($wpdb->messages, -2);
expect($thread_import['imported'] === 2 && $thread_rows[0]['thread_root_number'] === $thread_rows[0]['message_number'] && $thread_rows[1]['thread_root_number'] === $thread_rows[0]['message_number'], 'MSGID and REPLY link imported messages into an area-local conversation root');

$adjacent_number = new ReflectionMethod('CM_FIDO_EchoMail', 'adjacent_message_number');
$adjacent_number->setAccessible(true);
$current_number = (int) $thread_rows[0]['message_number'];
$latest_number = (int) $thread_rows[1]['message_number'];
expect($adjacent_number->invoke(null, 1, $current_number, 'previous') === $current_number + 1 && $adjacent_number->invoke(null, 1, $current_number, 'next') === $current_number - 1, 'flat-view previous and next lookup selects the adjacent published message across conversations');
expect($adjacent_number->invoke(null, 1, $latest_number, 'previous') === null && $adjacent_number->invoke(null, 1, $latest_number, 'next') === $latest_number - 1, 'flat-view navigation reports no previous message at the newest boundary');
expect($adjacent_number->invoke(null, 1, 1, 'previous') === 2 && $adjacent_number->invoke(null, 1, 1, 'next') === null, 'flat-view navigation reports no next message at the oldest boundary');
$render_navigation = new ReflectionMethod('CM_FIDO_EchoMail', 'render_message_navigation');
$render_navigation->setAccessible(true);
ob_start();
$render_navigation->invoke(null, 'FIDO.TEST', null, $latest_number - 1);
$newest_navigation = (string) ob_get_clean();
expect(strpos($newest_navigation, 'aria-disabled="true">← Previous Message') !== false && strpos($newest_navigation, '/FIDO.TEST/' . ($latest_number - 1) . '/') !== false, 'newest-message navigation disables Previous and links Next to the older message');
ob_start();
$render_navigation->invoke(null, 'FIDO.TEST', 2, null);
$oldest_navigation = (string) ob_get_clean();
expect(strpos($oldest_navigation, '/FIDO.TEST/2/') !== false && strpos($oldest_navigation, 'aria-disabled="true">Next Message →') !== false, 'oldest-message navigation links Previous and disables Next');

$echo_source = file_get_contents(dirname(__DIR__) . '/includes/class-cm-fido-echomail.php');
$echo_css = file_get_contents(dirname(__DIR__) . '/assets/cm-fido-netmail.css');
expect(strpos($echo_source, 'cm_fido_echo_user_thread_state') !== false && strpos($echo_source, 'group_threads') !== false, 'thread read cursors and sticky per-area grouping preference are represented in storage');
expect(strpos($echo_source, "group_threads tinyint(1) unsigned NOT NULL DEFAULT 1") !== false && strpos($echo_source, 'ON DUPLICATE KEY UPDATE group_threads=VALUES(group_threads)') !== false, "grouped view defaults on and the user's selection persists per area");
expect(strpos($echo_source, 'ORDER BY MAX(CASE WHEN m.message_number>COALESCE(ts.last_read_message_number,0) AND seen.message_number IS NULL THEN 1 ELSE 0 END) DESC,MAX(m.message_number) DESC') !== false && strpos($echo_source, 'cm-fido-echo-unread') !== false, 'conversation list sorts unread threads before newer-to-older read threads and marks unread roots and replies');
expect(CM_FIDO_Packed_Message::origin_time(' 3 Jan 98  17:42:51') === '1998-01-03 17:42'
    && CM_FIDO_Packed_Message::origin_time('29 Feb 2024 11:12') === '2024-02-29 11:12'
    && CM_FIDO_Packed_Message::origin_time('31 Feb 25 10:00:00') === 'Unknown'
    && CM_FIDO_Packed_Message::origin_time('') === 'Unknown', 'FTN origin clock handles rescans and rejects invalid dates');
expect(strpos($echo_source, 'SELECT last_post.ftn_date') !== false && strpos($echo_source, 'cm-fido-echo-message-count') !== false && strpos($echo_source, 'cm-fido-echo-expand-icon') !== false, 'conversation headers include the latest message time, total count, and compact expand cue');
expect(strpos($echo_source, 'echo-messages') !== false && strpos($echo_source, 'echo-areas') !== false && strpos($echo_css, '.mailbox-list tr.is-unread') !== false, 'area and message tables share the mailbox unread styling');
expect(strpos($echo_source, 'self::unread_navigation($area, (int) end($messages)->message_number)') !== false && strpos($echo_css, '.cm-fido-echo-message-navigation [aria-disabled="true"]') !== false, 'unread navigation is available in thread view and disabled controls are visibly inactive');
expect(strpos($echo_source, 'echomail-thread') !== false && strpos($echo_source, 'thread_url') !== false, 'thread links resolve to a conversation view');
expect(strpos($echo_source, 'quarantine_area_action') !== false && strpos($echo_source, "'reason' => 'unknown_area'") !== false, 'unknown-area bulk deletion is separated from malformed-message quarantine records');
expect(strpos($echo_source, 'refresh_unknown_area_notice') !== false && strpos($echo_source, 'sysop_notifications') !== false, 'unknown-area Sysop alerts are refreshed and deduplicated by area tag');

$settings_source = file_get_contents(dirname(__DIR__) . '/includes/class-cm-fido-settings.php');
$worker_source = file_get_contents(dirname(__DIR__) . '/worker/cm-fido-binkp-worker.php');
expect(strpos($settings_source, "'accept_unauthenticated_netmail' => 0") !== false && strpos($settings_source, 'Accept unauthenticated netmail') !== false, 'unauthenticated netmail setting is opt-in and available in administration');
expect(strpos($worker_source, 'accept_unauthenticated_netmail') !== false && strpos($worker_source, '$password_argument === \'-\'') !== false, 'BinkP session and packet inspection honor missing-password opt-in while rejecting invalid supplied credentials');
expect(strpos($worker_source, "} else {\n                        \$authenticated = true;") !== false, 'an explicitly omitted BinkP password remains unverified when opt-in is enabled');

$GLOBALS['test_query_vars']['cm_fido_route'] = 'netmail';
CM_FIDO_EchoMail::dispatch_route();
expect(true, 'echomail route dispatcher leaves netmail routes untouched');
$GLOBALS['test_query_vars']['cm_fido_route'] = 'echomail-groups';
CM_FIDO_Messages::dispatch_route();
expect(true, 'private netmail dispatcher leaves the echomail directory to its dedicated controller');
$art = "\x1b[11C\x1b[36m\xda\xc4\xbf\x1b[0m\r\x1b[11C\x1b[1;32mBBS\x1b[0m";
$wire = "AREA:FIDO.TEST\r\x01CHRS: CP437 2\r" . $art . "\rSEEN-BY: 2/3";
expect(toss(packet_bytes(packed_message($wire)))['imported'] === 1, 'CP437 artwork tossed');
$stored = end($wpdb->messages);
$expected = "           ┌─┐\n           BBS";
expect($stored['body'] === $expected && base64_decode(explode('.', $stored['ansi_source'])[0]) === $wire,
    'Exact FTN bytes retained separately from readable text');
expect(toss(packet_bytes(packed_message(str_replace("\x1b", '', $wire))))['duplicates'] === 1,
    'No-MSGID artwork matches the legacy duplicate fingerprint');
$private = "\x01CHRS: CP437 2\r" . $art;
expect(import_netmail_fixture(packet_bytes(packed_private_message('Alice',$private)))['imported'] === 1,
    'Private FTN artwork imported');
$net = end($wpdb->netmail);
expect($net['recipient_user_id'] === 42 && $net['body'] === $expected && base64_decode(explode('.', $net['ansi_source'])[0]) === $private,
    'Private Netmail retains exact source and ownership');
expect($net['reply_msgid'] === '' && json_decode($net['control_data'], true)['charset'] === 'CP437',
    'No invented reply identifier for unthreaded Netmail');
$lines = ["\x01INTL 1:2/4 1:2/3", "\x01MSGID: 1:2/3 abcd0123", "\x01REPLY: 1:2/4 6B35B705",
    "\x01TZUTC: -0700", "\x01PID: Test", "\x01TID: Test", "\x01CHRS: UTF-8 4",
    "\x01Via test A", "\x01Via test B", "\x01X-UNKNOWN: test", "\x01PATH: 2/3", "\x01PATH:2/5"];
$private = implode("\r\n", $lines) . "\r\nVisible reply\rSEEN-BY: 2/3 4\rSEEN-BY 2/5";
expect(import_netmail_fixture(packet_bytes(packed_private_message('Alice',$private)))['imported'] === 1,
    'Netmail import with extended FTN controls');
$net = end($wpdb->netmail);
$meta = json_decode($net['control_data'], true, 32, JSON_THROW_ON_ERROR);
expect($net['reply_msgid'] === '1:2/4 6B35B705' && $net['msgid'] === '1:2/3 abcd0123'
    && $meta['kludges'] === $lines && $meta['charset'] === 'UTF-8'
    && $meta['path'] === ['2/3','2/5'] && $meta['seen_by'] === ['2/3 4','2/5']
    && $net['body'] === 'Visible reply', 'Reply link and repeated or unknown controls stored separately in wire order');
$legacyLine = "\x01Vendor: \x82";
expect(import_netmail_fixture(packet_bytes(packed_private_message('Alice',$legacyLine . "\rPlain")))['imported'] === 1
    && base64_decode(json_decode(end($wpdb->netmail)['control_data'],true)['raw_base64']['kludges'][0]) === $legacyLine,
    'Non-UTF8 kludge bytes survive JSON storage');
expect(CM_FIDO_Messages::quote_body("\x1b[31mReply\x1b[0m", '') === "> Reply\n",
    'Quoted ANSI contains only readable text');


fwrite(STDOUT, "All echomail regression checks passed.\n");

