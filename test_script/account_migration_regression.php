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
require_once dirname(__DIR__).'/worker/cm-fido-axip-worker.php';
use CM_FIDO_Accounts as Accounts;
use CM_FIDO_Packet_Terminal_Auth as Auth;
global $wpdb;
$cards=CM_FIDO_BPQ_Import::users_table();
if ((int)$wpdb->get_var("SELECT COUNT(*) FROM $cards") || count_users()['total_users']!==1) exit(2);
function accountCheck(bool $ok,string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException('FAIL '.$label.' '.$wpdb->last_error);
    echo "PASS $label\n";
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
$alice=$insert(['caller_login'=>'alice']+$caller);
$pending=$insert(['caller_login'=>'pending','caller_state'=>'pending','approved'=>0]+$caller);
$station=$insert(['callsign'=>'K1BBS','callsign_key'=>'K1BBS','source_flags'=>16]);
$bpq=$insert(['callsign'=>'K1ABC','callsign_key'=>'K1ABC']);
CM_FIDO_BPQ_Import::replaceTerminalPassword(CM_FIDO_BPQ_Import::identity_by_id($bpq),$term);
$blocked=$insert(['caller_login'=>'blocked','source_flags'=>1]+$caller);
$sysop=$insert(['caller_login'=>'operator','source_flags'=>8]+$caller);
$conflict=$insert(['caller_login'=>'duplicate']+$caller);
$subscriber=wp_insert_user(['user_login'=>'duplicate','user_pass'=>$web,'role'=>'subscriber']);
$both=wp_insert_user(['user_login'=>'twoaccounts','user_pass'=>$web,'role'=>'subscriber']);
$dual=$insert(['caller_login'=>'twoaccounts','wordpress_user_id'=>$both]+$caller);
$admin=(int)get_users(['role'=>'administrator','fields'=>'ID'])[0];
$priv=$insert(['caller_login'=>'sysaccount','wordpress_user_id'=>$admin]+$caller);
for ($i=0;$i<14;$i++) $insert(['callsign'=>'BBS'.$i,'callsign_key'=>'BBS'.$i,'source_flags'=>16]);
wp_set_current_user($admin);
$route=['callsign'=>'K1BBS','enabled'=>true,'fbb_blocked'=>true,'allow_binary'=>true,'use_b1'=>true];
$poll=static function() use ($route) {
    $eligible=CM_FIDO_AXIP_Inbound_FBB::eligibleRoute('K1BBS-7',[$route]);
    if (!$eligible) return '';
    $dir=sys_get_temp_dir().'/station-'.bin2hex(random_bytes(8));
    mkdir($dir,0700);
    $mail=new CM_FIDO_AXIP_Inbound_FBB('K1BBS-7','K0BBS-1',$eligible,$dir,
        static fn($frame)=>$frame['queue_id'],static fn()=>true,static fn()=>true,'K1BBS-7');
    $mail->receive("[BPQ-6-B1F$]\rFF\r",['queue_id'=>'20261207190000-0000000000000001']);
    $out=$mail->output;
    $mail->end();
    return $out;
};
$wire=$poll();
accountCheck(str_contains($wire,'B1FHIM') && str_contains($wire,"FQ\r") && !str_contains($wire,'Password'),'authorized station polls without interactive authentication');
$before=$wpdb->get_results("SELECT * FROM $cards ORDER BY id",ARRAY_A);
$job=Accounts::batch('analyze');
accountCheck(!$job['done'] && $job['cursor']===20,'batch checkpoint');
while (!$job['done']) $job=Accounts::batch('next');
accountCheck($job['conflicts']===[$conflict] && !username_exists('alice') && !Accounts::account($alice),'read-only analysis finds ambiguous names');
$_GET['view']='migration';
ob_start();
Accounts::admin();
$html=ob_get_clean();
unset($_GET['view']);
accountCheck(str_contains($html,'Conflicts (1)') && str_contains($html,'Protected accounts') &&
    str_contains($html,'Restricted accounts') && str_contains($html,'BBS stations (15)'),'preview separates conflicts, protected users, restrictions and stations');
accountCheck(!str_contains(serialize($job),$caller['caller_password_hash']) && $poll()===$wire,'analysis excludes password hashes and preserves station polling');
$job=Accounts::batch('run');
accountCheck(!isset($job['preview']),'migration replaces the analysis snapshot');
while (!$job['done']) $job=Accounts::batch('next');
accountCheck($before===$wpdb->get_results("SELECT * FROM $cards ORDER BY id",ARRAY_A),'migration preserves every packet column including hashes, flags and links');
accountCheck($poll()===$wire,'migrated BBS station produces byte-identical passwordless poll');
accountCheck(Accounts::account($station)->status==='station' && !username_exists('K1BBS') && !Auth::authenticate('K1BBS','','test'),'station retained without web or anonymous interactive login');
accountCheck(!username_exists('blocked') && !username_exists('pending') && !username_exists('operator')
    && !Accounts::account($conflict)->wp_id,'protected, pending, disabled and conflicting accounts not provisioned');
$archive=$wpdb->prefix.'cm_fido_accounts_archive';
$copy=$wpdb->get_var("SELECT snapshot FROM $archive WHERE packet_id=$bpq");
$bytes=base64_decode($copy);
$original=sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),hash_hmac('sha256','bbs archive v1',wp_salt('auth'),true));
accountCheck($original===serialize($before[$bpq-1]) && !str_contains($copy,$term),'authenticated archive restores original BPQ card');
$uid=(int)Accounts::account($alice)->wp_id;
accountCheck($uid && !Accounts::guardSession($uid) && !Accounts::guardReset(true,$uid)
    && (bool)Auth::authenticate('alice',$term,'test') && (bool)Auth::authenticate('K1ABC',$term,'test'),'reserved account blocked, native and BPQ passwords preserved');
