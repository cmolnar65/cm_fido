<?php
declare(strict_types=1);
// Only a disposable WordPress instance and a memory stream. No rig commands or network traffic.
require __DIR__.'/fixtures/fbb_test_database.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-js8-port.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-worker-status.php';

function health_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function health_method(string $class, string $name): ReflectionMethod {
    $m = new ReflectionMethod($class, $name);
    if (PHP_VERSION_ID < 80100) $m->setAccessible(true);
    return $m;
}
$admin = (int) get_users(['role'=>'administrator','number'=>1,'fields'=>'ID'])[0];
wp_set_current_user($admin);
$now = time();
$card = ['portnum'=>19,'driver'=>'js8modem','host'=>'127.0.0.1','tcpport'=>18082,'enabled'=>true,
    'channel'=>0,'listen_only'=>true,'station_query_callsign'=>'KO4YAW','radio_log_enabled'=>false];
$port = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 19);
$socket = fopen('php://temp','w+');
foreach (['socket','modem'] as $name) {
    $p = new ReflectionProperty($port, $name);
    if (PHP_VERSION_ID < 80100) $p->setAccessible(true);
    if ($name === 'socket') $p->setValue($port, $socket);
    else $api = $p->getValue($port);
}
$accept = static function ($id, $payload, $at, $type='RESPONSE') use ($port, $api) {
    [, $events] = $api->accept(json_encode(['version'=>1,'type'=>$type,'id'=>$id,'payload'=>$payload],JSON_THROW_ON_ERROR),$at,null);
    foreach ($events as $event) health_method($port::class,'modemEvent')->invoke($port,$event,$at);
};
$start = static function ($requests) use ($api, $accept, $now) {
    $events = ['RX.FRAME','RX.DIRECTED','RX.INCOMPLETE','RX.BUFFER','TX.QUEUED','TX.START','TX.FRAME','TX.END','TX.CANCEL','TX.ERROR'];
    $api->begin('offline-test-token',$now);
    $accept('auth',['authenticated'=>true],$now);
    $accept('capabilities',['api_versions'=>[1],'directed_assembly'=>true,'mode_speeds'=>['A','B','E'],
        'events'=>$events,'requests'=>$requests,'tx_ptt_mode'=>'hamlib'],$now);
    $accept('check-receive-modes',['speeds'=>['A','B','E']],$now);
    $accept('subscribe',['events'=>$events],$now);
};
$start([]);
health_check($api->ready() && $api->healthProbe($now,true)==='', 'Older modem receives no health requests');
$start(['RIG.GET_HEALTH']);
$sample = ['connection_state'=>'connected','online'=>true,'connection_attempts'=>4,'successful_connections'=>3,
    'consecutive_failures'=>1,'cleanup_errors'=>2,'transient_reads'=>5,'last_successful_poll_age_ms'=>300,
    'ptt_confirmed'=>true,'release_pending'=>false,'ptt'=>false,'last_error'=>'read frequency',
    'last_error_code'=>-6,'last_error_duration_ms'=>120,'last_error_age_ms'=>2000,'token'=>'never-display'];
