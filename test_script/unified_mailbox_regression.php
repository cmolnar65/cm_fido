<?php
declare(strict_types=1);
// Disposable WordPress only. Connection-local tables isolate mailbox fixtures.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';

function mailbox_check(bool $ok, string $label): void
{
    global $wpdb;
    if (!$ok || $wpdb->last_error !== '') throw new RuntimeException('FAIL: ' . $label . ' ' . $wpdb->last_error);
    echo "PASS: $label\n";
}
global $wpdb;
$user = (int) (get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0] ?? 0);
mailbox_check($user > 0, 'disposable administrator');
wp_set_current_user($user);
CM_FIDO_ISP_Mail::install();
CM_FIDO_Winlink::install();
$prefix = $wpdb->prefix . 'cm_fido_';
$packet = $prefix . 'packet_';
$messages = CM_FIDO_Packet_Bulletins::deferred_table();
$netmail = $prefix . 'netmail';
foreach ([$packet.'users', $packet.'callsigns', $messages, $netmail, $prefix."outbox", $packet."outgoing_messages", $prefix."aprs_messages", $prefix."isp_outbox", $prefix."winlink_outbox", $prefix."winlink_messages", $wpdb->usermeta] as $table) {
    $schema = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
    mailbox_check($schema && str_starts_with($schema[1], 'CREATE TABLE ') && false !== $wpdb->query('CREATE TEMPORARY TABLE ' . substr($schema[1], strlen('CREATE TABLE '))), 'temporary '.$table);
}
mailbox_check(false !== $wpdb->insert($wpdb->usermeta, [
    'user_id' => $user,
    'meta_key' => $wpdb->prefix . 'capabilities',
    'meta_value' => serialize(['subscriber' => true]),
]), 'temporary subscriber permissions');
$now = gmdate('Y-m-d H:i:s');
$wpdb->insert($packet.'users',['user_id'=>$user,'callsign'=>'K1ABC','permit_email'=>1,'approval_status'=>'approved','updated_at'=>$now]);
$wpdb->insert($packet.'callsigns',['user_id'=>$user,'callsign'=>'K1ABC','callsign_key'=>'K1ABC','claim_status'=>'active','created_at'=>$now]);
mailbox_check((bool)CM_FIDO_Packet_Users::terminal_profile($user), 'approved test mailbox');
$id = random_int(100000000, 900000000);
foreach ([$user,$user+1] as $offset=>$owner) {
    $wpdb->insert($messages,['id'=>$id+$offset,'bid_key'=>'TEST'.$offset,'message_type'=>'P','raw_headers'=>'',
        'raw_message'=>'test','received_at'=>$now,'recipient_user_id'=>$owner,'recipient_status'=>'approved']);
    $wpdb->insert($netmail,['id'=>$id+$offset,'recipient_user_id'=>$owner,'body'=>'test','received_at'=>$now,'ftn_date'=>'07 Jun 98 15:03:42',
        'dedupe_key'=>hash('sha256',(string)$owner),'packet_sha256'=>hash('sha256','packet')]);
}
$owner = ['user_id'=>$user,'packet_id'=>0];
wp_cache_delete($user,'user_meta');
$policy=[];
add_filter('pre_option_cm_fido_mail_policy',static function () use (&$policy) { return $policy; });
$box=new CM_FIDO_Mailbox($user);
$keys=array_column($box->listing(),'key');
mailbox_check(in_array('ip'.$id,$keys,true) && in_array('if'.$id,$keys,true),'Packet and FTN with overlapping IDs');
$listed = array_column($box->listing(), null, 'key');
mailbox_check($listed['if'.$id]['stamp'] === $now && $listed['ip'.$id]['stamp'] === $now
    && !isset($listed['ip'.$id]['origin_time'])
    && str_contains(CM_FIDO_Mailbox_UI::summary($listed['if'.$id]),'1998-06-07 15:03')
    && str_contains(CM_FIDO_Mailbox_UI::summary($box->open('if'.$id)),'1998-06-07 15:03'),
    'Combined inbox and reader display the FTN clock without changing Packet or sort timestamps');
$initialIndicators=$box->indicators();
mailbox_check($initialIndicators['unread']>=2, 'Unified unread count includes Packet and FTN');
$indicatorLine=CM_FIDO_Mailbox_UI::indicatorLine($box);
mailbox_check(str_contains($indicatorLine,'Unread Inbox: '.$initialIndicators['unread'])
    && str_contains(CM_FIDO_Mailbox_UI::terminal($user,0,'IN'),$indicatorLine),
    'Web and direct terminal share permission-aware indicators');