accountCheck(Accounts::rollback($alice)==='Rolled back' && !Accounts::guardSession($uid)
    && Accounts::migrate($alice)==='reserved' && (int)Accounts::account($alice)->wp_id===$uid,'quarantine and reprocess reuse reservation');
accountCheck(Accounts::migrate($bpq)==='reserved' && $copy===$wpdb->get_var("SELECT snapshot FROM $archive WHERE packet_id=$bpq"),'immutable archive on repeat');
$_GET=[];
ob_start(); CM_FIDO_Packet_Users::render_admin_page(); $directory=ob_get_clean();
accountCheck(str_contains($directory,'alice') && str_contains($directory,'K1BBS') && !str_contains($directory,'imported'),'single directory with ordinary labels');
$secrets=['current'=>$term,'new'=>$next,'confirm'=>$next,'web'=>$web];
accountCheck((bool)Auth::authenticate('twoaccounts',$term,'dual') && !Auth::authenticate('twoaccounts',$web,'dual')
    && Accounts::webProof($both,$web),'existing dual passwords work on their own interfaces');
accountCheck(!str_contains(Accounts::security($priv,$admin,'admin','share',$secrets),'saved')
    && !str_contains(Accounts::security($sysop,0,'operator','share',$secrets),'saved'),'administrator and sysop cannot consolidate');
update_user_meta($both,'_cm_fido_terminal_secret',password_hash('OtherTerminal777',PASSWORD_DEFAULT));
accountCheck((bool)Auth::authenticate('twoaccounts','OtherTerminal777','secondary'),'existing extra terminal credential preserved until user action');
$change=['current'=>'OtherTerminal777','new'=>'TerminalOnly4321','confirm'=>'TerminalOnly4321'];
accountCheck(str_contains(Accounts::security($dual,$both,'dual','change',$change),'changed')
    && !Auth::authenticate('twoaccounts','OtherTerminal777','secondary') && !Auth::authenticate('twoaccounts',$term,'secondary')
    && Auth::authenticate('twoaccounts',$change['new'],'secondary') && Accounts::webProof($both,$web),'terminal change retires both terminal secrets and keeps WordPress password');
$secrets['current']=$change['new'];
accountCheck(!str_contains(Accounts::security($dual,$both,'dual','share',['web'=>'wrong']+$secrets),'saved'),'web proof required');
accountCheck(str_contains(Accounts::security($dual,$both,'dual','share',$secrets),'saved') && Accounts::webProof($both,$next)
    && Auth::authenticate('twoaccounts',$next,'dual') && !Auth::authenticate('twoaccounts',$change['new'],'dual'),'explicit dual-proof consolidation retires old terminal password');
wp_set_current_user(0);
$stationData=['node'=>'TEST','callsign'=>'TEST','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST','welcome'=>''];
$x=new CM_FIDO_Packet_Terminal_Session($stationData,true,'acct',displayTransport:'telnet');
$x->receive("\xff\xfd\x01alice\r$term\rACCOUNT VERIFY\r$term\r");
accountCheck(!$x->secretInput() && !str_contains($x->output,$term),'Telnet switches to visible address after masked password');
$x->receive("alice@example.orx\x08g\r");
accountCheck(str_contains($x->output,"alice@example.orx\x08 \x08g"),'Telnet echoes address and corrections');
accountCheck(!str_contains($x->output,$term) && preg_match('/Enter ([A-F0-9]{20})/',$letter,$m)===1,'corrected address accepted without echoing password');
$x->receive("ACCOUNT EMAIL\r$term\ralice@example.org\r");
accountCheck(str_contains($x->output,'alice@example.org') && $x->secretInput(),'ACCOUNT EMAIL shows address then masks verification code');
$x->receive("$m[1]\rACCOUNT SHARE\r$term\r$next\r$next\r");
accountCheck(!str_contains($x->output,$m[1]) && str_contains($x->output,'Shared password saved') && !str_contains($x->output,$next)
    && Accounts::native($uid)===$alice && Accounts::webProof($uid,$next) && Auth::authenticate('alice',$next,'activated'),'verified terminal-only activation and shared sign-in');
$browser=new CM_FIDO_Packet_Terminal_Session($stationData,false,webUserId:$uid,displayTransport:'web');
accountCheck(str_contains($browser->output,'Messaging') && CM_FIDO_QWK_State::caller($uid)['key']==='packet:'.$alice,'Web Terminal retains packet reader identity');
$x->output='';
$x->receive("ACCOUNT CODES\r$next\r");
accountCheck(preg_match_all('/[0-9A-F]{20}/',$x->output,$matches)===5,'five emergency codes');
$reset=['login'=>'alice','code'=>$matches[0][0],'new'=>'Reset1234','confirm'=>'Reset1234'];
accountCheck(str_contains(Accounts::security(0,0,'forgot','reset',$reset),'saved')
    && !str_contains(Accounts::security(0,0,'forgot','reset',$reset),'saved') && Accounts::webProof($uid,$reset['new']),'single-use recovery updates shared login');
