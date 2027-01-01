<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

trait CM_FIDO_Account_Admin
{
    /** Stable high-water marks exclude newly created reservations from this pass. */
    public static function batch(string $action): array
    {
        return self::locked(static fn()=>self::advance($action),'batch');
    }

    private static function advance(string $action): array
    {
        global $wpdb;
        $cards=CM_FIDO_BPQ_Import::users_table();
        $job=get_option(self::JOB,[]);
        if ($action!=='next') {
            if (!in_array($action,['analyze','run','undo'],true) || ($action==='run' && (($job['op']??'')!=='analyze' || empty($job['done'])))) throw new RuntimeException();
            if ($action==='undo' && (($job['op']??'')!=='run' || empty($job['token']))) throw new RuntimeException();
            $token=$action==='undo'?$job['token']:bin2hex(random_bytes(16));
            $job=['token'=>$token,'op'=>$action,'source'=>'packet','cursor'=>0,'counts'=>[],'conflicts'=>[],'done'=>false,
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live migration progress and directory data for this operator.
                'packet'=>(int)$wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i',$cards)),
                'web'=>(int)$wpdb->get_var($wpdb->prepare('SELECT MAX(ID) FROM %i',$wpdb->users))];
            if ($action==='analyze') $job['preview']=[];
            if ($action==='analyze') $job['web_policy']=1;
            self::audit('job:'.$token,$action);
            update_option(self::JOB,$job,false);
        }
        if (!$job || $job['done']) return $job;
        $packet=$job['source']==='packet';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live migration progress and directory data for this operator.
        $ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE id>%d AND id<=%d ORDER BY id LIMIT 20',
            $packet?$cards:$wpdb->users,$job['cursor'],$job[$job['source']]));
        if ($wpdb->last_error) throw new RuntimeException();
        foreach ($ids as $key) {
            $id=(int)$key;
            if (!$packet && (CM_FIDO_Terminal_Callers::forWordPress($id) || get_user_meta($id,'_cm_fido_owner',true))) {
                $job['cursor']=$id;
                continue;
            }
            $p=$packet?$id:0;
            $u=$packet?0:$id;
            if ($job['op']==='analyze') {
                $row=$p?CM_FIDO_BPQ_Import::identity_by_id($p):null;
                $account=$p?self::account($p):null;
                $status=$p?self::classify($row,$account):'web';
                // Older jobs have counts only. Never mix a partial preview with their totals.
                if (isset($job['preview'])) {
                    $uid=$p?(int)($row->wordpress_user_id?:($account->wp_id??0)):$u;
                    $user=$uid?get_userdata($uid):null;
                    $profile=$uid?self::profile($uid):null;
                    $flags=[];
                    if ((int)($row->source_flags??0)&16) $flags[]='Packet BBS flag';
                    if (!empty($profile->bbs_user)) $flags[]='WordPress BBS flag';
                    if (!empty($profile->excluded)) $flags[]='Excluded';
                    if ($uid && $user && (!$p || ($row->caller_state && !$row->caller_login))) {
                        $flags[]=match (self::webAccess($uid)) {
                            'new'=>self::inheritsWebApproval($uid)?'Normal BBS access · automatic profile':'Needs BBS profile · pending on first sign-in',
                            'approved'=>'Existing terminal access',
                            'pending'=>'Pending approval',
                            default=>'Blocked · review access',
                        };
                        if (self::separate($uid,null) || get_user_meta($uid,'_cm_fido_terminal_secret',true)) {
                            $flags[]='Separate terminal password';
                        }
                        if (CM_FIDO_Terminal_Callers::byLogin($user->user_login) || CM_FIDO_BPQ_Import::find_identity($user->user_login)) {
                            $flags[]='Login collision · review before use';
                        }
                    }
                    if ($status==='conflict' && is_email($row->caller_login??'')
                        && (strlen($row->caller_login)>60 || sanitize_user($row->caller_login,true)!==$row->caller_login)) {
                        $flags[]='Email works for terminal login. WordPress requires a different username.';
                    }
                    // Allowlist display fields only. Never serialize a card or WP_User here.
                    $job['preview'][$status][]=[$p?:'—', ($row->callsign??'')?:($profile->callsign??''),
                        ($row?self::login($row):'')?:($user->user_login??''), $row->full_name??$user->display_name??'',
                        $uid?'#'.$uid.' '.($user->user_login??'(missing)'):'',
                        $status==='create'?self::login($row):'', implode(', ',$flags)];
                }
            } elseif ($job['op']==='undo') {
                $status=self::rollback($p,$u,$job['token']);
            } else $status=self::migrate($p,$u,$job['token']);
            if ($status==='conflict') $job['conflicts'][]=$id;
            $job['counts'][$status]=1+($job['counts'][$status]??0);
            $job['cursor']=$id;
            update_option(self::JOB,$job,false);
        }
        if (count($ids)<20) {
            if ($packet) { $job['source']='web'; $job['cursor']=0; }
            else { $job['done']=true; self::audit('job:'.$job['token'],$job['op'].' finished'); }
        }
        update_option(self::JOB,$job,false);
        return $job;
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_options') || get_option(self::SCHEMA)!==self::VERSION || is_multisite()) wp_die('Unavailable');
        check_admin_referer('cm_fido_accounts');
        $op=sanitize_key(wp_unslash($_POST['operation']??''));
        $p=absint($_POST['packet']??0);
        $u=absint($_POST['user']??0);
        try {
            if ($op==='temporary') {
                nocache_headers();
                wp_die(esc_html(self::temporary($p,$u)),'Recovery',['response'=>200,'back_link'=>true]);
            }
            if ($op==='services') {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Services validates each value against its fixed permission choices.
                CM_FIDO_Services::save($u,$p,(array)wp_unslash($_POST['services']??[]));
                self::audit($p?'packet:'.$p:'wp:'.$u,'service permissions saved');
            } elseif ($op==='provision') {
                update_option('cm_fido_accounts_provision',isset($_POST['enabled'])?'yes':'no');
                self::audit('settings',isset($_POST['enabled'])?'provision on':'provision off');
            } elseif ($op==='one') self::migrate($p,$u);
            elseif ($op==='rollback') self::rollback($p,$u);
            else self::batch($op);
        } catch (Throwable $e) {
            wp_die('Operation stopped. Check the account history and resume from the last saved record.','',['response'=>409,'back_link'=>true]);
        }
        wp_safe_redirect(add_query_arg(['view'=>$p||$u?'record':'migration','packet'=>$p,'user'=>$u],self::url()));
        exit;
    }

    private static function url(): string
    {
        return admin_url('admin.php?page=cm-fido-packet-users');
    }

    private static function buttons(array $buttons,int $p=0,int $u=0): void
    {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cm_fido_accounts">';
        wp_nonce_field('cm_fido_accounts');
        echo '<input type="hidden" name="packet" value="'.(int)$p.'"><input type="hidden" name="user" value="'.(int)$u.'">';
        if (isset($buttons['provision'])) echo '<label><input type="checkbox" name="enabled" '.checked(get_option('cm_fido_accounts_provision'),'yes',false).'> Reserve Subscriber logins on approval</label> ';
        foreach ($buttons as $op=>$label) echo '<button class="button" name="operation" value="'.esc_attr($op).'">'.esc_html($label).'</button> ';
        echo '</form>';
    }

    private static function link(string $text,array $args): void
    {
        echo '<a href="'.esc_url(add_query_arg($args,self::url())).'">'.esc_html($text).'</a> ';
    }

    private static function migrationPreview(array $job): void
    {
        if (!isset($job['preview'])) {
            echo '<p>For a record-by-record preview, select <strong>Analyze accounts</strong> again and finish all batches.</p>';
            return;
        }
        $groups=[
            'station'=>['BBS stations','Keep station access. No new Subscriber login.'],
            'conflict'=>['Conflicts','Review these identities before migration.'],
            'restricted'=>['Restricted accounts','Keep access restrictions. No new Subscriber login.'],
            'protected'=>['Protected accounts','No automatic Subscriber reservation.'],
            'linked'=>['Linked accounts','Keep the existing WordPress link.'],
            'create'=>['Proposed Subscriber logins','Reserve these usernames with web access locked until activation.'],
            'web'=>['Web accounts','Keep existing WordPress logins. Existing eligible users receive normal BBS access. New registrations require approval. No callsign is required.'],
            'reserved'=>['Reserved accounts','Keep existing reservations.'],
            'active'=>['Activated accounts','Keep existing activations.'],
            'resume'=>['Incomplete reservations','Resume existing reservations.'],
        ];
        if (!empty($job['preview']['web']) && empty($job['web_policy'])) {
            echo '<p>Select <strong>Analyze accounts</strong> again to include WordPress terminal access details.</p>';
        }
        echo '<h3>Read-only migration preview · '.(int)array_sum($job['counts']).' records</h3>';
        echo '<p>These rows reflect the last analysis. If accounts change, analyze again before migration. Expand each group to review its records.</p>';
        foreach ($groups+array_fill_keys(array_keys($job['preview']),null) as $key=>$group) {
            $rows=$job['preview'][$key]??[];
            if (!$rows) continue;
            [$label,$note]=$group??[$key,'Review before migration.'];
            echo '<details'.($key==='station'?' open':'').'><summary style="cursor:pointer;padding:8px 0"><strong>'.
                esc_html($label.' ('.count($rows).')').'</strong></summary><p>'.esc_html($note).'</p>';
            echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
            foreach (['Packet ID','Callsign','Terminal login','Name','WordPress ID and login','Proposed login','Flags and terminal access'] as $heading) {
                echo '<th scope="col">'.esc_html($heading).'</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($rows as $fields) {
                echo '<tr>';
                foreach ($fields as $value) echo '<td>'.esc_html((string)$value===''?'—':(string)$value).'</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div></details>';
        }
    }

    private static function migration(): void
    {
        global $wpdb;
        $job=get_option(self::JOB,[]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live migration progress and directory data for this operator.
        $archived=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i',self::table('_archive')));
        echo '<h2 id="bbs-accounts">Account migration</h2><p>Back up the database and WordPress salts first. Analyze makes no account changes. Each submission processes up to 20 source IDs. Run archives original cards and reserves eligible Subscriber logins. Web access stays locked until activation. Rollback quarantines unused reservations and preserves activated accounts for review.</p>';
        echo '<p>Archived cards · '.(int)$archived.'</p>';
        self::buttons(['provision'=>'Save']);
        $buttons=['analyze'=>'Analyze accounts'];
        if ($job) {
            echo '<p>'.esc_html($job['op'].' · '.($job['done']?'finished':$job['source'].' through ID '.$job['cursor'])).'</p>';
            foreach ($job['counts'] as $name=>$count) echo esc_html("$name ($count)  ");
            foreach ($job['conflicts'] as $p) self::link("Review #$p",['view'=>'record','packet'=>$p]);
            if (!$job['done']) $buttons=['next'=>'Continue batch'];
            elseif ($job['op']==='analyze') {
                self::migrationPreview($job);
                $buttons['run']='Run migration';
            }
            if ($job['op']==='run') $buttons['undo']='Roll back unused records';
        }
        self::buttons($buttons);
        echo '<h3>History</h3>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $page=max(1,absint($_GET['history']??1));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live migration progress and directory data for this operator.
        $events=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT 51 OFFSET %d',self::table('_events'),50*($page-1)));
        foreach (array_slice($events,0,50) as $e) echo '<div>'.esc_html("$e->created UTC · operator $e->actor · $e->subject · $e->event").'</div>';
        if (count($events)>50) self::link('Older history',['view'=>'migration','history'=>$page+1]);
    }

    private static function directory(bool $pending): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $search=sanitize_text_field(wp_unslash($_GET['find']??''));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $page=max(1,absint($_GET['directory']??1));
        $view=$pending?'pending':'users';
        $like='%'. $wpdb->esc_like($search).'%';
        echo '<form method="get" id="bbs-profiles"><input type="hidden" name="view" value="'.esc_attr($view).'"><input type="hidden" name="page" value="cm-fido-packet-users"><label>Login, name or callsign <input type="search" name="find" value="'.esc_attr($search).'"></label> <button class="button">Search</button></form>';
        $cards=CM_FIDO_BPQ_Import::users_table();
        $accounts=self::table();
        $profiles=$wpdb->prefix.'cm_fido_packet_users';
        // Core and BBS tables can have different character sets and collations.
        // Normalize before COALESCE and UNION so search and sorting use the same rules.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read live migration progress and directory data for this operator.
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM (
            SELECT p.id pid,COALESCE(p.wordpress_user_id,a.wp_id,0) uid,
                COALESCE(CONVERT(p.caller_login USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                         CONVERT(w.user_login USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                         CONVERT(p.callsign USING utf8mb4) COLLATE utf8mb4_unicode_ci) login,
                CONVERT(w.user_login USING utf8mb4) COLLATE utf8mb4_unicode_ci web,
                CONVERT(p.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci name,
                CONVERT(p.callsign USING utf8mb4) COLLATE utf8mb4_unicode_ci callsign,
                CONVERT(IF(pr.approval_status='pending' OR pr.requested_callsign<>'','pending',
                    COALESCE(NULLIF(p.caller_state,''),IF(p.approved,'approved','disabled'))) USING utf8mb4) COLLATE utf8mb4_unicode_ci state,
                p.source_flags flags,a.status,pr.bbs_user,pr.excluded
            FROM %i p LEFT JOIN %i a ON a.packet_id=p.id LEFT JOIN %i w ON w.ID=COALESCE(p.wordpress_user_id,a.wp_id)
            LEFT JOIN %i pr ON pr.user_id=w.ID
            UNION ALL
            SELECT 0,w.ID,
                CONVERT(w.user_login USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                CONVERT(w.user_login USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                CONVERT(w.display_name USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                COALESCE(NULLIF(CONVERT(pr.callsign USING utf8mb4) COLLATE utf8mb4_unicode_ci,''),
                         CONVERT(pr.requested_callsign USING utf8mb4) COLLATE utf8mb4_unicode_ci),
                CONVERT(IF(pr.requested_callsign<>'','pending',COALESCE(pr.approval_status,'web')) USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                0,a.status,pr.bbs_user,pr.excluded
            FROM %i w LEFT JOIN %i pr ON pr.user_id=w.ID LEFT JOIN %i a ON a.wp_id=w.ID
            LEFT JOIN %i p ON p.wordpress_user_id=w.ID WHERE p.id IS NULL AND a.packet_id IS NULL
            ) directory WHERE (%d=0 OR state='pending') AND (login LIKE %s OR web LIKE %s OR name LIKE %s OR callsign LIKE %s)
            ORDER BY (state='pending') DESC,login,pid,uid LIMIT 26 OFFSET %d",
            $cards,$accounts,$wpdb->users,$profiles,$wpdb->users,$profiles,$accounts,$cards,(int)$pending,$like,$like,$like,$like,25*($page-1)));
        echo '<table class="widefat striped"><thead><tr><th>Login</th><th>Name</th><th>Callsign</th><th>Access</th><th>Account</th></tr></thead><tbody>';
        foreach (array_slice($rows,0,25) as $r) {
            echo '<tr><td>';
            self::link($r->login?:('#'.$r->pid),['view'=>'record','packet'=>$r->pid,'user'=>$r->uid]);
            $access=$r->excluded || ((int)$r->flags&1)?'excluded':$r->state;
            if ($r->bbs_user || ((int)$r->flags&16)) $access.=' · BBS';
            foreach ([$r->name,$r->callsign,$access,$r->status?:'Review'] as $text) echo '</td><td>'.esc_html((string)$text);
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if ($page>1) self::link('Previous',['view'=>$view,'find'=>$search,'directory'=>$page-1]);
        if (count($rows)>25) self::link('Next',['view'=>$view,'find'=>$search,'directory'=>$page+1]);
    }

    /** Return the WP profile to append below a selected directory card, or null when done. */
    public static function admin(): ?int
    {
        if (!current_user_can('manage_options')) return null;
        echo '<h1>BBS users</h1><p>';
        foreach (['users'=>'User directory','pending'=>'Pending approvals','migration'=>'Account migration','tools'=>'Add user and import tools'] as $key=>$title) self::link($title,['view'=>$key]);
        echo '</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $view=sanitize_key(wp_unslash($_GET['view']??'users'));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $p=absint($_GET['packet']??$_GET['saved_caller']??$_GET['edit_bpq']??0);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $u=absint($_GET['user']??0);
        if (get_option(self::SCHEMA)!==self::VERSION) {
            echo '<p>Account storage unavailable. Check database installation before migration.</p>';
            return null;
        }
        if ($view==='migration') { self::migration(); return null; }
        if ($view==='tools') { CM_FIDO_BPQ_Import::render_admin_panel(true); return null; }
        if (!$p && !$u) { self::directory($view==='pending'); return null; }
        $row=$p?CM_FIDO_BPQ_Import::identity_by_id($p):null;
        $a=self::account($p,$u);
        if ($row) $u=(int)($row->wordpress_user_id?:($a->wp_id??0));
        echo '<h2>'.esc_html(($row?self::login($row):'')?:(get_userdata($u)->user_login??'Account')).'</h2>';
        if ($a && $a->status==='conflict') {
            echo '<p>Check login, callsign, email and existing account links. Verify ownership independently before linking. Reprocess the record after resolving conflicts.</p>';
        }
        if ($a) echo '<p>'.esc_html($a->status.($a->shared?' · Shared password':' · Independent credentials')).'</p>';
        $buttons=['one'=>'Process this record'];
        if ($a && self::live($a) && !self::protectedUser($u,$row)) $buttons['temporary']='Issue temporary code';
        if ($a && !$a->shared && $a->status!=='active' && !$a->verified_email) $buttons['rollback']='Roll back this record';
        self::buttons($buttons,$p,$u);
        if ($u && get_edit_user_link($u)) echo '<p><a href="'.esc_url(get_edit_user_link($u)).'">Edit WordPress profile</a></p>';
        CM_FIDO_Services::render($u,$p,admin_url('admin-post.php'));
        if ($row && $row->caller_state!=='') CM_FIDO_Terminal_Callers::renderAdmin($p);
        elseif ($row) CM_FIDO_BPQ_Import::render_identity_editor($p);
        return $u?:null;
    }
}
