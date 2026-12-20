<?php
/** Offline monitor fixture: no radio, network, WordPress database, or archive writes. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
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
echo "PASS $count JS8 heartbeat monitor checks\n";
