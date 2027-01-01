<?php
/** Run with: php test_script/packet_bulletin_fanout.php */

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-bulletins.php';

function expect_same(array $actual, array $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$label}\n" . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

$card = [
    'enabled' => true, 'fbb_blocked' => true, 'personal_only' => false,
    'bulletin_routes' => ['TEST'], 'hierarchical_routes' => "WW\nEU",
];
$routes = [
    ['callsign' => 'N2NOV', 'at_callsign' => 'N2NOV-7'] + $card,
    ['callsign' => 'KO4YAW', 'connect_script' => "C 1 KO4YAW-15\nBBS"] + $card,
    ['callsign' => 'KE0GB', 'hierarchical_routes' => 'NOAM'] + $card,
    ['callsign' => 'NC8Q', 'enabled' => false] + $card,
    ['callsign' => 'K7EK', 'personal_only' => true] + $card,
    ['callsign' => 'N0HI', 'bulletin_routes' => ['OTHER']] + $card,
];

$select = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'bulletin_forwarding_partners');
$select->setAccessible(true);
expect_same($select->invoke(null, 'TEST', 'WW', '', $routes), ['N2NOV', 'KO4YAW'],
    'all enabled cards matching the area and distribution are selected');
expect_same($select->invoke(null, 'TEST', 'USA.NOAM', '', $routes), ['KE0GB'],
    'hierarchical distributions match a full suffix component');
expect_same($select->invoke(null, 'TEST', 'XNOAM', '', $routes), [],
    'a partial distribution component does not match');
expect_same($select->invoke(null, 'TEST', '', '', $routes), ['N2NOV', 'KO4YAW', 'KE0GB'],
    'a bulletin without an explicit distribution uses the area subscription');
expect_same($select->invoke(null, 'TEST', 'WW', "R:261207/2110Z @:N2NOV.#RICH.NY.USA.NOAM\nR:261207/2111Z @KO4YAW-15", $routes), [],
    'routing history suppresses a base callsign and a connect-script peer');
expect_same($select->invoke(null, 'TEST', 'WW', 'R:261207/2110Z @:N2NOV.#RICH.NY.USA.NOAM $:123_KO4YAW', $routes), ['KO4YAW'],
    'only the routing station, not the BID, suppresses a delivery');
expect_same($select->invoke(null, 'TEST', 'N2NOV-7', '', $routes), ['N2NOV'],
    'a directed bulletin can match the card AT address');

$distributionCards = [
    ['callsign' => 'N2NOV', 'bulletin_routes' => [], 'bulletins_by_distribution' => true] + $card,
    ['callsign' => 'KO4YAW', 'bulletin_routes' => ['OTHER'], 'bulletins_by_distribution' => true] + $card,
    ['callsign' => 'K7EK', 'bulletin_routes' => [], 'bulletins_by_distribution' => true, 'personal_only' => true] + $card,
    ['callsign' => 'NC8Q', 'bulletin_routes' => []] + $card,
];
expect_same($select->invoke(null, 'NEWAREA', 'WW', '', $distributionCards), ['N2NOV', 'KO4YAW'],
    'distribution-only cards fan out to matching peers across area tags');
expect_same($select->invoke(null, 'NEWAREA', '', '', $distributionCards), [],
    'distribution-only cards require an explicit distribution');
expect_same($select->invoke(null, 'NEWAREA', 'XWW', '', $distributionCards), [],
    'distribution-only cards still reject a non-matching distribution');
expect_same($select->invoke(null, 'NEWAREA', 'WW', 'R:261207/2110Z @:N2NOV', $distributionCards), ['KO4YAW'],
    'distribution-only cards still exclude a peer in the routing trace');
expect_same($select->invoke(null, 'NEWAREA', 'WW', '', $distributionCards, true), [],
    'distribution-only cards still require opt-in to relay received bulletins');

require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';
define('OBJECT_K', 'OBJECT_K');

