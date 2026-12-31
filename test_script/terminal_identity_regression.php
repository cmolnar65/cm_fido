<?php
declare(strict_types=1);
// Disposable WordPress only. Keep all test identities and packet queues connection-local.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/template.php';
foreach (['auth','data','session'] as $part) require_once dirname(__DIR__)."/worker/class-cm-fido-packet-terminal-$part.php";
require_once dirname(__DIR__).'/worker/cm-fido-ax25-fbb-forwarder.php';
function checkIdentity(bool $ok, string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException($label.' '.$wpdb->last_error);
    echo "PASS: $label\n";
}
global $wpdb;
CM_FIDO_ISP_Mail::install();
wp_set_current_user(1);
$users = CM_FIDO_BPQ_Import::users_table();
$out = CM_FIDO_Packet_Bulletins::outgoing_table();
$areas = CM_FIDO_Packet_Bulletins::areas_table();
$deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
foreach ([$users,CM_FIDO_APRS_Messages::table(),CM_FIDO_ISP_Mail::table(),CM_FIDO_ISP_Mail::receipts_table(),
    $wpdb->prefix.'cm_fido_qwk_packets',$wpdb->prefix.'cm_fido_qwk_delivered',CM_FIDO_Packet_Bulletins::events_table(),$out,$areas,$deliveries,CM_FIDO_Packet_Bulletins::bids_table(), CM_FIDO_Packet_Bulletins::bulletins_table(),
    CM_FIDO_Packet_Bulletins::deferred_table(), CM_FIDO_Terminal_Callers::mailTable()] as $table) {
    $schema = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$table),ARRAY_N);
    checkIdentity($schema && false !== $wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],13)), 'temporary '.$table);
}
add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1]);
$now = current_time('mysql',true);
$wpdb->insert($users,['caller_login'=>'testoperator','caller_state'=>'pending','caller_password_hash'=>password_hash('FirstPass123',PASSWORD_DEFAULT),
    'approved'=>0,'callsign'=>'','callsign_key'=>'CALLER:TESTOPERATOR','source_flags'=>0x40000,'full_name'=>'Test Caller','caller_email'=>'test@example.org',
    'caller_qth'=>'Denver','postal_code'=>'80202','imported_at'=>$now,'updated_at'=>$now]);