foreach (['ip','if'] as $source) {
    try {
        $box->open($source.($id+1));
        throw new LogicException('foreign mail visible');
    } catch (RuntimeException $e) { mailbox_check(true,'foreign ID refused '.$source); }
}
mailbox_check($box->open('if'.$id,true)['body']==='test' && $box->open('if'.$id)['seen'],'FTN read state');
mailbox_check($box->open('ip'.$id,true)['body']==='test' && $box->open('ip'.$id)['seen'],'Packet read state');
mailbox_check($box->indicators()['unread']===$initialIndicators['unread']-2, 'Read operations update unified unread count');
$beforeBulk=$box->indicators()['unread'];
for ($i=1;$i<=510;++$i) {
    $wpdb->insert($netmail,['id'=>$id+$i+1,'recipient_user_id'=>$user,'body'=>'bulk test',
        'received_at'=>$now,'dedupe_key'=>hash('sha256','bulk'.$i),'packet_sha256'=>hash('sha256','packet')]);
}
mailbox_check($box->indicators()['unread']===$beforeBulk+510,'Unread indicator counts beyond 500 visible records');
$wpdb->query($wpdb->prepare('UPDATE %i SET terminal_read=1 WHERE id BETWEEN %d AND %d',$netmail,$id+3,$id+510));
[$totals,$neighbors] = $box->inboxReaderState($box->open('if'.($id+300)), 'FTN', '', false);
mailbox_check($neighbors === ['if'.($id+511),'if'.($id+2)] && $totals === $box->indicators(),
    'Unread neighbors cross pages of read mail with identical receipt times and preserve totals');
$anchor = (object)['id'=>$id+300,'received_at'=>$now];
[, $links] = CM_FIDO_Mailbox_UI::inboxReader(false, $anchor, false);
mailbox_check(str_contains($links[0], '/netmail/'.($id+511).'/') && str_contains($links[1], '/netmail/'.($id+2).'/'),
    'Netmail links skip read messages across pages at identical receipt times');
$box->trash('if'.($id+511),false);
[, $links] = CM_FIDO_Mailbox_UI::inboxReader(false, $anchor, false);
mailbox_check($links[0] === null && $links[1] !== null, 'Netmail navigation skips combined trash');
$box->trash('if'.($id+511),true);
mailbox_check(CM_FIDO_Mailbox_UI::inboxReader(false, $anchor, true)[1] === null
    && CM_FIDO_Mailbox_UI::inboxReader(false, (object)['id'=>$id+1,'received_at'=>$now], false)[1] === null,
    'No inbox links in administrator review or on another owner’s message');
$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id BETWEEN %d AND %d',$netmail,$id+2,$id+511));
$box->trash('ip'.$id,false);
mailbox_check(!$box->listing(false,1,'Packet') && $box->listing(false,1,'Packet','',false,true)[0]['key']==='ip'.$id,'trash');
$box->trash('ip'.$id,true);
mailbox_check($box->open('ip'.$id)['seen'],'restore preserves read state');
foreach ([$user,$user+1] as $offset=>$ownerId) {
    $wpdb->insert($prefix.'aprs_messages',['id'=>$id+$offset,'message_key'=>hash('sha256',(string)$ownerId),
        'kind'=>'outbound','owner_id'=>$ownerId,'source_call'=>'K1ABC','target_call'=>'K1DEF','body'=>'test','port'=>7,'created_at'=>time()]);
}
mailbox_check(array_column($box->listing(true,1,'APRS'),'key')===['sa'.$id],'APRS Sent isolation');
mailbox_check(str_contains(CM_FIDO_Mailbox_UI::terminal($user,0,'SENT'),'sa'.$id),'terminal sent listing');
$wpdb->update($messages,['source_bbs'=>'ISP','bid_key'=>'ISP-'.str_repeat('a',60),'raw_message'=>"\r\n\r\nHELLO",
    'from_field'=>'someone@example.com','subject'=>'Meeting'],['id'=>$id]);
