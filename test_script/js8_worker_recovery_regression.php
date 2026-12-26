<?php
declare(strict_types=1);
/** Local sockets and a disposable ledger only. No RF or external endpoints. */
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
require __DIR__ . '/fixtures/js8_outbox_db.php';
require __DIR__ . '/fixtures/js8_worker_options.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
require __DIR__ . '/../worker/class-cm-fido-js8net-port.php';
require __DIR__ . '/../worker/class-cm-fido-js8-worker-state.php';
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
function wp_generate_uuid4(): string { return bin2hex(random_bytes(16)); }
function verify(bool $ok, string $name): void {
    if (!$ok) { throw new RuntimeException($name); }
    echo "PASS: $name\n";
}
use CM_FIDO_JS8_Relay_Outbox as Outbox;
use CM_FIDO_JS8_Worker_State as State;
$wpdb = new JS8OutboxDB();
$now = time();
$job = ['id'=>'interactive', 'port'=>7, 'expires'=>$now+180, 'command'=>'SNR?'];
$route = ['kind'=>'direct', 'path'=>['KO4YAW','XX9XXX']];
$id = Outbox::add($job, $route, $now);
$accept = static fn(int $port): bool => $port === 7;
$first = Outbox::takeInteractive($now, $accept);
verify($first['relay_number'] === $id && Outbox::takeInteractive($now, $accept) === null, 'one active worker claim');
$owner = new ReflectionProperty(Outbox::class, 'owner');
$owner->setValue(null, null); // simulate restart after worker.lock handoff
$second = Outbox::takeInteractive($now+1, $accept);
verify($first['claim_owner'] !== $second['claim_owner'] && $second['command'] === 'SNR?', 'restart reclaims preflight body');
$owner->setValue(null, $first['claim_owner']);
verify(!Outbox::update($job['id'], 'SUBMITTING', $now+1), 'stale worker cannot submit');
$owner->setValue(null, $second['claim_owner']);
Outbox::releaseInteractive($second, $now+2);
verify(Outbox::takeInteractive($now+3, $accept)['id'] === 'interactive', 'disconnected preflight can resume');
verify(Outbox::takeInteractive($now+3, static fn()=>false, true) === null, 'busy worker retains its active claim');
verify(Outbox::takeInteractive($now+3, $accept, true)['id'] === 'interactive', 'idle worker can recover after failed claim release');
verify(Outbox::update($job['id'], 'SUBMITTING', $now+4), 'durable submission barrier');
$owner->setValue(null, null);
verify(Outbox::takeInteractive($now+5, $accept) === null && !str_contains($wpdb->raw, 'SNR?'), 'uncertain submission never replayed');
Outbox::add(['id'=>'expired'] + $job, $route, $now);
Outbox::takeInteractive($now+6, $accept);
$owner->setValue(null, null);
verify(Outbox::takeInteractive($now+181, $accept) === null && str_contains($wpdb->raw, 'queue_expired'), 'expired claim not reclaimed');
$wpdb->raw = '[]';
verify(Outbox::next(7, $now) === null, 'idle auto queue');
Outbox::add(['automatic'=>true] + $job, $route + ['fingerprint'=>'abcd'], $now);
verify(Outbox::next(7, $now)['id'] === 'interactive', 'changed live option invalidates idle cache');
$wpdb->raw = '[]';
$card = ['driver'=>'js8modem','host'=>'127.0.0.1','tcpport'=>2442,'portnum'=>7,'channel'=>0,
    'enabled'=>1,'listen_only'=>0,'radio_log_enabled'=>false,'js8_relay'=>['forward'=>true,'return_ack'=>true]];
$system = ['enable_packet_mail'=>true];
verify(State::valid($system, [7=>$card], []) && !State::valid($system, '', []) && !State::valid($system, [''], [])
    && !State::valid(null, [], []), 'invalid option snapshots fail closed');
$file = CM_FIDO_JS8_STATE_DIR . '/relay.json';
$row = ['fingerprint'=>'f','role'=>'relay','port'=>7,'time'=>$now,'expires'=>$now+300,'dedup_until'=>$now+300,
    'return_until'=>$now+300,'stage'=>'waiting','pending'=>'XX9XXX>MSG TEST'];
file_put_contents($file, json_encode([$row, ['stage'=>'return_waiting'] + $row]));
$port = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$pending = static fn() => count(array_column(json_decode(file_get_contents($file), true), 'pending'));
$port->heartbeatTick($now, $card, false);
verify($pending() === 2, 'modem initialization preserves pending relay and ACK');
$port->heartbeatTick($now+1, [], false, null, false);
verify($pending() === 2, 'unreadable configuration preserves relay and ACK');
$card['js8_relay']['return_ack'] = false;
$port->heartbeatTick($now+2, $card, false);
verify($pending() === 1, 'explicit ACK revocation removes only return');
$port->heartbeatTick($now+3, [], false);
verify($pending() === 0, 'explicit port removal cancels waiting relay');

$server = stream_socket_server('tcp://127.0.0.1:0');
$card['tcpport'] = (int) explode(':', stream_socket_get_name($server, false))[1];
$card['driver'] = 'js8';
$card['listen_only'] = 1;
$port = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$netCard = ['driver'=>'js8net', 'host'=>'localhost', 'portnum'=>8] + $card;
$net = new CM_FIDO_JS8Net_Port($netCard);
$port->tick(microtime(true));
$net->tick(microtime(true));
verify($port->status()['connecting'] && $net->status()['connecting'], 'two ports start without waiting for completion');
$peer = stream_socket_accept($server, 1);
fwrite($peer, json_encode(['type'=>'TX.FRAME','value'=>'LIVE PORT']) . "\n");
for ($i=0; $i<200; ++$i) {
    $port->tick(microtime(true));
    $net->tick(microtime(true));
    if ($port->monitor()['latest'] && !$net->status()['connecting']) { break; }
    usleep(5000);
}
verify(in_array('TX.FRAME LIVE PORT', array_column($port->monitor()['events'], 'js8'), true), 'active port receives during parallel connection');
$web = stream_socket_accept($server, 1);
stream_set_timeout($web, 1);
verify(str_starts_with((string) fgets($web), 'GET /ws '), 'async DNS and WebSocket upgrade');
$net->checkSettings(['tcpport'=>1] + $netCard, microtime(true));
$port->heartbeatTick($now, ['enabled'=>0] + $card, false);
$port->tick(microtime(true)+10);
$net->tick(microtime(true)+10);
foreach ([$port,$net] as $backend) {
    verify(!(new ReflectionProperty($backend,'socket'))->getValue($backend) && !$backend->status()['connecting'],
        $backend->status()['driver'] . ' disabled endpoint closed and reconnect suppressed');
}

$versions = [];
$snapshot = $port->monitor();
$path = CM_FIDO_JS8_STATE_DIR . '/monitor.json';
$writes = 0;
for ($i=0; $i<3600; ++$i) {
    if (State::monitorChanged($versions, 7, $snapshot, $path)) {
        file_put_contents($path, json_encode($snapshot));
        ++$writes;
    }
}
verify($writes === 1, '3600 idle status cycles publish one monitor snapshot');
++$snapshot['latest'];
verify(State::monitorChanged($versions, 7, $snapshot, $path), 'new event triggers publication');
$snapshot['generation'] = 'replacement';
verify(State::monitorChanged($versions, 7, $snapshot, $path), 'new generation triggers publication');
unlink($path);
verify(State::monitorChanged($versions, 7, $snapshot, $path), 'missing idle monitor recreated');
