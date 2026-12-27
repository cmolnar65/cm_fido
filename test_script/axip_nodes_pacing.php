<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/worker/class-cm-fido-netrom-nodes-pacer.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

require_once dirname(__DIR__) . '/worker/cm-fido-axip-worker.php';

function get_option($key, $default = []) {
    global $port;
    return $key === 'cm_fido_settings' ? ['enable_packet_mail' => true] : ['port1' => $port];
}
$port = ['config_enabled' => 1, 'udp_ports' => [['port' => 10093]]];
$cfg = cm_fido_axip_load_config();
expect([$cfg['nodes_gap'], $cfg['nodes_min_quality'], $cfg['nodes_min_lifetime']] === [5,85,0], 'existing MAP settings retain default eligibility');
$port += ['nodes_gap'=>'2', 'nodes_min_quality'=>'99', 'nodes_min_lifetime'=>'300'];
$cfg = cm_fido_axip_load_config();
expect([$cfg['nodes_gap'], $cfg['nodes_min_quality'], $cfg['nodes_min_lifetime']] === [2,99,300], 'saved Port 1 settings load');
$port['nodes_gap'] = 0;
expect(cm_fido_axip_load_config()['nodes_gap'] === 5, 'zero cannot disable pacing');

$routes = new CM_FIDO_NETROM_Route_Engine('LOCAL', 200);
for ($i = 0; $i < 935; ++$i) {
    $routes->addManualNode("N$i", 'TEST', 'SOURCE', 180);
}
foreach ([6,7] as $size) {
    $maps = array_fill_keys(array_map(fn($i) => "K$i", range(1, $size)), true);
    $pacer = new CM_FIDO_NETROM_Nodes_Pacer();
    $stats = [];
    $builds = 0;
    $payloads = static function ($peer) use ($routes, &$builds) {
        ++$builds;
        return $routes->nodesBroadcastPayloads($peer);
    };
    $send = static function ($item) use (&$stats, &$now) {
        $stats[$item['peer']][] = [$now, $item['fragment'], strlen($item['payload'])];
        return true;
    };
    for ($now = 0; $now < 901; ++$now) {
        $pacer->tick($now, $maps, $payloads, $send);
    }
    $expected = array_map(fn($i) => [1 + 5 * ($i-1), $i, 238], range(1,85));
    expect($builds === $size && $stats === array_fill_keys(array_keys($maps), $expected),
        "$size partners each sent 935 destinations in 85 ordered fragments in 420 simulated seconds");
    $pacer->tick($now, $maps, $payloads, $send);
    expect($builds === 2 * $size, 'normal start-to-start cadence is 900 seconds');
}

$pacer = new CM_FIDO_NETROM_Nodes_Pacer(2);
$maps = ['BAD'=>true, 'GOOD'=>true];
$attempts = [];
$version = 'old';
$generate = static function () use (&$version) { return [$version, $version]; };
$send = static function ($item) use (&$attempts, &$now) {
    $attempts[] = [$now, $item['peer'], $item['fragment'], $item['payload']];
    return $item['peer'] !== 'BAD' || $now >= 61;
};
foreach ([0,1,2,3,4,60,61] as $now) {
    if ($now === 2) {
        $version = 'new';
        $pacer->request(2, 'GOOD');
    }
    $pacer->tick($now,$maps,$generate,$send);
}
expect($attempts === [[1,'BAD',1,'old'],[1,'GOOD',1,'old'],[3,'GOOD',2,'old'],[61,'BAD',1,'new']],
    'failed peer retries fresh after 60s while healthy peer finishes unchanged and coalesces polls');
unset($maps['BAD']);
$pacer->request(62,'GOOD');
$pacer->tick(62,$maps,$generate,$send);
$pacer->request(65,'GOOD');
$pacer->tick(65,$maps,$generate,$send);
expect($pacer->nextEligible('BAD') === null && $pacer->nextEligible('GOOD') === 962.0, 'stop drops pending fragments and repeated polls are throttled');

$maps = array_fill_keys(range(1,24),true);
$pacer = new CM_FIDO_NETROM_Nodes_Pacer(1);
$order = [];
$send = static function ($item) use (&$order) { $order[] = $item['peer']; return true; };
foreach ([0,1,1.1,1.99] as $t) $pacer->tick($t,$maps,$generate,$send);
expect(count($order) === 8, 'rolling one-second budget caps bursts even across multiple iterations');
$pacer->tick(2,$maps,$generate,$send,true);
expect(count($order) === 9, 'busy iteration yields after one fragment');
foreach ([2,3] as $t) $pacer->tick($t,$maps,$generate,$send);
expect($order === array_map('strval',range(1,24)), 'all waiting peers get a turn before a repeat');

$engine = new CM_FIDO_NETROM_Route_Engine('LOCAL', 200);
foreach ([['DEST','ONE','A',220],['DEST','TWO','B',150],['NOCALL','X','B',200],
    ['TEMP','##temp','B',200],['BAD-16','X','B',200],['LOW','X','B',90]] as $entry) {
    $engine->addManualNode(...$entry);
}
$alt = $engine->nodesBroadcastPayloads('A',11,100,4499,time()+9999);
expect(count($alt) === 1 && strlen($alt[0]) === 28 && str_contains($alt[0],'TWO'),
    'split horizon selects eligible manual alternate and filters temporary, invalid and low quality routes');
expect(strlen($engine->nodesBroadcastPayloads('DEST',11,100)[0]) === 7, 'never advertise a destination back to itself');
expect(strlen($engine->nodesBroadcastPayloads('A',11,100,0,null,['A'=>true])[0]) === 7, 'temporary next hops are excluded');
$learned = new CM_FIDO_NETROM_Route_Engine('LOCAL',200);
$frame = ['frame'=>str_repeat(' ',14)."\x03\xCF\xFFPEER  ", 'address_count'=>2,'destination'=>'NODES'];
$learned->handle($frame,'REMOTE');
$future = time()+4400;
expect(strlen($learned->nodesBroadcastPayloads('A',11,85,0,$future)[0]) === 28
    && strlen($learned->nodesBroadcastPayloads('A',11,85,120,$future)[0]) === 7
    && strlen($learned->nodesBroadcastPayloads('A',11,85,0,$future+120)[0]) === 7,
    'remaining lifetime floor applies to learned routes even before expiry sweep');
