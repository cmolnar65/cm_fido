<?php
declare(strict_types=1);

// Fresh disposable single-site WordPress only. Run in a separate process from migration tests.
use CM_FIDO_Accounts as Accounts;
use CM_FIDO_Terminal_Callers as Callers;

if (PHP_SAPI !== 'cli' || getenv('CM_FIDO_ACCOUNT_TEST') !== 'disposable' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/user.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-auth.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-data.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-packet-terminal-session.php';
global $wpdb;
$admins = get_users(['role'=>'administrator','fields'=>'ID']);
$cards = CM_FIDO_BPQ_Import::users_table();
if (is_multisite() || count($admins)!==1 || count_users()['total_users']!==1
    || (string)$wpdb->get_var("SELECT COUNT(*) FROM $cards") !== '0') exit(2);

function checkCycle(bool $ok, string $label): void {
    global $wpdb;
    if (!$ok || $wpdb->last_error) throw new RuntimeException('FAIL '.$label);
    fwrite(STDOUT,"PASS $label\n");
}
function terminal(): CM_FIDO_Packet_Terminal_Session {
    static $n = 0;
    $station = ['node'=>'TEST','callsign'=>'TEST','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST','welcome'=>''];
    $session = new CM_FIDO_Packet_Terminal_Session($station,true,'192.0.2.'.(++$n),displayTransport:'telnet');
    $session->receive("\xff\xfd\x01");
    return $session;
}
function loginTerminal(string $password, bool $allow): CM_FIDO_Packet_Terminal_Session {
    $s = terminal();
    $s->receive("tuser2\r$password\rSTATUS\r");
    checkCycle(str_contains($s->output,$allow?'Terminal account approved.':'Login incorrect.')
        && !str_contains($s->output,$password), $allow?'Terminal accepts current password':'Terminal rejects retired password');
    return $s;
}
function loginWeb(string $password, int $expected): void {
    $user = wp_authenticate('tuser2',$password);
    checkCycle($expected ? $user instanceof WP_User && $user->ID===$expected : is_wp_error($user),
        $expected?'WordPress accepts current password':'WordPress refuses login');
}
$letter = '';
add_filter('pre_wp_mail', static function($result,$args) use (&$letter) {
    $letter = $args['message'];
    return true;
},10,2);
update_option('cm_fido_accounts_provision','yes');
update_option(Callers::OPTION, true);
update_option(Callers::PASSWORD_MIN_OPTION, 8);
wp_set_current_user(0);
$first = 'TestEntry24';
$second = 'Recovered25';
$shared = 'Combined26';
$changed = 'Changed27';
$profile = 'Profile28';
$email = 'tuser2@example.org';
$s = terminal();
$s->receive("NEW\rTest User Two\rtuser2\r\r80012\rAurora\r\r\r$first\r$first\r");
$row = Callers::byLogin('tuser2');
$id = (int)$row->id;
$a = Accounts::account($id);
checkCycle(!$row->approved && $row->caller_state==='pending' && !$row->caller_email && !$row->callsign
    && $a->status==='restricted' && !$a->wp_id && !$a->managed && !$a->shared && !username_exists('tuser2')
    && !str_contains($s->output,$first) && str_contains($s->output,'Login: '),'NEW without callsign or email, no WordPress login before approval');
$s->receive("tuser2\r$first\rSTATUS\rFIDO\rS\rNODE\r");
checkCycle(str_contains($s->output,'Terminal application pending.') && str_contains($s->output,'read-only')
    && !str_contains($s->output,'Sysop Menu'),'Pending caller has restricted posting');
$s->receive("ACCOUNT CODES\r$first\r");
checkCycle(preg_match_all('/[A-F0-9]{20}/',$s->output,$codes)===5,'Five emergency codes issued before approval');

$s->receive("BBS\rSP SYSOP\rPrivate question\rMay I use this BBS?\r/EX\r");
$table = Callers::mailTable();
checkCycle((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE caller_id=%d AND from_sysop=0",$table,$id))===1,
    'Pending caller can contact SYSOP');
checkCycle(Callers::submitMail($id,'Reply','Welcome',(int)$admins[0])==='Local personal mail saved.','Private reply saved');
$key = 'il'.$wpdb->insert_id;

// Exercise the same nonce, approval and provisioning handler as the sysop form.
wp_set_current_user((int)$admins[0]);
$_SERVER['REQUEST_METHOD']='POST';
$_REQUEST = $_POST = ['caller'=>(string)$id,'operation_approve'=>'Approve','_wpnonce'=>wp_create_nonce('cm_fido_terminal_review')];
$redirect = static function($target) use ($id) {
    if (!str_contains($target,'saved_caller='.$id)) throw new RuntimeException('Unexpected approval redirect');
    throw new ApprovalComplete();
};
class ApprovalComplete extends RuntimeException {}
add_filter('wp_redirect',$redirect);
try {
    Callers::review();
} catch (ApprovalComplete $done) {
    checkCycle(true,'Sysop approval returned to the original card');
} finally {
    remove_filter('wp_redirect',$redirect);
    $_REQUEST = $_POST = [];
    $_SERVER['REQUEST_METHOD']='GET';
    wp_set_current_user(0);
}
$row = Callers::byLogin('tuser2');
$reserved = Accounts::account($id);
$uid = (int)$reserved->wp_id;
$wp = get_userdata($uid);
checkCycle((int)$row->id===$id && $row->approved && $row->caller_state==='approved' && $reserved->id===$a->id
    && $reserved->status==='reserved' && $reserved->managed && !$reserved->shared && $wp->user_login==='tuser2'
    && $wp->user_email==='' && $wp->roles===['subscriber'] && !user_can($uid,'manage_options')
    && !Accounts::guardSession($uid) && !get_user_meta($uid,'_cm_fido_activated',true),'Approval alone reserves one locked Subscriber on the same card');
loginWeb($first,0);
$s = loginTerminal($first,true);
checkCycle(str_contains($s->output,'Messaging') && !str_contains($s->output,'Sysop Menu'),'Approved caller menu');
checkCycle((new CM_FIDO_Mailbox(0,$id))->open($key)['body']==='Welcome','Terminal mailbox has sysop reply');
$reset = terminal();
$reset->receive("RESET\rtuser2\r{$codes[0][0]}\r$second\r$second\r");
checkCycle(str_contains($reset->output,'Terminal password changed.') && !str_contains($reset->output,$codes[0][0])
    && Accounts::account($id)->status==='reserved','Preapproval emergency code resets only terminal password without email');
$retry = terminal();
$retry->receive("RESET\rtuser2\r{$codes[0][0]}\rReplay29\rReplay29\r");
checkCycle(!str_contains($retry->output,'Terminal password changed.'),'Used emergency code cannot reset again');
loginTerminal($first,false);
loginWeb($second,0);
$s = loginTerminal($second,true);
$s->receive("ACCOUNT VERIFY\r$second\r$email\r");
checkCycle(preg_match('/Enter ([A-F0-9]{20})/',$letter,$match)===1,'Intercepted email verification');
$s->receive("ACCOUNT EMAIL\r$second\r$email\r$match[1]\rACCOUNT SHARE\r$second\r$shared\r$shared\r");
$active = Accounts::account($id);
checkCycle(str_contains($s->output,'Shared password saved.') && $active->shared && $active->managed
    && $active->status==='active' && $active->verified_email===$email && get_userdata($uid)->user_email===$email
    && get_user_meta($uid,'_cm_fido_activated',true)==='1' && Accounts::native($uid)===$id,'Shared activation preserves mailbox owner and verified email');
loginWeb($second,0);
loginTerminal($second,false);
loginWeb($shared,$uid);
$s = loginTerminal($shared,true);
$s->receive("ACCOUNT CHANGE\r$shared\r$changed\r$changed\r");
checkCycle(str_contains($s->output,'Shared password saved.'),'Terminal changes shared password');
loginWeb($shared,0);
loginTerminal($shared,false);
loginWeb($changed,$uid);
loginTerminal($changed,true);
wp_set_current_user($uid);
$_POST = ['email'=>$email,'nickname'=>'tuser2','pass1'=>$profile,'pass2'=>$profile];
checkCycle(edit_user($uid)===$uid,'WordPress profile changes password');
$_POST = [];
wp_set_current_user(0);
loginWeb($changed,0);
loginTerminal($changed,false);
loginWeb($profile,$uid);
loginTerminal($profile,true);
checkCycle(Accounts::native($uid)===$id && Accounts::account($id)->shared && count_users()['total_users']===2,
    'One Subscriber and original mailbox remain after both changes');

$other = terminal();
$other->receive("NEW\rOther Caller\rotheruser\r\r80012\rAurora\r\r\r$first\r$first\r");
$otherId = (int)Callers::byLogin('otheruser')->id;
checkCycle($otherId>0 && $otherId!==$id && Callers::submitMail($otherId,'Private','Other message',(int)$admins[0])==='Local personal mail saved.',
    'Independent caller has separate mail');
$otherKey = 'il'.$wpdb->insert_id;
$box = new CM_FIDO_Mailbox($uid);
checkCycle($box->open($key)['body']==='Welcome','Shared web account retains original private reply');
$denied = false;
try {
    $box->open($otherKey);
} catch (RuntimeException $e) {
    $denied = $e->getMessage()==='Message unavailable.';
}
checkCycle($denied,'Shared account cannot open another mailbox message');
