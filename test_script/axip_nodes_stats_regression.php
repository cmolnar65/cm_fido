<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-netrom-nodes-stats.php';
require_once __DIR__ . '/../worker/class-cm-fido-netrom-nodes-pacer.php';
require_once __DIR__ . '/../worker/cm-fido-ax25-link-engine.php';

function check_nodes(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

$peer = 'N2NOV-7';
$maps = [$peer => ['broadcast' => true]];
$stats = new CM_FIDO_NETROM_Nodes_Stats();
$pacer = new CM_FIDO_NETROM_Nodes_Pacer();
$snapshot = fn() => $stats->snapshot($maps, $maps, 192, $pacer, false, 0, 0, null);
$row = fn() => $snapshot()['peers'][$peer];
$tick = static function (int $time, bool $ok = true) use ($pacer, $maps, $stats): void {
    $pacer->tick($time, $maps, static fn() => ['private1', 'private2'],
        static function (array $item) use ($stats, $ok, $time): bool {
            $stats->record($item + ['route_entries' => $item['fragment'] === 1 ? 11 : 5], $ok, $time);
            return $ok;
        });
};
$tick(100);
check_nodes($row()['next'] === 101 && $row()['state'] === 'waiting', 'initial due time');
$tick(101);
$tick(111, false);
check_nodes($row()['next'] === 171 && $row()['failed'] === 1 && $row()['sent'] === 1
    && $row()['destinations'] === 11 && $row()['last_sent'] === 101, 'failed fragment preserves progress and reports retry');
$tick(171);
check_nodes($row()['completed'] === 1 && $row()['destinations'] === 16 && $row()['last_complete'] === 171
    && $row()['next'] === 1001, 'successful retry counted once and refresh scheduled from first fragment');
$pacer->request(181);
$tick(181);
$stats->interrupt($maps);
check_nodes($row()['interrupted'] === 0 && $row()['sent'] === 1 && $row()['next'] === 186, 'active snapshot survives refresh');
$stats->interrupt([]);
$stats->interrupt([]);
$legacy = $stats->snapshot($maps, $maps, 192, null, false, 205, 0, null);
check_nodes(!$legacy['independent'] && $legacy['peers'][$peer]['next'] === 205 && $row()['interrupted'] === 1
    && $row()['last_complete'] === 171, 'discard counted once and last completion retained across queue resets');
check_nodes($stats->snapshot($maps, [], 192, null, false, 0, 0, null)['peers'][$peer]['state'] === 'stopped'
    && $stats->snapshot($maps, $maps, 0, null, false, 0, 0, null)['peers'][$peer]['state'] === 'disabled',
    'stopped and zero quality peers are distinguishable');
$file = tempnam(sys_get_temp_dir(), 'nodes-status');
try {
    $engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, $file);
    $engine->publish($maps, [10093], [], [], [], [], $legacy);
    $json = file_get_contents($file);
    check_nodes(json_decode($json, true)['nodes_tx'] === $legacy && !str_contains($json, 'private'),
        'status file contains only outbound metrics, no payload');
} finally {
    unlink($file);
}

$pacer = new CM_FIDO_NETROM_Nodes_Pacer(60);
$stats = new CM_FIDO_NETROM_Nodes_Stats();
$time = time();
$payloads = static fn() => array_fill(0, 85, 'fragment');
$send = static function ($item) use ($stats, $time) {
    $stats->record($item + ['route_entries'=>11], true, $time);
    return true;
};
$pacer->tick($time-1, $maps, $payloads, $send);
$pacer->tick($time, $maps, $payloads, $send);
$live = $stats->snapshot($maps, $maps, 192, $pacer, false, 0, 0, null)['peers'][$peer];
check_nodes($live['remaining'] === 84 && $live['eta'] === $time+5040 && $live['expiry_warning'],
    'long projected broadcasts warn before local routes expire');
