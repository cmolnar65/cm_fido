<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('ABSPATH')) exit(1);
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
    return [$tick,$respond,$get,$log,$worker,$set,$card,$now];
}
$sent=static fn($requests)=>array_values(array_filter($requests,static fn($r)=>$r['type']==='TX.SEND'));
