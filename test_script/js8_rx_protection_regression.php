<?php
/** Offline receive protection tests, no radio or DB. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
class CM_FIDO_JS8_Queries {
    public static function observe(...$args): void {}
    public static function authorized(...$args): bool { return false; } // The synthetic caller has no approved account.
}
require __DIR__ . '/fixtures/js8_worker_options.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
require_once __DIR__ . '/../includes/class-cm-fido-rf-beacon.php';
$count = 0;
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    ++$GLOBALS['count'];
}
$guard = new CM_FIDO_JS8_RX_Protection();
$frame = static fn(string $text, int $bits, int $offset = 2468, int $speed = 0): array =>
    ['type'=>'RX.ACTIVITY','value'=>$text,'params'=>['BITS'=>$bits,'DIAL'=>7078000,'OFFSET'=>$offset,'SPEED'=>$speed]];
$directed = static fn(string $from,string $to,int $speed=0): array =>
    ['type'=>'RX.DIRECTED','value'=>'ACK','params'=>['FROM'=>$from,'TO'=>$to,'SPEED'=>$speed,'DIAL'=>7078000,'OFFSET'=>2468]];
foreach ([0=>15,1=>10,2=>6,4=>30,8=>4,99=>30] as $speed=>$seconds) {
    check(CM_FIDO_JS8_RX_Protection::seconds($speed)===$seconds,'slot duration');
    $guard->clear();
    $guard->receive($directed('W7FAA','KO4YAW',$speed),'KO4YAW',1000);
    check($guard->active(1000+6*$seconds-1) && !$guard->active(1000+6*$seconds),'six slots by speed');
}
$guard->receive($frame('W7FAA: OTHERCALL HEARING KO4YAW',1),'KO4YAW',2000);
check(!$guard->active(2000),'callsign mentioned, not destination');
$guard->receive($directed('W7FAA','@HB'),'KO4YAW',2000);
check(!$guard->active(2000),'group HB does not protect');
$guard->receive($frame('W7FAA: KO4YAW HEARING',1),'KO4YAW',2001);
check($guard->active(2001) && $guard->replyPeer(2001)==='','early header starts protection, no reply');
$guard->receive($frame('MORE',0,2471),'KO4YAW',2050);
check(!$guard->active(2091),'unmatched offset does not extend');
$guard->receive($frame('W7FAA: KO4YAW HEARING',1),'KO4YAW',2100);
$guard->receive($frame('MORE',0,2470),'KO4YAW',2180);
check($guard->active(2269) && $guard->replyPeer(2180)==='','matched continuation extends');
$guard->receive($directed('W7FAA','KO4YAW'),'KO4YAW',2181);
check($guard->replyPeer(2181)==='W7FAA','completed directed request permits peer reply');
$guard->receive($directed('W8NAL','KO4YAW'),'KO4YAW',2182);
check($guard->replyPeer(2182)==='','multiple peers prevent reply exception');
$guard->clear(); $guard->outgoing('W7FAA',0,3000);
$guard->txEvent('TX.START',[],3002); $guard->txEvent('TX.FRAME',[],3100); $guard->txEvent('TX.END',[],3110);
check($guard->active(3199) && !$guard->active(3200),'outgoing window from TX.END, not submission');
$guard->outgoing('@BLOG',0,3300);
check($guard->replyPeer(3300)==='' && $guard->active(3389),'group query receive window');
$guard->configure(['js8_rx_protection'=>false]); $guard->receive($directed('W7FAA','KO4YAW'),'KO4YAW',3400);
check(!$guard->active(3400),'disabled clears and ignores activity');
$guard->configure(['js8_rx_protection_slots'=>2]); $guard->receive($directed('W7FAA','KO4YAW'),'KO4YAW',3500);
check($guard->active(3529) && !$guard->active(3530),'configured two slots');

$card=['portnum'=>7,'driver'=>'js8','enabled'=>true,'host'=>'localhost','tcpport'=>2442,'channel'=>0,'listen_only'=>false,'js8_heartbeat_interval'=>5];
$worker=new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',7);
$socket=fopen('php://temp','w+');
$set=static fn(string $key,$v)=>(new ReflectionProperty($worker,$key))->setValue($worker,$v);
$get=static fn(string $key)=>(new ReflectionProperty($worker,$key))->getValue($worker);
$set('socket',$socket);
$tick=static fn(int $now,bool $manual=false,?array $settings=null)=>$worker->heartbeatTick($now,$settings??$card,$manual);
$event=static fn(array $message,int $now)=>(new ReflectionMethod($worker,'handleRadioEvent'))->invoke($worker,$message,$now);
$allowed=static fn(array $job,int $now)=>(new ReflectionMethod($worker,'rxJobAllowed'))->invoke($worker,$job,$now);
$ready=['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false]],
    'STATION.CALLSIGN'=>['value'=>'KO4YAW'],'STATION.GRID'=>['value'=>'DM79'],
    'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']];
$tick(10000,true);
check($get('job')['kind']==='manual','manual HB preflight');
$event($frame('W7FAA: KO4YAW HEARING',1),10001);
$set('checks',$ready);
$tick(10001);
check($get('job')===null && $get('pendingHeartbeat')!==null,'incoming header cancels preflight, retains HB');
check(!$allowed(['kind'=>'reply','call'=>'K9ROB'],10001),'unrelated HB reply blocked');
check(!$allowed(['kind'=>'query','call'=>'W7FAA'],10001),'same-peer incomplete request blocked');
check(!$allowed(['kind'=>'auto-pickup'],10001),'auto pickup blocked');
$event($directed('W7FAA','KO4YAW'),10015);
check($allowed(['kind'=>'query','call'=>'W7FAA'],10015) && !$allowed(['kind'=>'query','call'=>'W8NAL'],10015),'only matching completed request eligible');
check($allowed(['kind'=>'mail-query','mail'=>['from'=>'W7FAA']],10015) && $allowed(['kind'=>'mail-ack','call'=>'W7FAA'],10015),'matching mailbox response and ACK eligible');
$worker->queueStationQuery(['expires'=>10050,'destination'=>'W8NAL','command'=>'SNR?','id'=>'fixture','endpoint'=>CM_FIDO_RF_Beacon::endpoint($card)]);
for($now=10016;$now<=10104;$now+=4) { $tick($now); }
check($get('outboundQuery')['expires']>10105 && $get('job')===null,'caller queue survives protected wait');
$tick(10110);
check($get('job')['kind']==='station-query','caller queue resumes before heartbeat after hold');
$set('checks',$ready); $tick(10111);
check($get('job')===null,'unapproved synthetic caller is not transmitted');
$tick(10112);
check($get('job')['kind']==='manual','pending heartbeat resumes after caller is resolved');
$set('checks',$ready); $tick(10113);
rewind($socket);
check(substr_count(stream_get_contents($socket),'"type":"STATION.SEND_HB"')===1,'one heartbeat submitted after hold');
check($get('outboundQuery')===null,'caller job claimed once after protected wait');
fclose($socket);
echo "PASS $count directed receive protection checks\n";