$r=$box->open('ip'.$id);
mailbox_check($r['mode']==='Internet' && $box->listing(false,1,'Internet','Meet')[0]['key']==='ip'.$id,'Internet origin and search');
mailbox_check(!in_array('JS8',$box->modes($r,'reply',7),true),'default denies cross-mode');
$policy=['users'=>[$user],'ports'=>[7],'until'=>time()+600];
$box=new CM_FIDO_Mailbox($user);
foreach (['reply','forward'] as $action) {
    mailbox_check(in_array('JS8',$box->modes($r,$action,7),true) && !in_array('JS8',$box->modes($r,$action,8),true),'emergency scope '.$action);
}
$pickup=static fn(int $port)=>CM_FIDO_Mailbox_UI::terminal($user,0,'READ ip'.$id,true,$port);
mailbox_check(str_contains($pickup(7),'Repeat radio pickup disabled'),'packet terminal repeat pickup permission');
$policy['rules']['user:'.$user]['read_pickup']=true;
mailbox_check(str_contains($pickup(7),'HELLO') && !str_contains($pickup(8),'HELLO'),'terminal emergency applies only on incoming port');
$policy['until']=time()-1;
mailbox_check(!CM_FIDO_Mail_Policy::allows('internet_rf',$user,'JS8',7),'emergency expires');
$policy['rules']['port:7']['internet_rf']=false;
$policy['until']=time()+600;
mailbox_check(!CM_FIDO_Mail_Policy::allows('internet_rf',$user,'JS8',7),'port deny wins');
$policy=[];
CM_FIDO_JS8_Mail::terminalPreference($user,'ALL');
$get=static fn()=>CM_FIDO_JS8_Mail::query(['kind'=>'get','from'=>'K1ABC','id'=>$id],time(),7);
mailbox_check($get()==='K1ABC NO','Internet disabled for RF');
$policy['rules']['user:'.$user]['internet_rf']=true;
mailbox_check($get()==='K1ABC NO','read pickup disabled');
$policy['rules']['user:'.$user]['read_pickup']=true;
mailbox_check(str_contains($get(),'MSG HELLO'),'authorized Internet retrieval over RF');
add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1]);
add_filter('pre_option_cm_fido_isp_settings',static fn()=>['enabled'=>1,'smtp'=>['enabled'=>1],'send_calls'=>['K1ABC']]);
add_filter('pre_option_cm_fido_isp_version',static fn()=>'3');
$box=new CM_FIDO_Mailbox($user);
mailbox_check(str_contains($box->send('ip'.$id,'reply','','',0,'Reply sent'),'Queued'),'default Internet reply goes to the ISP queue');
mailbox_check($box->indicators()['pending']>=1 && str_contains(CM_FIDO_Mailbox_UI::indicatorLine($box),'Pending delivery:'),
    'Pending delivery indicator includes queued Internet mail');