$id = (int)$wpdb->insert_id;
function card(): string {
    ob_start();
    CM_FIDO_Terminal_Callers::renderAdmin();
    return ob_get_clean();
}
checkIdentity($id && !str_contains(card(),'Edit User'), 'Pending accounts have no packet privileges editor');
class SavedCaller extends Exception {}
add_filter('wp_redirect',static function($url){ throw new SavedCaller($url); });
add_filter('wp_die_handler',static fn()=>static function($msg){throw new DomainException((string)$msg);});
$_SERVER['REQUEST_METHOD']='POST';
$_POST=$_REQUEST=['caller'=>(string)$id,'operation_approve'=>'1','_wpnonce'=>wp_create_nonce('cm_fido_terminal_review')];
try { CM_FIDO_Terminal_Callers::review(); } catch (SavedCaller $saved) {
    checkIdentity(str_ends_with($saved->getMessage(),'#caller-'.$id),'Approval returns to the identity card');
}
$_GET['saved_caller']=$id;
$html = card();
checkIdentity(str_contains($html,'Edit User') && str_contains($html,'id="caller-'.$id.'" open') && !str_contains($html,'FirstPass123') && !str_contains($html,'$2y$'), 'Approved identity card hides credentials');
function saveCaller(int $id, array $extra=[]): void {
    $key='caller_nonce_'.$id;
    preg_match('/name="'.$key.'" value="([^"]+)"/',card(),$nonce);
    $_POST=$extra+['caller'=>(string)$id,$key=>$nonce[1],'full_name'=>'Test User','email'=>'updated@example.org','qth'=>'Aurora',
        'postal_code'=>'80012','home_bbs'=>'K0XYZ','callsign'=>'K0TST','qra'=>'DM79','edit_bpq_flags'=>'1','save_caller'=>'1',
        'bpq_flags'=>['permit_email'=>'1','allow_sending_bulls'=>'1'],'bpq_aprs_ssid'=>'5'];
    $_REQUEST=$_POST;
    try { CM_FIDO_Terminal_Callers::editCaller(); } catch (SavedCaller $saved) {}
}
try {
    saveCaller($id,['replacement'=>'NewPassword123','confirmation'=>'Wrong']);
    throw new RuntimeException('Password mismatch accepted');
} catch (DomainException $e) {
    if (!str_contains($e->getMessage(),'same password')) throw $e;
    checkIdentity(CM_FIDO_BPQ_Import::identity_by_id($id)->callsign==='', 'Mismatched reset blocks entire edit');
}
saveCaller($id,['replacement'=>'NewPassword123','confirmation'=>'NewPassword123']);
$row=CM_FIDO_BPQ_Import::identity_by_id($id);
checkIdentity(!$row->wordpress_user_id && $row->caller_qth==='Aurora' && $row->callsign==='K0TST' && $row->source_flags===(string)(0x50001000), 'Profile and inverted bulletin permission saved without WordPress user');
$station=['welcome'=>'','alias'=>'TEST','nodecall'=>'TEST','node'=>'TEST','bbs'=>'TEST','callsign'=>'K0XYZ'];
$session=new CM_FIDO_Packet_Terminal_Session($station,true,'fixture');
$session->receive("testoperator\rNewPassword123\r");
(new ReflectionProperty($session,'telnetEcho'))->setValue($session,true);
$session->output='';
$session->receive("PASSWD\rNewPassword123\rChangedPass123\rChangedPass123\r");
checkIdentity(str_contains($session->output,'Terminal password changed.') && !str_contains($session->output,'Pass123'), 'Self-service password change hides all three inputs');
checkIdentity(!CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','FirstPass123','fixture')
    && !CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','NewPassword123','fixture')
    && CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','ChangedPass123','fixture')['packet_id']===$id, 'Reset and change invalidate previous passwords');
$session->receive("PASSWD\rIncorrect123\rWrongPass123\rWrongPass123\r");
checkIdentity(str_contains($session->output,'Password unchanged') && !str_contains($session->output,'Incorrect123'), 'Wrong current password refused without echo');
$wpdb->insert($areas,['area_tag'=>'TEST','display_name'=>'Test','enabled'=>1]);
$session->receive("BBS\rSP W1ABC\rPrivate\rSample\r/EX\rAREA TEST\rSB\rPublic\rSample\r/EX\r");
$rows=$wpdb->get_results("SELECT * FROM $out ORDER BY id");
checkIdentity(array_column($rows,'message_type')===['P','B'] && (int)$rows[0]->from_packet_id===$id && (int)$rows[1]->from_packet_id===$id
    && !$rows[0]->from_user_id && !$rows[1]->from_user_id, 'SP and SB use a distinct terminal sender in the queue');
$sent=(new CM_FIDO_Mailbox(0,$id))->listing(true,1,'Packet');
checkIdentity(count($sent)===1 && $sent[0]['subject']==='Private','Sender sees own personal packet in Sent Mail');
$peer='N0HUB';
$route=['callsign'=>$peer,'enabled'=>true,'fbb_blocked'=>true,'bulletin_routes'=>['TEST'],'to_calls'=>'W1ABC'];
$forwarder=new CM_FIDO_AX25_FBB_Forwarder('K0XYZ',static fn()=>false,static fn()=>null);
$next=new ReflectionMethod($forwarder,'nextMessage');
$offer=static fn(string $type)=>$next->invoke($forwarder,$peer,['script_types'=>$type]+$route,[$route],$peer);
$resolution=CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P','W1ABC','','',[$route]);
checkIdentity($resolution['state']==='ready_route','Off-air personal route resolved');
$wpdb->update($out,['state'=>'ready_route','route_peer'=>$peer,'route_target'=>$resolution['route_target']],['id'=>$rows[0]->id]);
$wpdb->update($out,['state'=>'ready_route','route_target'=>$peer],['id'=>$rows[1]->id]);
$wpdb->insert($deliveries,['outgoing_id'=>$rows[1]->id,'route_peer'=>$peer,'state'=>'ready_route','updated_at'=>$now]);
checkIdentity($offer('P')?->id===$rows[0]->id && $offer('B')?->id===$rows[1]->id,'FBB selects permitted local authors with received forwarding disabled');

require_once dirname(__DIR__).'/worker/class-cm-fido-ax25-fbb-receiver.php';
$private=CM_FIDO_Packet_Bulletins::deferred_table();
$receiver=new CM_FIDO_AX25_FBB_Receiver('K0XYZ',sys_get_temp_dir(),static fn()=>false,static fn()=>null);
$store=new ReflectionMethod($receiver,'storeCompletedMessage');
$bid='FBBTEST01';
$wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(),['bid_key'=>$bid,'message_type'=>'P','storage_type'=>'incoming',
    'state'=>'receiving','source_map_peer'=>$peer,'received_at'=>$now,'updated_at'=>$now]);