function current_time(string $type, bool $utc): string { return '2026-12-08 14:00:00'; }
function sanitize_text_field(string $value): string { return trim($value); }
function get_option(string $key, $default = false) { return $default; }
function wp_generate_uuid4(): string { return 'test-claim'; }

final class FanoutDatabase
{
    public string $prefix = 'test_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $outbox = [];
    public array $deliveries = [];
    public int $bidUpdates = 0;

    public function insert(string $table, array $values): int
    {
        if ($table === CM_FIDO_Packet_Bulletins::outgoing_table()) {
            if (isset($this->outbox[$values['bid_key']])) {
                return 0;
            }
            $this->outbox[$values['bid_key']] = $values + ['id' => ++$this->insert_id];
            return 1;
        }
        $this->deliveries[$values['outgoing_id']][$values['route_peer']] = $values;
        return 1;
    }
    public function prepare(string $sql, ...$args): array { return $args; }
    public function get_results(array $ids, string $format = ''): array
    {
        if ($format === '' && $ids[0] === CM_FIDO_Packet_Bulletins::bulletin_deliveries_table()) {
            $peer = $ids[3];
            $rows = [];
            foreach ($this->outbox as $row) {
                if (($this->deliveries[$row['id']][$peer]['state'] ?? '') === 'ready_route') {
                    $rows[] = (object) ($row + ['delivery_peer' => $peer]);
                }
            }
            return $rows;
        }
        return array_map(static fn(array $row): object => (object) $row, $this->deliveries[$ids[1]] ?? []);
    }
    public function update(string $table, array $changes, array $where): int
    {
        if ($table === CM_FIDO_Packet_Bulletins::bids_table()) {
            ++$this->bidUpdates;
            return 1;
        }
        if ($table === CM_FIDO_Packet_Bulletins::outgoing_table()) {
            foreach ($this->outbox as &$row) {
                if ($row['id'] === $where['id']) {
                    $row = array_replace($row, $changes);
                    return 1;
                }
            }
            return 0;
        }
        $row = &$this->deliveries[$where['outgoing_id']][$where['route_peer']];
        if ($where !== array_intersect_key($row, $where)) {
            return 0;
        }
        $row = array_replace($row, $changes);
        return 1;
    }
}

$wpdb = new FanoutDatabase();
$card['forward_received_bulletins'] = true;
$relayRoutes = [
    ['callsign' => 'N2NOV'] + $card,
    ['callsign' => 'K7EK'] + $card,
    ['callsign' => 'GB7RJJ', 'bulletin_routes' => [], 'bulletins_by_distribution' => true] + $card,
    ['callsign' => 'KE0GB', 'connect_script' => "C 1 KE0GB-7\nBBS"] + $card,
    ['callsign' => 'NC8Q', 'forward_received_bulletins' => false] + $card,
];
$body = "R:261207/2110Z 42@KE0GB-7.CO.USA.NOAM\r\nPrivate fixture bytes: \x82\r\n";
$message = [
    'bid' => 'RELAY1', 'area' => 'TEST', 'distribution' => 'WW', 'from' => 'TESTER',
    'subject' => 'Fixture', 'date' => '2026/12/07 21:10', 'source_peer' => 'N2NOV-7',
    'body' => $body, 'b2_headers' => '',
];
expect_same([CM_FIDO_Packet_Bulletins::queue_received_bulletin($message, 'KO4YAW-7', $relayRoutes)], [true],
    'the received bulletin queues under its original BID');
expect_same(array_keys($wpdb->deliveries[1]), ['K7EK', 'GB7RJJ'],
    'relay skips the ingress, a numbered routing hop, and a partner without opt-in');
expect_same([CM_FIDO_Packet_Bulletins::queue_received_bulletin(array_replace($message, [
    'bid' => 'RELAY2', 'body' => "R:261208/1400Z @:KO4YAW-1\r\n" . $body,
]), 'KO4YAW-7', $relayRoutes), count($wpdb->outbox)], [true, 1], 'a return loop never enters the relay queue');

