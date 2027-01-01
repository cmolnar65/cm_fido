<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

trait CM_FIDO_Account_Security
{
    private static function pendingRecovery(object $a,string $op): bool
    {
        if ($a->wp_id || !$a->packet_id || !in_array($op,['codes','reset','change'],true)) return false;
        $r=CM_FIDO_BPQ_Import::identity_by_id((int)$a->packet_id);
        return $r && !$r->wordpress_user_id && $r->caller_login && $r->caller_state==='pending'
            && CM_FIDO_Terminal_Callers::active($r) && !self::protectedUser(0,$r);
    }

    private static function live(object $a): bool
    {
        if (!in_array($a->status,['active','reserved','indexed','linked','protected'],true)) return false;
        $uid=(int)$a->wp_id;
        $p=(int)$a->packet_id;
        $r=$p?CM_FIDO_BPQ_Import::identity_by_id($p):null;
        if ($uid && (!user_can($uid,'read') || !empty(self::profile($uid)->excluded))) return false;
        if (!$p) return $uid && CM_FIDO_Packet_Users::terminal_profile($uid)!==null
            && !self::station(null,self::profile($uid)) && !CM_FIDO_Terminal_Callers::forWordPress($uid);
        if (!$r || !CM_FIDO_Terminal_Callers::verified(0,$p) || self::station($r,self::profile($uid))) return false;
        return $a->managed ? self::owned($a) && !$r->wordpress_user_id && !self::protectedUser($uid,$r)
            : (int)$r->wordpress_user_id===$uid;
    }

    /** Managed users keep their original packet mailbox and do not acquire radio privileges. */
    public static function native(int $uid): int
    {
        if (!$uid || !get_user_meta($uid,'_cm_fido_owner',true)) return 0;
        $a=self::account(0,$uid);
        return $a && $a->managed && $a->status==='active' && self::live($a)?(int)$a->packet_id:0;
    }

    public static function guardSession($uid)
    {
        if (!$uid || !get_user_meta((int)$uid, '_cm_fido_owner', true)) {
            return $uid;
        }
        if (!empty($GLOBALS['current_user'])) {
            return self::native((int)$uid) ? $uid : 0;
        }

        // Capability filters can ask for the current user while WordPress is still
        // resolving the cookie. Keep that lookup anonymous until all checks pass.
        // wp_set_current_user() would fire login-related hooks prematurely.
        $hadUser = array_key_exists('current_user', $GLOBALS);
        $previous = $GLOBALS['current_user'] ?? null;
        try {
            $GLOBALS['current_user'] = new WP_User(0);
            return self::native((int)$uid) ? $uid : 0;
        } finally {
            if ($hadUser) {
                $GLOBALS['current_user'] = $previous;
            } else {
                unset($GLOBALS['current_user']);
            }
        }
    }

    public static function guardReset($allow,$uid)
    {
        return $allow && !self::guardSession($uid)?false:$allow;
    }

    public static function guardWeb($user)
    {
        if ($user instanceof WP_User && !self::guardSession($user->ID)) return new WP_Error('bbs_unavailable','Account unavailable.');
        return $user;
    }

    public static function choices(object $a): array
    {
        if (!self::live($a)) return [];
        $uid=(int)$a->wp_id;
        $r=$a->packet_id?CM_FIDO_BPQ_Import::identity_by_id((int)$a->packet_id):null;
        $menu=['change'=>$a->shared?'Change shared password':'Change terminal password'];
        if (self::protectedUser($uid,$r)) return $menu;
        $menu+=['verify'=>'Send email verification code','email'=>'Confirm recovery address with code',
            'codes'=>'Replace emergency recovery codes'];
        if ($a->managed && $a->status==='reserved') $menu['activate']='Activate WordPress web login (keep terminal password)';
        if ($uid && !$a->shared && !self::separate($uid,$r)) {
            $menu['share']='Choose one password for both logins';
        }
        return $menu;
    }

    public static function separate(int $uid,?object $r): bool
    {
        return self::protectedUser($uid,$r) || CM_FIDO_Mail_Policy::allows('separate_password',$uid,'',0,null,(int)($r->id??0));
    }

    public static function useWeb(int $uid,?object $row): bool
    {
        if (!$uid || self::separate($uid,$row)) return false;
        if ($row && self::shared($row)) {
            $a=self::account((int)$row->id);
            return $a && (int)$a->wp_id===$uid && self::live($a);
        }
        return !$row || (!$row->caller_password_hash && !$row->bpq_password_cipher);
    }

    public static function shared(?object $row): bool
    {
        if (!$row || empty($row->id)) return false;
        $a=self::account((int)$row->id);
        return $a && (bool)$a->shared;
    }