$proposal=['bid_key'=>$bid,'type'=>'P','from'=>'W1ABC','to'=>'K0TST@K0XYZ','at'=>'K0XYZ','b2'=>true,
    'subject'=>'Incoming test','body'=>'Private text'];
$raw="Incoming test\r\nPrivate text";
checkIdentity($store->invoke($receiver,$proposal,$raw,$peer) && $store->invoke($receiver,$proposal,$raw,$peer),
    'Repeated FBB storage succeeds without duplicating the BID');
$box=new CM_FIDO_Mailbox(0,$id);
$inbox=$box->listing(false,1,'Packet');
checkIdentity(count($inbox)===1 && !$inbox[0]['seen'] && $inbox[0]['subject']==='Incoming test','FBB delivery appears once in native combined inbox');
$mid=(int)substr($inbox[0]['key'],2);
$caller=CM_FIDO_QWK_State::caller(0,$id);
checkIdentity(CM_FIDO_QWK_State::private_eligible($caller) && CM_FIDO_QWK_Mail::private_visible($caller,$mid)
    && count(CM_FIDO_Packet_Users::offline_personal_batch(0,0,$id))===1,'Private QWK pickup checks native ownership');
$session->output='';
checkIdentity(count(CM_FIDO_Caller_Notices::packetNotices('packet'))===1, 'Unread native recipient eligible for configured mail notices');
CM_FIDO_Caller_Notices::save(0,$id,[],['packet'=>['Packet'=>'off']]);
checkIdentity(!CM_FIDO_Caller_Notices::packetNotices('packet'), 'Caller can mute packet announcements');
CM_FIDO_Caller_Notices::save(0,$id,[],['packet'=>['Packet'=>'default']]);
$session->receive("AREA -\rLP\rRP $mid\rSRP $mid\rReply text\r/EX\r");
$reply=$wpdb->get_row("SELECT * FROM $out ORDER BY id DESC LIMIT 1");
checkIdentity(str_contains($session->output,'Incoming test') && str_contains($session->output,'Private text')
    && $reply->subject==='Re: Incoming test' && $reply->to_callsign==='W1ABC' && (int)$reply->from_packet_id===$id,
    'LP, RP and SRP reply to the owned FBB sender');