$wpdb->update($cards,['approved'=>0,'caller_state'=>'rejected'],['id'=>$alice]);
accountCheck(!Accounts::guardSession($uid) && !Auth::authenticate('alice',$reset['new'],'revoked'),'live revocation blocks managed web and terminal access');
$wpdb->update($cards,['approved'=>1,'caller_state'=>'approved'],['id'=>$alice]);
$letter='';
$loginArt = CM_FIDO_Telnet_Login_Screen::configured([
    'enabled'=>1, 'artwork'=>base64_encode('Recovery artwork'),
    'positions'=>['login'=>['row'=>10,'column'=>5],'password'=>['row'=>12,'column'=>7],'new'=>['row'=>15,'column'=>9]],
]);
$forgot=new CM_FIDO_Packet_Terminal_Session($stationData+['ansi_login'=>$loginArt],true,'request',displayTransport:'telnet');
$forgot->receive("\xff\xfd\x01\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0\xff\xfb\x00\xff\xfd\x00\xff\xfb\x1f\xff\xfa\x1f".pack('nn',80,25)."\xff\xf0");
$loginPrompt = "\x1b[10;5H\x1b[KLogin: ";
accountCheck(str_ends_with($forgot->output,$loginPrompt),'Recovery starts with configured ANSI login');
$forgot->output='';
$forgot->receive("FORGOT\ralice\r");
accountCheck(str_contains($forgot->output,'Recovery artwork') && str_contains($forgot->output,'Use RESET within 10 minutes.')
    && str_ends_with($forgot->output,$loginPrompt),'FORGOT redraws artwork, delivery notice and empty login field');
$forgot->output='';
accountCheck(preg_match('/Enter ([A-F0-9]{20})/',$letter,$match)===1,'forgot sends a code to a verified address via intercepted mail');
$forgot->receive("\xff\xfd\x01RESET\ralice\r$match[1]\rForgottenPass234\rForgottenPass234\r");
accountCheck(!str_contains($forgot->output,$match[1]) && !str_contains($forgot->output,'ForgottenPass234')
    && Accounts::webProof($uid,'ForgottenPass234'),'email reset on terminal without echo');
accountCheck(str_contains($forgot->output,'Recovery artwork') && str_contains($forgot->output,'Shared password saved.')
    && str_ends_with($forgot->output,$loginPrompt),'RESET redraws login and preserves the result');
$forgot->output='';
$forgot->receive("/RESET\r/ABORT\r");
accountCheck(str_contains($forgot->output,'Recovery artwork') && str_contains($forgot->output,'Cancelled.')
    && str_ends_with($forgot->output,$loginPrompt),'Cancelled recovery returns to ANSI login');
$forgot->receive("/FORGOT\r");
$forgot->output='';
$forgot->receive("\xff\xfa\x1f".pack('nn',60,20)."\xff\xf0/ABORT\r");
accountCheck(!str_contains($forgot->output,'Recovery artwork') && str_ends_with($forgot->output,'Login: '),'Shrunken terminal returns to plain login');
wp_set_current_user($admin);
$code=Accounts::temporary($bpq,0);
accountCheck(preg_match('/([A-F0-9]{20})$/',$code,$match)===1,'sysop issues a private code to a BPQ caller without email');
$reset=['login'=>'K1ABC','code'=>$match[1],'new'=>'NoEmailPass098','confirm'=>'NoEmailPass098'];
accountCheck(str_contains(Accounts::security(0,0,'bpqreset','reset',$reset),'changed')
    && Auth::authenticate('K1ABC',$reset['new'],'bpqreset') && !Auth::authenticate('K1ABC',$term,'bpqreset'),'BPQ caller changes terminal password without web or email');
