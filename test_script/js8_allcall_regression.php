<?php
/** Replay the packed-frame assembly results from JS8Modem in memory only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
define('ABSPATH', __DIR__);
class CM_FIDO_JS8_Queries { public static function observe(...$args): void {} }
class CM_FIDO_JS8_Mail {
    public static string $answer = 'NO';
    public static function query(array $job, int $now): string {
        if ($job['kind'] !== 'list') throw new RuntimeException('Discovery attempted retrieval');
        return $job['from'].' '.self::$answer;
    }
}
function wp_unslash($value) { return $value; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key,$val,$ttl) { $GLOBALS['cache'][$key]=$val; return true; }
require __DIR__.'/fixtures/js8_worker_options.php';
require __DIR__.'/../includes/class-cm-fido-js8-received.php';
require __DIR__.'/../worker/class-cm-fido-js8-port.php';
require __DIR__.'/fixtures/js8_rig.php';
function checkAC(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo "PASS $label\n";
}
[$tick,$respond,$get,$log,$worker,$set,$card,$now] = rigFixture(19,'hamlib');
$set('reply',null);
$set('serviceCard',$card);
$set('stationFields',['STATION.CALLSIGN'=>['value'=>'KO4YAW']]);
$api=$get('modem');
$frames=json_decode(file_get_contents(__DIR__.'/fixtures/js8_allcall.json'),true,32,JSON_THROW_ON_ERROR);
$events=static function(array $packet) use ($api,$now) {
    $packet['payload']['first_slot_utc']=gmdate('Y-m-d\TH:i:s\Z',$now-15);
    $packet['payload']['last_slot_utc']=gmdate('Y-m-d\TH:i:s\Z',$now);
    return $api->accept(json_encode($packet,JSON_THROW_ON_ERROR),$now,7078000)[1];
};
$receive=static function(array $packet) use ($worker,$events,$now) {
    foreach ($events($packet) as $event) (new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$event,$now);
};
foreach (CM_FIDO_JS8_Allcall::SWITCHES as $key=>$name) {
    checkAC(CM_FIDO_JS8_Allcall::enabled([],$key) && !CM_FIDO_JS8_Allcall::enabled([$key=>'0'],$key),$name);
}
foreach (CM_FIDO_JS8_Allcall::MINUTES as $key=>$name) {
    checkAC(CM_FIDO_JS8_Allcall::minutes([],$key)===30 && CM_FIDO_JS8_Allcall::minutes([$key=>'45'],$key)===45
        && CM_FIDO_JS8_Allcall::minutes([$key=>-1],$key)===30,$name);
}
foreach (['SNR?','HEARING?','INFO?','GRID?','STATUS?','AGN?','MSG','MSG TO:','QUERY','CMD','ACK','YES','NO','CQ','>','WX?','BULL'] as $cmd) {
    checkAC(!CM_FIDO_JS8_Allcall::allows($card,$cmd),'suppress '.$cmd);
}
$legacy=['FROM'=>'N6GRG','TO'=>'@ALLCALL','UTC'=>$now*1000,'CMD'=>' QUERY CALL',
    'TEXT'=>'N6GRG: @ALLCALL QUERY CALL W1ABC? ♢ '];
checkAC(CM_FIDO_JS8_Allcall::parse('RX.DIRECTED',$legacy,$now)['text']==='W1ABC','original JS8Call sender prefix');
foreach (['W2ABC: @ALLCALL QUERY CALL W1ABC? ♢','@ALLCALL QUERY CALL ♢','@ALLCALL QUERY CALL W1ABC?','@ALLCALL QUERY CALL W1ABC? EXTRA ♢'] as $invalid) {
    checkAC(CM_FIDO_JS8_Allcall::parse('RX.DIRECTED',['TEXT'=>$invalid]+$legacy,$now)===null,'reject malformed or incomplete text');
}
checkAC(CM_FIDO_JS8_Allcall::parse('RX.DIRECTED',$legacy,$now+91)===null,'reject stale replay');
foreach ([2,3] as $i) {
    $yes=$events($frames[$i]);
    checkAC(!in_array('RX.DIRECTED',array_column($yes,'type'),true) && $yes[0]['params']['REASON']==='complete, unverified','YES remains unverified');
}
$bad=$frames[0];
$bad['type']='RX.INCOMPLETE';
$bad['payload']['reason']='timeout';
$bad['payload']['text']='';
$bad['payload']['structurally_complete']=false;
$bad['payload']['integrity']=['verified'=>false,'status'=>'unverified'];
$receive($bad);
checkAC(!$get('allcallQueue') && $get('allcallStats')['incomplete']===1,'lost continuation never authorizes TX');
$set('heard',[['call'=>'W1ABC','band'=>'40m','snr'=>-10,'time'=>$now-1620]]);
$receive($frames[0]);
$job=$get('allcallQueue')['N6GRG'] ?? null;
checkAC($job && $job['not_before'] >= $now+15 && $job['not_before'] <= $now+45,'stagger one to three slots');
$receive($frames[0]);
checkAC(count($get('allcallQueue'))===1 && str_contains($log(),'duplicate pending'),'duplicate suppressed');
$format=static fn($card)=>CM_FIDO_JS8_Port::formatQuery($job,$now,$card,'KO4YAW',$get('heard'),[],null);
checkAC($format($card)==='N6GRG YES -10 (27M)' && $format(['js8_allcall_age'=>20])==='','SNR and configured expiration');
checkAC(!$sent($tick(0)) && !$get('job'),'early tick is silent');
$pre=$tick(46);
$respond($pre,47);
$tx=$sent($tick(47));
checkAC(count($tx)===1 && $tx[0]['payload']['text']==='N6GRG YES -10 (27M)','one positive reply after modem preflight');
$block=new ReflectionMethod($worker,'allcallBlock');
$job['expires']=$now+4000;
checkAC($block->invoke($worker,$job,$card,$now+1846)==='requester cooldown'
    && $block->invoke($worker,$job,$card,$now+1847)===''
    && $block->invoke($worker,$job,$card+['js8_allcall_cooldown'=>60],$now+1847)==='requester cooldown','cooldown from submission, configurable');
foreach (['js8_auto_enabled','js8_allcall','js8_allcall_call'] as $key) {
    checkAC($block->invoke($worker,$job,$card+[$key=>false],$now+1900)!=='','recheck '.$key);
}
checkAC($block->invoke($worker,$job,['driver'=>'js8','js8_response_owner'=>'native']+$card,$now+1900)!=='','native ownership');
$set('serviceCard',$card+['js8_mail'=>true]);
$receive($frames[1]);
checkAC(!$get('allcallQueue') && str_contains($log(),'requester cooldown'),'cooldown spans inquiries');
$GLOBALS['cache']=[];
$receive($frames[1]);
$mail=$get('allcallQueue')['N6GRG'];
checkAC((new ReflectionMethod($worker,'queryResponse'))->invoke($worker,$mail,$now,$card)==='','no broadcast NO');
CM_FIDO_JS8_Mail::$answer='YES MSG ID 123 +2';
$receive($frames[1]);
checkAC(($get('allcallQueue')['N6GRG']['command'] ?? '')==='QUERY MSGS','header-only inquiry permits positive mailbox discovery');
$worker->heartbeatTick($now+48,$card+['js8_auto_enabled'=>false],false);
checkAC(!$get('allcallQueue') && !$get('job'),'AUTO off cancels pending replies');

// Run a complete mailbox transaction through a different logical port.
[$tick,$respond,$get,$log,$worker,$set,$card,$now] = rigFixture(21,'hamlib');
$card['js8_mail']=true;
$set('reply',null);
$set('serviceCard',$card);
$set('stationFields',['STATION.CALLSIGN'=>['value'=>'KO4YAW']]);
$packet=$frames[1];
$packet['payload']['first_slot_utc']=$packet['payload']['last_slot_utc']=gmdate('Y-m-d\TH:i:s\Z',$now);
[, $mailEvents]=$get('modem')->accept(json_encode($packet,JSON_THROW_ON_ERROR),$now,7078000);
foreach ($mailEvents as $event) (new ReflectionMethod($worker,'modemEvent'))->invoke($worker,$event,$now);
$worker->heartbeatTick($now+46,$card,false);
$stream=$get('socket');
rewind($stream);
$requests=[];
while (($line=fgets($stream))!==false) $requests[]=json_decode($line,true,32,JSON_THROW_ON_ERROR);
ftruncate($stream,0);
rewind($stream);
$respond($requests,47);
$worker->heartbeatTick($now+47,$card,false);
rewind($stream);
$tx=json_decode((string)fgets($stream),true,32,JSON_THROW_ON_ERROR);
checkAC($tx['type']==='TX.SEND' && $tx['payload']['text']==='N6GRG YES MSG ID 123 +2','positive offer includes additional eligible count');
checkAC($worker->status()['allcall']['submitted']===1,'Worker Status tracks submissions');
