<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

require_once __DIR__.'/trait-cm-fido-account-security.php';
require_once __DIR__.'/trait-cm-fido-account-admin.php';

/** Identity directory. Mail, claims and access flags retain their original numeric owners. */
final class CM_FIDO_Accounts
{
    use CM_FIDO_Account_Security, CM_FIDO_Account_Admin;

    private const EXISTING_WEB = 'cm_fido_existing_web_max_id';
    private const VERSION = '2';
    private const SCHEMA = 'cm_fido_accounts_schema';
    private const JOB = 'cm_fido_accounts_job';

    public static function init(): void
    {
        add_action('init',[self::class,'install'],2);
        add_action('admin_post_cm_fido_accounts',[self::class,'handle']);
        add_filter('authenticate',[self::class,'guardWeb'],PHP_INT_MAX,3);
        add_filter('allow_password_reset',[self::class,'guardReset'],99,2);
        add_filter('determine_current_user',[self::class,'guardSession'],99);
    }

    private static function table(string $suffix=''): string
    {
        global $wpdb;
        return $wpdb->prefix.'cm_fido_accounts'.$suffix;
    }

    public static function install(): void
    {
        global $wpdb;
        // Freeze the existing-user boundary once, independently of account migration and analysis.
        if (get_option(self::EXISTING_WEB,false)===false) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
            $last=$wpdb->get_var($wpdb->prepare('SELECT COALESCE(MAX(ID),0) FROM %i',$wpdb->users));
            if ($last!==null && !$wpdb->last_error) add_option(self::EXISTING_WEB,(int)$last,'',false);
        }
        if (get_option(self::SCHEMA)===self::VERSION) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $charset=$wpdb->get_charset_collate();
        $tables=[
            ''=>"id bigint unsigned NOT NULL AUTO_INCREMENT,
                packet_id bigint unsigned NULL,
                wp_id bigint unsigned NULL,
                run_token varchar(32) NOT NULL DEFAULT '',
                managed tinyint NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL DEFAULT 'indexed',
                shared tinyint NOT NULL DEFAULT 0,
                verified_email varchar(254) NOT NULL DEFAULT '',
                updated datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY packet_id (packet_id),
                UNIQUE KEY wp_id (wp_id)",
            '_archive'=>"packet_id bigint unsigned NOT NULL,
                snapshot longtext NOT NULL,
                created datetime NOT NULL,
                PRIMARY KEY  (packet_id)",
            '_events'=>"id bigint unsigned NOT NULL AUTO_INCREMENT,
                actor bigint unsigned NOT NULL,
                subject varchar(64) NOT NULL,
                event varchar(64) NOT NULL,
                created datetime NOT NULL,
                PRIMARY KEY  (id)",
            '_codes'=>"id bigint unsigned NOT NULL AUTO_INCREMENT,
                account_id bigint unsigned NOT NULL,
                purpose varchar(24) NOT NULL,
                digest char(64) NOT NULL,
                expires bigint NOT NULL,
                PRIMARY KEY  (id),
                KEY account_id (account_id)"
        ];
        foreach ($tables as $suffix=>$columns) {
            if (!CM_FIDO_Schema::apply('CREATE TABLE '.self::table($suffix)." (\n$columns\n) $charset;")) return;
        }
        update_option(self::SCHEMA,self::VERSION);
    }

    private static function audit(string $subject,string $event): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Account ownership and migration must reflect committed rows across workers.
        if (!$wpdb->insert(self::table('_events'),['actor'=>get_current_user_id(),'subject'=>$subject,
            'event'=>$event,'created'=>gmdate('Y-m-d H:i:s')])) throw new RuntimeException('Audit unavailable');
    }

    // Serialize provisioning, rollback, token consumption and password transitions across workers.
    private static function locked(callable $operation,string $scope='account'): mixed
    {
        global $wpdb;
        $key='bbs_accounts_'.md5(DB_NAME.self::table().$scope);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$key))!==1) throw new RuntimeException('Busy');
        try { return $operation(); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key)); }
    }

    public static function account(int $packet,int $user=0): ?object
    {
        global $wpdb;
        if ((!$packet && !$user) || get_option(self::SCHEMA)!==self::VERSION) return null;
        $field=$packet?'packet_id':'wp_id';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE %i=%d",self::table(),$field,$packet?:$user));
    }

    private static function profile(int $user): ?object
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
        return $user?$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id=%d',$wpdb->prefix.'cm_fido_packet_users',$user)):null;
    }

    private static function station(?object $row,?object $profile): bool
    {
        return !empty($profile->bbs_user) || ((int)($row->source_flags??0)&16)!==0;
    }

    /** Only for WordPress users without an existing BBS card. A profile under review stays restricted. */
    public static function inheritsWebApproval(int $uid): bool
    {
        global $wpdb;
        if ($uid<1 || $uid>(int)get_option(self::EXISTING_WEB,0) || !user_can($uid,'read')
            || get_user_meta($uid,'_cm_fido_owner',true)) return false;
        $user=get_userdata($uid);
        if (!$user || !empty($user->user_status) || !empty($user->spam) || !empty($user->deleted)) return false;
        if (self::profile($uid) || $wpdb->last_error) return false;
        $account=self::account(0,$uid);
        if ($wpdb->last_error || ($account && ($account->packet_id || $account->managed || $account->status!=='indexed'))) return false;
        return !CM_FIDO_Terminal_Callers::byLogin($user->user_login) && !$wpdb->last_error
            && !CM_FIDO_BPQ_Import::find_identity($user->user_login) && !$wpdb->last_error;
    }

    /** Read-only eligibility for ordinary BBS access. Packet privileges still require terminal_profile(). */
    public static function webAccess(int $uid): string
    {
        if (!$uid || !user_can($uid,'read') || get_user_meta($uid,'_cm_fido_owner',true)) return 'blocked';
        $profile=self::profile($uid);
        if (!empty($profile->excluded) || ($profile->approval_status??'')==='rejected') return 'blocked';
        $row=CM_FIDO_Terminal_Callers::forWordPress($uid);
        if ($row && $row->caller_state!=='') {
            return CM_FIDO_Terminal_Callers::active($row)?$row->caller_state:'blocked';
        }
        if (CM_FIDO_Packet_Users::terminal_profile($uid)) return 'approved';
        // Never substitute a pending mailbox for a disabled card, station or broken packet mapping.
        if ($row || !empty($profile->bbs_user) || !empty($profile->callsign)
            || ($profile->approval_status??'')==='approved') return 'blocked';
        return 'new';
    }

    private static function protectedUser(int $user,?object $row): bool
    {
        $profile=self::profile($user);
        return self::station($row,$profile) || !empty($profile->sysop_user) || ((int)($row->source_flags??0)&8)
            || ($user && (user_can($user,'manage_options') || user_can($user,'edit_users')
                || array_intersect(['administrator','sysop'],(array)(get_userdata($user)->roles??[]))));
    }

    private static function archive(object $row): void
    {
        global $wpdb;
        $table=self::table('_archive');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
        if ($wpdb->get_var($wpdb->prepare('SELECT packet_id FROM %i WHERE packet_id=%d',$table,$row->id))) return;
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key=hash_hmac('sha256','bbs archive v1',wp_salt('auth'),true);
        $snapshot=base64_encode($nonce.sodium_crypto_secretbox(serialize((array)$row),$nonce,$key));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Account ownership and migration must reflect committed rows across workers.
        if (!$wpdb->insert($table,['packet_id'=>$row->id,'snapshot'=>$snapshot,'created'=>gmdate('Y-m-d H:i:s')])) {
            throw new RuntimeException('Archive unavailable');
        }
    }

    private static function login(object $row): string
    {
        return (string)($row->caller_login ?: $row->callsign);
    }

    private static function classify(object $row,?object $account): string
    {
        global $wpdb;
        $uid=(int)$row->wordpress_user_id;
        $profile=self::profile($uid);
        if (self::station($row,$profile)) return 'station';
        if (!CM_FIDO_Terminal_Callers::verified(0,(int)$row->id) || !empty($profile->excluded)) return 'restricted';
        if ($uid) {
            if ($account && $account->managed) return 'conflict';
            if (!get_userdata($uid) || ($account && (int)$account->wp_id && (int)$account->wp_id!==$uid)) return 'conflict';
            return 'linked';
        }
        if ($account && $account->managed) {
            if (!self::owned($account)) return 'conflict';
            return get_user_meta((int)$account->wp_id,'_cm_fido_activated',true)?'active':'reserved';
        }
        if ($account && $account->wp_id) return 'conflict';
        if (self::protectedUser(0,$row)) return 'protected';
        $login=self::login($row);
        if ($account && in_array($account->status,['create','resume'],true) && ($previous=get_user_by('login',$login))
            && (int)get_user_meta($previous->ID,'_cm_fido_owner',true)===(int)$row->id) return 'resume';
        if (is_multisite() || !$login || strlen($login)>60 || sanitize_user($login,true)!==$login || username_exists($login)
            || ($row->caller_email && email_exists($row->caller_email))
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
            || $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id<>%d AND (caller_login=%s OR callsign_key=%s OR (caller_email<>\'\' AND caller_email=%s))',
                CM_FIDO_BPQ_Import::users_table(),$row->id,$login,$login,$row->caller_email))
            || ($row->callsign && $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE callsign_key=%s',
                $wpdb->prefix.'cm_fido_packet_callsigns',$row->callsign)))) return 'conflict';
        return 'create';
    }

    private static function owned(object $a): bool
    {
        return $a->wp_id && (int)get_user_meta((int)$a->wp_id,'_cm_fido_owner',true)===(int)$a->packet_id;
    }

    public static function migrate(int $packet,int $user=0,string $run=''): string
    {
        global $wpdb;
        return self::locked(static function() use ($wpdb,$packet,$user,$run) {
            $row=$packet?CM_FIDO_BPQ_Import::identity_by_id($packet):null;
            if ($packet && !$row) return 'missing';
            if (!$row && (!$user || !get_userdata($user))) return 'missing';
            if ($row) {
                self::archive($row);
                $user=(int)$row->wordpress_user_id;
            }
            $a=self::account($packet,$user);
            if (!$row && $a && $a->packet_id) return 'indexed';
            $status=$row?self::classify($row,$a):'indexed';
            $subject=$packet?'packet:'.$packet:'wp:'.$user;
            self::audit($subject,'review '.$status);
            if ($status==='conflict' && $a && $a->managed) return 'conflict';
            if ($user && ($other=self::account(0,$user)) && (!$a || $a->id!==$other->id)) {
                if ($other->packet_id || $other->managed || $other->shared) return 'conflict';
                if (!$a) $a=$other;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
                elseif (!$wpdb->delete(self::table(),['id'=>$other->id,'packet_id'=>null])) throw new RuntimeException();
            }
            if ($a && $a->managed && $a->status==='rolled_back' && $status==='active') return 'conflict';
            $data=['packet_id'=>$packet?:null,'wp_id'=>$user?:($a->wp_id??null),'status'=>$status,'updated'=>gmdate('Y-m-d H:i:s')];
            if (!$a || $status==='create') $data['run_token']=$run;
            if ($status==='conflict' && $a) unset($data['wp_id']);
            if (!$a) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Account ownership and migration must reflect committed rows across workers.
                if (!$wpdb->insert(self::table(),$data)) throw new RuntimeException();
                $a=self::account($packet,$user);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
            } elseif ($wpdb->update(self::table(),$data,['id'=>$a->id])===false) throw new RuntimeException();
            if ($status==='resume') {
                $uid=(int)username_exists(self::login($row));
                if (!$uid || (int)get_user_meta($uid,'_cm_fido_owner',true)!==$packet
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
                    || !$wpdb->update(self::table(),['wp_id'=>$uid,'managed'=>1,'status'=>'reserved'],['id'=>$a->id])) throw new RuntimeException();
                $status='reserved';
            }
            if ($status==='create') {
                // Reserve a login only. Never install an unverified address or reuse the caller's password.
                $uid=wp_insert_user(['user_login'=>self::login($row),'display_name'=>$row->full_name?:self::login($row),
                    'user_pass'=>wp_generate_password(48,true,true),'user_email'=>'','role'=>'subscriber',
                    'meta_input'=>['_cm_fido_owner'=>$packet]]);
                if (is_wp_error($uid)) $status='conflict';
                else {
                    $data['wp_id']=$uid;
                    $data['managed']=1;
                    $status='reserved';
                }
                $data['status']=$status;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
                if ($wpdb->update(self::table(),$data,['id'=>$a->id])===false) throw new RuntimeException();
            }
            self::audit($subject,$status);
            return $status;
        });
    }

    public static function rollback(int $packet,int $user=0,string $run=''): string
    {
        global $wpdb;
        return self::locked(static function() use ($wpdb,$packet,$user,$run) {
            $a=self::account($packet,$user);
            if ($run!=='' && (!$a || $a->run_token!==$run)) return 'unchanged';
            if (!$a || $a->shared || $a->status==='active' || ($a->managed && get_user_meta((int)$a->wp_id,'_cm_fido_activated',true)) || $a->verified_email) return 'Manual review required';
            self::audit('account:'.$a->id,'rollback');
            self::invalidate((int)$a->id);
            // A reservation may already own third-party data. Quarantine it, never delete a WP user.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
            $ok=$a->managed ? $wpdb->update(self::table(),['status'=>'rolled_back'],['id'=>$a->id])
                : $wpdb->delete(self::table(),['id'=>$a->id]);
            if ($ok===false) throw new RuntimeException();
            return 'Rolled back';
        });
    }

    public static function managed(int $packet): bool
    {
        return (bool)(self::account($packet)->managed??false);
    }

    public static function registered(int $packet): void
    {
        if (!$packet || is_multisite() || get_option(self::SCHEMA)!==self::VERSION) return;
        // Pending cards can generate recovery codes, but cannot reserve a WordPress login.
        try { self::migrate($packet); }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational failure only. Keep diagnostics off the protocol stream and omit secrets.
        catch (Throwable $e) { error_log('BBS registration needs reprocessing for packet ID '.$packet); }
    }

    public static function approved(int $packet): void
    {
        if (is_multisite()) return;
        if (get_option('cm_fido_accounts_provision')!=='yes') {
            global $wpdb;
            $a=self::account($packet);
            if ($a && !$a->wp_id && $a->status==='restricted') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Account ownership and migration must reflect committed rows across workers.
                $wpdb->update(self::table(),['status'=>'indexed'],['id'=>$a->id]);
            }
            return;
        }
        try { self::migrate($packet); }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational failure only. Keep diagnostics off the protocol stream and omit secrets.
        catch (Throwable $e) { error_log('BBS account needs reprocessing for packet ID '.$packet); }
    }
}