$code=Accounts::temporary($bpq,0);
preg_match('/([A-F0-9]{20})$/',$code,$match);
$wpdb->update($wpdb->prefix.'cm_fido_accounts_codes',['expires'=>1],['purpose'=>'sysop']);
accountCheck(!str_contains(Accounts::security(0,0,'bpqreset','reset',['code'=>$match[1]]+$reset),'changed'),'expired temporary code fails');
$_GET=['view'=>'record','packet'=>$bpq];
ob_start(); CM_FIDO_Packet_Users::render_admin_page(); $editor=ob_get_clean();
accountCheck(str_contains($editor,'K1ABC') && !str_contains($editor,'NoEmailPass098'),'unified card renders without passwords');
wp_set_current_user(0);
CM_FIDO_Terminal_Callers::useWorkerSetting(true,get_option(CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION));
update_option('cm_fido_accounts_provision','yes');
$signup=new CM_FIDO_Packet_Terminal_Session($stationData,true,'register',displayTransport:'telnet');
$signup->receive("NEW\rNo Radio\rnewuser\r\r80012\rAurora\r\r\r$term\r$term\rnewuser\r$term\rACCOUNT CODES\r$term\r");
$fresh=CM_FIDO_Terminal_Callers::byLogin('newuser');
accountCheck($fresh && !username_exists('newuser') && preg_match_all('/[A-F0-9]{20}/',$signup->output,$tokens)===5,'terminal signup without email or callsign offers pending emergency codes');
$wpdb->update($cards,['approved'=>1,'caller_state'=>'approved'],['id'=>$fresh->id]);
Accounts::approved((int)$fresh->id);
accountCheck(Accounts::account((int)$fresh->id)->status==='reserved' && username_exists('newuser'),'automatic reservation only after approval');
$reset=['login'=>'newuser','code'=>$tokens[0][0],'new'=>'NoEmailPass098','confirm'=>'NoEmailPass098'];
accountCheck(str_contains(Accounts::security(0,0,'fresh','reset',$reset),'changed'),'registration recovery code survives approval');
accountCheck(!CM_FIDO_BPQ_Import::link_identity('K1ABC',$subscriber),'cannot silently redirect managed identity');
$wpdb->update($cards,['source_flags'=>17],['id'=>$station]);
accountCheck($poll()==='','excluded station cannot poll');
$wpdb->update($cards,['source_flags'=>16],['id'=>$station]);
$letter='';
$noEmail=$reset['new'];
$newId=(int)$fresh->id;
Accounts::security($newId,0,'fresh','verify',['current'=>$noEmail,'address'=>'fresh@example.org']);
accountCheck(preg_match('/Enter ([A-F0-9]{20})/',$letter,$m)===1,'new caller can verify their first email');
Accounts::security($newId,0,'fresh','email',['current'=>$noEmail,'address'=>'fresh@example.org','code'=>$m[1]]);
$activation=new CM_FIDO_Packet_Terminal_Session($stationData,true,'fresh',displayTransport:'telnet');
$activation->receive("\xff\xfd\x01newuser\r$noEmail\rACCOUNT ACTIVATE\r$noEmail\rBad1!\rBad2!\r");
accountCheck(str_contains($activation->output,'9-72 characters') && str_contains($activation->output,'at least 9 characters') && str_contains($activation->output,'Remove special characters')
    && str_contains($activation->output,'confirmation do not match') && !str_contains($activation->output,'Bad1!')
    && !str_contains($activation->output,'Bad2!') && Accounts::account($newId)->status==='reserved',
    'Rejected activation reports all failed rules and mismatch privately and leaves the reservation intact');
$activation->output='';
$activation->receive("ACCOUNT ACTIVATE\r$noEmail\r$web\r$web\r");
$res=$activation->output;
accountCheck(str_contains($res,'Your terminal password stays unchanged.')
    && str_contains($res,'Current terminal password: ***') && str_contains($res,'New WordPress web password: ***')
    && str_contains($res,'Confirm WordPress web password: ***') && !str_contains($res,$web) && !str_contains($res,$noEmail),
    'Activation identifies and masks both credentials');
$newWP=(int)Accounts::account($newId)->wp_id;
accountCheck(str_contains($res,'activated') && Accounts::webProof($newWP,$web) && !Auth::authenticate('newuser',$web,'fresh')
    && Auth::authenticate('newuser',$noEmail,'fresh'),'separate activation keeps original terminal password');
// Simulate a company permission filter consulting the visitor during cookie resolution.
$beforeUser = $GLOBALS['current_user'];
$lookups = 0;
$observed = [];
$denyRead = false;
$watch = static function ($id) use (&$lookups) {
    if (++$lookups > 1) throw new RuntimeException('Recursive current-user lookup');
    return $id;
};
$company = static function ($caps, $required, $args, $target) use (&$observed, &$denyRead, $newWP) {
    if ((int)$target->ID === $newWP && doing_filter('determine_current_user')) {
        $observed[] = get_current_user_id();
        if ($denyRead) $caps['read'] = false;
    }
    return $caps;
};
$cookie = wp_generate_auth_cookie($newWP, time()+300, 'logged_in');
$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
add_filter('determine_current_user', $watch, PHP_INT_MIN);
add_filter('user_has_cap', $company, 10, 4);
try {
    unset($GLOBALS['current_user']);
    accountCheck(get_current_user_id() === $newWP && $lookups === 1 && $observed && !array_filter($observed),
        'Managed cookie resolves once and permission callbacks see no unverified identity');
    $lookups = 0;
    $denyRead = true;
    unset($GLOBALS['current_user']);
    accountCheck(get_current_user_id() === 0 && $lookups === 1, 'Capability denial still blocks a valid managed cookie');
    $denyRead = false;
    $lookups = 0;
    unset($GLOBALS['current_user']);
    accountCheck(Accounts::guardSession($newWP) === $newWP && !isset($GLOBALS['current_user']) && !$lookups,
        'Direct session validation restores unresolved visitor state');
} finally {
    remove_filter('user_has_cap', $company, 10);
    remove_filter('determine_current_user', $watch, PHP_INT_MIN);
    unset($_COOKIE[LOGGED_IN_COOKIE]);
    wp_set_current_user($beforeUser->ID);
}
$ssh=new CM_FIDO_Packet_Terminal_Session($stationData,false,displayTransport:'ssh');
$ssh->receive("packet:$newId 80 25\nACCOUNT\r");
accountCheck(str_contains($ssh->output,'1  Change terminal password') && $ssh->secretInput(),'SSH packet key reaches account menu');
$ssh->receive("2\r$noEmail\r$web\r");
accountCheck(!$ssh->secretInput() && str_contains($ssh->output,'Current terminal password: ***') && !str_contains($ssh->output,$noEmail) && !str_contains($ssh->output,$web),'SSH hides both passwords before email entry');
$ssh->receive("fresh+test@example.org\x7f");
accountCheck(str_contains($ssh->output,"fresh+test@example.org\x08 \x08"),'SSH echoes email address and backspace');
$ssh->receive(str_repeat("\x7f",strlen('fresh+test@example.or'))."/ABORT\rACCOUNT\r");
$ssh->receive("1\r$noEmail\r$next\r$next\r");
accountCheck(!$ssh->secretInput() && !str_contains($ssh->output,$next) && Auth::authenticate('newuser',$next,'fresh')
    && Accounts::webProof($newWP,$web),'numbered SSH password change leaves web password intact');
