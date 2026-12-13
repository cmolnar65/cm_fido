<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';

function get_option(string $name, $default = false) { return $default; }
function update_option(string $name, $value, $autoload = null): bool { return true; }
function wp_date(string $format, ?int $timestamp = null): string { return gmdate($format, $timestamp ?? time()); }
function cm_fido_axip_crc(string $bytes): int { return 0; }

final class CM_FIDO_Packet_Bulletins
{
    public static function outgoing_table(): string { return 'outgoing'; }
    public static function bulletin_deliveries_table(): string { return 'deliveries'; }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $failBatch = false;
    public array $ready = [];
    public array $batches = [];
    public array $selected = [];

    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_col(array $query): array
    {
        $this->batches[] = $query;
        $this->last_error = $this->failBatch ? 'Test database failure' : '';
        return $this->ready;
    }
    public function get_results(array $query): array
    {
        $this->selected[] = $query[1][2];
        return [];
    }
};

$peers = ['K1AAA-7', 'K1BBB-7'];
$routes = [];
foreach ($peers as $peer) {
    $routes[] = [
        'callsign' => strstr($peer, '-', true),
        'connect_script' => "C 1 $peer\nBBS",
        'enabled' => true,
        'fbb_blocked' => true,
        'send_new_without_poll' => true,
        'request_reverse' => true,
    ];
}
$events = [];
$log = static function (array $event) use (&$events): void { $events[] = $event; };
$send = static fn(...$args): bool => true;
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $send, $log);
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$attempts = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'lastAttempt');
if (PHP_VERSION_ID < 80100) {
    $attempts->setAccessible(true);
}
$now = time();
$attempts->setValue($forwarder, array_fill_keys($peers, ['forward' => $now, 'reverse' => $now]));

$forwarder->tick($routes, $engine, $peers, $send, [], null, true);
expect(count($wpdb->batches) === 1 && $wpdb->selected === [], 'two idle partners share one empty lookup');
expect($wpdb->batches[0][1] === [[
    CM_FIDO_Packet_Bulletins::outgoing_table(), 'K1AAA', 'K1BBB',
    CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(), 'K1AAA', 'K1BBB',
]], 'batch keys use the card callsigns for both queue tables');

$wpdb->ready = ['K1BBB'];
$forwarder->tick($routes, $engine, $peers, $send, [], null, true);
expect(count($wpdb->batches) === 2 && $wpdb->selected === ['K1BBB'], 'new queue work reaches the existing selector on the next pass');

$wpdb->failBatch = true;
$wpdb->ready = [];
$wpdb->selected = [];
$forwarder->tick($routes, $engine, $peers, $send, [], null, true);
expect($wpdb->selected === ['K1AAA', 'K1BBB'], 'batch query failure falls back to both original lookups');
expect(in_array('packet_fbb_queue_batch_lookup_failed', array_column($events, 'event'), true), 'batch fallback is logged');

$wpdb->selected = [];
$forwarder->tick($routes, $engine, $peers, $send);
expect(count($wpdb->batches) === 3 && $wpdb->selected === ['K1AAA', 'K1BBB'], 'disabled batching uses the original lookups');

$wpdb->selected = [];
$attempts->setValue($forwarder, [$peers[0] => ['forward' => $now, 'reverse' => 0]]);
$forwarder->tick([$routes[0]], $engine, $peers, $send, [$peers[0] => true], null, true);
expect(count($wpdb->batches) === 3 && $wpdb->selected === ['K1AAA'], 'a due reverse poll bypasses the batch lookup');

$backoffForwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', $send, $log, null, null, '', true);
$attempts->setValue($backoffForwarder, array_fill_keys($peers, ['forward' => $now, 'reverse' => $now]));
$defer = new ReflectionMethod(CM_FIDO_AX25_FBB_Forwarder::class, 'deferQueuedRetry');
if (PHP_VERSION_ID < 80100) {
    $defer->setAccessible(true);
}
for ($failure = 0; $failure < 6; $failure++) {
    $defer->invoke($backoffForwarder, $peers[0], 'test_failure');
}
$backoffEvents = array_filter($events, static fn(array $event): bool => $event['event'] === 'packet_fbb_queued_retry_backoff');
expect(array_column($backoffEvents, 'retry_after_seconds') === [30, 60, 120, 240, 300, 300], 'queued backoff doubles and caps at five minutes');

$wpdb->selected = [];
$backoffForwarder->tick($routes, $engine, $peers, $send);
expect($wpdb->selected === ['K1BBB'], 'a delayed peer does not prevent another partner from being checked');
$wpdb->selected = [];
$attempts->setValue($backoffForwarder, [$peers[0] => ['forward' => $now, 'reverse' => 0]]);
$backoffForwarder->tick([$routes[0]], $engine, $peers, $send, [$peers[0] => true]);
expect($wpdb->selected === ['K1AAA'], 'scheduled reverse polling bypasses queued backoff');
$wpdb->selected = [];
$attempts->setValue($backoffForwarder, [$peers[0] => ['forward' => $now, 'reverse' => $now]]);
$backoffForwarder->requestPoll('K1AAA', [$routes[0]], $peers, []);
$backoffForwarder->tick([$routes[0]], $engine, $peers, $send, [$peers[0] => true]);
expect($wpdb->selected === ['K1AAA'], 'a manual poll bypasses queued backoff');