    public static function webProof(int $uid,string $password): bool
    {
        if (!$uid || $password==='') return false;
        clean_user_cache($uid);
        $u=get_userdata($uid);
        if (!$u) return false;
        $result=wp_authenticate($u->user_login,$password);
        return $result instanceof WP_User && (int)$result->ID===$uid;
    }

    private static function terminalProof(object $a,?object $r,string $password): bool
    {
        $uid=(int)$a->wp_id;
        if ($password==='') return false;
        if ($a->shared) return !self::separate($uid,$r) && self::webProof($uid,$password);
        if ($r && $r->caller_password_hash && strlen($password)<=72 && password_verify($password,$r->caller_password_hash)) return true;
        if ($r && $r->bpq_password_cipher && CM_FIDO_BPQ_Import::verify_identity_password($r,$password)) return true;
        $hash=$uid?(string)get_user_meta($uid,'_cm_fido_terminal_secret',true):'';
        if ($hash!=='') return strlen($password)<=72 && password_verify($password,$hash);
        return self::useWeb($uid,$r) && self::webProof($uid,$password);
    }

    private static function invalidate(int $id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Credential transactions and single-use recovery tokens require the live database.
        if ($wpdb->delete(self::table('_codes'),['account_id'=>$id])===false) throw new RuntimeException();
    }

    private static function digest(object $a,string $purpose,string $code): string
    {
        $r=$a->packet_id?CM_FIDO_BPQ_Import::identity_by_id((int)$a->packet_id):null;
        $uid=(int)$a->wp_id;
        $boundUser=$purpose==='backup' && $a->managed && !$a->shared?0:$uid;
        $state=[$a->id,$a->packet_id,$boundUser,$purpose,$code,$a->verified_email,$a->shared,
            $r->caller_password_hash??'', $r->bpq_password_cipher??'',
            $uid?get_user_meta($uid,'_cm_fido_terminal_secret',true):'',
            $uid && $a->shared ? get_userdata($uid)->user_pass : ''];
        return hash_hmac('sha256',serialize($state),wp_salt('secure_auth'));
    }

    private static function issue(object $a,string $purpose,int $seconds): string
    {
        global $wpdb;
        $code=strtoupper(bin2hex(random_bytes(10)));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
        if (!$wpdb->insert(self::table('_codes'),['account_id'=>$a->id,'purpose'=>$purpose,
            'digest'=>self::digest($a,$purpose,$code),'expires'=>time()+$seconds])) throw new RuntimeException();
        return $code;
    }