$browser=new CM_FIDO_Packet_Terminal_Session($stationData,false,webUserId:$newWP,displayTransport:'web');
$browser->receive("ACCOUNT EMAIL\r$next\r$web\r");
accountCheck(!$browser->secretInput() && str_contains($browser->output,'Email address: '),'Web Terminal uses normal input for address');
$browser->receive("fresh@example.org\r");
accountCheck($browser->secretInput() && str_contains($browser->output,'One-time code: '),'Web Terminal restores masking for code');
$browser->receive("/ABORT\rPASSWD\r");
accountCheck($browser->secretInput(),'web client requests masked input for password flow');
$browser->receive("/ABORT\r");
accountCheck(!$browser->secretInput(),'cancel clears masked input');
$later=$insert(['caller_login'=>'latercaller']+$caller);
Accounts::approved($later);
$_GET=['view'=>'pending'];
wp_set_current_user($admin);
ob_start(); CM_FIDO_Packet_Users::render_admin_page(); $pendingList=ob_get_clean();
accountCheck(str_contains($pendingList,'>pending</a>') && !str_contains($pendingList,'>alice</a>'),'pending view filters the unified directory');
// Snapshot at rollback time so a password changed after migration must survive.
$rollbackSnapshot=static function() use ($wpdb,$cards,$archive) {
    return [
        $wpdb->get_results("SELECT * FROM $cards ORDER BY id",ARRAY_A),
        $wpdb->get_results("SELECT * FROM $archive ORDER BY packet_id",ARRAY_A),
        $wpdb->get_results("SELECT ID,user_login,user_pass,user_email FROM $wpdb->users ORDER BY ID",ARRAY_A),
    ];
};
$unused=Accounts::account($bpq);
$unusedWp=(int)$unused->wp_id;
$prior=$rollbackSnapshot();
$job=Accounts::batch('undo');
accountCheck(!$job['done'] && $job['cursor']===20 && Accounts::account($bpq)->status==='rolled_back',
    'Rollback checkpoints after 20 cards and quarantines the unused reservation');
unset($job);
$job=Accounts::batch('next');
while (!$job['done']) $job=Accounts::batch('next');
accountCheck(Accounts::account($later)->status==='reserved','batch rollback ignores later registrations');
accountCheck(Accounts::native($newWP)===$newId && Accounts::native($uid)===$alice
    && Accounts::account($bpq)->status==='rolled_back' && $poll()===$wire,'rollback preserves activated users, passwords and station polling');

accountCheck($prior===$rollbackSnapshot() && !Accounts::guardSession($unusedWp) && !Accounts::guardReset(true,$unusedWp)
    && is_wp_error(Accounts::guardWeb(get_userdata($unusedWp))),
    'Resumed rollback preserves every source card, archive and WordPress credential while blocking web access');
accountCheck(Accounts::rollback($newId)==='Manual review required' && Accounts::rollback($alice)==='Manual review required',
    'Individual rollback refuses activated and shared accounts');
accountCheck(Accounts::migrate($bpq)==='reserved' && Accounts::migrate($bpq)==='reserved'
    && Accounts::account($bpq)->id===$unused->id && (int)Accounts::account($bpq)->wp_id===$unusedWp
    && !Accounts::guardSession($unusedWp) && $prior===$rollbackSnapshot(),
    'Two reprocesses reuse the original account and WordPress IDs without duplicating cards, archives or users');
accountCheck(Auth::authenticate('K1ABC','NoEmailPass098','afterrollback') && !Auth::authenticate('K1ABC',$term,'afterrollback')
    && $poll()===$wire,'Rollback and reprocessing preserve the updated terminal password and passwordless station polling');

// Web-first callers have no radio identity. Use the same mailbox on every transport.
$login='existing.web.caller.with.a.long.name@example.org';
$wid=wp_insert_user(['user_login'=>$login,'user_pass'=>$web,'role'=>'subscriber']);
$browserId=wp_insert_user(['user_login'=>'browserfirst','user_pass'=>$web,'role'=>'subscriber']);
$noAccess=wp_insert_user(['user_login'=>'excludedweb','user_pass'=>$web,'role'=>'subscriber']);
$profiles=$wpdb->prefix.'cm_fido_packet_users';
$wpdb->insert($profiles,['user_id'=>$noAccess,'excluded'=>1,'updated_at'=>$now]);
// Simulate loading this update on an established site.
delete_option('cm_fido_existing_web_max_id');
Accounts::install();
$laterWeb=wp_insert_user(['user_login'=>'laterweb','user_pass'=>$web,'role'=>'subscriber']);
Accounts::install();
accountCheck(CM_FIDO_Terminal_Callers::verified($wid) && !CM_FIDO_Terminal_Callers::verified($laterWeb)
    && !CM_FIDO_Terminal_Callers::verified($noAccess),'existing active site users inherit ordinary web access, later registrations and exclusions do not');
