<?php
/** JS8Modem v1 wire and scheduler adapter checks; memory-only, no modem or network. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
define('CM_FIDO_JS8MODEM_API_TOKENS', [8=>'offline-fixture-token', 9=>'short']);
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-groups.php';
require __DIR__ . '/../worker/class-cm-fido-js8modem-api.php';

$count=0;
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    ++$GLOBALS['count'];
    echo "PASS: $label\n";
}
function wire(string $line): array {
    return json_decode($line,true,64,JSON_THROW_ON_ERROR);
}
function reply(CM_FIDO_JS8Modem_API $api, string $id, array $payload, int $now, string $type='RESPONSE'): array {
    return $api->accept(json_encode(['version'=>1,'type'=>$type,'id'=>$id,'payload'=>$payload], JSON_THROW_ON_ERROR),$now,7078000);
}
function notifyModem(CM_FIDO_JS8Modem_API $api,string $type,array $payload,int $now): array {
    return $api->accept(json_encode(['version'=>1,'type'=>$type,'payload'=>$payload], JSON_THROW_ON_ERROR),$now,7078000)[1];
}
function legacy(string $type,int $id,string $value='',array $params=[]): string {
    return json_encode(['type'=>$type,'value'=>$value,'params'=>['_ID'=>$id]+$params],JSON_THROW_ON_ERROR)."\n";
}
$now=time();
$events=['RX.FRAME','RX.DIRECTED','RX.INCOMPLETE','RX.BUFFER','TX.QUEUED','TX.START','TX.FRAME','TX.END','TX.CANCEL','TX.ERROR'];
$all=['A','B','E'];
$caps=['api_versions'=>[1],'directed_assembly'=>true,'transmission'=>true,'events'=>$events,'mode_speeds'=>$all];
$token=CM_FIDO_JS8Modem_API::token(8);
check($token==='offline-fixture-token' && CM_FIDO_JS8Modem_API::token(7)==='' && CM_FIDO_JS8Modem_API::token(9)==='', 'per-port token validation');
$api=new CM_FIDO_JS8Modem_API();
$auth=wire($api->begin($token,$now));
check($auth['type']==='AUTH' && $auth['payload']['token']===$token && !$api->ready(), 'AUTH is first');
check($api->encode(legacy('TX.SEND_MESSAGE',1,'XX9XXX MSG TEST'))==='', 'no application traffic before authentication');
check(reply($api,'other',['authenticated'=>true],$now)===['',[]] && !$api->ready(),'ignore wrong auth correlation');
check(reply($api,'auth',['message'=>$token],$now,'ERROR')===['',[]] && $api->failed() && !str_contains($api->state(),$token),'authentication rejection is fail closed and redacted');

$handshake=static function (CM_FIDO_JS8Modem_API $api,array $modes) use ($now,$token,$caps,$all,$events): void {
    $api->begin($token,$now);
    [$next]=reply($api,'auth',['authenticated'=>true],$now);
    check(wire($next)['type']==='MODEM.GET_CAPABILITIES','authenticated discovery');
    [$next]=reply($api,'capabilities',array_replace($caps,['mode_speeds'=>$modes]),$now);
    if ($modes!==$all) {
        $request=wire($next);
        check($request['type']==='MODE.SET_SPEED' && $request['payload']['speeds']===$all,'restore all decoder modes instead of TX-only mask');
        [$next]=reply($api,'receive-modes',['speeds'=>$all],$now);
    }
    check(wire($next)['type']==='MODE.GET_SPEED' && !$api->ready(),'read back full receive mask before accepting traffic');
    [$next]=reply($api,'check-receive-modes',['speeds'=>['E','A','B']],$now);
    check(wire($next)['type']==='SUBSCRIBE' && wire($next)['payload']['events']===$events,'subscribe to structured events and all TX stages');
    reply($api,'subscribe',['events'=>$events],$now);
    check($api->ready() && $api->txAvailable() && $api->receiveModes()===$all,'ready only after verified mode mask and subscription');
};
$api->begin($token,$now);
reply($api,'auth',['authenticated'=>true],$now);
reply($api,'capabilities',array_replace($caps,['directed_assembly'=>false]),$now);
check($api->failed() && !$api->txAvailable(),'reject inadequate capabilities');
$api->begin($token,$now);
reply($api,'auth',['authenticated'=>true],$now);
reply($api,'capabilities',$caps,$now);
reply($api,'check-receive-modes',['speeds'=>['A']],$now);
check($api->failed() && !$api->ready(),'reject partial receive mask readback');
$handshake($api,['A']);
check($api->transmitSpeed()===0 && !$api->setTransmitSpeed(2) && $api->setTransmitSpeed(1),'default Normal; independent Fast selection, reject unsupported Turbo');
$mode=wire($api->encode(legacy('MODE.GET_SPEED',10)));
check($mode['type']==='MODE.GET_SPEED' && $mode['id']==='10','read-only mode poll retains correlation');
[, $normalized]=reply($api,'10',['speeds'=>$all],$now);
check($normalized[0]['params']['SPEED']===1 && $normalized[0]['params']['RX_MODES']===$all && $normalized[0]['params']['_ID']===10,'TX preference independent of receiver mask');
check($api->encode(legacy('MODE.SET_SPEED',11,'',['SPEED'=>4]))==='', 'legacy speed write cannot mutate receive mask');
$api->disconnected();
$handshake($api,$all);
check($api->transmitSpeed()===1,'TX preference preserved on reconnect');
$rx=['source'=>'XX9XXX','destination'=>'KO4YAW','command'=>'MSG','text'=>'TEST MESSAGE',
    'structurally_complete'=>true,'integrity'=>['verified'=>true,'status'=>'verified','checksum_bits'=>16],
    'last_slot_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now),'offset_hz'=>800,'mode'=>1,'frames'=>[['snr_db'=>-13]]];
$observed=notifyModem($api,'RX.DIRECTED',$rx,$now);
check(count($observed)===1 && $observed[0]['type']==='RX.DIRECTED' && $observed[0]['params']['TEXT']==='KO4YAW MSG TEST MESSAGE ♢'
    && $observed[0]['params']['FREQ']===7078800 && $observed[0]['params']['SNR']===-13,'verified complete directed message normalized for existing application parser');
foreach ([
    ['RX.FRAME',$rx], ['RX.INCOMPLETE',$rx], ['RX.BUFFER',$rx],
    ['RX.DIRECTED',array_replace($rx,['structurally_complete'=>false])],
    ['RX.DIRECTED',array_replace($rx,['integrity'=>['verified'=>false,'status'=>'verified','checksum_bits'=>16]])],
    ['RX.DIRECTED',array_replace($rx,['integrity'=>['verified'=>true,'status'=>'unverified','checksum_bits'=>16]])],
    ['RX.DIRECTED',array_replace($rx,['integrity'=>['verified'=>true,'status'=>'verified','checksum_bits'=>0]])],
    ['RX.DIRECTED',array_replace($rx,['last_slot_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now-121)])],
    ['RX.DIRECTED',array_replace($rx,['source'=>'INVALID'])],
] as [$type,$payload]) {
    $observed=notifyModem($api,$type,$payload,$now);
    check(count($observed)===1 && $observed[0]['type']==='JS8MODEM.OBSERVATION','unverified or incomplete payload cannot enter BBS directed handler');
}
$heartbeat=array_replace($rx, ['command'=>'HEARTBEAT SNR','text'=>'-09',
    'reason'=>'integrity_not_available','structurally_complete'=>true,
    'integrity'=>['status'=>'unverified','verified'=>false]]);
$observation=notifyModem($api,'RX.INCOMPLETE',$heartbeat,$now);
check(count($observation)===1 && $observation[0]['type']==='JS8MODEM.OBSERVATION'
    && $observation[0]['params']['REASON']==='complete, unverified'
    && $observation[0]['value']==='XX9XXX: KO4YAW HEARTBEAT SNR -09',
    'complete checksumless heartbeat remains an unverified observation');
foreach ([
    array_replace($heartbeat,['structurally_complete'=>false]),
    array_replace($heartbeat,['reason'=>'checksum_mismatch']),
    array_replace($heartbeat,['integrity'=>['status'=>'unverified','verified'=>true]]),
    array_replace($heartbeat,['integrity'=>['status'=>'verified','verified'=>false]]),
    array_replace($heartbeat,['integrity'=>[]]),
] as $candidate) {
    $observation=notifyModem($api,'RX.INCOMPLETE',$candidate,$now);
    check(count($observation)===1 && $observation[0]['type']==='JS8MODEM.OBSERVATION'
        && $observation[0]['params']['REASON']==='incomplete or unverified',
        'incomplete or inconsistent observation does not claim completion');
}
check($api->accept('not JSON',$now,null)===['',[]],'malformed wire ignored');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',20,'XX9XXX MSG TEST')));
$rid=$send['payload']['request_id'];
check($send['id']==='20' && $send['type']==='TX.SEND' && $send['payload']['mode']==='B' && $api->busy(),'Fast send uses B without receive mutation');
check(!$api->setTransmitSpeed(4) && $api->encode(legacy('TX.SEND_MESSAGE',21,'XX9XXX MSG SECOND'))==='','active request blocks speed change and second TX');
check(notifyModem($api,'TX.START',['request_id'=>'other'],$now)===[],'unrelated TX event ignored');
check(notifyModem($api,'TX.FUTURE',['request_id'=>$rid],$now)===[],'unknown TX event ignored');
check(notifyModem($api,'TX.FRAME',['request_id'=>$rid,'index'=>0],$now)===[],'frame before start ignored');
$queued=reply($api,'20',['request_id'=>$rid,'accepted'=>true],$now)[1];
check($queued[0]['type']==='TX.QUEUED' && $queued[0]['params']['REQUEST_ID']===$rid,'queue response correlated');
check(notifyModem($api,'TX.QUEUED',['request_id'=>$rid],$now)===[],'duplicate queue event suppressed');
check(notifyModem($api,'TX.START',['request_id'=>$rid],$now)[0]['type']==='TX.START','modulation start tracked');
check(notifyModem($api,'TX.FRAME',['request_id'=>$rid,'index'=>1],$now)[0]['params']['FRAME_INDEX']===1,'frame tracked');
$end=notifyModem($api,'TX.END',['request_id'=>$rid,'remote_delivery'=>'unknown'],$now);
check($end[0]['type']==='TX.END' && !$api->busy() && !isset($end[0]['params']['DELIVERED']),'modem completion is not remote delivery');
check($api->setTransmitSpeed(4),'Slow selectable after completion');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',22,'XX9XXX MSG SLOW')));
$rid=$send['payload']['request_id'];
check($send['payload']['mode']==='E','Slow TX mode E');
$rejected=reply($api,'22',['code'=>'queue_full','message'=>$token],$now,'ERROR')[1];
check($rejected[0]['type']==='TX.ERROR' && $rejected[0]['params']['REQUEST_ID']===$rid && !$api->busy()
    && !str_contains(json_encode($rejected),$token),'queue rejection correlated and redacted');

$send=wire($api->encode(legacy('TX.SEND_MESSAGE',23,'XX9XXX MSG CANCEL')));
$rid=$send['payload']['request_id'];
$cancel=wire($api->cancel(24));
check($cancel['type']==='TX.CANCEL' && $cancel['payload']['request_id']===$rid,'cancel targets current request');
$stages=notifyModem($api,'TX.START',['request_id'=>$rid],$now);
check(array_column($stages,'type')===['TX.QUEUED','TX.START'],'start before queue response emits ordered stages');
check(reply($api,'23',['request_id'=>$rid,'accepted'=>true],$now)[1]===[],'late queue response does not duplicate stages');
check(notifyModem($api,'TX.CANCEL',['request_id'=>$rid],$now)[0]['type']==='TX.CANCEL' && !$api->busy(),'terminal cancellation releases request');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',25,'XX9XXX MSG DISCONNECT')));
$rid=$send['payload']['request_id'];
$api->disconnected();
check($api->busy() && $api->requestId()===$rid,'disconnect preserves uncertain request ID, not payload');
$handshake($api,$all);
check($api->encode(legacy('TX.SEND_MESSAGE',26,'XX9XXX MSG NO REPLAY'))==='','uncertain request blocks new transmission after reconnect');
check(wire($api->cancel(27))['payload']['request_id']===$rid,'explicit recovery cancellation keeps original ID');
check(reply($api,'27',['code'=>'unknown_request_id'],$now,'ERROR')[1][0]['type']==='JS8MODEM.RECOVERY'
    && !$api->busy(),'unknown recovery request releases modem uncertainty without delivery claim');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',29,'XX9XXX MSG ERROR')));
$rid=$send['payload']['request_id'];
check(notifyModem($api,'TX.ERROR',['request_id'=>$rid,'message'=>$token],$now)[0]['params']['REASON']==='modem_error'
    && !$api->busy(),'terminal modem error releases active request without reflecting remote text');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',30,'XX9XXX MSG TEST')));
$rid=$send['payload']['request_id'];
$bad=reply($api,'30',['code'=>'unsupported_character','message'=>$token],$now,'ERROR')[1];
check($bad[0]['type']==='TX.ERROR' && $bad[0]['params']['REQUEST_ID']===$rid
    && $bad[0]['params']['REASON']==='unsupported_character' && !$api->busy()
    && !str_contains(json_encode($bad),$token),'unsupported character rejection is correlated and redacted');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',31,'XX9XXX MSG TEST')));
$rid=$send['payload']['request_id'];
$bad=notifyModem($api,'TX.ERROR',['request_id'=>$rid,'reason'=>'message_cannot_be_encoded_losslessly','message'=>$token],$now);
check($bad[0]['type']==='TX.ERROR' && $bad[0]['params']['REQUEST_ID']===$rid
    && $bad[0]['params']['REASON']==='message_cannot_be_encoded_losslessly' && !$api->busy()
    && !str_contains(json_encode($bad),$token),'lossless encoding failure is correlated and redacted');
$send=wire($api->encode(legacy('TX.SEND_MESSAGE',32,'XX9XXX MSG TEST')));
$rid=$send['payload']['request_id'];
$bad=notifyModem($api,'TX.ERROR',['request_id'=>$rid,'reason'=>$token],$now);
check($bad[0]['params']['REASON']==='modem_error' && !str_contains(json_encode($bad),$token),
    'unknown modem error text is redacted');
$api->encode(legacy('MODE.GET_SPEED',28));
reply($api,'28',['speeds'=>['E']],$now);
check($api->failed() && !$api->txAvailable() && $api->receiveModes()===[],'decoder mask drift fails closed');
echo "PASS $count JS8Modem API checks\n";