$row = (object) ($wpdb->outbox['RELAY1'] + ['delivery_peer' => 'K7EK']);
$raw = $row->raw_message;
[$headers, $wireBody] = explode("\r\n\r\n", $raw, 2);
expect_same([substr($wireBody, strpos($wireBody, "\r\n") + 2), substr_count($wireBody, '@:KO4YAW-7'),
    str_contains($headers, "To: TEST@WW\r\n"), str_ends_with($headers, 'Body: ' . strlen($wireBody))],
    [$body, 1, true, true], 'the wire body retains the exact original bytes with one new routing hop');

$message['bid'] = 'RELAY3';
$message['b2_headers'] = "MID: RELAY3\nType: Bulletin\nTo: TEST@WW\nFrom: TESTER\nDate: 2026/12/07 21:10\nSubject: Fixture\nX-Test: keep\nBody: " . strlen($body);
expect_same([CM_FIDO_Packet_Bulletins::queue_received_bulletin($message, 'KO4YAW-7', $relayRoutes)], [true],
    'a received B2 envelope queues without changing its BID');
[$b2Headers, $b2Body] = explode("\r\n\r\n", $wpdb->outbox['RELAY3']['raw_message'], 2);
expect_same([str_contains($b2Headers, "X-Test: keep\r\n"), str_ends_with($b2Headers, 'Body: ' . strlen($b2Body)),
    substr($b2Body, strpos($b2Body, "\r\n") + 2)], [true, true, $body],
    'B2 relay preserves extension headers and updates the exact body size');

$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(): bool => true, static function (): void {});
$next = new ReflectionMethod($forwarder, 'nextMessage');
$next->setAccessible(true);
$nextRow = $next->invoke($forwarder, 'GB7RJJ', ['script_types' => 'B'] + $relayRoutes[2], $relayRoutes, 'GB7RJJ-7');
expect_same([$nextRow->bid_key ?? null, $nextRow->route_peer ?? null], ['RELAY1', 'GB7RJJ'],
    'the FBB worker selects a queued distribution-only delivery with a blank area list');

require_once dirname(__DIR__) . '/worker/class-cm-fido-fbb-decoder.php';
$encoder = new CM_FIDO_FBB_Encoder();
$decoder = new CM_FIDO_FBB_Decoder();
$offer = new ReflectionMethod($forwarder, 'sendProposal');
$claim = new ReflectionMethod($forwarder, 'markInTransfer');
$finish = new ReflectionMethod($forwarder, 'finishMessage');
foreach ([$offer, $claim, $finish] as $method) {
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
}
foreach (['FA' => $wireBody, 'FB' => $wireBody, 'FC' => $raw] as $mode => $wire) {
    $state = ['message' => $row, 'mode' => $mode];
    $offer->invokeArgs($forwarder, ['K7EK-6', &$state]);
    expect_same([str_contains($state['proposal_line'], ' RELAY1 '), $state['wire_payload']],
        [true, $encoder->encode($wire, $mode !== 'FB', $mode !== 'FB')], "{$mode} offers the original BID and the correct body or B2 envelope");
}
$localBody = "Locally posted text\r\n> Quoted line\r\n";
$localHeaders = "MID: LOCAL1\r\nTO: TEST@WW\r\nFROM: TESTER\r\nSUBJECT: Local\r\nTYPE: BULLETIN\r\nBODY: " . strlen($localBody);
$local = (object) [
    'id' => 9, 'from_user_id' => 1, 'created_at' => '2026-12-13 14:39:48',
    'bid_key' => 'LOCAL1', 'message_type' => 'B', 'area_tag' => 'TEST',
    'route_target' => 'WW', 'from_callsign' => 'TESTER', 'subject' => 'Local',
    'raw_message' => $localHeaders . "\r\n\r\n" . $localBody,
];
$localWire = "R:261213/1439Z @:KO4YAW $:LOCAL1\r\n\r\n" . $localBody;
$localB2 = substr($localHeaders, 0, strrpos($localHeaders, 'BODY:')) . 'BODY: ' . strlen($localWire)
    . "\r\n\r\n" . $localWire;
