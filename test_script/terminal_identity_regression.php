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
wp_set_current_user(1);
$users = CM_FIDO_BPQ_Import::users_table();
$out = CM_FIDO_Packet_Bulletins::outgoing_table();
$areas = CM_FIDO_Packet_Bulletins::areas_table();
$deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
foreach ([$users,$out,$areas,$deliveries,CM_FIDO_Packet_Bulletins::bids_table(), CM_FIDO_Packet_Bulletins::bulletins_table(),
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
$session=new CM_FIDO_Packet_Terminal_Session(['welcome'=>'','alias'=>'TEST','nodecall'=>'TEST','node'=>'TEST','bbs'=>'TEST','callsign'=>'K0XYZ'],true,'fixture');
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
saveCaller($id,['bpq_flags'=>[]]);
checkIdentity(!$offer('P') && !$offer('B'), 'Already queued mail is withheld after both permissions are revoked');
checkIdentity(is_wp_error(CM_FIDO_Packet_Users::submit_personal(0,'W1ABC','','Test','Sample',false,[],true,0,$id))
    && is_wp_error(CM_FIDO_Packet_Bulletins::submit_bulletin(0,'TEST','','Test','Sample',0,$id)), 'Revoking flags blocks both send paths');
saveCaller($id,['bpq_flags'=>['excluded'=>'1']]);
checkIdentity(!CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','ChangedPass123','fixture'),'Excluded caller cannot log in');
saveCaller($id);
checkIdentity((bool)CM_FIDO_Packet_Terminal_Auth::authenticate('testoperator','ChangedPass123','fixture'),'Re-enabling keeps existing password');