$job=Accounts::batch('analyze');
while (!$job['done']) $job=Accounts::batch('next');
$rows=array_column($job['preview']['web'],6,2);
accountCheck(str_contains($rows[$login],'Normal BBS access') && str_contains($rows['laterweb'],'pending') && str_contains($rows['excludedweb'],'Blocked')
    && !CM_FIDO_Terminal_Callers::forWordPress($wid),'preview reports access without creating callers');
accountCheck(!Auth::authenticate($login,'wrong','webfirst') && !Auth::authenticate($login,$web,'webfirst',false)
    && !CM_FIDO_Terminal_Callers::forWordPress($wid),'failed and packet attempts cannot provision WordPress callers');
accountCheck(!Auth::authenticate('excludedweb',$web,'excluded') && !CM_FIDO_Web_Terminal::callerCanConnect($noAccess)
    && !CM_FIDO_Terminal_Callers::forWordPress($noAccess),'excluded user cannot create a mailbox');
$tel=new CM_FIDO_Packet_Terminal_Session($stationData,true,'webfirst',displayTransport:'telnet');
$tel->receive("$login\r$web\rSTATUS\r");
$record=CM_FIDO_Terminal_Callers::forWordPress($wid);
accountCheck($record && $record->caller_state==='approved' && $record->approved && !$record->callsign
    && str_contains(strtolower($tel->output),'approved') && CM_FIDO_Terminal_Callers::verified($wid),'existing WordPress login opens an approved terminal session');
$ssh=new CM_FIDO_Packet_Terminal_Session($stationData,false,displayTransport:'ssh');
$ssh->receive("$wid 80 24\nSTATUS\r");
accountCheck(str_contains(strtolower($ssh->output),'approved') && Auth::authenticate($login,$web,'webfirst')['packet_id']==$record->id,'SSH mapping and repeat password login share approved identity');
accountCheck(CM_FIDO_Web_Terminal::callerCanConnect($browserId) && !CM_FIDO_Terminal_Callers::forWordPress($browserId),'web menu is read-only');
$browser=new CM_FIDO_Packet_Terminal_Session($stationData,false,webUserId:$browserId,displayTransport:'web');
$browser->receive("STATUS\r");
accountCheck(str_contains(strtolower($browser->output),'approved') && CM_FIDO_Terminal_Callers::verified($browserId),'Web Terminal first connection inherits approval');
accountCheck(Auth::authenticate('laterweb',$web,'later') && !CM_FIDO_Terminal_Callers::verified($laterWeb)
    && CM_FIDO_Terminal_Callers::forWordPress($laterWeb)->caller_state==='pending','new WordPress caller still needs approval');
accountCheck(Auth::authenticate($login,$web,'webfirst') && CM_FIDO_Terminal_Callers::verified($wid)
    && !CM_FIDO_Packet_Users::terminal_profile($wid) && Accounts::webProof($wid,$web),'approval preserves WordPress password without radio access');
$wpdb->update($cards,['approved'=>0,'caller_state'=>'rejected'],['id'=>$record->id]);
accountCheck(!Auth::authenticate($login,$web,'webfirst') && !CM_FIDO_Web_Terminal::callerCanConnect($wid),'rejected caller cannot reapply through WordPress sign-in');
$address='person+tag@'.str_repeat('a',60).'.'.str_repeat('b',60).'.org';
$signup=new CM_FIDO_Packet_Terminal_Session($stationData,true,'emaillogin',displayTransport:'telnet');
$signup->receive("NEW\rEmail Caller\r$address\r\r80012\rAurora\r\r\r$term\r$term\r");
$emailCard=CM_FIDO_Terminal_Callers::byLogin($address);
accountCheck($emailCard && $emailCard->caller_login===$address && !$emailCard->caller_email
    && Auth::authenticate($address,$term,'emaillogin') && !CM_FIDO_Terminal_Callers::verified(0,(int)$emailCard->id),
    'long plus-address login works without treating it as verified contact email');
$wpdb->update($cards,['approved'=>1,'caller_state'=>'approved'],['id'=>$emailCard->id]);
Accounts::approved((int)$emailCard->id);
accountCheck(Auth::authenticate($address,$term,'emaillogin') && !username_exists($address),'incompatible WordPress usernames retain approved terminal access');
$privileged=wp_insert_user(['user_login'=>'protectedadmin','user_pass'=>$web,'role'=>'administrator']);
accountCheck(!Auth::authenticate('protectedadmin',$web,'adminonly') && !CM_FIDO_Terminal_Callers::forWordPress($privileged),'administrator WordPress password cannot open a terminal profile');
$wpdb->insert($profiles,['user_id'=>$browserId,'excluded'=>1,'updated_at'=>$now]);
$browser->receive("STATUS\r");
accountCheck($browser->closing,'exclusion closes an existing callsign-free session');

