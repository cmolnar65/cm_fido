<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
chdir(dirname(__DIR__,2));
$_SERVER['SERVER_NAME']=$_SERVER['HTTP_HOST']='fixture.invalid';
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/cm-fido/';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
global $wpdb;
add_filter('pre_option_home',static fn()=>'https://fixture.invalid');
add_filter('pre_option_siteurl',static fn()=>'https://fixture.invalid');
add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1,'bbs_name'=>'Mail workspace fixture']);
$admin=(int)(get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0] ?? 0);
$mode=$argv[1] ?? '';
$id=(int)($argv[2] ?? 0);
if ($mode==='setup') {
    wp_set_current_user($admin);
    $id=wp_create_user('mail_workspace_'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)),
        bin2hex(random_bytes(5)).'@example.invalid');
    if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
    $call='K0'.strtoupper(substr(bin2hex(random_bytes(2)),0,4));
    $profiles=$wpdb->prefix.'cm_fido_packet_users';
    $calls=$wpdb->prefix.'cm_fido_packet_callsigns';
    if (!$wpdb->insert($profiles,['user_id'=>$id,'callsign'=>$call,'approval_status'=>'approved','permit_email'=>1,'updated_at'=>gmdate('Y-m-d H:i:s')])
        || !$wpdb->insert($calls,['user_id'=>$id,'callsign'=>$call,'callsign_key'=>$call,'claim_status'=>'active','created_at'=>gmdate('Y-m-d H:i:s')])) {
        throw new RuntimeException('Could not create approved caller.');
    }
    $netmail=$wpdb->prefix.'cm_fido_netmail';
    $token=hash('sha256','mail workspace fixture '.$id);
    $visible="\x1b[4;33;44mFixture original body\x1b[0m <img src=x> &#27;";
    if (!$wpdb->insert($netmail,['recipient_user_id'=>$id,'subject'=>'Original workspace message','body'=>'Fixture original body <img src=x> &#27;',
        'ansi_source'=>CM_FIDO_ANSI::source("\x01MSGID: hidden fixture metadata\r".$visible,$visible),
        'from_name'=>'Example Caller','origin_address'=>'1:2/3','ftn_date'=>'07 Jun 98  15:03:42','received_at'=>gmdate('Y-m-d H:i:s'),
        'dedupe_key'=>$token,'packet_sha256'=>$token])) throw new RuntimeException('Could not create original message.');
    $key='if'.$wpdb->insert_id;
    $stamp=['revision'=>1,'updated'=>time()];
    add_option('cm_fido_mail_contacts_wp_'.$id,['123456789012'=>[
        'label'=>'Numeric contact','mode'=>'FTN','port'=>0,'to'=>'Example Caller@1:2/3',
    ]+$stamp],'',false);
    add_option('cm_fido_mail_drafts_wp_'.$id,['123456789012'=>CM_FIDO_Mail_Workspace::editorFields([
        'operation'=>'reply','key'=>$key,'mode'=>'FTN','subject'=>'Numeric draft',
    ])+$stamp],'',false);
    echo json_encode(['id'=>$id,'key'=>$key,'home'=>CM_FIDO_BBS_URL::url()]);
    exit;
}
$user=get_userdata($id);
if (!$user || !str_starts_with($user->user_login,'mail_workspace_')) exit(2);
if ($mode==='neighbors') {
    foreach (['Net','Packet','Mixed'] as $group) {
        foreach ([1,2,3,4,5,6] as $n) {
            $row = ['recipient_user_id'=>$id, 'recipient_status'=>'approved',
                'subject'=>($n===4?'Outside':'Navigate '.$group).' '.$n,
                'received_at'=>'2025-04-01 10:00:0'.$n];
            $token = 'NV'.$id.$group[0].$n;
            if ($group==='Packet' || ($group==='Mixed' && $n!==3)) {
                if (!$wpdb->insert(CM_FIDO_Packet_Bulletins::deferred_table(), $row + [
                    'bid_key'=>$token, 'message_type'=>'P','from_field'=>'N2NOV','to_field'=>'K1ABC',
                    'raw_headers'=>'','raw_message'=>'Neighbor','mail_port'=>1,'state'=>'delivered_local',
                ])) throw new RuntimeException($wpdb->last_error);
                if (in_array($n,[2,5],true)) CM_FIDO_Packet_Users::mark_personal_read($id,$wpdb->insert_id);
            } else {
                $hash = hash('sha256',$token);
                if (!$wpdb->insert($wpdb->prefix.'cm_fido_netmail',$row + [
                    'from_name'=>'Tester','body'=>'Neighbor','terminal_read'=>(int)in_array($n,[2,5],true),
                    'dedupe_key'=>$hash,'packet_sha256'=>$hash,
                ])) throw new RuntimeException($wpdb->last_error);
            }
        }
    }
    exit;
}
if ($mode==='packet') {
    if (!$wpdb->insert(CM_FIDO_Packet_Bulletins::deferred_table(),[
        'bid_key'=>'WEBTEST'.$id, 'message_type'=>'P', 'from_field'=>'N2NOV', 'to_field'=>'K1ABC',
        'subject'=>'Packet workspace message', 'raw_headers'=>'', 'raw_message'=>"\x1b[31mPacket fixture body\x07".str_repeat('x',1025),
        'mail_port'=>1, 'source_map_peer'=>'N2NOV-7', 'state'=>'delivered_local',
        'received_at'=>gmdate('Y-m-d H:i:s'), 'recipient_user_id'=>$id, 'recipient_status'=>'approved',
    ])) throw new RuntimeException('Could not create packet message.');
    exit;
}
if ($mode==='outbox') {
    $now = gmdate('Y-m-d H:i:s');
    foreach (['sent','failed','queued','sending'] as $state) {
        if (!$wpdb->insert($wpdb->prefix.'cm_fido_outbox',[
            'sender_user_id'=>$id, 'to_name'=>'Example Caller', 'from_name'=>$user->user_login,
            'recipient_address'=>'1:2/3', 'next_hop_address'=>'1:2/4', 'subject'=>'Fixture '.$state,
            'msgid'=>'WEBTEST'.$id.'-'.$state, 'body'=>'Test only', 'status'=>$state,
            'created_at'=>$now, 'updated_at'=>$now, 'sent_at'=>$state==='sent' ? $now : null,
            'last_error'=>$state==='failed' ? 'Test error' : '',
        ])) throw new RuntimeException('Could not create outgoing netmail.');
    }
    foreach (['sent','ready_route'] as $state) {
        if (!$wpdb->insert(CM_FIDO_Packet_Bulletins::outgoing_table(),[
            'from_user_id'=>$id, 'from_callsign'=>'K1ABC', 'to_callsign'=>'N2NOV', 'message_type'=>'P',
            'bid_key'=>($state==='sent' ? 'JS8-' : 'PKT-').'TEST'.$id, 'subject'=>'Fixture '.$state,
            'state'=>$state, 'state_detail'=>$state==='sent' ? 'js8_tx_completed' : '',
            'mail_port'=>$state==='sent' ? 7 : 1, 'route_peer'=>$state==='sent' ? '' : 'N2NOV-7',
            'route_lines'=>'', 'raw_headers'=>'', 'raw_message'=>'Test only', 'last_error'=>'',
            'created_at'=>$now, 'updated_at'=>$now, 'sent_at'=>$state==='sent' ? $now : null,
        ])) throw new RuntimeException('Could not create outgoing packet mail.');
    }
    exit;
}
if ($mode==='echo') {
    $now = gmdate('Y-m-d H:i:s');
    if (!$wpdb->insert(CM_FIDO_EchoMail::areas_table(), [
        'area_tag'=>'WEBTEST'.$id, 'display_name'=>'Fixture discussions', 'enabled'=>1,
        'description'=>str_repeat('LongDescription',8), 'created_at'=>$now, 'updated_at'=>$now,
    ])) throw new RuntimeException($wpdb->last_error);
    $area = $wpdb->insert_id;
    foreach ([1,2] as $number) {
        if (!$wpdb->insert(CM_FIDO_EchoMail::messages_table(), [
            'area_id'=>$area, 'message_number'=>$number, 'thread_root_number'=>1,
            'ftn_date'=>$number === 1 ? '30 Dec 26  02:12:11' : '03 Jan 98 17:42:51',
            'subject'=>$number === 1 ? str_repeat('LongSubject',12) : 'Fixture reply',
            'author_name'=>'Test caller', 'body'=>$number === 1
                ? "Discussion body [11C is a literal example"
                : "[0m[11C[36m#[5C[1;32mFamily BBS[0;36m#\n[11C#[15C#[0m\n<img src=x>", 'control_data'=>'{}',
            'dedupe_key'=>hash('sha256',"fixture-$id-$number"), 'created_at'=>$now,
        ])) throw new RuntimeException($wpdb->last_error);
    }
    update_option('mail_workspace_echo_'.$id,$area);
    exit;
}
if ($mode==='check-unread') {
    wp_set_current_user($id);
    $owner = ['user_id'=>$id,'packet_id'=>0];
    $tag = 'WEBTEST'.$id;
    $area = CM_FIDO_EchoMail::terminal_area($tag,$owner);
    $rows = CM_FIDO_EchoMail::terminal_reader_rows($owner,$area,PHP_INT_MAX,true);
    $plain = CM_FIDO_EchoMail::terminal_messages($owner,$area,PHP_INT_MAX);
    $scan = CM_FIDO_New_Mail::scan($id,0,true);
    $matches = array_filter($scan ?? [],static fn($a)=>$a->area_tag===$tag);
    $conference = array_key_first($matches);
    if (!$conference || (int)$matches[$conference]->unread!==1 || count($rows)!==1 || (int)$rows[0]->id!==1
        || count($plain)!==2 || $plain[0]->unread || !$plain[1]->unread) {
        throw new RuntimeException('Terminal and NEWMAIL must retain only the unread parent.');
    }
    $batch = new ReflectionMethod(CM_FIDO_QWK_Mail::class, 'message_batch');
    $batch->setAccessible(true);
    $mail = $batch->invoke(null,$matches[$conference],$conference,CM_FIDO_QWK_State::caller($id,0),0);
    if (count($mail)!==1 || (int)$mail[0]->message_number!==1) throw new RuntimeException('QWK unread mismatch');
    exit;
}
if ($mode==='extra-echo') {
    $area = get_option('mail_workspace_echo_'.$id);
    if (!$wpdb->insert(CM_FIDO_EchoMail::messages_table(), [
        'area_id'=>$area,'message_number'=>3,'thread_root_number'=>3,'subject'=>'Another thread',
        'author_name'=>'Test caller','body'=>'Newer post','control_data'=>'{}',
        'dedupe_key'=>hash('sha256',"fixture-$id-3"),'created_at'=>gmdate('Y-m-d H:i:s'),
    ])) throw new RuntimeException($wpdb->last_error);
    exit;
}
if ($mode==='cleanup') {
    delete_transient('cm_fido_list_echo_'.hash('sha256','workspace'.$id));
    $area = get_option('mail_workspace_echo_'.$id);
    if ($area) {
        foreach ([CM_FIDO_EchoMail::messages_table(), CM_FIDO_EchoMail::thread_state_table(), CM_FIDO_EchoMail::individual_reads_table(),
            $wpdb->prefix.'cm_fido_echo_user_area_state'] as $table) {
            $wpdb->delete($table,['area_id'=>$area]);
        }
        $wpdb->delete(CM_FIDO_EchoMail::areas_table(),['id'=>$area]);
        delete_option('mail_workspace_echo_'.$id);
    }
    $wpdb->delete($wpdb->prefix.'cm_fido_outbox',['sender_user_id'=>$id]);
    $wpdb->delete(CM_FIDO_Packet_Bulletins::outgoing_table(),['from_user_id'=>$id]);
    $wpdb->delete(CM_FIDO_Packet_Bulletins::deferred_table(),['recipient_user_id'=>$id]);
    wp_set_current_user($admin);
    foreach (['cm_fido_mail_contacts_wp_','cm_fido_mail_drafts_wp_','cm_fido_notice_wp_','cm_fido_tour_done_wp_',
        'cm_fido_tour_seen_web_wp_','cm_fido_tour_seen_terminal_wp_','cm_fido_caller_settings_wp_'] as $prefix) {
        delete_option($prefix.$id);
    }
    $wpdb->delete($wpdb->prefix.'cm_fido_netmail',['recipient_user_id'=>$id]);
    $wpdb->delete($wpdb->prefix.'cm_fido_packet_callsigns',['user_id'=>$id]);
    $wpdb->delete($wpdb->prefix.'cm_fido_packet_users',['user_id'=>$id]);
    require_once ABSPATH.'wp-admin/includes/user.php';
    wp_delete_user($id);
    exit;
}
if ($mode==='terminal') {
    require_once 'worker/class-cm-fido-packet-terminal-data.php';
    require_once 'worker/class-cm-fido-packet-terminal-auth.php';
    require_once 'worker/class-cm-fido-packet-terminal-session.php';
    $station=['node'=>'TEST','callsign'=>'TEST','welcome'=>'','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST'];
    $session=new CM_FIDO_Packet_Terminal_Session($station,false,'',false,false,'',$id,'web');
    echo $session->output;
    foreach (array_slice($argv,3) as $line) {
        $session->output='';
        $session->receive($line."\r");
        echo $session->output;
    }
    exit;
}
if ($mode==='lists') { require __DIR__.'/web_message_lists.php'; exit; }
if ($mode!=='request') exit(2);
wp_set_current_user($id);
$request=json_decode(base64_decode($argv[3] ?? ''),true,16,JSON_THROW_ON_ERROR);
if (str_contains($request["path"] ?? "", "/echomail/") || str_contains($request["body"] ?? "", "cm_fido_echo_view_mode")) {
    $_COOKIE[LOGGED_IN_COOKIE] = "fixture|2000000000|workspace$id|fixture";
}
parse_str($request['query'],$_GET);
parse_str($request['body'],$posted);
$_POST=wp_slash($posted);
$_REQUEST=$_POST+$_GET;
$_SERVER['REQUEST_METHOD']=$request['method'];
$_SERVER['REQUEST_URI']='/cm-fido/?'.$request['query'];
add_filter('wp_redirect',static function (string $location,int $status): string {
    echo 'FIXTURE_REDIRECT '.json_encode([$location,$status]);
    exit;
},10,2);
if (($_POST['action'] ?? '') === 'cm_fido_echo_view_mode') CM_FIDO_EchoMail::view_mode_action();
if (preg_match('~/echomail/(?:([^/]+)/(?:(thread/)?([0-9]+)/)?)?$~', $request['path'] ?? '', $match)) {
    $view = isset($match[3]) ? ($match[2] ? 'thread' : 'message') : (isset($match[1]) ? 'area' : 'groups');
    set_query_var('cm_fido_route','echomail-'.$view);
    set_query_var('cm_fido_echo_area',$match[1] ?? '');
    set_query_var('cm_fido_echo_number',(int)($match[3] ?? 0));
    CM_FIDO_EchoMail::dispatch_route();
}
if (preg_match('~/(netmail|packet/personal)/(?:([0-9]+)/)?$~', $request['path'] ?? '', $match)) {
    $ftn = $match[1] === 'netmail';
    set_query_var('cm_fido_route', ($ftn ? 'netmail' : 'packet-personal').(isset($match[2]) ? '-message' : ''));
    set_query_var($ftn ? 'cm_fido_message_id' : 'cm_fido_packet_personal_id', (int)($match[2] ?? 0));
    if ($ftn) CM_FIDO_Messages::dispatch_route();
    else CM_FIDO_Packet_Users::dispatch_route();
    exit(2);
}
if (isset($_GET['mailbox'])) {
    set_query_var('cm_fido_route','bbs-home');
    CM_FIDO_Mailbox_UI::web();
}
if (isset($_GET['caller_tour'])) CM_FIDO_First_Login::web();
if (isset($_GET['caller_settings'])) CM_FIDO_Caller_Settings::web();
CM_FIDO_First_Login::renderInvitation($id);
echo '<a href="'.esc_url(CM_FIDO_First_Login::url()).'">Replay tour</a>';