$sent=$box->listing(true,1,'Internet');
mailbox_check(count($sent)===1 && $sent[0]['peer']==='someone@example.com' && $box->open($sent[0]['key'])['body']==='Reply sent','sent copy and original destination');
$denied=CM_FIDO_Mailbox_UI::terminal($user,0,'forward if'.$id.'|Internet||other@example.com|');
mailbox_check(str_contains($denied,'not authorized') && count($box->listing(true,1,'Internet'))===1,'unauthorized terminal override has no side effect');
$policy['rules']['user:'.$user]['switch_forward']=true;
$queued=CM_FIDO_Mailbox_UI::terminal($user,0,'forward if'.$id.'|Internet||other@example.com|See below');
mailbox_check(str_contains($queued,'Queued'),'authorized terminal mode change');
$sent=(new CM_FIDO_Mailbox($user))->listing(true,1,'Internet','other@example.com');
mailbox_check($box->open($sent[0]['key'])['body']==="See below\ntest",'forward retains text');
$policy['rules']['user:'.$user]['switch_reply']=true;
$wpdb->update($messages,['source_bbs'=>'K1DEF','source_map_peer'=>'K1XYZ','bid_key'=>'PKT-1','from_field'=>'K1DEF','mail_port'=>3],['id'=>$id]);
$box=new CM_FIDO_Mailbox($user);
mailbox_check(str_contains(CM_FIDO_Mailbox_UI::terminal($user,0,'READ ip'.$id),'Packet #3'),'packet port visible');
try {
    $box->send('ip'.$id,'reply','','',0,'Test');
    throw new LogicException('Missing partner should fail');
} catch (RuntimeException $e) {
    mailbox_check(str_contains($e->getMessage(),'matching partner'), 'no silent packet port fallback');
}
add_filter('pre_option_cm_fido_winlink',static fn()=>['outbound'=>1]);
add_filter('pre_option_cm_fido_winlink_schema',static fn()=>'3');
$schema=$wpdb->get_row("SHOW CREATE TABLE {$prefix}winlink_accounts",ARRAY_N);
mailbox_check(false!==$wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],strlen('CREATE TABLE '))),'temporary Winlink accounts');
$wpdb->insert($prefix.'winlink_accounts',['owner_key'=>'wp:'.$user.':K1ABC','enabled'=>1,'ssids'=>'','secret'=>'']);
mailbox_check(CM_FIDO_Winlink::mailboxSend($user,'K1DEF','Test','Winlink body'),'Winlink owner submission');
$sent=$box->listing(true,1,'Winlink');
mailbox_check(count($sent)===1 && trim($box->open($sent[0]['key'])['body'])==='Winlink body','Winlink sent envelope');
$policy['rules']['user:'.$user]['receive']=false;
$box=new CM_FIDO_Mailbox($user);
mailbox_check(!$box->listing(),'receive override hides Inbox');
mailbox_check($box->indicators()['unread']===0,'Unread indicator respects receive denial');
$policy=[];
$wpdb->update($messages,['js8_port'=>7,'from_field'=>'K1DEF'],['id'=>$id]);
$box=new CM_FIDO_Mailbox($user);
mailbox_check($box->open('ip'.$id)['mode']==='JS8','JS8 mode selection');
$policy['rules']['user:'.$user]['reply']=false;
try {
    $box->send('ip'.$id,'reply','','',0,'hello');
    throw new LogicException('policy change ignored');
} catch (RuntimeException $e) {
    mailbox_check(str_contains($e->getMessage(),'not authorized'),'policy rechecked before submission');
}
try {
    new CM_FIDO_Mailbox($user,0,$user);
    throw new LogicException('ordinary user acquired review');
} catch (RuntimeException $e) {
    mailbox_check(true,'review refuses non-administrator');
}
$policy=[];
wp_set_current_user($user);
add_filter('user_has_cap',static fn($caps)=>['manage_options'=>true]+$caps);
$review=new CM_FIDO_Mailbox($user,0,$user);
delete_user_meta($user,'_cm_fido_personal_read_'.$id);
$review->open('ip'.$id,true);
mailbox_check(!get_user_meta($user,'_cm_fido_personal_read_'.$id,true),'administrator review does not mark read');
try {
    $review->trash('ip'.$id,false);
    throw new LogicException('review enabled trash');
} catch (RuntimeException $e) {
    mailbox_check(true,'administrator review cannot trash mail');
}
$policy=['retention'=>2];
$box=new CM_FIDO_Mailbox($user);
$box->trash('ip'.$id,false);
update_user_meta($user,'_cm_fido_personal_trashed_'.$id,time()-3*DAY_IN_SECONDS);
mailbox_check(!$box->listing(false,1,'JS8','',false,true) && $review->open('ip'.$id)['mode']==='JS8','expired trash leaves the source record available for oversight');

// Draft submission reuses the normal queues and one owner-scoped send claim.
$policy=[];
$box=new CM_FIDO_Mailbox($user);
$workspace=new CM_FIDO_Mail_Workspace($box);
$draft=$workspace->saveDraft('',0,[
    'operation'=>'compose','mode'=>'Winlink','to'=>'K1DEF','subject'=>'Workspace draft','body'=>"First line\nSecond line",
]);
try {
    $policy=['rules'=>['user:'.$user.':Winlink'=>['send'=>false]]];
    try {
        $workspace->send($draft['id'],$draft['revision'],$draft);
        throw new LogicException('Revoked mode submitted a saved draft.');
    } catch (RuntimeException $error) {
        mailbox_check(str_contains($error->getMessage(),'not permitted'),'Draft submission rechecks revoked permissions');
    }
    $policy=[];
    $saved=$workspace->saveDraft($draft['id'],$draft['revision'],array_replace($draft,['body'=>"Edited draft\nSecond line"]));
    try {
        $workspace->send($draft['id'],$draft['revision'],$draft);
        throw new LogicException('Stale revision submitted.');
    } catch (RuntimeException $error) {
        mailbox_check(str_contains($error->getMessage(),'changed'),'Stale draft revision cannot submit');
    }
    $before=count($box->listing(true,1,'Winlink'));
    mailbox_check(str_contains($workspace->send($saved['id'],$saved['revision'],$saved),'Queued')
        && count($box->listing(true,1,'Winlink'))===$before+1,'Draft queues exactly one existing Winlink delivery');
    try {
        $workspace->send($saved['id'],$saved['revision'],$saved);
        throw new LogicException('Submitted draft replayed.');
    } catch (RuntimeException $error) {
        mailbox_check(count($box->listing(true,1,'Winlink'))===$before+1,'Submitted draft cannot be replayed');
    }
} finally {
    foreach ($workspace->drafts() as $entry) {
        if ($entry['id']===$draft['id']) $workspace->delete('drafts',$entry['id'],$entry['revision']);
    }
}