    private static function consume(object $a,string $purpose,string $code): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Credential transactions and single-use recovery tokens require the live database.
        return 1===$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE account_id=%d AND purpose=%s AND digest=%s AND expires>=%d',
            self::table('_codes'),$a->id,$purpose,self::digest($a,$purpose,strtoupper(trim($code))),time()));
    }

    private static function limited(string $key,int $max): bool
    {
        $name='cm_fido_security_'.hash('sha256',$key);
        if (!wp_using_ext_object_cache()) {
            wp_cache_delete('_transient_'.$name,'options');
            wp_cache_delete('_transient_timeout_'.$name,'options');
        }
        $tries=(int)get_transient($name);
        if ($tries>=$max) return true;
        set_transient($name,$tries+1,10*MINUTE_IN_SECONDS);
        return false;
    }

    private static function resolve(string $login): ?object
    {
        $r=CM_FIDO_Terminal_Callers::byLogin($login);
        $call=CM_FIDO_BPQ_Import::find_identity($login);
        if ($r && $call && $r->id!==$call->id) return null;
        $u=get_user_by('login',$login);
        $a=self::account((int)($r->id??$call->id??0),(int)($u->ID??0));
        return $a && (!$u || (int)$a->wp_id===(int)$u->ID)?$a:null;
    }

    public static function temporary(int $packet,int $user): string
    {
        global $wpdb;
        return self::locked(static function() use ($packet,$user,$wpdb) {
            $a=self::account($packet,$user);
            if (!current_user_can('manage_options') || !$a || !self::live($a)
                || self::protectedUser((int)$a->wp_id,CM_FIDO_BPQ_Import::identity_by_id($packet))) return 'Unavailable';
            self::audit('account:'.$a->id,'temporary code');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Credential transactions and single-use recovery tokens require the live database.
            $wpdb->delete(self::table('_codes'),['account_id'=>$a->id,'purpose'=>'sysop']);
            return 'One-time code valid for 15 minutes — '.self::issue($a,'sysop',900);
        });
    }

    private static function mailCode(object $a,string $email,string $purpose,?callable $deliver): bool
    {
        global $wpdb;
        if (!is_email($email) || self::limited('mail:'.$a->id,3) || self::limited('address:'.strtolower($email),3)) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Credential transactions and single-use recovery tokens require the live database.
        $wpdb->delete(self::table('_codes'),['account_id'=>$a->id,'purpose'=>$purpose]);
        $code=self::issue($a,$purpose,600);
        return $deliver ? $deliver($email,$code) : self::deliverCode($email,$code);
    }

    /** Used only inside the one-shot terminal code sender, after site mail plugins. */
    public static function terminalMailer(object $mailer): void
    {
        if (!in_array($mailer->Mailer, ['mail','sendmail','qmail'], true)) return;
        // NoNewPrivileges prevents setgid postdrop. Keep this unauthenticated hop on loopback.
        $mailer->isSMTP();
        $mailer->Host = '127.0.0.1';
        $mailer->Port = 25;
        $mailer->SMTPAuth = false;
        $mailer->SMTPSecure = '';
        $mailer->SMTPAutoTLS = false;
        $mailer->SMTPDebug = 0;
        $mailer->Timeout = 5;
        $mailer->getSMTPInstance()->Timelimit = 8;
    }

    public static function deliverCode(string $email,string $code): bool
    {
        return wp_mail($email,'Anything Goes BBS verification',"Enter $code in your BBS session within 10 minutes. Do not share this code.");
    }

    public static function security(int $packet,int $user,string $endpoint,string $op,array $v,?callable $deliver=null): string
    {
        global $wpdb;
        $failure='Unable to complete request. Check your credentials or contact the sysop.';
        $sent='If eligible, a code was sent. Use RESET within 10 minutes.';
        try {
            return self::locked(static function() use ($wpdb,$packet,$user,$endpoint,$op,$v,$failure,$sent,$deliver) {
                $forgot=in_array($op,['send','reset'],true);
                $deny=$op==='send'?$sent:$failure;
                if (self::limited('endpoint:'.($endpoint?:$user.'-'.$packet),24)) return $deny;
                $a=$forgot?self::resolve($v['login']):self::account($packet,$user);
                if (!$a || (!$forgot && $user && $user!==(int)$a->wp_id)) return $deny;
                $uid=(int)$a->wp_id;
                $id=(int)$a->id;
                $r=$a->packet_id?CM_FIDO_BPQ_Import::identity_by_id((int)$a->packet_id):null;
                if ($uid) clean_user_cache($uid);
                if (!self::live($a) && !self::pendingRecovery($a,$op)) return $deny;
                $protected=self::protectedUser($uid,$r);
                $subject='account:'.$id;
                self::audit($subject,$op.' request');
                if ($forgot && $protected) return $deny;
                if ($op==='send') {
                    if ($a->verified_email && (!$uid || $a->status==='reserved' || get_userdata($uid)->user_email===$a->verified_email)) {
                        self::mailCode($a,$a->verified_email,'email',$deliver);
                    }
                    return $sent;
                }
                if (self::limited('attempt:'.$id,10)) return $failure;
                if (!$forgot && !self::terminalProof($a,$r,$v['current'])) return $failure;
                if ($op==='codes' && !$protected) {
                    self::invalidate($id);
                    $codes=[];
                    for ($i=0;$i<5;$i++) $codes[]=self::issue($a,'backup',365*DAY_IN_SECONDS);
                    self::audit($subject,'backup codes issued');
                    return "Save privately. Single use, valid one year. Previous codes cancelled.\n".implode("\n",$codes);
                }
                if (in_array($op,['verify','email'],true) && !$protected) {
                    $email=$v['address'];
                    if (!is_email($email) || strlen($email)>100 || (email_exists($email) && (int)email_exists($email)!==$uid)) return $failure;
                    if ($uid && !$a->managed && strcasecmp(get_userdata($uid)->user_email,$email)!==0) return 'Use your existing WordPress email address.';
                    if ($a->managed && $a->status==='reserved' && $r->caller_email && strcasecmp($email,$r->caller_email)!==0) return 'Use your application email or contact the sysop.';
                    if ($a->managed && $a->status==='active' && !$a->shared && strcasecmp(get_userdata($uid)->user_email,$email)!==0
                        && !self::webProof($uid,$v['web']??'')) return 'WordPress verification required.';
                    $purpose='v'.substr(hash('sha256',$email),0,22);
                    if ($op==='verify') return self::mailCode($a,$email,$purpose,$deliver)?'Code sent. Use ACCOUNT EMAIL to confirm.':$failure;
                    if (!self::consume($a,$purpose,$v['code'])) return $failure;
                    if ($a->managed && $a->status==='active' && is_wp_error(wp_update_user(['ID'=>$uid,'user_email'=>$email]))) return $failure;
                    self::invalidate($id);
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                    if ($wpdb->update(self::table(),['verified_email'=>$email],['id'=>$id])===false) return $failure;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                    if ($r && $r->caller_login) $wpdb->update(CM_FIDO_BPQ_Import::users_table(),['caller_email'=>$email],['id'=>$r->id]);
                    self::audit($subject,'recovery email verified');
                    return 'Recovery email verified.';
                }
                if (!in_array($op,['change','reset','share','activate'],true)) return $failure;
                $new=$v['new'];
                $error = CM_FIDO_Terminal_Callers::passwordError($new, $v['confirm']);
                if ($error !== '') return $error;
                $share=$op==='share' || ($a->shared && $op!=='activate');
                if ($share && (!$uid || self::separate($uid,$r))) return $failure;
                $activate=$a->managed && $a->status==='reserved' && in_array($op,['activate','share'],true);
                if ($op==='activate' && !$activate) return $failure;
                if ($op==='activate' && hash_equals($new,$v['current'])) return 'Choose a WordPress web password different from your terminal password.';
                if ($share && $op==='reset' && true!==apply_filters('allow_password_reset',true,$uid)) return $failure;
                if ($activate && (!$a->verified_email || email_exists($a->verified_email))) return 'Verify an unused address with ACCOUNT VERIFY first.';
                if ($op==='share' && !$activate && !self::webProof($uid,$v['web'])) return $failure;
                // A failed compare-and-swap must not retire just one of the two credentials.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                if ($wpdb->query('START TRANSACTION')===false) return $failure;
                $committed=false;
                try {
                    if ($op==='reset' && !self::consume($a,'email',$v['code']) && !self::consume($a,'backup',$v['code'])
                        && !self::consume($a,'sysop',$v['code'])) return $failure;
                    self::invalidate($id);
                    if ($share || $activate) {
                        if ($activate && is_wp_error(wp_update_user(['ID'=>$uid,'user_email'=>$a->verified_email]))) return $failure;
                        wp_set_password($new,$uid);
                        clean_user_cache($uid);
                        if (!wp_check_password($new,get_userdata($uid)->user_pass,$uid)) return $failure;
                        if ($share) {
                            if (get_user_meta($uid,'_cm_fido_terminal_secret',true)!==''
                                && !delete_user_meta($uid,'_cm_fido_terminal_secret')) return $failure;
                            // Retire independent secrets only after a successful, explicit transition.
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                            if ($r && !$a->shared && $wpdb->update(CM_FIDO_BPQ_Import::users_table(),
                                ['caller_password_hash'=>'!shared','bpq_password_cipher'=>null],
                                ['id'=>$r->id,'wordpress_user_id'=>$r->wordpress_user_id,'caller_password_hash'=>$r->caller_password_hash,
                                    'bpq_password_cipher'=>$r->bpq_password_cipher])!==1) return $failure;
                        }
                        if ($activate && !update_user_meta($uid,'_cm_fido_activated',1)) return $failure;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                        if ($wpdb->update(self::table(),['shared'=>(int)$share,'status'=>$activate?'active':$a->status],['id'=>$id])===false) return $failure;
                    } else {
                        if ($uid && wp_check_password($new,get_userdata($uid)->user_pass,$uid)) return 'Choose a password different from WordPress.';
                        if ($r && ($r->caller_login || !$r->caller_state)) {
                            if (!CM_FIDO_BPQ_Import::replaceTerminalPassword($r,$new)) return $failure;
                            // A second, older mailbox credential must not survive a terminal reset.
                            if ($uid && get_user_meta($uid,'_cm_fido_terminal_secret',true)!==''
                                && !delete_user_meta($uid,'_cm_fido_terminal_secret')) return $failure;
                        } elseif (!$uid || !update_user_meta($uid,'_cm_fido_terminal_secret',password_hash($new,PASSWORD_DEFAULT))) return $failure;
                    }
                    self::audit($subject,$op.' complete');
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                    $committed=$wpdb->query('COMMIT')!==false;
                    if (!$committed) return $failure;
                } finally {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Credential transactions and single-use recovery tokens require the live database.
                    if (!$committed) $wpdb->query('ROLLBACK');
                    if ($uid) clean_user_cache($uid);
                }
                return $share?'Shared password saved.':($activate?'WordPress web login activated. Terminal password unchanged.':'Terminal password changed.');
            });
        } catch (Throwable $e) { return $failure; }
    }
}
