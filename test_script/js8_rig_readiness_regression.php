<?php
/** Exercise the authenticated adapter and scheduler against memory streams only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
define('ABSPATH', __DIR__);
define('CM_FIDO_JS8MODEM_VOX_PORTS', [8]);
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
require __DIR__.'/fixtures/js8_worker_options.php';
require __DIR__.'/../includes/class-cm-fido-js8-received.php';
require __DIR__.'/../worker/class-cm-fido-js8-port.php';

function verifyRig(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo "PASS $label\n";
}

function rigFixture(int $port, string $mode, bool $probe=true): array {
    $now=time();
    $card=['portnum'=>$port,'driver'=>'js8modem','enabled'=>true,'host'=>'127.0.0.1','tcpport'=>18083,'channel'=>0,
        'station_query_callsign'=>'KO4YAW','listen_only'=>false,'js8_auto_reply'=>true,'radio_log_enabled'=>false];
    $worker=new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',$port);
    $get=static fn($key)=>(new ReflectionProperty($worker,$key))->getValue($worker);
    $set=static fn($key,$value)=>(new ReflectionProperty($worker,$key))->setValue($worker,$value);
    $api=$get('modem');
    $accept=static function ($id,$payload,$at) use ($api,$worker) {
        [, $events]=$api->accept(json_encode(['version'=>1,'type'=>'RESPONSE','id'=>$id,'payload'=>$payload],JSON_THROW_ON_ERROR),$at,null);
        foreach ($events as $event) (new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$event,$at);
    };
    $events=['RX.FRAME','RX.DIRECTED','RX.INCOMPLETE','RX.BUFFER','TX.QUEUED','TX.START','TX.FRAME','TX.END','TX.CANCEL','TX.ERROR'];
    $api->begin('memory-fixture',$now);
    $accept('auth',['authenticated'=>true],$now);
    $accept('capabilities',['api_versions'=>[1],'events'=>$events,'transmission'=>true,'directed_assembly'=>true,
        'mode_speeds'=>['A','B','E'],'requests'=>$probe ? ['TX.GET_STATUS'] : [],'tx_ptt_mode'=>$mode],$now);
    $accept('check-receive-modes',['speeds'=>['A','B','E']],$now);
    $accept('subscribe',['events'=>$events],$now);
    $stream=fopen('php://temp','w+');
    $set('socket',$stream);
    $set('reply',['call'=>'VE6CU','snr'=>-8,'queued'=>$now,'expires'=>$now+20]);
    $read=static function () use ($stream) {
        rewind($stream);
        $lines=[];
        while (($line=fgets($stream))!==false) $lines[]=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        ftruncate($stream,0);
        rewind($stream);
        return $lines;
    };
    $tick=static function ($after) use ($worker,$card,$now,$read) {
        $worker->heartbeatTick($now+$after,$card,false);
        return $read();
    };
    $respond=static function ($requests,$after,$rig=[],$config=[],$tx=[]) use ($now,$mode,$accept) {
        foreach ($requests as $request) {
            $payload=match ($request['type']) {
                'RIG.GET_STATUS'=>$rig+($mode==='vox' ? ['online'=>false,'ptt'=>null,'ptt_source'=>'unavailable']
                    : ['online'=>true,'ptt'=>false,'rx_frequency_hz'=>7078000]),
                'MODEM.GET_STATUS'=>$config+['mode_speeds'=>['A','B','E'],'tx_ptt_mode'=>$mode,'rig_enabled'=>$mode==='hamlib',
                    'tx_enabled'=>true,'audio_enabled'=>true,'engine_running'=>true,'tx_queued'=>0,'tx_audio_frequency_hz'=>1500],
                'TX.GET_STATUS'=>$tx+['state'=>'idle','idle'=>true,'active'=>null,'queued_request_ids'=>[],'core_transmitting'=>false,
                    'tx_enabled'=>true,'engine_running'=>true,'stopping'=>false,'capture_ready'=>true,'tx_ptt_mode'=>'vox','physical_ptt'=>null],
                'STATION.GET_CALLSIGN'=>['callsign'=>'KO4YAW'],
                'STATION.GET_GRID'=>['grid'=>'DM79'],
                'MODE.GET_SPEED'=>['speeds'=>['A','B','E']],
                default=>throw new RuntimeException('Unexpected request '.$request['type']),
            };
            $accept($request['id'],$payload,$now+$after);
        }
    };
    $log=static fn()=>implode("\n",array_column($worker->monitor()['events'],'js8'));
    return [$tick,$respond,$get,$log,$worker];
}
$sent=static fn($requests)=>array_values(array_filter($requests,static fn($r)=>$r['type']==='TX.SEND'));
[$tick,$respond,$get,$log,$worker]=rigFixture(7,'hamlib');
$first=$tick(0);
$respond($first,1,['online'=>false,'ptt'=>false,'rx_frequency_hz'=>null]);
verifyRig(!$sent($tick(1)) && str_contains($log(),'JS8Modem rig offline, PTT unknown') && !str_contains($log(),'JS8Call'),
    'Port 7 outage inhibits TX and distinguishes offline from keyed');
verifyRig(str_contains($worker->status()['rig_status'],'hamlib rig offline') && $worker->status()['dial']===null,'offline status clears dial');
verifyRig($tick(5)===[] && $get('reply')['retry_at']!==null,'no premature retry');
$second=$tick(6);
verifyRig($second && !array_intersect(array_column($first,'id'),array_column($second,'id')),'new request IDs on retry');
$respond($first,7);
verifyRig(!$get('checks'),'old responses discarded');
$respond($second,7,['online'=>false]);
verifyRig(!$sent($tick(7)) && $get('reply')['retries']===2,'second bounded retry');
$third=$tick(12);
$respond($third,13);
$tx=$sent($tick(13));
verifyRig(count($tx)===1 && $tx[0]['payload']['text']==='VE6CU HEARTBEAT SNR -08','one reply after connection restored');
verifyRig(substr_count($log(),'rig connection restored')===1 && substr_count($log(),'rig offline')===3,'one loss and restoration event plus retry reasons');
verifyRig(!$sent($tick(19)) && !$get('reply'),'no replay after API write');
foreach ([
    [['ptt'=>true],[], 'PTT active'],
    [['ptt'=>null],[], 'PTT unknown'],
    [[],['tx_queued'=>2],'TX queue busy (depth 2)'],
    [[],['tx_enabled'=>false],'TX disabled'],
    [[],['audio_enabled'=>false],'TX disabled'],
] as [$rig,$config,$reason]) {
    [$tick,$respond,$get,$log]=rigFixture(7,'hamlib');
    $respond($tick(0),1,$rig,$config);
    verifyRig(!$sent($tick(1)) && str_contains($log(),$reason),$reason);
    if (isset($config['tx_enabled'])) verifyRig(!$get('reply'),'TX disabled cancels reply');
}
[$tick,$respond,$get,$log]=rigFixture(7,'hamlib');
foreach ([0,6,12] as $at) {
    $respond($tick($at),$at+1,['online'=>false]);
    verifyRig(!$sent($tick($at+1)),'offline inhibits attempt '.($at/6+1));
}
verifyRig(!$get('reply') && str_contains($log(),'retry limit'),'busy reply stops after two retries');
[$tick,$respond,$get,$log]=rigFixture(7,'hamlib');
$tick(0);
$tick(5);
verifyRig($get('reply')['retries']===1 && str_contains($log(),'JS8Modem readiness check timed out'),'preflight timeout requeues unsent reply');
verifyRig(!$sent($tick(21)) && !$get('reply') && !$get('job'),'expired reply dropped');

foreach ([
    [7,true,[],[],[],1,'external VOX disabled'],
    [8,false,[],[],[],1,'requires TX.GET_STATUS'],
    [8,true,['ptt'=>true],[],[],1,'inconsistent VOX'],
    [8,true,[],['rig_enabled'=>true],[],1,'TX disabled'],
    [8,true,[],[],['capture_ready'=>false],1,'capture unavailable'],
    [8,true,[],[],['active'=>['phase'=>'active']],1,'idle unconfirmed'],
    [8,true,[],[],['physical_ptt'=>false],1,'idle unconfirmed'],
    [8,true,[],[],['tx_ptt_mode'=>'hamlib'],1,'idle unconfirmed'],
    [8,true,[],[],[],4,'stale VOX readiness'],
    [8,true,[],[],[],1,''],
] as [$port,$probe,$rig,$config,$state,$at,$reason]) {
    [$tick,$respond,$get,$log,$worker]=rigFixture($port,'vox',$probe);
    $respond($tick(0),1,$rig,$config,$state);
    $tx=$sent($tick($at));
    verifyRig($reason==='' ? count($tx)===1 : (!$tx && str_contains($log(),$reason)), $reason ?: 'opted-in VOX sends with fresh idle and capture checks');
    verifyRig(str_contains($worker->status()['rig_status'],'physical PTT unknown'),'VOX never implies physical PTT off');
}

// Stock JS8Call provides PTT without a Hamlib online field.
$card=['driver'=>'js8','portnum'=>9,'enabled'=>true,'host'=>'localhost','tcpport'=>2442,'channel'=>0,
    'listen_only'=>false,'js8_auto_reply'=>true,'radio_log_enabled'=>false];
$worker=new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',9);
$socket=fopen('php://temp','w+');
$now=time();
(new ReflectionProperty($worker,'socket'))->setValue($worker,$socket);
(new ReflectionProperty($worker,'reply'))->setValue($worker,['call'=>'VE6CU','snr'=>-8,'queued'=>$now,'expires'=>$now+20]);
foreach ([0=>true,6=>false] as $delay=>$keyed) {
    $worker->heartbeatTick($now+$delay,$card,false);
    $ids=(new ReflectionProperty($worker,'preflightIds'))->getValue($worker);
    foreach (['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
        'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
        'RIG.PTT_STATUS'=>['params'=>['PTT'=>$keyed]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']] as $type=>$msg) {
        $msg['params']['_ID']=$ids[$type];
        (new ReflectionMethod($worker,'handleRadioEvent'))->invoke($worker,['type'=>$type]+$msg,$now+$delay+1);
    }
    $worker->heartbeatTick($now+$delay+1,$card,false);
    rewind($socket);
    $writes=substr_count(stream_get_contents($socket),'"type":"TX.SEND_MESSAGE"');
    verifyRig($writes===($keyed ? 0 : 1),$keyed ? 'JS8Call active PTT blocks reply' : 'JS8Call retries once when idle');
}
verifyRig(str_contains(implode("\n",array_column($worker->monitor()['events'],'js8')),'JS8Call PTT active'),'JS8Call diagnostic identifies driver');