foreach (['FA' => $localWire, 'FB' => $localWire, 'FC' => $localB2] as $mode => $wire) {
    $state = ['message' => $local, 'mode' => $mode];
    $offer->invokeArgs($forwarder, ['K7EK-6', &$state]);
    $length = strlen($wire);
    $expectedPayload = $encoder->encode($wire, $mode !== 'FB', $mode !== 'FB');
    $expectedProposal = $mode === 'FC'
        ? 'FC EM LOCAL1 ' . $length . ' ' . strlen($expectedPayload) . " 0\r"
        : "$mode B TESTER WW TEST LOCAL1 $length\r";
    expect_same([$state['proposal_line'], $decoder->decode($state['wire_payload'], $mode !== 'FB', $mode !== 'FB', 65536)],
        [$expectedProposal, $wire],
        "Local $mode sends the origin trace with the correct body and proposal size");
}

foreach ([$local, $row] as $bulletin) {
    $state = ['message' => $bulletin, 'mode' => 'MBL'];
    $offer->invokeArgs($forwarder, ['K7EK-6', &$state]);
    $expectedBody = $bulletin === $local ? $localWire : $wireBody;
    expect_same([$state['mbl_body']], [rtrim(str_replace("\r\n", "\r", $expectedBody), "\r") . "\r"],
        'MBL sends the bulletin trace without an extra hop');
}

expect_same([$claim->invoke($forwarder, $row)], [true], 'the first peer claims only its own relay delivery');
$finish->invoke($forwarder, 'K7EK-6', ['message' => $row], 'forwarded');
expect_same([$wpdb->deliveries[1]['K7EK']['state'], $wpdb->deliveries[1]['GB7RJJ']['state'], $wpdb->bidUpdates],
    ['sent', 'ready_route', 0], 'the acknowledgment leaves the other peer pending and the received BID untouched');
$sync = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'sync_bulletin_deliveries');
if (PHP_VERSION_ID < 80100) {
    $sync->setAccessible(true);
}
expect_same([$sync->invoke(null, $row, $relayRoutes), count($wpdb->deliveries[1]), $wpdb->deliveries[1]['K7EK']['state']],
    [true, 2, 'sent'], 'queue reconciliation does not duplicate a delivery or reset an acknowledged peer');

$sessions = new ReflectionProperty($forwarder, 'sessions');
if (PHP_VERSION_ID < 80100) {
    $sessions->setAccessible(true);
}
$second = (object) ($wpdb->outbox['RELAY1'] + ['delivery_peer' => 'GB7RJJ']);
foreach (['=' => 'deferred', 'E' => 'held'] as $reply => $expected) {
    $sessions->setValue($forwarder, ['GB7RJJ-7' => [
        'phase' => 'proposal_sent', 'message' => $second, 'buffer' => '',
    ]]);
    $forwarder->handleInformation('GB7RJJ-7', "FS $reply\r");
    expect_same([$wpdb->deliveries[1]['GB7RJJ']['state'], $wpdb->deliveries[1]['K7EK']['state']],
        [$expected, 'sent'], "FS $reply handles only its own delivery");
    $sync->invoke(null, $row, $relayRoutes);
    expect_same([$wpdb->deliveries[1]['GB7RJJ']['state']],
        [$expected === 'held' ? 'held' : 'ready_route'], "FS $reply retains the correct retry policy");
}

$wpdb->deliveries[1]['GB7RJJ']['state'] = 'expired';
expect_same([$sync->invoke(null, $row, $relayRoutes), $wpdb->deliveries[1]['GB7RJJ']['state'],
    $wpdb->outbox['RELAY1']['state']], [true, 'expired', 'completed'],
    'reconciliation preserves an expired delivery and distinguishes a partly delivered bulletin');
