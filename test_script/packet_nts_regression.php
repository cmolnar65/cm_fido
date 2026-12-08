<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-packet-nts.php';

function current_time(string $format, bool $gmt): string { return '2026-12-08 15:00:00'; }
function check(bool $result, string $description): void
{
    echo ($result ? 'PASS: ' : 'FAIL: ') . $description . "\n";
    if (!$result) {
        exit(1);
    }
}

$enabled = ['enabled' => 1, 'fbb_blocked' => 1, 'forward_nts' => 1];
$local = ['callsign' => 'TESTA', 'to_calls' => '01*', 'nts_pickup_only' => 1] + $enabled;
$exact = ['callsign' => 'TESTB', 'to_calls' => "01234\n!01235"] + $enabled;
$fallback = ['callsign' => 'TESTC', 'at_callsign' => 'NTSMA'] + $enabled;
$wild = ['callsign' => 'TESTD', 'at_callsign' => 'NTS*'] + $enabled;
$disabled = ['callsign' => 'TESTE', 'to_calls' => '01234', 'forward_nts' => 0] + $enabled;
$routes = [$disabled, $wild, $fallback, $local, $exact];
check(CM_FIDO_Packet_NTS::route('01234', 'NTSMA', '', $routes)['callsign'] === 'TESTB', 'postal specificity and leading zero survive');
check(CM_FIDO_Packet_NTS::route('01234', 'NTSMA', "R: X @:TESTB-7.EXAMPLE\r", $routes)['callsign'] === 'TESTA', 'routing history excludes that station and selects pickup');
check(CM_FIDO_Packet_NTS::route('01235', 'NTSMA', '', [$exact, $wild, $fallback])['callsign'] === 'TESTC', 'postal exclusion and exact AT fallback');
check(CM_FIDO_Packet_NTS::route('01234', 'NTSMA', '', [$disabled]) === null, 'explicit partner opt-in');
$opaque = "R: X @:OLDHOP\r\nRAW-BYTES\r\n  \r\n";
$row = (object) ['bid_key' => 'FIXTURE01', 'from_field' => 'ORIGIN', 'to_field' => '01234@NTSMA',
    'at_route' => 'NTSMA', 'subject' => 'Fixture', 'raw_message' => $opaque, 'source_map_peer' => 'SOURCE-7',
    'received_at' => '2026-12-08 15:00:00'];
$record = CM_FIDO_Packet_NTS::relayRecord($row, 'LOCAL');
check($record !== null && str_ends_with($record['raw_message'], $opaque)
    && str_contains($record['raw_message'], "\r\nType: Traffic\r\n")
    && str_contains($record['raw_message'], "To: 01234@NTSMA\r\n"), 'traffic envelope wraps the exact received bytes');
check(CM_FIDO_Packet_NTS::visited($record['route_lines'], 'SOURCE'), 'source link is excluded even without a received R line');
$row->raw_message = $record['raw_message'];
check(CM_FIDO_Packet_NTS::relayRecord($row, 'LOCAL') === null, 'local loop blocks rewrapping the envelope');

require_once __DIR__ . '/../worker/cm-fido-ax25-fbb-forwarder.php';
function get_option(string $name, $default = false) { return $default; }

$proposal = new ReflectionMethod(CM_FIDO_AX25_FBB_Forwarder::class, 'sendProposal');
foreach (['FB', 'FA', 'FC'] as $mode) {
    $wire = '';
    $sender = new CM_FIDO_AX25_FBB_Forwarder('LOCAL', static function (string $peer, string $bytes) use (&$wire): bool {
        $wire .= $bytes;
        return true;
    }, static function (array $event): void {});
    $state = ['mode' => $mode, 'message' => (object) ($record + ['route_peer' => 'TESTA'])];
    $proposal->invokeArgs($sender, ['TESTA', &$state]);
    $line = strtok($wire, "\r");
    $expected = $mode === 'FC' ? 'FC EM FIXTURE01 ' : $mode . ' T ORIGIN NTSMA 01234 FIXTURE01 ';
    $payload = $state['wire_payload'] ?? '';
    $decoder = new CM_FIDO_FBB_Encoder();
    $binary = $mode !== 'FB';
    check(str_starts_with($line, $expected) && $payload !== ''
        && $decoder->encode($mode === 'FC' ? $record['raw_message'] : CM_FIDO_Packet_NTS::radiogram($record['raw_message']), $binary, $binary) === $payload,
        $mode . ' emits the traffic proposal and the correct envelope or raw body');
}