checkIdentity((bool)$box->listing(false,1,'Packet')[0]['seen'] && !CM_FIDO_Packet_Users::offline_personal_batch(0,0,$id),'Terminal and QWK share read state');
$wpdb->insert($users,['caller_login'=>'other','caller_state'=>'approved','approved'=>1,'callsign'=>'K0OTH','callsign_key'=>'K0OTH',
    'source_flags'=>0x1000,'full_name'=>'Other','imported_at'=>$now,'updated_at'=>$now]);
$other=(int)$wpdb->insert_id;
checkIdentity($other && CM_FIDO_Terminal_Callers::packetSender($other) && !CM_FIDO_Packet_Users::nativeMessage($other,$mid)
    && !CM_FIDO_Packet_Users::nativeTrash($other,$mid) && !is_array(CM_FIDO_Packet_Terminal_Data::draft(0,'SRP',(string)$mid,'',$other)),
    'A second caller cannot read, delete or reply by guessing the ID');
$local=CM_FIDO_Packet_Users::submit_personal(0,'K0TST','','Local test','Second message',false,[],true,0,$other);
checkIdentity(!is_wp_error($local),'Native sender queues local packet');
$process=new ReflectionMethod(CM_FIDO_Packet_Bulletins::class,'process_outgoing_message');
$process->invoke(null,(int)$wpdb->get_var("SELECT MAX(id) FROM $out"),[]);
checkIdentity(count($box->listing(false,1,'Packet'))===2,'Local delivery reaches native inbox');
$box->trash('ip'.$mid,false);
checkIdentity(!CM_FIDO_Packet_Users::nativeMessage($id,$mid),'Trash removes terminal access');
$box->trash('ip'.$mid,true);

$ssh = new CM_FIDO_Packet_Terminal_Session($station,false,displayTransport:'ssh');
$ssh->receive("packet:$id 0 0\nBBS\rLP\r");
checkIdentity(str_contains($ssh->output,'Incoming test'),'SSH terminal key mapping selects the native caller');
$deny=static fn()=>['rules'=>['packet:'.$id.':Packet'=>['receive'=>false]]];
add_filter('pre_option_cm_fido_mail_policy',$deny);
checkIdentity(!$box->listing(false,1,'Packet') && !CM_FIDO_Packet_Users::nativeMessage($id,$mid),'Caller-specific receive denial applies to both readers');
remove_filter('pre_option_cm_fido_mail_policy',$deny);
add_filter('pre_option_cm_fido_packet_forwarding_partners',static fn()=>['bpq:N0HUB'=>['enabled'=>true,'callsign'=>'N0HUB','connect_script'=>'C 1 N0HUB']]);
$box->send('ip'.$mid,'reply','','',0,'Remote reply');
checkIdentity($wpdb->get_var("SELECT route_peer FROM $out ORDER BY id DESC LIMIT 1")==='N0HUB','Combined reply preserves configured partner and source port');
$localKey=$box->listing(false,1,'Packet','Local test')[0]['key'];
$sentNotice=$box->send($localKey,'reply','','',0,'Reply from combined inbox');
checkIdentity($sentNotice!=='' && $wpdb->get_var("SELECT to_callsign FROM $out ORDER BY id DESC LIMIT 1")==='K0OTH','Combined inbox can reply as terminal caller');
checkIdentity(CM_FIDO_QWK_State::set_private(0,$id,true) && CM_FIDO_QWK_State::private_enabled($caller),
    'Terminal-only QWK private opt-in');
$archive=CM_FIDO_QWK_Mail::export(0,$id);
checkIdentity(is_array($archive) && !empty($archive['archive']) && CM_FIDO_Packet_Users::offline_personal_batch(0,0,$id)
    && CM_FIDO_QWK_State::acknowledge_packet(0,$id,$archive['token']) && !CM_FIDO_Packet_Users::offline_personal_batch(0,0,$id),
    'QWK export marks native messages only on transfer confirmation');
