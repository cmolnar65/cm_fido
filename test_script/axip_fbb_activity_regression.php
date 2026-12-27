<?php
declare(strict_types=1);
require_once dirname(__DIR__)."/worker/cm-fido-axip-worker.php";
require_once dirname(__DIR__).'/includes/class-cm-fido-fbb-activity.php';
define('CM_FIDO_VERSION','test');
function get_option($name,$default) { return $default; }
function check_activity(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$peer='T1ABC-8';
$links = new CM_FIDO_AX25_Link_Engine('K0BBS-1',1,'');
$route=['enabled'=>true,'callsign'=>$peer,'fbb_blocked'=>true,'allow_binary'=>true,'use_b1'=>true,
    'use_b2'=>true,'request_reverse'=>true,'connect_script'=>"C 1 $peer\nBBS"];
$send = static fn()=>true;
$start = static function() use (&$events,&$writes,$peer,$route,$send) {
    $events=$writes=[];
    $f = new CM_FIDO_AX25_FBB_Forwarder('K0BBS',
        static function($peer,$bytes) use (&$writes) { $writes[]=$bytes; return true; },
        static function($e) use (&$events) { $events[]=$e; },environment:['unused','localhost']);
    $f->tick([$route],new CM_FIDO_AX25_Link_Engine('K0BBS-1',1,''),[$peer],$send);
    $f->onLinkConnected($peer);
    return $f;
};
foreach (['FHIM'=>'Normal','B1FHIM'=>'B1','B2FHIM'=>'B2'] as $flags=>$mode) {
    $f=$start();
    $f->handleInformation($peer,"[BPQ-6.0-");
    $f->handleInformation($peer,$flags."$]\r");
    $f->handleInformation($peer,'de T1ABC>');
    check_activity(!in_array("BBS\r",$writes,true) && in_array($mode,array_column($events,"advertised_mode"),true),
        "direct fragmented $mode greeting suppresses BBS");
    if ($mode!=='Normal') check_activity($f->reverseMode($peer)===($mode==='B1'?'FA':'FC'), 'negotiated reverse mode');
    else check_activity(isset($events[array_key_last($events)]['sid_reason']), 'normal SID does not enable unconfigured binary forwarding');
}
$f=$start();
$f->handleInformation($peer,"[NODE-INFO]\rNODE>");
check_activity(!$writes && !in_array("packet_fbb_direct_mailbox",array_column($events,"event"),true),'node prompt is insufficient evidence');
$prop=new ReflectionProperty($f,'sessions');
$prop->setAccessible(true);
$state=$prop->getValue($f);
$state[$peer]['bbs_deadline']=0;
$prop->setValue($f,$state);
$f->tick([],$links,[$peer],$send);
$f->handleInformation($peer,"[BPQ-6.0-B1F$]\r>\r");
check_activity($writes[0]==="BBS\r" && !in_array('packet_fbb_direct_mailbox',array_column($events,'event'),true),
    'fallback BBS is sent once and response is not attributed to a direct greeting');
$f->onLinkDisconnected($peer,'link_disconnected');
check_activity(end($events)['phase']==='reverse_receive','incomplete reverse disconnect remains a failure');
$f=$start();
$state=$prop->getValue($f);
unset($state[$peer]['bbs_deadline']);
$state[$peer]['partner']['netrom_mailbox']=true;
$state[$peer]['phase']='waiting_idmsg';
$prop->setValue($f,$state);
$f->handleInformation($peer,"Welcome\r[BPQ-6.0-B2F$]\r>\r");
check_activity(!in_array("BBS\r",$writes,true) && in_array('B2',array_column($events,'advertised_mode'),true),
    'NET/ROM banner and direct greeting in one block');
foreach (['BBS BUSY'=>'remote_busy','Mailbox unavailable'=>'remote_mailbox_unavailable','Invalid command'=>'remote_command_rejected'] as $line=>$reason) {
    $f=$start();
    $f->handleInformation($peer,$line."\r");
    check_activity(end($events)['reason']===$reason,$reason);
}
$f=$start();
$f->tick([array_replace($route,['connect_script'=>'ATTACH 7'])],$links,[$peer],$send);
check_activity(end($events)['reason']==='invalid_connect_script','invalid script warning');
$f=$start();
$prop->setValue($f,[]);
$last=new ReflectionProperty($f,'lastAttempt');
$last->setAccessible(true);
$last->setValue($f,[$peer=>['forward'=>time()-3600,'reverse'=>time()-3594]]);
$f->tick([$route],new CM_FIDO_AX25_Link_Engine('K0BBS-1',1,''),[$peer],$send);
check_activity(end($events)['coalesced'] && end($events)['reverse_poll'],'nearby automatic polls combined');

$meta=['event'=>'packet_fbb_bulletin_tossed','bid'=>'BID_123','message_type'=>'B','area'=>'NEWS','message_number'=>7];
check_activity(CM_FIDO_FBB_Event::decode(CM_FIDO_FBB_Event::encode($meta+['peer'=>'fake','body'=>'secret']))==$meta,
    'receiver IPC retains only bounded metadata');
$path=tempnam(sys_get_temp_dir(),'fbb-');
$now=time();
try {
    foreach ([$meta,['event'=>'packet_fbb_outbound_message_accepted'],
        ['event'=>'packet_fbb_outbound_message_finished','result'=>'forwarded','message_type'=>'B'],
        ['event'=>'packet_fbb_outbound_duplicate_skipped','bid'=>'A'],
        ['event'=>'packet_fbb_outbound_duplicate_skipped','bid'=>'A'],
        ['event'=>'packet_fbb_outbound_duplicate_skipped','bid'=>'A','peer'=>'K0BBB'],
        ['event'=>'packet_fbb_outbound_session_failed','time'=>gmdate('c',$now-1900)]] as $e) {
        file_put_contents($path,json_encode($e+['time'=>gmdate('c',$now),'peer'=>$peer])."\n",FILE_APPEND);
    }
    $row=CM_FIDO_FBB_Activity::read($path,30,$now)['rows'][$peer];
    check_activity($row['TX bulletins']===1 && $row['RX bulletins']===1 && $row['Repeat skips']===1
        && !isset($row['Failures']), 'distinct transfers, duplicate accounting and time window');
    $filtered=CM_FIDO_FBB_Activity::read($path,15,$now,'K0BBB');
    check_activity(array_keys($filtered['rows'])===['K0BBB'] && array_unique(array_column($filtered['recent'],1))===['K0BBB'],'partner filter isolates totals and recent events');
    foreach ([90,360,1440,10080] as $minutes) check_activity(CM_FIDO_FBB_Activity::read($path,$minutes,$now)['rows'][$peer]['Failures']===1, "window $minutes");
} finally { unlink($path); }

function wp_date($format,$at) { return gmdate($format,$at); }
$history=[];
$recycle=['event'=>'packet_fbb_idle_link_closed_for_poll'];
foreach ([0,100,200,300] as $delta) {
    $warning=CM_FIDO_FBB_Event::observe($history,$recycle,true,$now+$delta);
    check_activity($warning===($delta===200),'persistent link threshold and cooldown '.$delta);
}
CM_FIDO_FBB_Event::observe($history,['event'=>'packet_fbb_outbound_mailbox_ready',
    'remote_sid'=>'BPQ-6.0.26-B2FWIHJM$','proposal_format'=>'FA'],false,$now);
check_activity($history['capability']['advertised']==='B2' && $history['capability']['selected']==='B1'
    && !isset($history['recycles']), 'remote B2 differs from selected B1, persistence reset');
foreach (array_merge(array_fill(0,14,'connecting'),['waiting_prompt','reverse_receive']) as $phase) {
    CM_FIDO_FBB_Event::observe($history,['event'=>'packet_fbb_outbound_session_failed','phase'=>$phase,
        'reason'=>'session_timeout','body'=>'SECRET'],false,$now);
}
check_activity(count($history['failures'])===12 && !str_contains(json_encode($history),'SECRET')
    && array_slice(array_column($history['failures'],'stage'),-3)===['connection','negotiation','transfer'],
    'bounded history distinguishes connection, negotiation and transfer');
$receiver=new CM_FIDO_AX25_FBB_Receiver('K0BBS','',static fn()=>true,static function(){},maintenanceOnly:true);
$f=new CM_FIDO_AX25_FBB_Forwarder('K0BBS',$send,static function(){});
foreach (['0100-2359'=>[false,'01:00'],'2300-0100'=>[true,'00:30'],"0300-0400\n0500-0600"=>[false,'03:00']] as $window=>[$open,$next]) {
    $stamp=strtotime('2026-12-27 00:30 UTC');
    $entry=$f->partnerStatus([$route+['times'=>$window]],[$peer],$links,$receiver,$stamp)[$peer];
    check_activity($entry['window_open']===$open && $entry['windows']===$window
        && gmdate('H:i',$entry['next_poll'])===$next,'respects local forwarding windows '.$next);
}
