<?php
declare(strict_types=1);

/** Offline AX/IP forwarding-drain and independent-peer regression. */
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-link-engine.php';
require_once dirname(__DIR__) . '/worker/cm-fido-ax25-fbb-forwarder.php';

function get_option(string $name, $default = false) { return $default; }
function update_option(string $name, $value, $autoload = null): bool { return true; }
function cm_fido_axip_crc(string $bytes): int
{
    $crc = 0xffff;
    foreach (unpack('C*', $bytes) as $byte) {
        $crc ^= $byte;
        for ($i = 0; $i < 8; $i++) {
            $crc = ($crc & 1) ? (($crc >> 1) ^ 0x8408) : ($crc >> 1);
        }
    }
    return $crc;
}
function check_stage(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

$frames = [];
$events = [];
$send = static function(string $peer, string $frame) use (&$frames): bool {
    $frames[] = [$peer, $frame];
    return true;
};
$log = static function(array $event) use (&$events): void { $events[] = $event; };
$engine = new CM_FIDO_AX25_Link_Engine('KO4YAW-7', 1, '', false, false);
$forwarder = new CM_FIDO_AX25_FBB_Forwarder('KO4YAW', static fn(string $peer, string $text): bool => true, $log);
$incoming = static fn(string $source, int $control): array => [
    'source' => $source, 'destination' => 'KO4YAW-7', 'address_count' => 2,
    'frame' => str_repeat("\0", 14) . chr($control),
];
$engine->handle($incoming('KC2NJV-8', 0x2f), 'KC2NJV-8', $send, $log);
$engine->handle($incoming('KE0GB-7', 0x2f), 'KE0GB-7', $send, $log);
check_stage($engine->sendApplication('KC2NJV-8', 'waiting for acknowledgment'), 'first peer queues data');
$engine->tick($send, $log);
$disconnects = new ReflectionProperty(CM_FIDO_AX25_FBB_Forwarder::class, 'disconnectWhenIdle');
if (PHP_VERSION_ID < 80100) $disconnects->setAccessible(true);
$disconnects->setValue($forwarder, ['KC2NJV-8' => true, 'KE0GB-7' => true]);
$forwarder->tick([], $engine, ['KC2NJV-8', 'KE0GB-7'], $send, draining: ['KC2NJV-8'=>true]);
check_stage($engine->isConnected('KC2NJV-8'), 'Port 1 keeps link open until pending data is acknowledged');
check_stage($engine->isDisconnecting('KE0GB-7'), 'second peer closes independently');
$pending = $disconnects->getValue($forwarder);
check_stage(isset($pending['KC2NJV-8']) && !isset($pending['KE0GB-7']), 'only the draining peer stays pending');
$engine->handle($incoming('KC2NJV-8', 0x21), 'KC2NJV-8', $send, $log);
$forwarder->tick([], $engine, ['KC2NJV-8', 'KE0GB-7'], $send, draining: ['KC2NJV-8'=>true]);
check_stage($engine->isDisconnecting('KC2NJV-8'), 'drained Port 1 link can close after acknowledgement');
check_stage(!isset($forwarder->autoConnectReservations()['KC2NJV-8']), 'configuration drain permits final reservation release');
echo "PASS: AX/IP FBB link drain checks\n";

putenv('CM_FIDO_AXIP_PEER_BYTES=4096');
putenv('CM_FIDO_AXIP_TOTAL_BYTES=8192');
$netrom = [];
$pressure = new CM_FIDO_AXIP_Pressure(fn()=>$engine->pendingBytes(),static function () use (&$netrom) { return $netrom; });
$engine->setPressure($pressure);
foreach (['KO4YAW-15','K0NEW-1','K0NEW-2'] as $peer) $engine->handle($incoming($peer,0x2f),$peer,$send,$log);
check_stage($engine->sendApplication('KO4YAW-15',str_repeat('a',4000)), 'direct application queue accepts complete write');
$before = $engine->pendingBytes();
check_stage(!$engine->sendApplication('KO4YAW-15',str_repeat('b',100)) && $engine->pendingBytes()===$before
    && !$engine->sendApplication('KO4YAW-15','x'), 'blocked peer refuses whole writes until low watermark');
check_stage($engine->sendApplication('K0NEW-1','x'), 'second station progresses under peer pressure');
$netrom = ['K0NET'=>4050];
check_stage(!$engine->sendApplication('K0NEW-2',str_repeat('x',200)), 'shared NET/ROM and direct byte limit');
$netrom = [];
check_stage($engine->sendApplication('K0NEW-2','x') && $pressure->refused()===3, 'global low watermark resumes writes');
$engine->transportClosed('KO4YAW-15',$log);
check_stage($engine->pendingBytes()['KO4YAW-15']===0,'transport closure returns queued byte capacity');
