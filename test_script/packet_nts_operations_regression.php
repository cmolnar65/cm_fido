<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-packet-nts.php';
require_once __DIR__ . '/../includes/class-cm-fido-packet-nts-operations.php';

function check(bool $ok, string $label): void
{
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        exit(1);
    }
}
function user_can(int $user, string $capability): bool { return $user === 1 && $capability === 'manage_options'; }
function sanitize_textarea_field(string $text): string { return strip_tags($text); }
function sanitize_text_field(string $text): string { return strip_tags($text); }

final class CM_FIDO_Packet_Bulletins
{
    public static function deferred_table(): string { return 'traffic'; }
    public static function outgoing_table(): string { return 'outbox'; }
}

final class NTSOperationsDatabase
{
    public string $prefix = 'wp_';
    public array $writes = [];
    public array $transactions = [];
    public string $queueState = 'ready_route';
    public bool $eventFails = false;

    public function prepare(string $sql, ...$values): string
    {
        return preg_replace_callback('/%i/', static function () use (&$values): string {
            return (string) array_shift($values);
        }, $sql);
    }
    public function query(string $sql): int { $this->transactions[] = $sql; return 1; }
    public function get_row(string $sql): object
    {
        if (str_contains($sql, 'FROM outbox')) {
            return (object) ['id' => 9, 'state' => $this->queueState];
        }
        return (object) ['state' => 'pending', 'bid_key' => 'FIXTURE', 'received_at' => '2020-01-01 08:00:00'];
    }
    public function update(string $table, array $update, array $where): int { $this->writes[$table] = $update; return 1; }
    public function insert(string $table, array $row): int|false
    {
        $this->writes[$table] = $row;
        return $this->eventFails ? false : 1;
    }
}

$parser = CM_FIDO_Packet_NTS_Operations::preamble("MID: DATA\r\n\r\nR: @:NODE\r7 P HXCD HXB2 N0ABC");
check($parser === ['number' => '7', 'precedence' => 'P', 'hx' => ['C' => '', 'D' => '', 'B' => '2'], 'origin' => 'N0ABC'],
    'parses combined HX and preserves numeric instructions through an envelope');
check(CM_FIDO_Packet_NTS_Operations::preamble("BODY\r7 P HXB2 N0ABC") === [], 'never scans body text for precedence');
check(CM_FIDO_Packet_NTS_Operations::utc('2024-02-29T12:02') === 1709208120
    && CM_FIDO_Packet_NTS_Operations::utc('2026-02-29 12:02:00') === null, 'UTC intake rejects invalid dates');
check(CM_FIDO_Packet_NTS_Operations::deadlines('P', 7200, 3600, null, ['B' => '1'])
    === ['relay_due' => 14400, 'transit_due' => 10800, 'hxb_due' => 7200],
    'Priority and HXB deadlines use their respective clocks');
check(CM_FIDO_Packet_NTS_Operations::deadlines('EMERGENCY', 7200, null, null, [])
    === ['relay_due' => 9000], 'unknown filing time does not create a fabricated end-to-end target');
check(CM_FIDO_Packet_NTS_Operations::deadlines('C', 7200, 3600, 8000, ['B' => ''])
    === ['transit_due' => 176400], 'attempt closes the local relay clock but leaves end-to-end deadline');

$input = ['occurred' => '2020-01-01T08:15:00', 'mode' => 'CW', 'station' => 'N0ABC', 'net' => 'Fixture net'];
$wpdb = new NTSOperationsDatabase();
check(!CM_FIDO_Packet_NTS_Operations::save(1, 2, 'handoff', $input) && !$wpdb->transactions, 'non-admin cannot record a handoff');
$wpdb->queueState = 'in_transfer';
check(!CM_FIDO_Packet_NTS_Operations::save(1, 1, 'handoff', $input) && !$wpdb->writes
    && $wpdb->transactions === ['START TRANSACTION', 'ROLLBACK'], 'handoff leaves an in-flight FBB claim untouched');
$wpdb = new NTSOperationsDatabase();
check(CM_FIDO_Packet_NTS_Operations::save(1, 1, 'handoff', $input) && $wpdb->writes['outbox']['state'] === 'cancelled'
    && $wpdb->writes['traffic']['state'] === 'relayed_net'
    && $wpdb->writes['wp_cm_fido_packet_nts_events']['event_at'] === '2020-01-01 08:15:00'
    && in_array('COMMIT', $wpdb->transactions, true), 'accepted handoff records UTC and cancels the waiting queue in one transaction');
$wpdb = new NTSOperationsDatabase();
$wpdb->eventFails = true;
check(!CM_FIDO_Packet_NTS_Operations::save(1, 1, 'handoff', $input) && !in_array('COMMIT', $wpdb->transactions, true),
    'failed audit write rolls back the handoff');
$wpdb = new NTSOperationsDatabase();
check(CM_FIDO_Packet_NTS_Operations::save(1, 1, 'cancel', $input + ['note' => 'Disposition fixture'])
    && $wpdb->writes['outbox']['state_detail'] === 'nts_operator_cancelled'
    && $wpdb->writes['traffic']['state'] === 'cancelled',
    'operator cancellation is distinct from an alternate relay');
