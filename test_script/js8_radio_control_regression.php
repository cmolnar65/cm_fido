<?php
/** Offline radio control contract and scheduler checks, no modem or RF connection. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
function __($s, $domain = '') { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_attr($s) { return esc_html($s); }
function esc_html__($s,$domain='') { return esc_html($s); }
function esc_attr__($s,$domain="") { return esc_attr($s); }
function wp_json_encode($v) { return json_encode($v); }
function user_can($id, $cap): bool { return $id === 9 && $cap === 'manage_options' && empty($GLOBALS['revoked']); }
function clean_user_cache($id): void {}
function get_option($name, $default = []) { return ['enable_packet_mail'=>true]; }
class CM_FIDO_Settings { const OPTION_NAME = 'settings'; }
class CM_FIDO_KISS_Port_Settings {
    public static array $card;
    public static string $dir;
    public static function ports(): array { return [7=>self::$card]; }
    public static function liveStatus(): array { return [7=>self::$card + ['connection_state'=>'connected']]; }
    public static function js8StateDirectory(): string { return self::$dir; }
}
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
require __DIR__ . '/fixtures/js8_worker_options.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require_once __DIR__ . '/../includes/class-cm-fido-rf-beacon.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
$count = 0;
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    ++$GLOBALS['count'];
}
$dir = sys_get_temp_dir() . '/js8-control-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
CM_FIDO_KISS_Port_Settings::$dir = $dir;
$card = ['portnum'=>7, 'driver'=>'js8', 'enabled'=>true, 'host'=>'localhost', 'tcpport'=>2242, 'channel'=>0,
    'listen_only'=>false, 'js8_heartbeat_interval'=>5, 'radio_log_enabled'=>false];
CM_FIDO_KISS_Port_Settings::$card = $card;
$parse = static fn(string $line) => CM_FIDO_JS8_Radio_Control::parse($line, $card);
foreach (['RIG STATUS','FREQ','FREQ 14078000','BAND 40m','OFFSET 1500','SPEED JS8 40','HALT','TUNE ON','TUNE OFF','FREE',
    'FILTER 1500 500','FILTER OFF','GROUPS @TEST @BBS','GROUPS CLEAR','VERSION','HB STATUS','RIG RESUME'] as $line) {
    check($parse($line) !== null, 'accept ' . $line);
}
foreach (['FREQ 1','BAND bogus','OFFSET 2501','SPEED 3','TUNE ON 50','FILTER 9000 20','GROUPS bad','RIG RAW'] as $line) {
    check($parse($line) === null, 'reject ' . $line);
}
check(CM_FIDO_JS8_Radio_Control::parsePresets("40m=7078000\n20m=14078000") === ['40m'=>7078000,'20m'=>14078000], 'custom presets');
check(CM_FIDO_JS8_Radio_Control::parsePresets('40m=14078000') === null, 'wrong band preset');
check(CM_FIDO_JS8_Radio_Control::request(1,7,'HALT') !== null && CM_FIDO_JS8_Radio_Control::take(7) === null, 'non-sysop rejected');
check(CM_FIDO_JS8_Radio_Control::request(9,7,'FREQ 14078000') === null, 'queue authorized control');
check(CM_FIDO_JS8_Radio_Control::request(9,7,'SPEED FAST') !== null, 'no competing queued replacement');
check(CM_FIDO_JS8_Radio_Control::request(9,7,'HALT') === null, 'emergency halt supersedes queued operation');
$request = CM_FIDO_JS8_Radio_Control::take(7);
check($request['line'] === 'HALT' && CM_FIDO_JS8_Radio_Control::take(7) === null, 'atomic one-time claim');
$GLOBALS['revoked'] = true;
check(CM_FIDO_JS8_Radio_Control::authorize($request,7,$card,time()) === null, 'revoked permission rejected');
$GLOBALS['revoked'] = false;
check(CM_FIDO_JS8_Radio_Control::authorize($request,7,array_replace($card,['tcpport'=>2243]),time()) === null, 'changed endpoint rejected');
$worker = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$socket = fopen('php://temp', 'w+');
(new ReflectionProperty($worker,'socket'))->setValue($worker,$socket);
$get = static fn($key) => (new ReflectionProperty($worker,$key))->getValue($worker);
$job = static fn(string $line, int $now) => ['user'=>9,'port'=>7,'line'=>$line,'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),'expires'=>$now+20];
$tick = static fn(int $now, ?array $request=null, ?array $settings=null, bool $manual=false) =>
    $worker->heartbeatTick($now,$settings ?? $card,$manual,$request);
$respond = static function (int $now, array $values) use ($worker,$get): void {
    foreach ($values as $type=>$data) {
        $data['type'] = $type;
        $data['params']['_ID'] = $get('controlJob')['ids'][$type];
        (new ReflectionMethod($worker,'handleRadioEvent'))->invoke($worker,$data,$now);
    }
};
$ready = ['RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>''],
    'STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'AUTO_REPLY'=>false,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false,'CAN_HB'=>true]]];
$wire = static function () use ($socket): array {
    rewind($socket); $rows = array_values(array_filter(explode("\n",stream_get_contents($socket))));
    ftruncate($socket,0); rewind($socket); return array_map(static fn($r)=>json_decode($r,true),$rows);
};
$find = static function (array $rows,string $type): array {
    foreach ($rows as $row) { if ($row['type']===$type) { return $row; } }
    return [];
};
$now = time();
$tick($now,$job('FREQ 14078000',$now));
check($find($wire(),'RIG.SET_FREQ') === [], 'no mutation before preflight');
$respond($now+1,$ready); $tick($now+1);
check($find($wire(),'RIG.SET_FREQ')['params']['DIAL'] === 14078000, 'frequency write after idle preflight');
$tick($now+2);
$respond($now+3,['RIG.FREQ'=>['params'=>['DIAL'=>14078000,'OFFSET'=>1500]]]);
$tick($now+3);
check($worker->status()['dial'] === 14078000 && str_contains($worker->status()['radio_control']['message'],'14.078000 MHz'), 'fresh frequency readback updates map status');
$wire();
$tick($now+4,$job('SPEED FAST',$now+4));
$respond($now+5,array_replace($ready,['TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>1]]]));
$tick($now+5);
check($find($wire(),'MODE.SET_SPEED') === [] && str_contains($worker->status()['radio_control']['message'],'busy'), 'refuse speed change during queued TX');
$tick($now+6,$job('HALT',$now+6));
check($find($wire(),'RIG.TX_HALT') !== [] && $worker->status()['radio_hold'], 'halt immediately holds BBS transmission');
$respond($now+7,['RIG.TX_HALT'=>['params'=>['value'=>true]]]); $tick($now+7,null,null,true);
check($get('job') === null && $find($wire(),'STATION.SEND_HB') === [], 'hold blocks manual heartbeat');
$tick($now+8,$job('RIG RESUME',$now+8)); $respond($now+9,$ready); $tick($now+9);
check(!$worker->status()['radio_hold'], 'explicit resume with idle modem');
$wire();
// clear pending heartbeat from earlier hold to isolate TUNE checks.
(new ReflectionProperty($worker,'pendingHeartbeat'))->setValue($worker,null);
foreach ([20,5,30] as $seconds) {
    $now += 100;
    $settings = $seconds === 20 ? $card : array_replace($card,['js8_tune_seconds'=>$seconds]);
    $tick($now,$job('TUNE ON',$now),$settings);
    $respond($now+1,$ready); $tick($now+1,null,$settings);
    check($find($wire(),'RIG.SET_TUNE')['value'] === 'true' && $worker->status()['tune_until'] === $now+1+$seconds, 'tune start timeout ' . $seconds);
    $respond($now+2,['RIG.SET_TUNE'=>['params'=>['value'=>true]]]); $tick($now+2,null,$settings);
    $tick($now+$seconds,null,$settings);
    check($find($wire(),'RIG.SET_TUNE') === [], 'no premature stop ' . $seconds);
    $tick($now+1+$seconds,null,$settings);
    check($find($wire(),'RIG.SET_TUNE')['value'] === 'false', 'automatic tune stop ' . $seconds);
    $respond($now+2+$seconds,['RIG.SET_TUNE'=>['params'=>['value'=>false]]]); $tick($now+2+$seconds,null,$settings);
    check($worker->status()['radio_hold'] && !$get('tuneStopPending'), 'hold persists after tune');
    $replacement = new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',7);
    $replacement->restoreRadioHold();
    check($replacement->status()['radio_hold'], 'hold survives worker restart');
    $tick($now+3+$seconds,$job('RIG RESUME',$now+3+$seconds),$settings);
    $respond($now+4+$seconds,$ready); $tick($now+4+$seconds,null,$settings);
    $wire();
}
$now += 200;
foreach ([
    ['RIG STATUS','RIG.GET_FREQ','RIG.FREQ',['DIAL'=>7078000,'OFFSET'=>1000]],
    ['VERSION','STATION.VERSION','STATION.VERSION',['VERSION'=>'fixture']],
    ['FREE','RX.GET_FREE_OFFSETS','RX.FREE_OFFSETS',['FREE'=>[['LOW'=>500,'HIGH'=>1000,'WIDTH'=>500]]]],
    ['FILTER','RX.GET_FILTER','RX.FILTER',['CENTER'=>1500,'WIDTH'=>500,'ENABLED'=>true]],
    ['GROUPS','STATION.GET_CONFIG','STATION.CONFIG',['MY_GROUPS'=>['@TEST']]],
] as [$line,$api,$response,$params]) {
    $now += 10;
    $tick($now,$job($line,$now));
    check($find($wire(),$api) !== [], 'read API ' . $line);
    $responses = [$response=>['params'=>$params]];
    if ($line === 'RIG STATUS') {
        $responses += ['RIG.PTT_STATUS'=>['params'=>['PTT'=>false]], 'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],
            'STATION.CONFIG'=>$ready['STATION.CONFIG'],'MODE.SPEED'=>['params'=>['SPEED'=>0]]];
        $respond($now+1,$responses); $tick($now+1);
        check($get('controlJob') !== null, 'status waits for correlated station identity');
        $responses = ['STATION.CALLSIGN'=>['value'=>'KO4YAW']];
        $respond($now+2,$responses); $tick($now+2);
    } else {
        $respond($now+1,$responses); $tick($now+1);
    }
    check(str_contains($worker->status()['radio_control']['message'],$response),'read correlated response ' . $line);
}
foreach ([
    ['FILTER 1400 400','RX.SET_FILTER','RX.FILTER',['CENTER'=>1400,'WIDTH'=>400,'ENABLED'=>true]],
    ['FILTER OFF','RX.SET_FILTER_ENABLED','RX.SET_FILTER_ENABLED',['ENABLED'=>false]],
    ['GROUPS @TEST','STATION.SET_GROUPS','STATION.SET_GROUPS',['GROUPS'=>['@TEST']]],
] as [$line,$api,$response,$params]) {
    $now += 10;
    $tick($now,$job($line,$now));
    $wire();
    $respond($now+1,$ready); $tick($now+1);
    check($find($wire(),$api) !== [], 'mutation API ' . $line);
    $respond($now+2,[$response=>['params'=>$params]]); $tick($now+2);
    check(str_contains($worker->status()['radio_control']['message'],$response),'mutation correlated response ' . $line);
}
$now += 10;
$tick($now,$job('SPEED FAST',$now)); $wire();
$respond($now+1,$ready); $tick($now+1);
check($find($wire(),'MODE.SET_SPEED')['params']['SPEED'] === 1,'set speed uses numeric mode');
$tick($now+2); $respond($now+3,['MODE.SPEED'=>['params'=>['SPEED'=>1]]]); $tick($now+3);
check(str_contains($worker->status()['radio_control']['message'],'"SPEED":1'), 'verify mode readback');
$now += 10;
$tick($now,$job('BAND 40m',$now)); $wire();
$respond($now+1,$ready); $tick($now+1);
check($find($wire(),'RIG.SET_FREQ')['params']['DIAL'] === 7078000,'band uses preset dial');
$tick($now+2); $respond($now+3,['RIG.FREQ'=>['params'=>['DIAL'=>14078000,'OFFSET'=>1500]]]); $tick($now+3);
check($worker->status()['radio_hold'] && str_contains($worker->status()['radio_control']['message'],'differs'), 'mismatched readback holds TX');
(new ReflectionProperty($worker,'nextHeartbeat'))->setValue($worker,$now+10000);
// Discovery uses the structured RF sender and destination; subscriptions are additive.
$now += 10;
$tick($now,$job('GROUPS ADD @MYGROUP',$now)); $wire();
$respond($now+1,array_replace($ready,['STATION.CONFIG'=>['params'=>['MY_GROUPS'=>['@TEST','@GROUP/1']]]]));
$tick($now+1);
check($find($wire(),'STATION.SET_GROUPS')['params']['GROUPS'] === ['@TEST','@GROUP/1','@MYGROUP'], 'add group preserves previous list');
$respond($now+2,['STATION.SET_GROUPS'=>['params'=>['GROUPS'=>['@MYGROUP','@TEST','@GROUP/1']]]]); $tick($now+2);
check(str_contains($worker->status()['radio_control']['message'],'confirmed') && in_array('@MYGROUP',$worker->status()['groups'],true),'group response confirms set regardless of ordering');
$now += 10;
$tick($now,$job('GROUPS ADD @OTHER',$now)); $wire();
$respond($now+1,$ready); $tick($now+1);
check($find($wire(),'STATION.SET_GROUPS')===[] && str_contains($worker->status()['radio_control']['message'],'no changes made'),'missing group list fails closed');
check($parse('GROUPS ADD @HB')===null && $parse('GROUPS ADD @APRSIS')===null && $parse('GROUPS ADD @GROUP/1')!==null, 'reserved and predefined groups');
$receive = new ReflectionMethod($worker,'receive');
$now += 10;
$wire();
$emit = static function(string $to, string $from, int $dial, int $time, string $type='RX.DIRECTED') use ($worker,$receive): void {
    $receive->invoke($worker,json_encode(['type'=>$type,'value'=>'TEST','params'=>['FROM'=>$from,'TO'=>$to,'DIAL'=>$dial]]),$time);
};
$emit('@MYGROUP','XX9XXX',7078000,$now);
$emit('@MYGROUP','XX9XXX',7078000,$now+1);
$emit('@MYGROUP','N0ABC',14078000,$now+2);
$emit('@HB','XX9XXX',7078000,$now+3);
$emit('@ALLCALL','XX9XXX',7078000,$now+4);
$emit('@MYGROUP','KO4YAW',7078000,$now+5);
$emit('@OTHER','XX9XXX',7078000,$now+6,'RX.ACTIVITY');
$groups = $worker->groups($now-3600,$now+7);
check(count($groups['rows'])===2,'deduplicate sender/band; ignore routine, self and ambiguous activity');
check(count(array_filter($worker->monitor()['events'],static fn($e)=>str_contains($e['js8']??'','New group discovered: @MYGROUP')))===1,'notify once per retained group');
check($wire()===[],'passive observation emits no API command');
file_put_contents(CM_FIDO_JS8_Groups::path(7),json_encode($groups));
$rows=CM_FIDO_JS8_Groups::read(7,$card,$now+7);
check(count($rows)===2 && CM_FIDO_JS8_Groups::read(7,array_replace($card,['host'=>'changed']),$now+7)===[],'snapshot persists and rejects mismatched endpoint');
check(count(CM_FIDO_JS8_Groups::summaries($now+7,'40m'))===1 && count(CM_FIDO_JS8_Groups::summaries($now+7,'20m'))===1,'band summaries independent');
check(CM_FIDO_JS8_Groups::subscriptionStatus($card,$card+['connection_state'=>'connected','groups'=>['@TEST'],'groups_time'=>$now-91],$now)===null,'stale subscription is unknown');
check(CM_FIDO_JS8_Groups::subscriptionStatus($card,$card+['connection_state'=>'connected','groups'=>['@TEST'],'groups_time'=>$now],$now)===['@TEST'],'fresh subscription list');
ob_start();
(new ReflectionMethod(CM_FIDO_JS8_Received::class,'renderGroups'))->invoke(null,$now+7);
$html=ob_get_clean();
check(str_contains($html,'Heard Groups') && str_contains($html,'data-band="40m"') && str_contains($html,'data-band="20m"') && str_contains($html,'XX9XXX'),'map renders group observations independently of map pins');

check(str_contains(implode("\n",CM_FIDO_JS8_Groups::consoleLines('HEARDGROUP @MYGROUP 40M',$now+7)),'XX9XXX'),'detail exposes sender');
check($worker->groups($now+3,$now+8)['rows']===[],'expired observations removed');
unlink(CM_FIDO_JS8_Groups::path(7));
fclose($socket);
foreach (glob($dir.'/*') as $file) { unlink($file); }
rmdir($dir);
echo "PASS $count JS8 radio control checks\n";
