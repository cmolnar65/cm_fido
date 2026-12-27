<?php
/** Offline monitor fixture: no radio, network, WordPress database, or archive writes. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
require __DIR__ . '/fixtures/js8_worker_options.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
$count = 0;
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    ++$GLOBALS['count'];
}
function setField(object $object, string $name, $value): void {
    (new ReflectionProperty($object, $name))->setValue($object, $value);
}
$now = time();
$card = ['portnum'=>7, 'driver'=>'js8', 'enabled'=>1, 'host'=>'localhost', 'tcpport'=>2442, 'listen_only'=>false,
    'js8_heartbeat_interval'=>5, 'radio_log_enabled'=>false];
$worker = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$method = new ReflectionMethod($worker, 'receive');
$socket = fopen('php://temp', 'w+');
setField($worker,'socket',$socket);
setField($worker,'listenOnly',false);
setField($worker,'interval',5);
setField($worker,'checks',['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
    'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
    'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']]);
$complete = new ReflectionMethod($worker,'completeHeartbeat');
$lines = static fn() => array_column($worker->monitor()['events'], 'js8');
$hbLines = static fn() => array_values(array_filter($lines(), static fn($s) => str_starts_with($s, 'HB ')));
foreach (['manual','scheduled'] as $kind) {
    $now += 30;
    ftruncate($socket,0); rewind($socket);
    setField($worker,'job',['kind'=>$kind]);
    $complete->invoke($worker,$now,$card);
    rewind($socket); $command=json_decode(stream_get_contents($socket),true);
    check($command['type']==='STATION.SEND_HB','native heartbeat API request');
    check(in_array('TX requested ('.$kind.') KO4YAW: @HB HEARTBEAT DM79',$lines(),true),'heartbeat text and origin visible');
    $before=count($hbLines());
    $method->invoke($worker,json_encode(['type'=>'STATION.SEND_HB','params'=>['_ID'=>-999]]),$now);
    check(count($hbLines())===$before,'unrelated reply is not heartbeat acknowledgment');
    $method->invoke($worker,json_encode(['type'=>'STATION.SEND_HB','params'=>['_ID'=>$command['params']['_ID']]]),$now);
    $method->invoke($worker,json_encode(['type'=>'TX.START','params'=>[]]),$now+1);
    $method->invoke($worker,json_encode(['type'=>'TX.FRAME','params'=>[]]),$now+2);
    $method->invoke($worker,json_encode(['type'=>'TX.END','params'=>[]]),$now+3);
    $events=array_slice($hbLines(),$before);
    check(count($events)===4 && str_contains($events[0],'not RF confirmation'),'correlated API response and possible TX stages exposed');
    check(str_contains($events[1],'KO4YAW: @HB HEARTBEAT DM79') && str_contains($events[2],'possible TX.FRAME 1')
        && str_contains($events[3],'RF unconfirmed'),'heartbeat frame context without claim of RF delivery');
    $method->invoke($worker,json_encode(['type'=>'TX.START','params'=>[]]),$now+4);
    $method->invoke($worker,json_encode(['type'=>'TX.FRAME','value'=>'OTHER TEXT','params'=>[]]),$now+5);
    check(count($hbLines())===$before+4 && in_array('TX.FRAME OTHER TEXT',$lines(),true),'unrelated transmission remains generic');
}
setField($worker,'observedHeartbeat',['id'=>55,'label'=>'TEST @HB','kind'=>'scheduled','time'=>$now,'ack'=>true,'started'=>false,'frames'=>0]);
(new ReflectionMethod($worker,'observeHeartbeatTx'))->invoke($worker,'',[],$now+181);
$events=$hbLines();
check(str_contains(end($events),'expired'),'unobserved heartbeat expires without RF confirmation');
fclose($socket);

// Exercise the real scheduler with an in-memory API stream and correlated readiness responses.
$worker = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$socket = fopen('php://temp', 'w+');
setField($worker, 'socket', $socket);
$now = 10000;
$get = static fn(string $field) => (new ReflectionProperty($worker, $field))->getValue($worker);
$tick = static fn(int $time, bool $manual = false, ?array $settings = null) => $worker->heartbeatTick($time, $settings ?? $card, $manual);
$readiness = static function (int $time, array $overrides = []) use ($worker, $get): void {
    $responses = ['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
        'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
        'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']];
    foreach (array_replace($responses, $overrides) as $type => $response) {
        $response['type'] = $type;
        $response['params']['_ID'] = $get('preflightIds')[$type];
        (new ReflectionMethod($worker, 'handleRadioEvent'))->invoke($worker, $response, $time);
    }
};
$log = static fn() => implode("\n", array_column($worker->monitor()['events'], 'js8'));
$requests = static function () use ($socket): int {
    rewind($socket);
    $count = substr_count(stream_get_contents($socket), '"type":"STATION.SEND_HB"');
    fseek($socket, 0, SEEK_END);
    return $count;
};
$tick($now);
check($get('nextHeartbeat') === $now + 300, 'first scheduled due at configured interval');
$tick($now + 299);
check($get('job') === null && $requests() === 0, 'no early heartbeat');
setField($worker, 'busy', true);
$tick($now + 300);
check($get('nextHeartbeat') === $now + 300 && str_contains($log(), 'busy (PTT active); will retry'), 'due heartbeat retained when busy');
$tick($now + 301, true);
check($get('pendingHeartbeat')['kind'] === 'scheduled', 'manual request coalesces with pending schedule');
setField($worker, 'busy', false);
setField($worker, 'nextSend', $now + 315);
$tick($now + 305);
check(str_contains($log(), 'recent TX request (cooldown); will retry'), 'cooldown distinct from busy');
$tick($now + 314);
check($get('job') === null, 'cooldown prevents premature preflight');
$tick($now + 315);
$readiness($now + 316, ['TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>1]]]);
$tick($now + 316);
check($requests() === 0 && str_contains($log(), 'JS8Call TX queue busy (depth 1)'), 'preflight queue busy retains due heartbeat');
$tick($now + 321);
$readiness($now + 322);
$tick($now + 322);
check($requests() === 1 && $get('pendingHeartbeat') === null && $get('nextHeartbeat') === $now + 622, 'successful retry resets next interval once');
$tick($now + 621);
check($requests() === 1 && $get('job') === null, 'no duplicate or catch-up heartbeat');
$tick($now + 622);
$tick($now + 627);
check(str_contains($log(), 'readiness check timed out') && $get('pendingHeartbeat') !== null, 'preflight timeout retries');
$tick($now + 632);
$readiness($now + 633, ['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>true,'HBACK'=>false]]]);
$tick($now + 633);
check($requests() === 1 && $get('pendingHeartbeat') === null && str_contains($log(), 'native HB or HBACK'), 'native heartbeat guard cancels retry');
$tick($now + 634, true);
$readiness($now + 635);
$tick($now + 635);
check($requests() === 2 && $get('nextHeartbeat') === $now + 933, 'off-cycle manual success preserves the next scheduled interval');
setField($worker, 'busy', true);
$tick($now + 933);
$tick($now + 1233);
check($requests() === 2 && $get('pendingHeartbeat') === null && str_contains($log(), 'retry window expired'), 'retry expires without burst');
$tick($now + 1533);
$tick($now + 1534, false, array_replace($card, ['js8_heartbeat_interval'=>0]));
check($get('pendingHeartbeat') === null && $requests() === 2, 'disabling schedule cancels pending heartbeat');
$tick($now + 1535, true, array_replace($card, ['js8_heartbeat_interval'=>0]));
$tick($now + 1536, false, array_replace($card, ['listen_only'=>true]));
check($get('pendingHeartbeat') === null && $requests() === 2, 'listen-only cancels pending manual request');
setField($worker, 'busy', false);
setField($worker, 'socket', null);
$tick($now + 1600, false);
$tick($now + 1900);
check($get('pendingHeartbeat') !== null && str_contains($log(), 'JS8Call disconnected'), 'scheduled heartbeat held during disconnection');
setField($worker, 'socket', $socket);
$tick($now + 1905);
$readiness($now + 1906);
$tick($now + 1906);
check($requests() === 3 && $get('pendingHeartbeat') === null, 'fresh preflight after reconnection submits once');
fclose($socket);

 // An ACK window holds both heartbeat kinds and does not consume their retry window.
$wpdb = new class {
    public string $options = 'options'; public ?string $raw = null;
    public function prepare(string $sql, ...$args): array { return [$sql, $args]; }
    public function get_var(array $query): ?string { return in_array('cm_fido_js8_relay_outbox', $query[1], true) ? $this->raw : null; }
    public function query(array $query): int {
        if (str_starts_with($query[0], 'INSERT')) { $this->raw ??= '[]'; return 1; }
        if (str_starts_with($query[0], 'UPDATE')) {
            [, $value, , $prior] = $query[1];
            if ($this->raw !== $prior) { return 0; }
            $this->raw = $value; return 1;
        }
        throw new RuntimeException('Unexpected query');
    }
};
if (!function_exists('wp_rand')) { function wp_rand($min,$max) { static $id = 1000000; return ++$id; } }
$now = 20000;
$endpoint = CM_FIDO_RF_Beacon::endpoint($card + ['channel'=>0]);
foreach (['manual','scheduled'] as $heartbeatKind) {
    $jobId = 'ack-window-' . $heartbeatKind;
    $request = ['id'=>$jobId,'user'=>1,'packet'=>0,'port'=>7,'operator'=>'KO4YAW','expires'=>$now + 180];
    $route = ['path'=>['KO4YAW','XX9XXX'],'kind'=>'direct'];
    check(CM_FIDO_JS8_Relay_Outbox::add($request,$route,$now) !== null, 'ACK fixture queued');
    check(CM_FIDO_JS8_Relay_Outbox::update($jobId,'SUBMITTING',$now), 'ACK fixture submitting');
    check(CM_FIDO_JS8_Relay_Outbox::update($jobId,'SUBMITTED',$now), 'ACK fixture submitted');
    check(CM_FIDO_JS8_Relay_Outbox::update($jobId,'TRANSMITTING',$now + 1), 'ACK fixture transmitting');
    check(CM_FIDO_JS8_Relay_Outbox::update($jobId,'TX COMPLETED',$now + 2,'',0,[],
        ['kind'=>'ACK','station'=>'KO4YAW','peer'=>'XX9XXX','endpoint'=>$endpoint,'seconds'=>600]), 'ACK fixture completed');
    $testWorker = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
    $testSocket = fopen('php://temp','w+');
    setField($testWorker,'socket',$testSocket);
    $testGet = static fn(string $field) => (new ReflectionProperty($testWorker,$field))->getValue($testWorker);
    $testWorker->heartbeatTick($now + 3, $card, $heartbeatKind === 'manual');
    if ($heartbeatKind === 'scheduled') {
        setField($testWorker,'nextHeartbeat',$now + 4);
        $testWorker->heartbeatTick($now + 4,$card,false);
    }
    check(($testGet('pendingHeartbeat')['kind'] ?? '') === $heartbeatKind && $testGet('job') === null,
        $heartbeatKind . ' heartbeat waits during ACK window');
    $testWorker->heartbeatTick($now + 310,$card,false);
    check($testGet('pendingHeartbeat') !== null && $testGet('job') === null,
        $heartbeatKind . ' heartbeat survives normal retry expiry while held');
    check(str_starts_with(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,$endpoint,'KO4YAW','XX9XXX','ACK',$now + 311,$now + 311,true), 'matched:'),
        'ACK matched and hold released');
    $testWorker->heartbeatTick($now + 316,$card,false);
    check(($testGet('job')['kind'] ?? '') === $heartbeatKind, $heartbeatKind . ' heartbeat starts readiness checks after ACK');
    fclose($testSocket);
    $now += 1000;
}
$jobId = 'ack-window-reply';
$request = ['id'=>$jobId,'user'=>1,'packet'=>0,'port'=>7,'operator'=>'KO4YAW','expires'=>$now + 180];
$route = ['path'=>['KO4YAW','XX9XXX'],'kind'=>'direct'];
check(CM_FIDO_JS8_Relay_Outbox::add($request,$route,$now) !== null, 'reply hold fixture queued');
CM_FIDO_JS8_Relay_Outbox::update($jobId,'SUBMITTING',$now);
CM_FIDO_JS8_Relay_Outbox::update($jobId,'SUBMITTED',$now);
CM_FIDO_JS8_Relay_Outbox::update($jobId,'TRANSMITTING',$now+1);
CM_FIDO_JS8_Relay_Outbox::update($jobId,'TX COMPLETED',$now+2,'',0,[],
    ['kind'=>'ACK','station'=>'KO4YAW','peer'=>'XX9XXX','endpoint'=>$endpoint,'seconds'=>180]);
$replyCard = array_replace($card,['js8_auto_reply'=>true]);
$testWorker = new CM_FIDO_JS8_Port($replyCard, [], [], 'KO4YAW', 7);
$testSocket = fopen('php://temp','w+');
setField($testWorker,'socket',$testSocket);
setField($testWorker,'reply',['call'=>'WD5EED','snr'=>-10,'queued'=>$now+3,'expires'=>$now+23]);
$testWorker->heartbeatTick($now+3,$replyCard,false);
$replyField = new ReflectionProperty($testWorker,'reply');
check($replyField->getValue($testWorker) !== null, 'heartbeat reply waits during ACK window');
$testWorker->heartbeatTick($now+100,$replyCard,false);
check($replyField->getValue($testWorker) !== null, 'heartbeat reply survives its normal expiry during ACK hold');
CM_FIDO_JS8_Relay_Outbox::observeResponse(7,$endpoint,'KO4YAW','XX9XXX','ACK',$now+101,$now+101,true);
$testWorker->heartbeatTick($now+102,$replyCard,false);
check(((new ReflectionProperty($testWorker,'job'))->getValue($testWorker)['kind'] ?? '') === 'reply',
    'heartbeat reply starts readiness checks after ACK');
fclose($testSocket);
echo "PASS $count JS8 heartbeat monitor checks\n";