$control = health_method($port::class,'radioControlTick');
$request = ['line'=>'RIG STATUS','port'=>19,'user'=>$admin,'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),'expires'=>$now+20];
$control->invoke($port,$now,$card,true,$request);
rewind($socket);
$requests = [];
while (($line=fgets($socket))!==false) {
    $r = json_decode($line,true,32,JSON_THROW_ON_ERROR);
    $requests[] = $r['type'];
    $payload = match ($r['type']) {
        'RIG.GET_HEALTH'=>$sample,
        'RIG.GET_STATUS'=>['online'=>true,'ptt'=>false,'rx_frequency_hz'=>7078000],
        'MODEM.GET_STATUS'=>['mode_speeds'=>['A','B','E'],'rig_enabled'=>true,'tx_queued'=>0],
        'STATION.GET_CALLSIGN'=>['callsign'=>'KO4YAW'],
        'MODE.GET_SPEED'=>['speeds'=>['A','B','E']],
        default=>throw new RuntimeException('Unexpected command'),
    };
    $accept($r['id'],$payload,$now);
}
$control->invoke($port,$now,$card,true,null);
$live = $port->status();
$reply = $live['radio_control']['message'] ?? '';
health_check(in_array('RIG.GET_HEALTH',$requests,true) && str_contains($reply,'connections 3/4')
    && str_contains($reply,'PTT off') && str_contains($reply,'read frequency') && str_contains($reply,'Ownership check'),
    'RIG STATUS on logical port 19 shows health and existing ownership details');
health_check(!str_contains(json_encode($live),'never-display'), 'Snapshot discards non-diagnostic fields');
health_check($api->healthProbe($now+9)==='', 'Periodic probe rate limited');
$id=json_decode($api->healthProbe($now+10),true)['id'];
$accept('wrong',$sample,$now+10);
health_check($api->healthProbe($now+11,true)==='' && $api->health()['sampled_at']===$now,'One outstanding probe with strict correlation');
$accept($id,['release_pending'=>true,'last_error'=>'secret-server-text']+$sample,$now+11);
$pending=CM_FIDO_JS8_Rig_Health::describe($api->health(),$now+11);
health_check(str_contains($pending,'PTT release unconfirmed') && !str_contains($pending,'PTT off')
    && !str_contains($pending,'secret-server-text'), 'Unconfirmed release and redacted error');
$offline=CM_FIDO_JS8_Rig_Health::sample(['connection_state'=>'prolonged_outage','online'=>false,'next_retry_ms'=>60000]+$sample,$now,'hamlib');
$text=CM_FIDO_JS8_Rig_Health::describe($offline,$now+3);
health_check(str_contains($text,'retry in 57s') && str_contains($text,'PTT unknown'),'Offline and adjusted retry countdown');
foreach ([[$sample,'hamlib',31],[['last_successful_poll_age_ms'=>76000]+$sample,'hamlib',0],[$sample,'vox',0]] as [$data,$mode,$age]) {
    $text=CM_FIDO_JS8_Rig_Health::describe(CM_FIDO_JS8_Rig_Health::sample($data,$now,$mode),$now+$age);
    health_check(str_contains($text,'PTT unknown'), 'Stale sample, old poll or VOX never confirms PTT');
}
$other=['portnum'=>23]+$card;
$cards=[$card,$other,['portnum'=>7,'driver'=>'js8']+$card,['portnum'=>8,'enabled'=>false]+$card,['portnum'=>9]+$card];
$status=[19=>$live,23=>['port'=>23,'rig_health'=>$offline]+$live,9=>['port'=>9,'host'=>'changed']+$live];
ob_start();
health_method(CM_FIDO_Worker_Status::class,'renderRigHealth')->invoke(null,$cards,$status,$now);
$html=ob_get_clean();
health_check(str_contains($html,'>19<') && str_contains($html,'>23<') && !str_contains($html,'>7<')
    && str_contains($html,'Disabled') && str_contains($html,'prolonged outage') && substr_count($html,'cleanup errors 2')===2,
    'Worker Status separates configured modems and rejects mismatched endpoints and JS8Call');
ob_start();
health_method(CM_FIDO_KISS_Port_Settings::class,'renderRadioControl')->invoke(null,19,$card,$live);
$html=ob_get_clean();
health_check(str_contains($html,'transient reads 5') && str_contains($html,'connections 3/4') && substr_count($html,'transient reads 5') === 2,
    'Radio card shows worker diagnostics');
$id=json_decode($api->healthProbe($now+20),true)['id'];
$accept($id,['message'=>'private'],$now+20,'ERROR');
health_check(!$api->health() && $api->ready(),'Optional probe rejection leaves API ready');
$id=json_decode($api->healthProbe($now+30),true)['id'];
$accept($id,$sample,$now+36);
health_check(!$api->health(),'Late response ignored');
$api->disconnected();
health_check(!$api->healthCapable() && !$api->health(),'Disconnect invalidates health');