// Per-service decisions are stored separately from credentials and forwarding flags.
wp_set_current_user($admin);
$rules=array_fill_keys(['doors','chat','echo','netmail','internet','js8','aprs'],'inherit');
$legacy=0x7c2;
$radio=$insert(['callsign'=>'K8RDO','callsign_key'=>'K8RDO','source_flags'=>0x1000|$legacy]);
$flags=(string)(0x1000|$legacy);
ob_start();
CM_FIDO_BPQ_Import::render_imported_flags($flags);
$markup=ob_get_clean();
accountCheck(!preg_match('/F_(GGG|BBB|CCC|DDD|EEE|FFF)/',$markup) && str_contains($markup,'<details><summary>Diagnostics</summary>')
    && CM_FIDO_BPQ_Import::editedFlags($flags,['permit_email'=>'1','allow_sending_bulls'=>'1'],0)===$flags,'hidden BPQ flags survive ordinary saves and diagnostics collapse');
ob_start();
CM_FIDO_Services::render(0,$radio,admin_url('admin-post.php'));
$form=ob_get_clean();
accountCheck(substr_count($form,'<select name="services[')===9 && str_contains($form,'Packet radio'),'nine independent controls on approved packet identity');
add_filter('pre_option_cm_fido_settings',static fn()=>['enable_packet_mail'=>1]);
add_filter('pre_option_cm_fido_isp_settings',static fn()=>['enabled'=>1,'smtp'=>['enabled'=>1],'send_calls'=>['K8RDO']]);
CM_FIDO_Services::save(0,$radio,['netmail'=>'deny','echo'=>'deny','aprs'=>'deny','js8'=>'allow','internet'=>'allow','doors'=>'deny','chat'=>'deny','permit_email'=>'deny']+$rules);
$card=CM_FIDO_BPQ_Import::identity_by_id($radio);
accountCheck((int)$card->source_flags===$legacy && CM_FIDO_ISP_Mail::allowed(0,$radio)==='K8RDO' && CM_FIDO_Services::allows('js8',0,$radio,false),'packet send restriction preserves Internet, JS8, bulletin and hidden bits');
accountCheck(CM_FIDO_APRS_Messages::identity(0,$radio)==='' && CM_FIDO_APRS_Messages::identity(0,$radio,false)==='K8RDO','APRS transmit denied while reception remains available');
accountCheck(is_wp_error(CM_FIDO_Messages::queue_netmail(['user_id'=>0,'packet_id'=>$radio],[]))
    && !CM_FIDO_EchoMail::terminal_can_post(['user_id'=>0,'packet_id'=>$radio],(object)['enabled'=>true,'id'=>1]),'Netmail and Echomail send guards');
accountCheck(!CM_FIDO_Services::allows('doors',0,$radio) && !CM_FIDO_Services::allows('chat',0,$radio) && CM_FIDO_Services::allows('chat',0,$station),'general access is caller-specific');
CM_FIDO_Services::save(0,$radio,['js8'=>'deny','internet'=>'deny','aprs'=>'allow','allow_sending_bulls'=>'deny']+$rules);
accountCheck(CM_FIDO_APRS_Messages::identity(0,$radio)==='K8RDO' && CM_FIDO_ISP_Mail::allowed(0,$radio)===null
    && str_contains(CM_FIDO_JS8_Queries::request(0,$radio,7,'K1ABC','SNR?'),'disabled')
    && (int)CM_FIDO_BPQ_Import::identity_by_id($radio)->source_flags===($legacy|0x40000),'independent APRS grant, Internet, bulletin and JS8 denials');
CM_FIDO_Services::save($both,$dual,['doors'=>'deny','chat'=>'allow']+$rules);
accountCheck(!CM_FIDO_Services::allows('doors',0,$dual) && !CM_FIDO_Services::allows('doors',$both) && CM_FIDO_Services::allows('chat',$both),'linked users share one service policy');
$settingsKey='cm_fido_caller_settings_packet_'.$radio;
update_option($settingsKey,['menus'=>'text','display'=>'ascii','help'=>'expert','quote'=>'off']);
$prefs=CM_FIDO_Caller_Settings::preferences(0,$radio);
accountCheck($prefs['menus']==='menu' && $prefs['help']==='normal' && $prefs['display']==='auto' && $prefs['quote']==='off','one-time menu and discovery reset keeps unrelated settings');
CM_FIDO_Caller_Settings::save(0,$radio,['menus'=>'text']);
accountCheck(CM_FIDO_Caller_Settings::preferences(0,$radio)['menus']==='text','later menu opt-out persists');
$stationKey='cm_fido_caller_settings_packet_'.$station;
update_option($stationKey,['menus'=>'text','display'=>'ascii']);
CM_FIDO_Caller_Settings::preferences(0,$station);
accountCheck(get_option($stationKey)===['menus'=>'text','display'=>'ascii'] && $poll()===$wire,'BBS settings and polling untouched');