CM_FIDO_QWK_State::set_private(0,$id,false);
$policy=static fn()=>['rules'=>['packet:'.$id.':Packet'=>['reply'=>false]]];
add_filter('pre_option_cm_fido_mail_policy',$policy);
checkIdentity(!is_array(CM_FIDO_Packet_Terminal_Data::draft(0,'SRP',(string)$mid,'',$id))
    && CM_FIDO_Packet_Users::nativeMessage($id,$mid),'Reply restriction leaves read-only private access');
remove_filter('pre_option_cm_fido_mail_policy',$policy);
$alias=['private_users'=>['Test Operator'=>'packet:'.$id]];
checkIdentity(CM_FIDO_QWKNet_Exchange::alias($alias,'packet:'.$id)==='Test Operator'
    && CM_FIDO_QWKNet_Exchange::alias($alias,$id)==='', 'QWKnet distinguishes terminal IDs from WordPress IDs');
CM_FIDO_APRS_Messages::receive(['source'=>'W1ABC','target'=>'K0TST','id'=>'TEST','body'=>'Personal APRS','receipt'=>''],7,false,'');
checkIdentity(count($box->listing(false,1,'APRS'))===1 && !(new CM_FIDO_Mailbox(0,$other))->listing(false,1,'APRS'),
    'APRS delivery is scoped to the approved caller');
$event=['from'=>'W1ABC','to'=>'K0TST','body'=>'HELLO','station'=>'K0XYZ','command'=>'MSG TO:','utc'=>time()*1000];
checkIdentity(CM_FIDO_JS8_Mail::store($event,7,false,1,10,time())>0 && count($box->listing(false,1,'JS8'))===1
    && CM_FIDO_JS8_Origin::eligible(['enabled'=>true],0,'K0TST',$id)
    && !CM_FIDO_JS8_Origin::eligible(['enabled'=>true],0,'K0TST',$other),
    'JS8 stores approved callsign mail privately and rechecks operator identity');
add_filter('pre_option_cm_fido_isp_settings',static fn()=>['enabled'=>1,'smtp'=>['enabled'=>1],'send_calls'=>['K0TST']]);
$isp=CM_FIDO_ISP_Settings::recipient('K0TST');
checkIdentity(($isp['packet_id']??0)===$id && CM_FIDO_ISP_Mail::import('ISP-'.str_repeat('1',60),$isp,'test@example.org','ISP test','hello')
    && count($box->listing(false,1,'Internet'))===1,'Internet mail maps only to an eligible native owner');
$ispKey=$box->listing(false,1,'Internet')[0]['key'];
$box->send($ispKey,'reply','','',0,'Test reply');
checkIdentity(count($box->listing(true,1,'Internet'))===1,'Authorized ISP reply goes to the isolated terminal queue');
$wpdb->update($out,['state'=>'held'],['subject'=>'Re: Incoming test']);
saveCaller($id,['bpq_flags'=>[]]);
checkIdentity((bool)CM_FIDO_Packet_Users::nativeMessage($id,$mid) && !is_array(CM_FIDO_Packet_Terminal_Data::draft(0,'SRP',(string)$mid,'',$id)), 'Read access survives send permission removal');
checkIdentity(!$offer('P') && !$offer('B'), 'Already queued mail is withheld after both permissions are revoked');
checkIdentity(is_wp_error(CM_FIDO_Packet_Users::submit_personal(0,'W1ABC','','Test','Sample',false,[],true,0,$id))
    && is_wp_error(CM_FIDO_Packet_Bulletins::submit_bulletin(0,'TEST','','Test','Sample',0,$id)), 'Revoking flags blocks both send paths');
saveCaller($id,['bpq_flags'=>['excluded'=>'1']]);
checkIdentity(!CM_FIDO_Packet_Users::nativeMessage($id,$mid) && !CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','ChangedPass123','fixture'),'Excluded caller cannot log in');
saveCaller($id);
checkIdentity((bool)CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','ChangedPass123','fixture'),'Re-enabling keeps existing password');
