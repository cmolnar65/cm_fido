<?php
declare(strict_types=1);

// Run only on an empty, disposable single-site install. No SMTP, listeners, sockets or RF.
if (PHP_SAPI!=='cli' || getenv('CM_FIDO_ACCOUNT_TEST')!=='disposable' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['SERVER_NAME']=$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/';
foreach (['AUTH_KEY','SECURE_AUTH_KEY','AUTH_SALT','SECURE_AUTH_SALT','NONCE_SALT'] as $key) {
    if (!defined($key)) define($key,bin2hex(random_bytes(32)));
}
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/template.php';
use CM_FIDO_Accounts as Accounts;
use CM_FIDO_Packet_Terminal_Auth as Auth;
global $wpdb;
$cards=CM_FIDO_BPQ_Import::users_table();
if (is_multisite() || (int)$wpdb->get_var("SELECT COUNT(*) FROM $cards") || count_users()['total_users']!==1) exit(2);
function accountCheck(bool $ok,string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException('FAIL '.$label.' '.$wpdb->last_error);
    fwrite(STDOUT,"PASS $label\n");
}
$letter='';
add_filter('pre_wp_mail',static function($v,$mail) use (&$letter) { $letter=$mail['message']; return true; },10,2);
$now=gmdate('Y-m-d H:i:s');
$insert=static function(array $data) use ($wpdb,$cards,$now) {
    if (!$wpdb->insert($cards,$data+['callsign'=>'','callsign_key'=>'CALLER:'.strtoupper($data['caller_login']??''),
        'imported_at'=>$now,'updated_at'=>$now,'approved'=>1,'source_flags'=>0x40000])) throw new RuntimeException($wpdb->last_error);
    return (int)$wpdb->insert_id;
};
$term='OldTerminal987';
update_option(CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION, 9);
$web='WebPass12';
$next='NewPass12';
$caller=['caller_state'=>'approved','caller_password_hash'=>password_hash($term,PASSWORD_DEFAULT)];
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-auth.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-data.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-session.php';
use CM_FIDO_Terminal_Callers as Callers;
use CM_FIDO_Services as Services;
$admin=(int)get_users(['role'=>'administrator','fields'=>'ID'])[0];
wp_set_current_user($admin);
$p=$insert(['caller_login'=>'reader']+$caller);
$area=$wpdb->prefix.'cm_fido_echo_user_area_state';
$threads=CM_FIDO_EchoMail::thread_state_table();
$base=['user_id'=>-$p,'area_id'=>7,'updated_at'=>$now];
accountCheck($wpdb->insert($area,$base+['subscribed'=>1,'last_read_message_number'=>29])===1
    && $wpdb->insert($threads,$base+['thread_root_number'=>12,'last_read_message_number'=>22])===1
    && Callers::submitMail($p,'Private','Saved message',$admin)==='Local personal mail saved.','Populate mailbox and reader state');
$key='il'.$wpdb->insert_id;
CM_FIDO_Caller_Settings::preferences(0,$p);
CM_FIDO_Caller_Settings::save(0,$p,['display'=>'cp437','theme'=>'amber']);
$snapshot=static function() use ($wpdb,$p,$area,$threads,$key) {
    return [
        (new CM_FIDO_Mailbox(0,$p))->open($key)['body'],
        CM_FIDO_EchoMail::subscribed_area_ids(-$p),
        ...array_map(static fn($table)=>(int)$wpdb->get_var($wpdb->prepare(
            'SELECT last_read_message_number FROM %i WHERE user_id=%d AND area_id=7',$table,-$p)),[$area,$threads]),
        CM_FIDO_Caller_Settings::preferences(0,$p)
    ];
};
$before=$snapshot();
accountCheck(array_slice($before,0,4)===['Saved message',[7],29,22] && $before[4]['display']==='cp437'
    && $before[4]['theme']==='amber','Read populated fixtures before migration');
foreach (['migration','first reprocess','second reprocess'] as $step) {
    accountCheck(Accounts::migrate($p)==='reserved' && $snapshot()===$before,"Mail, subscriptions, read positions and preferences survive $step");
}
$a=Accounts::account($p);
$uid=(int)$a->wp_id;
$address='reader@example.org';
$proof=['current'=>$term,'address'=>$address];
Accounts::security($p,0,'reader','verify',$proof);
accountCheck(preg_match('/Enter ([A-F0-9]{20})/',$letter,$match)===1
    && Accounts::security($p,0,'reader','email',$proof+['code'=>$match[1]])==='Recovery email verified.'
    && str_contains(Accounts::security($p,0,'reader','activate',$proof+['new'=>$web,'confirm'=>$web]),'activated'),
    'Activate populated managed caller');
$deliveries=[];
$deliver=static function($email,$code) use (&$deliveries) {
    $deliveries[]=$code;
    return true;
};
for ($i=0;$i<3;$i++) $responses[]=Accounts::security(0,0,'mail','send',['login'=>'reader'],$deliver);
accountCheck(count($deliveries)===2 && count(array_unique($responses))===1,'Fourth email including initial verification suppressed with identical public response');
$codes=$wpdb->prefix.'cm_fido_accounts_codes';
$expire=static fn($purpose)=>$wpdb->update($codes,['expires'=>time()-1],['account_id'=>$a->id,'purpose'=>$purpose]);
$reset=static fn($code)=>str_contains(Accounts::security(0,0,'reset','reset',
    ['login'=>'reader','code'=>$code,'new'=>$next,'confirm'=>$next]),'changed');
accountCheck(!$reset($deliveries[0]) && $expire('email')===1 && !$reset($deliveries[1]),'Superseded and expired email codes denied');
$backup=static function($current) use ($p) {
    $result=Accounts::security($p,0,'reader','codes',compact('current'));
    accountCheck(preg_match_all('/[A-F0-9]{20}/',$result,$matches)===5,'Five emergency codes issued');
    return $matches[0];
};
$old=$backup($term);
accountCheck($reset($old[0]) && !$reset($old[1]),'Reset invalidates remaining codes');
$fresh=$backup($next);
accountCheck($expire('backup')===5 && !$reset($fresh[0]),'Expired replacement emergency codes denied');
accountCheck(Accounts::guardSession($uid)===$uid && Auth::authenticate('reader',$next,'before')
    && Accounts::webProof($uid,$web) && $snapshot()===$before,'Both logins and original mailbox work before revocation');

// A valid request at the account boundary must fail, even from a different endpoint.
accountCheck(!str_contains(Accounts::security($p,0,'different','codes',['current'=>$next]),'Save privately')
    && (int)get_transient('cm_fido_security_'.hash('sha256','attempt:'.$a->id))===10,'Account limit after ten requests');
wp_set_current_user($uid);
$rules=array_fill_keys(['doors','chat','netmail','echo','internet','js8','aprs','permit_email','allow_sending_bulls'],'allow');
$denied=false;
try {
    Services::save(0,$p,$rules);
} catch (RuntimeException $e) {
    $denied=true;
}
accountCheck($denied && !current_user_can('manage_options') && Accounts::temporary($p,0)==='Unavailable',
    'Subscriber cannot change permissions or issue sysop codes');
wp_set_current_user($admin);
$_SERVER['REQUEST_METHOD']='POST';
$_REQUEST=$_POST=['caller'=>(string)$p,'operation_reject'=>'Revoke access','_wpnonce'=>wp_create_nonce('cm_fido_terminal_review')];
class ReviewRedirect extends RuntimeException {}
$stop=static function() { throw new ReviewRedirect(); };
add_filter('wp_redirect',$stop);
try {
    Callers::review();
    throw new RuntimeException('Missing review redirect');
} catch (ReviewRedirect $e) {
    accountCheck(Callers::byLogin('reader')->caller_state==='rejected','Sysop revocation recorded');
} finally {
    remove_filter('wp_redirect',$stop);
    $_REQUEST=$_POST=[];
    $_SERVER['REQUEST_METHOD']='GET';
}
wp_set_current_user(0);
accountCheck(!Accounts::guardSession($uid) && is_wp_error(wp_authenticate('reader',$web))
    && !Auth::authenticate('reader',$next,'after') && !CM_FIDO_Web_Terminal::callerCanConnect($uid),
    'Revocation blocks existing session, web password, terminal password and Web Terminal');
wp_set_current_user($admin);
$radio=$insert(['callsign'=>'K8RDO','callsign_key'=>'K8RDO','source_flags'=>0x1000]);
if (defined('CM_FIDO_JS8_STATE_DIR')) throw new RuntimeException('Requires isolated JS8 storage');
define('CM_FIDO_JS8_STATE_DIR',sys_get_temp_dir().'/account-js8-'.bin2hex(random_bytes(8)));
mkdir(CM_FIDO_JS8_STATE_DIR,0700);
$path=CM_FIDO_JS8_Received::path(7);
file_put_contents($path,wp_json_encode([['call'=>'K1ABC','time'=>time()]]));
try {
    foreach ($rules as $service=>$unused) {
        Services::save(0,$radio,[$service=>'deny']+$rules);
        $profile=Callers::packetSender($radio)['profile'];
        foreach ($rules as $key=>$value) {
            $actual=in_array($key,['permit_email','allow_sending_bulls'],true)
                ? (bool)$profile->$key : Services::allows($key,0,$radio,false);
            if ($actual!==($key!==$service)) throw new RuntimeException("Denying $service gave unexpected $key");
        }
        accountCheck(true,"Deny only $service and retain the other eight grants");
        if ($service==='js8') {
            accountCheck(str_contains(CM_FIDO_JS8_Queries::request(0,$radio,7,'K1ABC','SNR?'),'disabled')
                && array_column(CM_FIDO_JS8_Received::read(7),'call')===['K1ABC'],'JS8 send blocked with passive snapshot readable');
        }
        if ($service==='aprs') {
            accountCheck(CM_FIDO_APRS_Messages::identity(0,$radio)==='' && CM_FIDO_APRS_Messages::identity(0,$radio,false)==='K8RDO',
                'APRS transmit blocked with receive identity available');
        }
    }
} finally {
    unlink($path);
    rmdir(CM_FIDO_JS8_STATE_DIR);
}

// Exercise the identities supplied by the root-owned SSH key options, without starting sshd.
$sysop=$insert(['caller_login'=>'operator','source_flags'=>8]+$caller);
$excluded=$insert(['caller_login'=>'excluded','source_flags'=>1]+$caller);
$wpdb->insert($wpdb->prefix.'cm_fido_packet_users',['user_id'=>$admin,'callsign'=>'K1ADM',
    'approval_status'=>'approved','updated_at'=>$now]);
$wpdb->insert($wpdb->prefix.'cm_fido_packet_callsigns',['user_id'=>$admin,'callsign'=>'K1ADM',
    'callsign_key'=>'K1ADM','claim_status'=>'active','created_at'=>$now]);
$mapped=static function(string $identity): bool {
    $station=['node'=>'TEST','callsign'=>'TEST','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST','welcome'=>''];
    $ssh=new CM_FIDO_Packet_Terminal_Session($station,false,displayTransport:'ssh');
    $ssh->receive("$identity 80 25\n");
    return !$ssh->closing && $ssh->output!=='';
};
accountCheck(!$mapped("packet:$p") && !$mapped("packet:$excluded"),'Revoked and excluded SSH mappings rejected');
foreach (['before','after'] as $stage) {
    if ($stage==='after') {
        Accounts::migrate($sysop);
        Accounts::migrate(0,$admin);
        Accounts::migrate($excluded);
    }
    accountCheck($mapped((string)$admin) && $mapped("packet:$sysop"),"Administrator and sysop SSH mappings accepted $stage migration");
}
update_option(CM_FIDO_Mail_Policy::OPTION,['rules'=>['default'=>['admin_ssh'=>false]]]);
accountCheck(!$mapped((string)$admin),'Administrator SSH policy still enforced');

$both=wp_insert_user(['user_login'=>'dual','user_pass'=>$web,'role'=>'subscriber']);
$dual=$insert(['caller_login'=>'dual','wordpress_user_id'=>$both]+$caller);
accountCheck(Accounts::migrate($dual)==='linked','Independent logins linked');
$proof=['current'=>$term,'web'=>$web,'new'=>$next,'confirm'=>$next];
$share=static fn($v)=>str_contains(Accounts::security($dual,$both,'dual','share',$v),'saved');
update_option(CM_FIDO_Mail_Policy::OPTION,['rules'=>['user:'.$both=>['separate_password'=>true]]]);
accountCheck(!$share($proof) && !Accounts::account($dual)->shared,'Per-user policy prevents sharing with correct proof');
update_option(CM_FIDO_Mail_Policy::OPTION,[]);
accountCheck(!$share(['current'=>'incorrect']+$proof) && !$share(['web'=>'incorrect']+$proof)
    && Auth::authenticate('dual',$term,'dual') && Accounts::webProof($both,$web),'Wrong proof on either side leaves passwords untouched');
accountCheck($share($proof) && !Accounts::webProof($both,$web) && !Auth::authenticate('dual',$term,'dual')
    && Accounts::webProof($both,$next) && Auth::authenticate('dual',$next,'dual'),'Dual proof retires both passwords');

for ($i=0;$i<24;$i++) Accounts::security(0,0,'endpoint','send',['login'=>'missing']);
$issue=static fn($endpoint)=>str_contains(Accounts::security($dual,$both,$endpoint,'codes',['current'=>$next]),'Save privately');
accountCheck(!$issue('endpoint') && $issue('other'),'Endpoint throttle after 24 requests leaves another endpoint available');
