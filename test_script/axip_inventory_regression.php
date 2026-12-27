<?php
declare(strict_types=1);
require __DIR__.'/fixtures/fbb_test_database.php';
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';

function inventory_check(bool $ok,string $name): void
{
    if (!$ok) throw new RuntimeException("FAIL: $name");
    echo "PASS: $name\n";
}

$peer=fbb_test_peer(15);
$root=sys_get_temp_dir().'/inventory-'.bin2hex(random_bytes(8));
mkdir($root,0700);
$id=gmdate('YmdHis').'-'.bin2hex(random_bytes(8));
$path="$root/$id.json";
$make=static function (string $bytes,string $destination='K0BBS-7') use ($peer) {
    $raw=cm_fido_ax25_encode_address($destination,false,true).cm_fido_ax25_encode_address($peer,true).$bytes;
    $frame=cm_fido_ax25_inspect_frame($raw);
    unset($frame['frame']);
    return $frame+['peer_callsign'=>$peer,'frame_base64'=>base64_encode($raw),'received_at'=>gmdate('c',time()-90000)];
};
$proposal=$make("\x10\xf0[TEST-1-B1FHIM$]\rFA B TEST WW AREA SAMPLE 120\rF>\r");
$banner=$make("\x10\xf0Welcome to TEST node\r");
$session="$root/.fbb-sessions/".hash('sha256',$peer).'.json';
try {
    inventory_check(CM_FIDO_AXIP_Inventory::classify($proposal)===['FBB proposals',['SAMPLE']],'SID with FA cannot be archived as a greeting');
    $ctrl=$make("\x3f",'K0BBS-5');
    $ctrl["frame"]=base64_decode($ctrl["frame_base64"]);
    inventory_check(CM_FIDO_AXIP_Spool_Control::unassignedConnect($ctrl,'K0BBS-7') &&
        !CM_FIDO_AXIP_Spool_Control::unassignedConnect($ctrl,'K0BBS-5'),'only unassigned local SSID SABM is excluded');
    $header=str_repeat("\x00",19);
    $ack=$make("\x10\xcf".$header."\x06\xae");
    inventory_check(CM_FIDO_AXIP_Spool_Control::unusualControl(base64_decode($ack['frame_base64']))==='ack_extra_data','nonstandard acknowledgment retained');
    $rtt=$make("\x10\xcf".cm_fido_ax25_encode_address('L3RTT',false).str_repeat("\x00",41));
    inventory_check(CM_FIDO_AXIP_Spool_Control::unusualControl(base64_decode($rtt['frame_base64']))==='short_rtt','short RTT packet diagnosed');
    $chat=$make("\x10\xcf".$header."\x05[BPQChatServer-1.0]\r");
    inventory_check(CM_FIDO_AXIP_Inventory::classify($chat)[0]==='Chat' &&
        CM_FIDO_AXIP_Inventory::classify($make("\x10\xf0?\r"))[0]==='Terminal command','Chat and terminal distinguished');
    file_put_contents($path,json_encode($proposal));
    inventory_check(!CM_FIDO_AXIP_Inventory::abandon($root,$id,$peer) && is_file($path),'proposal survives abandoned sign-on');
    file_put_contents($path,json_encode($banner));
    $digest=hash_file('sha256',$path);
    $inspect=static fn()=>(new CM_FIDO_AXIP_Inventory($root))->inspect($id);
    $move=static fn(bool $restore=false)=>CM_FIDO_AXIP_Inventory::move($root,$id,$digest,$restore,1,!$restore);
    inventory_check($inspect()['status']==='archive candidate' && !CM_FIDO_FBB_Recovery_DB::listPeer($peer),'dry run leaves ledger untouched');
    $lock=CM_FIDO_AXIP_Inventory::lock($root,true);
    $blocked=false;
    try { $move(); } catch (RuntimeException $e) { $blocked=true; }
    fclose($lock);
    inventory_check($blocked && is_file($path),'worker lock blocks moves');
    mkdir("$root/.fbb-sessions",0700);
    file_put_contents($session,json_encode(['peer'=>$peer,'phase'=>'complete','active'=>true,'pending_queue_ids'=>[$id]]));
    inventory_check(!$move(),'file checkpoint blocks archive');
    file_put_contents($session,json_encode(['peer'=>$peer,'phase'=>'complete','active'=>true,'pending_queue_ids'=>[],'safe_queue_ids'=>[$id]]));
    touch($session,time()-300);
    clearstatcache();
    inventory_check(!CM_FIDO_AX25_FBB_Receiver::cleanupEmptySessions($root,time()),'completed checkpoint kept while file exists');
    CM_FIDO_FBB_Recovery_DB::acquireOwner($peer);
    inventory_check(!$move(),'active database owner blocks move');
    CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    inventory_check(!CM_FIDO_AXIP_Inventory::move($root,$id,str_repeat('0',64),false,1),'stale digest denied');
    CM_FIDO_FBB_Recovery_DB::quarantine($root,$id,$peer,false);
    inventory_check($move() && !is_file($path),'reviewed candidate archived');
    inventory_check($move(true) && hash_file('sha256',$path)===$digest && !CM_FIDO_FBB_Recovery_DB::quarantine($root,$id,$peer,false),'restore preserves bytes across restart');
    inventory_check($inspect()['status']==='review' && !$move(),'bulk maintenance leaves restored evidence alone');
    $sender=new CM_FIDO_AX25_FBB_Forwarder('K0BBS',static fn()=>true,static function () {},
        archiveBanner:static fn($peer,$id)=>CM_FIDO_AXIP_Inventory::abandon($root,$id,$peer));
    $sessions=new ReflectionProperty($sender,'sessions');
    if (PHP_VERSION_ID<80100) $sessions->setAccessible(true);
    $base=['phase'=>'waiting_prompt','partner'=>['callsign'=>$peer],'reverse_only'=>true,'reverse_due'=>true,
        'buffer'=>'','remote_sid'=>'','script'=>['commands'=>[]]];
    $sessions->setValue($sender,[$peer=>$base]);
    $sender->handleInformation($peer,"Welcome to TEST node\r",$id);
    $sender->onLinkDisconnected($peer,'link_disconnected');
    inventory_check(!file_exists($path) && is_file("$root/.quarantine/$id.json"),'abandoned banner archived');
    $sessions->setValue($sender,[$peer=>$base]);
    $handled=[];
    $sender->handleInformation($peer,"[TEST-1-IHJM$]\rde TEST>\r",$id,$handled);
    inventory_check($handled===[$id] && $sender->activePeers()[$peer]['phase']==='mbl_ready','MBL fallback retires sign-on after SID admission');
    unlink("$root/.quarantine/$id.json");
    inventory_check(CM_FIDO_AX25_FBB_Receiver::cleanupEmptySessions($root,time())===1,'completed checkpoint with stale active flag removed');
    $lock = CM_FIDO_AXIP_Inventory::lock($root);
    $id=gmdate('YmdHis').'-'.bin2hex(random_bytes(8));
    $path="$root/$id.json";
    file_put_contents($path,json_encode($banner));
    CM_FIDO_FBB_Recovery_DB::quarantine($root,$id,$peer,false);
    $scan=static fn()=>CM_FIDO_AXIP_Inventory::reconcileLedger($root,$lock);
    inventory_check($scan()['present']===1,'exact active spool record counted');
    unlink($path);
    inventory_check($scan()['missing']===1,'missing evidence remains unresolved');
    file_put_contents("$root/.quarantine/$id.json",json_encode($proposal));
    inventory_check($scan()['review']===1,'changed archive cannot retire inventory');
    file_put_contents("$root/.quarantine/$id.json",json_encode($banner));
    inventory_check($scan()['archive_verified']===1 && $scan()['archive_verified']===0
        && is_file("$root/.quarantine/$id.json"),'verified archive reconciled once without touching bytes');
    fclose($lock);
} finally {
    CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    fbb_test_cleanup($peer);
    foreach ([$path,$session,"$root/.quarantine/$id.json"] as $file) if (is_file($file)) unlink($file);
    foreach (["$root/.fbb-sessions","$root/.quarantine",$root] as $dir) if (is_dir($dir)) rmdir($dir);
}