$word=$legacy|0x80001000;
$wpdb->update($cards,['source_flags'=>$word|4],['id'=>$radio]);
$wpdb->update($cards,['source_flags'=>20],['id'=>$station]);
$wpdb->update($profiles,['expert'=>1],['user_id'=>$noAccess]);
$wpdb->update($cards,['source_flags'=>4],['id'=>$dual]);
$wpdb->replace($profiles,['user_id'=>$both,'expert'=>1,'bbs_user'=>1,'updated_at'=>$now]);
delete_option('cm_fido_expert_reset_v1');
CM_FIDO_Caller_Settings::resetLegacyExpert();
$expertFlag=static fn($uid)=>(int)$wpdb->get_var($wpdb->prepare('SELECT expert FROM %i WHERE user_id=%d',$profiles,$uid));
accountCheck(get_option('cm_fido_expert_reset_v1') && !$expertFlag($noAccess) && (int)CM_FIDO_BPQ_Import::identity_by_id($radio)->source_flags===$word,'upgrade clears stored Expert only, including high-bit BPQ cards');
accountCheck($expertFlag($both) && (int)CM_FIDO_BPQ_Import::identity_by_id($dual)->source_flags===4 && (int)CM_FIDO_BPQ_Import::identity_by_id($station)->source_flags===20 && $poll()===$wire,'either BBS flag exempts both records and preserves polling');
$wpdb->update($profiles,['expert'=>1],['user_id'=>$noAccess]);
$wpdb->update($cards,['source_flags'=>$word|4],['id'=>$radio]);
CM_FIDO_Caller_Settings::resetLegacyExpert();
accountCheck($expertFlag($noAccess) && (int)CM_FIDO_BPQ_Import::identity_by_id($radio)->source_flags===($word|4),'upgrade never clears a subsequent Expert choice');

// Exercise the actual child protocol without SMTP. Only the child sees this fake WP root.
$fixture=sys_get_temp_dir().'/terminal-mail-'.bin2hex(random_bytes(8));
mkdir($fixture,0700);
file_put_contents($fixture.'/wp-load.php', <<<'STUB'
<?php
function is_email($email) { return filter_var($email,FILTER_VALIDATE_EMAIL); }
function add_action($name,$callback,$priority) {
    if ($name !== 'phpmailer_init' || $callback !== ['CM_FIDO_Accounts','terminalMailer'] || $priority !== PHP_INT_MAX) exit(1);
}
function remove_action($name,$callback,$priority) {}
class CM_FIDO_Accounts {
    public static function deliverCode($email,$code) {
        if ($email==='slow@example.org') {
            touch(__DIR__.'/waiting');
            sleep(60);
        }
        return $email==='ok@example.org' && strlen($code)===20;
    }
}
STUB);
CM_FIDO_Packet_Terminal_Session::enableMailWorkers($fixture);
wp_set_current_user(0);
$first=$insert(['caller_login'=>'mailtest']+$caller);
$second=$insert(['caller_login'=>'otherlogin']+$caller);
Accounts::migrate($first);
Accounts::migrate($second);
$client=new CM_FIDO_Packet_Terminal_Session($stationData,true,'mailtest',displayTransport:'telnet');
$client->receive("mailtest\r$term\rACCOUNT VERIFY\r$term\rslow@example.org\r\n");
$client->tick();
accountCheck(str_contains($client->output,'Email address received. Checking request...')
    && !str_contains($client->output,'Sending verification code') && !file_exists($fixture.'/waiting'),'Enter acknowledged before validation and mail');
$client->output='';
$client->tick();
accountCheck(str_contains($client->output,'Sending verification code') && !str_contains($client->output,'Code sent.'),'delivery progress without claiming success');
$until=microtime(true)+5;
while (!file_exists($fixture.'/waiting') && microtime(true)<$until) usleep(10000);
accountCheck(file_exists($fixture.'/waiting'),'delayed verification runs in another process');
$other=new CM_FIDO_Packet_Terminal_Session($stationData,true,'otherlogin',displayTransport:'telnet');
$other->receive("otherlogin\r$term\rACCOUNT\r");
accountCheck(str_contains($other->output,'Account security'),'second Telnet caller logs in during stalled delivery');
$job=new ReflectionProperty($client,'mailJob');
$job->setAccessible(true);
$deadline=new ReflectionProperty(CM_FIDO_Terminal_Mail_Job::class,'deadline');
$deadline->setAccessible(true);
$deadline->setValue($job->getValue($client),0);
$client->tick();
accountCheck(str_contains($client->output,'Could not confirm') && !$client->secretInput(),'timeout restores prompt without blocking');
foreach (['reject','ok'] as $address) {
    $client->output='';
    $client->receive("ACCOUNT VERIFY\r$term\r$address@example.org\r");
    $client->output='';
    $client->tick();
    $until=microtime(true)+5;
    while ($job->getValue($client) && microtime(true)<$until) { usleep(10000); $client->tick(); }
    accountCheck(str_contains($client->output,$address==='ok'?'Code sent.':'Could not confirm'),'worker reports mail result '.$address);
}
$other->receive("2\r$term\rslow@example.org\r");
$other->output='';
$other->tick();
accountCheck($job->getValue($other)!==null,'second caller can start delivery');
$other->end();
accountCheck($job->getValue($other)===null,'disconnect releases stalled mail worker');
$client->end();
unlink($fixture.'/waiting');
unlink($fixture.'/wp-load.php');
rmdir($fixture);
