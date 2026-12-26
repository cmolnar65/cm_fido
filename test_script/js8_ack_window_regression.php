<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
require __DIR__ . '/fixtures/js8_outbox_db.php';
$wpdb=new JS8OutboxDB();
require __DIR__.'/../includes/class-cm-fido-js8-relay-outbox.php';
function ck($v,$m) { if (!$v) throw new RuntimeException($m); echo "PASS: $m\n"; }
function createJob($id,$peer,$now,$seconds=180,$kind='ACK') {
    $job=['id'=>$id,'user'=>1,'packet'=>0,'port'=>7,'operator'=>'KO4YAW','expires'=>$now+180];
    $route=['path'=>['KO4YAW',$peer],'kind'=>'direct'];
    ck(CM_FIDO_JS8_Relay_Outbox::add($job,$route,$now)!==null,'job queued');
    ck(CM_FIDO_JS8_Relay_Outbox::update($id,'SUBMITTING',$now),'job submitting');
    ck(CM_FIDO_JS8_Relay_Outbox::update($id,'SUBMITTED',$now),'job submitted');
    ck(CM_FIDO_JS8_Relay_Outbox::update($id,'TRANSMITTING',$now+1),'job started');
    ck(CM_FIDO_JS8_Relay_Outbox::update($id,'TX COMPLETED',$now+60,'',0,[],
        ['kind'=>$kind,'station'=>'KO4YAW','peer'=>$peer,'endpoint'=>'ep','seconds'=>$seconds]),'job completed');
}
createJob('id1','WD5EED',1000);
ck(CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(7,'ep',1061)===1240,'three minutes begin at TX END');
ck(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,'ep','KO4YAW','OTHER1','ACK',1080,1080,true)==='ignored','wrong sender rejected');
ck(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,'ep','KO4YAW','WD5EED','ACK',1080,1080,true)==='matched:id1','possible ACK matched');
ck(CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(7,'ep',1081)===0,'matching ACK releases heartbeat hold');
createJob('id2','KN6OEH',1100);
createJob('id3','KN6OEH',1105);
ck(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,'ep','KO4YAW','KN6OEH','ACK',1170,1170,true)==='ambiguous','overlapping same-peer ACK is ambiguous');
ck(CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(7,'ep',1170)===1345,'ambiguous ACK leaves both windows active');
ck(CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(7,'ep',1345)===0,'hold ends at deadline');
ck(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,'ep','KO4YAW','KN6OEH','ACK',1346,1346,true)==='ignored','late ACK is not assigned');
createJob('id4','W1WTO',1400,180,'HEARING');
ck(CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(7,'ep',1461)===0,'query does not hold heartbeats');
ck(CM_FIDO_JS8_Relay_Outbox::observeResponse(7,'ep','KO4YAW','W1WTO','HEARING',1470,1470,true)==='matched:id4','query response recorded separately');
echo "PASS ACK window regression\n";