// Exercise both RF notice selectors without transmitting or sharing queue state.
require_once dirname(__DIR__).'/worker/class-cm-fido-mail-for.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-aprs-mail-notice.php';
CM_FIDO_APRS::install();
$queue=CM_FIDO_APRS_Gateway::table('gateway_queue');
$schema=$wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i',$queue),ARRAY_N);
mailbox_check($schema && false!==$wpdb->query('CREATE TEMPORARY TABLE '.substr($schema[1],strlen('CREATE TABLE '))),
    'temporary APRS announcement queue');
$wpdb->update($messages,['js8_port'=>0,'source_bbs'=>'ISP','bid_key'=>'ISP-'.str_repeat('a',60),
    'mail_port'=>0,'to_field'=>'K1ABC','recipient_callsign'=>'K1ABC'],['id'=>$id]);
foreach (['read','deleted','trashed'] as $flag) delete_user_meta($user,'_cm_fido_personal_'.$flag.'_'.$id);
$wpdb->update($packet.'users',['send_aprs_mail_for_ssid'=>1],['user_id'=>$user]);
$wpdb->insert($packet.'outgoing_messages',['bid_key'=>'NOTICE-PEER-1','message_type'=>'P','from_user_id'=>$user,
    'route_peer'=>'K1XYZ','state'=>'ready_route','route_lines'=>'','raw_headers'=>'','raw_message'=>'','last_error'=>'',
    'created_at'=>$now,'updated_at'=>$now]);
$aprsSettings=['enabled'=>1,'mail_notice_port'=>1];
add_filter('pre_option_'.CM_FIDO_APRS::OPTION_NAME,static function () use (&$aprsSettings) { return $aprsSettings; });
$current=str_replace(':','_',CM_FIDO_QWK_State::caller($user,0)['key']);
$option='cm_fido_notice_'.$current;
$previous=get_option($option,false);
try {
    CM_FIDO_Caller_Notices::save($user,0,['Internet'=>'both']);
    mailbox_check(str_contains(CM_FIDO_Caller_Notices::line($user,0,'web'),'Internet 1 unread'), 'Web notice follows per-mode mailbox visibility');
    mailbox_check(CM_FIDO_Mail_For::pendingRecipients()===['K1ABC','K1XYZ'],'Packet Mail For includes the local caller and the forwarding peer');
    $frames=[];
    $send=static function (string $frame) use (&$frames): bool { $frames[]=$frame; return false; };
    (new CM_FIDO_APRS_Mail_Notice('K0BBS'))->tick(1,255,$send,time());
    mailbox_check(count($frames)===1,'Configured APRS Mail For reaches the test transport');
    CM_FIDO_Caller_Notices::save($user,0,['Internet'=>'terminal'],['packet'=>['Internet'=>'off'],'aprs'=>['Internet'=>'off']]);
    $webNotice=CM_FIDO_Caller_Notices::line($user,0,'web',true);
    mailbox_check(!str_contains($webNotice,'Internet') && str_contains($webNotice,CM_FIDO_Mailbox_UI::indicatorLine($box))
        && str_contains(CM_FIDO_Caller_Notices::line($user,0,'terminal'),'Internet 1 unread'),'Internet notice moves to the interactive terminal only');
    mailbox_check(CM_FIDO_Mail_For::pendingRecipients()===['K1XYZ'],'Packet opt-out retains the forwarding peer announcement');
    (new CM_FIDO_APRS_Mail_Notice('K0BBS'))->tick(1,255,$send,time());
    mailbox_check(count($frames)===1,'APRS opt-out suppresses Internet-originated mail');
    $wpdb->update($messages,['source_bbs'=>'K1XYZ','bid_key'=>'NOTICE-PACKET-1'],['id'=>$id]);
    (new CM_FIDO_APRS_Mail_Notice('K0BBS'))->tick(1,255,$send,time());
    mailbox_check(count($frames)===2 && CM_FIDO_Mail_For::pendingRecipients()===['K1ABC','K1XYZ'],
        'Internet opt-outs leave Packet-originated mail announcements enabled');
    $aprsSettings['enabled']=0;
    (new CM_FIDO_APRS_Mail_Notice('K0BBS'))->tick(1,255,$send,time());
    mailbox_check(count($frames)===2,'Personal preferences do not enable a disabled APRS service');
} finally {
    if ($previous===false) delete_option($option);
    else update_option($option,$previous,false);
}
