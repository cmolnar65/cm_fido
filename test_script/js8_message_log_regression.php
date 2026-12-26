<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', sys_get_temp_dir() . '/js8-msg-log-' . bin2hex(random_bytes(8)));
require __DIR__ . '/fixtures/js8_outbox_db.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require_once __DIR__ . '/../includes/class-cm-fido-rf-beacon.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-relay-outbox.php';
class CM_FIDO_JS8_Queries {
    public static function observeDirectResponse(string $id, string $kind, int $now): void {}
}
function wp_unslash($v) { return $v; }
require __DIR__ . '/../includes/class-cm-fido-js8-message-log.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';
require __DIR__ . '/../includes/class-cm-fido-js8-mail.php';
class CM_FIDO_Packet_Users {
    public static function resolve_personal_recipient($call): array { return ['status'=>'approved','user_id'=>23]; }
    public static function approved_sender_for_user($user): array { return ['callsign'=>'KO4YAW']; }
}
class CM_FIDO_Packet_Bulletins { public static function deferred_table(): string { return 'mail'; } }
class FakeMessageDB {
    public int $insert_id=123;
    public int|false $result=1;
    public function prepare($sql,...$args) { return $sql; }
    public function query($sql) { return $this->result; }
    public function get_var($sql) { return 123; }
}
$wpdb=new FakeMessageDB();
function verify(bool $ok, string $name): void {
    if (!$ok) { throw new RuntimeException($name); }
    ++$GLOBALS['count'];
}
$count=0;
$now=time();
$base=['FROM'=>'W7FAA','TO'=>'KO4YAW','CMD'=>' MSG','UTC'=>$now*1000,'TEXT'=>'KO4YAW MSG HELLO ♢'];
try {
    $trace=CM_FIDO_JS8_Message_Log::inbound(7,'KO4YAW',$base,$now);
    verify(is_array($trace) && str_starts_with($trace['trace_id'],'rx-'),'trace assigned');
    CM_FIDO_JS8_Message_Log::write(7,'RX','mail.storage',$now,$trace+['mail_id'=>123,'recipient'=>'KO4YAW','reason'=>'stored','text'=>'HELLO']);
    CM_FIDO_JS8_Message_Log::inbound(7,'KO4YAW',array_replace($base,['TEXT'=>'KO4YAW MSG PARTIAL']),$now);
    verify(CM_FIDO_JS8_Message_Log::inbound(7,'KO4YAW',array_replace($base,['TO'=>'OTHER']),$now)===null,'overheard not copied');
    CM_FIDO_JS8_Message_Log::job(7,['id'=>'queued-1','operator'=>'KO4YAW','destination'=>'W7FAA','command'=>'MSG GOOD DAY'],'tx.worker_queued',$now);
    CM_FIDO_JS8_Message_Log::job(7,['id'=>'queued-1','operator'=>'KO4YAW','destination'=>'W7FAA','command'=>'MSG GOOD DAY'],'tx.deferred',$now,'guard');
    CM_FIDO_JS8_Message_Log::job(7,['command'=>'SNR?'],'tx.worker_queued',$now);
    $path=CM_FIDO_JS8_MESSAGE_LOG_DIR.'/port-7-js8-'.gmdate('Y-m-d',$now).'.jsonl';
    $rows=[];
    foreach(file($path,FILE_IGNORE_NEW_LINES) as $line){
        $envelope=json_decode($line,true,512,JSON_THROW_ON_ERROR);
        verify(hash('sha256',$envelope['record'])===$envelope['sha256'],'checksum');
        $rows[]=json_decode($envelope['record'],true,512,JSON_THROW_ON_ERROR);
    }
    verify(count($rows)===5,'five relevant records only');
    verify($rows[0]['text']==='KO4YAW MSG HELLO ♢' && $rows[1]['text']==='HELLO','assembled content');
    verify($rows[0]['trace_id']===$rows[1]['trace_id'] && $rows[1]['mail_id']==='123','mail correlation');
    verify($rows[2]['kind']==='rx.incomplete' && !isset($rows[2]['text']),'partial body excluded');
    verify($rows[3]['text']==='MSG GOOD DAY' && $rows[4]['reason']==='guard','outgoing correlation');
    verify((fileperms($path)&0777)===0640,'private file permissions');
    $event=CM_FIDO_JS8_Mail::event(['type'=>'RX.DIRECTED','params'=>$base],'KO4YAW');
    $diag=null;
    verify($event!==null && CM_FIDO_JS8_Mail::store($event,7,true,7,20,$now,0,$diag)===123,'mail store ID preserved');
    verify($diag['reason']==='stored' && $diag['recipient_user_id']===23 && $diag['ack_pending']==='yes','stored approved/ACK diagnostic');
    $wpdb->result=0; $wpdb->insert_id=0;
    verify(CM_FIDO_JS8_Mail::store($event,7,true,7,20,$now,0,$diag)===0 && $diag['reason']==='duplicate' && $diag['mail_id']===123,'duplicate traced without changing ACK result');
    $wpdb->result=false;
    verify(CM_FIDO_JS8_Mail::store($event,7,true,7,20,$now,0,$diag)===0 && $diag['reason']==='database_write_failed','failed write diagnostic');
    $rc=new ReflectionClass(CM_FIDO_JS8_Port::class);
    $worker=$rc->newInstanceWithoutConstructor();
    (new ReflectionProperty($worker,'number'))->setValue($worker,7);
    $tx=new ReflectionProperty($worker,'messageLogTx');
    $tx->setValue($worker,['data'=>['trace_id'=>'queued-1','text'=>'W7FAA MSG GOOD DAY','to'=>'W7FAA','from'=>'KO4YAW','status'=>'api_submitted_rf_unconfirmed'],'stage'=>'submitted','time'=>$now]);
    $observe=new ReflectionMethod($worker,'observeMessageLogTx');
    $observe->invoke($worker,'TX.START',[],$now+1);
    $observe->invoke($worker,'TX.END',[],$now+2);
    // Direct ACKs correlate against the persisted outbox after TX.END, even
    // when the transient modem observation is no longer available.
    $tx->setValue($worker, null);
    $wpdb = new JS8OutboxDB();
    $card = ['driver'=>'js8','host'=>'localhost','tcpport'=>2442,'channel'=>0];
    foreach (['port'=>$card,'serviceCard'=>$card,'localCall'=>'KO4YAW'] as $property=>$value) {
        (new ReflectionProperty($worker, $property))->setValue($worker, $value);
    }
    $job = ['id'=>'queued-1','user'=>23,'packet'=>0,'port'=>7,'operator'=>'KO4YAW','expires'=>$now+180];
    $route = ['path'=>['KO4YAW','W7FAA'],'kind'=>'direct'];
    verify(CM_FIDO_JS8_Relay_Outbox::add($job,$route,$now)!==null,'outbox job queued');
    foreach (['SUBMITTING','SUBMITTED','TRANSMITTING'] as $state) {
        verify(CM_FIDO_JS8_Relay_Outbox::update('queued-1',$state,$now),'outbox '.$state);
    }
    $window = ['kind'=>'ACK','station'=>'KO4YAW','peer'=>'W7FAA','endpoint'=>CM_FIDO_RF_Beacon::endpoint($card),'seconds'=>180];
    verify(CM_FIDO_JS8_Relay_Outbox::update('queued-1','TX COMPLETED',$now+2,'',0,[],$window),'ACK window opened');
    $response = new ReflectionMethod($worker,'observeOutboxResponse');
    $ack = ['TO'=>'KO4YAW','CMD'=>'ACK'];
    $before = file($path);
    $response->invoke($worker,['FROM'=>'OTHER1']+$ack,$now+3,true,false);
    verify(file($path)===$before,'unrelated ACK not attributed');
    $response->invoke($worker,['FROM'=>'W7FAA']+$ack,$now+4,true,false);
    verify(count(file($path))===count($before)+1,'matching possible ACK logged once');
    $response->invoke($worker,['FROM'=>'W7FAA']+$ack,$now+5,true,false);
    verify(count(file($path))===count($before)+1,'matching possible ACK ends observation');
    $last=array_map(static fn($line)=>json_decode(json_decode($line,true)['record'],true),array_slice(file($path),-3));
    verify(array_column($last,'kind')===['tx.possible_start','tx.possible_end','tx.possible_remote_ack'],'observations persisted');
    verify($last[2]['trace_id']==='queued-1','TX trace preserved');
    CM_FIDO_JS8_Message_Log::write(8,'RX','rx.complete',$now-40*86400,['text'=>'OLD']);
    CM_FIDO_JS8_Message_Log::maintain($now);
    verify(count(glob(CM_FIDO_JS8_MESSAGE_LOG_DIR.'/*.jsonl'))===1,'retention removes old disabled/removed ports');
    echo "PASS $count message log checks\n";
} finally {
    foreach(glob(CM_FIDO_JS8_MESSAGE_LOG_DIR.'/*.jsonl')?:[] as $file) { unlink($file); }
    if(is_dir(CM_FIDO_JS8_MESSAGE_LOG_DIR)) { rmdir(CM_FIDO_JS8_MESSAGE_LOG_DIR); }
}
