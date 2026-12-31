<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Shared reader. Source IDs are locators only. Every operation resolves the owner again. */
final class CM_FIDO_Mailbox
{
    public const PACKET_INBOX_MODE = "CASE WHEN js8_port>0 THEN 'JS8' WHEN source_bbs='ISP' AND LEFT(bid_key,4)='ISP-' THEN 'Internet' ELSE 'Packet' END";
    public const PAGE = 20;
    private int $caller;
    private array $settings;
    private bool $review;

    public function __construct(private int $user, int $packet = 0, int $reviewer = 0, private string $guest = '', private bool $radio = false, private int $accessPort = 0)
    {
        if ($user && PHP_SAPI==='cli') wp_cache_delete($user,'user_meta');
        if (!$reviewer && !$radio && $user && class_exists(CM_FIDO_Accounts::class) && ($native=CM_FIDO_Accounts::native($user))) {
            $packet=$native;
            $this->user=$user=0;
        }
        $this->review = $reviewer > 0;
        if ($this->review && ($reviewer !== get_current_user_id() || !user_can($reviewer,'manage_options'))) {
            throw new RuntimeException('Access denied.');
        }
        if ($guest!=='') {
            if (!$this->review || !preg_match('/^[A-Z0-9\/-]{1,16}$/D',$guest)) throw new RuntimeException('Invalid guest.');
            $this->caller=0;
        } elseif ($user > 0) {
            if (!get_userdata($user) || (!$this->review && !user_can($user,'read'))) throw new RuntimeException('Account unavailable.');
            $this->caller = (int)(CM_FIDO_Terminal_Callers::forWordPress($user)->id ?? 0);
        } else {
            $identity = $packet > 0 ? CM_FIDO_BPQ_Import::identity_by_id($packet) : null;
            if (!$identity || $identity->wordpress_user_id || (!$this->review && !CM_FIDO_Messages::mailbox_owner(0,$packet,true))) {
                throw new RuntimeException('Login required.');
            }
            $this->caller = $packet;
        }
        $this->settings = CM_FIDO_Mail_Policy::settings();
    }

    private function allowed(string $action, string $mode, int $port=0): bool
    {
        return CM_FIDO_Mail_Policy::allows($action,$this->user,$mode,$port,$this->settings,$this->caller);
    }

    /** Projections and predicates are fixed by this class. Read large payloads only on open. */
    private function sources(bool $sent, bool $trash = false): array
    {
        global $wpdb;
        $u = $this->user;
        $base = $wpdb->prefix.'cm_fido_';
        $sources = [];
        if ($this->guest!=='') {
            return $sent ? [] : ['g'=>[CM_FIDO_Packet_Bulletins::deferred_table(),
                $wpdb->prepare("message_type='G' AND recipient_callsign=%s AND js8_guest_until>=%s",$this->guest,gmdate('Y-m-d H:i:s')),
                "'JS8',from_field,subject,received_at,state,js8_port,'',0",'raw_message']];
        }
        $owner = CM_FIDO_Messages::mailbox_owner($u,$u?0:$this->caller,true);
        if ($owner) {
            $where = CM_FIDO_Messages::mailbox_predicate($sent,$owner);
            $sources['f'] = $sent
                ? [$base.'outbox',$where,"'FTN',to_name,subject,created_at,status,0,recipient_address,1",'body']
                : [$base.'netmail',$where,"'FTN',from_name,subject,received_at,'received',0,origin_address,terminal_read",'body,ansi_source,is_unverified'];
        }
        if ($this->caller && ($this->review || CM_FIDO_Terminal_Callers::active(CM_FIDO_BPQ_Import::identity_by_id($this->caller)))) {
            $sources['l'] = [CM_FIDO_Terminal_Callers::mailTable(),
                $wpdb->prepare('caller_id=%d AND from_sysop=%d',$this->caller,(int)!$sent),
                "'Local','SYSOP',subject,created_at,'local',0,'',read_at IS NOT NULL AS seen",'body'];
        }
        if (!$u) {
            if (!$sent && $this->caller) {
                $where = CM_FIDO_Packet_Users::nativeOwner($this->caller);
                if (!$this->review) $where .= $trash ? ' AND packet_deleted>0' : ' AND packet_deleted=0';
                $sources['p'] = [CM_FIDO_Packet_Bulletins::deferred_table(), $where,
                    self::PACKET_INBOX_MODE.",from_field,subject,received_at,state,IF(js8_port>0,js8_port,mail_port),source_map_peer,packet_read",
                    'raw_message,bid_key'];
            }
            if ($sent && $this->caller && CM_FIDO_Packet_Bulletins::mailboxPortColumn()) {
                $sources['p'] = [CM_FIDO_Packet_Bulletins::outgoing_table(),
                    $wpdb->prepare("message_type='P' AND from_user_id=0 AND from_packet_id=%d", $this->caller),
                    "'Packet',to_callsign,subject,created_at,state,mail_port,route_target,1",'raw_message'];
            }
            if ($sent && get_option('cm_fido_isp_version')==='3') {
                $sources['i'] = [CM_FIDO_ISP_Mail::table(),$wpdb->prepare('user_id=0 AND packet_id=%d',$this->caller),
                    "'Internet',recipient,subject,created_at,state,0,'',1",'body'];
            }
            if (CM_FIDO_APRS_Messages::identity(0,$this->caller,false) !== '') {
                $sources['a'] = [CM_FIDO_APRS_Messages::table(),$wpdb->prepare('owner_id=0 AND packet_id=%d AND kind=%s',$this->caller,$sent?'outbound':'inbound'),
                    "'APRS',".($sent?'target_call':'source_call').",'APRS message',created_at,state,port,'',0",'body'];
            }
            if ($this->review && get_option('cm_fido_winlink_schema')==='3') {
                $where=$wpdb->prepare('owner_key LIKE %s','bpq:'.$this->caller.':%');
                $sources['w']=$sent
                    ? [$base.'winlink_outbox',$where,"'Winlink','Winlink' AS target,subject,created_at,state,0,mid,1",'compressed_payload,envelope_size']
                    : [$base.'winlink_messages',$where,"'Winlink',sender,subject,received_at,'received',0,mid,0 AS seen",'envelope'];
            }
            return $sources;
        }
        if ($this->review || CM_FIDO_Packet_Users::terminal_profile($u)) {
            $mailPort = CM_FIDO_Packet_Bulletins::mailboxPortColumn() ? 'mail_port' : '0';
            $sources['p'] = $sent
                ? [CM_FIDO_Packet_Bulletins::outgoing_table(),$wpdb->prepare("message_type='P' AND from_user_id=%d",$u),
                   "IF(LEFT(bid_key,4)='JS8-','JS8','Packet'),to_callsign,subject,created_at,state,$mailPort,route_target,1",'raw_message']
                : [CM_FIDO_Packet_Bulletins::deferred_table(),$wpdb->prepare("message_type='P' AND recipient_user_id=%d AND recipient_status='approved'",$u),
                   self::PACKET_INBOX_MODE.",from_field,subject,received_at,state,IF(js8_port>0,js8_port,$mailPort),source_map_peer,0",'raw_message,bid_key'];
        }
        if ($sent && in_array(get_option('cm_fido_isp_version'),['1','2','3'],true)) {
            $sources['i'] = [CM_FIDO_ISP_Mail::table(),$wpdb->prepare('user_id=%d',$u),
                "'Internet',recipient,subject,created_at,state,0,'',1",'body'];
        }
        if ($this->review || CM_FIDO_APRS_Messages::identity($u,0,false) !== '') {
            $sources['a'] = [CM_FIDO_APRS_Messages::table(),$wpdb->prepare('owner_id=%d AND kind=%s',$u,$sent?'outbound':'inbound'),
                "'APRS',".($sent?'target_call':'source_call').",'APRS message',created_at,state,port,'',0",'body'];
        }
        $call = strtoupper((string)(CM_FIDO_Packet_Users::terminal_profile($u)->callsign ?? ''));
        if (get_option('cm_fido_winlink_schema')==='3' && ($call || $this->review)) {
            $where = $this->review ? $wpdb->prepare('owner_key LIKE %s','wp:'.$u.':%') : $wpdb->prepare('owner_key=%s','wp:'.$u.':'.$call);
            $sources['w'] = $sent
                ? [$base.'winlink_outbox',$where,"'Winlink','Winlink' AS target,subject,created_at,state,0,mid,1",'compressed_payload,envelope_size']
                : [$base.'winlink_messages',$where,"'Winlink',sender,subject,received_at,'received',0,mid,0 AS seen",'envelope'];
        }
        return $sources;
    }

    private function rows(bool $sent, string $key, string $mode, string $search, bool $oldest, int $limit, bool $trash, ?callable $count = null): array
    {
        global $wpdb;
        $out = [];
        $direction = $sent?'s':'i';
        if ($sent && !$key && !$trash && ($this->user || $this->caller) && (!$mode || $mode==='JS8')
            && (!$this->radio || $this->allowed('pickup','JS8',$this->accessPort))) {
            foreach (CM_FIDO_JS8_Relay_Outbox::mailboxPending($this->user,$this->caller) as $item) {
                $item['route'] ??= '';
                if (!$this->visible($item,true,$mode,$search,$trash)) continue;
                if ($count) $count($item);
                else $out[]=$item;
            }
        }
        foreach ($this->sources($sent, $trash) as $source=>[$table,$where,$fields,$body]) {
            $prefix = $direction.$source;
            if ($key !== '' && !str_starts_with($key,$prefix)) continue;
            $fixed=['a'=>'APRS','w'=>'Winlink','l'=>'Local','f'=>'FTN','i'=>'Internet','g'=>'JS8'];
            if ($mode!=='' && isset($fixed[$source]) && $fixed[$source]!==$mode) continue;
            $cols = explode('|','mode|peer|subject|stamp|status|port|route|seen');
            $payload = $key === '' ? '' : ','.$body;
            // Append the author clock after the optional body columns. Keep received_at for merged paging.
            if ($source === 'f' && !$sent) $payload .= ',ftn_date';
            if ($key !== '') {
                if (!ctype_digit(substr($key,2))) continue;
                $where .= $wpdb->prepare(' AND id=%d',(int)substr($key,2));
            }
            $order = $oldest?'ASC':'DESC';
            $offset = $found = 0;
            $cursor = 0;
            do {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only internal projection, owner predicate and fixed sort direction.
                $sql = $count
                    ? "SELECT id,$fields FROM %i WHERE $where AND id>%d ORDER BY id LIMIT %d"
                    : "SELECT id,$fields$payload FROM %i WHERE $where ORDER BY 5 $order,id $order LIMIT %d OFFSET %d";
                $started=CM_FIDO_DB_Diagnostics::begin();
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind the table and paging values. The projection is fixed and its prepared owner predicate reads current mailbox state.
                $records = $wpdb->get_results($wpdb->prepare($sql,$table,...($count?[$cursor,256]:[$key?1:64,$offset])),ARRAY_N);
                CM_FIDO_DB_Diagnostics::finish('mailbox-list',$started,$wpdb->last_error!=='');
                if ($wpdb->last_error!=='') throw new RuntimeException('Cannot read mailbox storage.');
                foreach ($records as $record) {
                    $id = (int)$record[0];
                    $cursor = $id;
                    $r = array_combine($cols,array_slice($record,1,8));
                    $r['key'] = $prefix.$id;
                    if ($key && $key !== $r['key']) continue;
                    if (is_numeric($r['stamp'])) $r['stamp'] = gmdate('Y-m-d H:i:s',(int)$r['stamp']);
                    if ($source === 'f' && !$sent && !$count) {
                        $r['origin_time'] = CM_FIDO_Packed_Message::origin_time((string) end($record));
                    }
                    if (!$this->visible($r,$sent,$mode,$search,$trash)) continue;
                    if ($key) {
                        if ($source === 'f' && !$sent) {
                            $r['ansi_source'] = $record[10] ?? null;
                            $r['is_unverified'] = !empty($record[11]);
                        }
                        $r['body'] = match($source) {
                            'p','g'=>CM_FIDO_Packet_Users::personal_message_body((string)$record[9]),
                            'w'=>self::winlinkBody($record,$r,$sent),
                            default=>(string)$record[9],
                        };
                    }
                    if ($key && $source==='p' && !$sent && $r['mode']==='Internet') {
                        $r['scan'] = get_user_meta($this->user,'_cm_fido_scan_'.$record[10],true);
                    }
                    if ($count) $count($r);
                    else $out[] = $r;
                    ++$found;
                }
                $offset += 64;
            } while ($count ? count($records)===256 : (!$key && count($records)===64 && $found<$limit));
        }
        if (($this->user || $this->caller) && (!$key || str_starts_with($key,$direction.'q')) && (!$mode || $mode==='QWKnet')) {
            foreach (CM_FIDO_QWKNet::mailboxItems($this->user ?: 'packet:'.$this->caller,$sent,$this->review) as $r) {
                if (($key && $r['key']!==$key) || !$this->visible($r,$sent,$mode,$search,$trash)) continue;
                if ($count) $count($r);
                else $out[]=$r;
            }
        }
        usort($out,static fn($a,$b)=>($oldest?1:-1)*([$a['stamp'],$a['key']]<=>[$b['stamp'],$b['key']]));
        return $out;
    }

    private static function winlinkBody(array $row,array &$r,bool $sent): string
    {
        require_once dirname(__DIR__).'/worker/class-cm-fido-winlink-b2.php';
        try {
            $raw = $sent ? (new CM_FIDO_FBB_Decoder())->decode($row[9],true,true,(int)$row[10]) : $row[9];
            $parsed = CM_FIDO_Winlink_B2::envelope($raw,$r['route']);
            if ($sent && preg_match('/^To: (.+)$/mi',$raw,$m)) $r['peer']=trim($m[1]);
            return $parsed['body'];
        } catch (Throwable $e) {
            throw new RuntimeException('Cannot decode Winlink message.');
        }
    }

    private function flag(string $key,string $flag): string
    {
        return str_starts_with($key,'ip') ? '_cm_fido_personal_'.$flag.'_'.substr($key,2) : '_cm_fido_box_'.$flag.'_'.$key;
    }

    private static function matchesFilter(array $row, string $mode, string $search): bool
    {
        return (!$mode || $mode === $row['mode'])
            && ($search === '' || stripos($row['peer'].' '.$row['subject'], $search) !== false);
    }

    private function visible(array &$r,bool $sent,string $mode,string $search,bool $trash): bool
    {
        if (!self::matchesFilter($r, $mode, $search)) return false;
        if (!$sent && !$this->review && !$this->allowed('receive',$r['mode'],(int)$r['port'])) return false;
        if ($this->radio && !$this->review && (!$this->allowed('pickup',$r['mode'],$this->accessPort)
            || ($r['mode']==='Internet' && !$this->allowed('internet_rf','Packet',$this->accessPort)))) return false;
        $key=$r['key'];
        $nativeKey = 'cm_fido_box_packet_'.$this->caller.'_'.$key;
        $native = !$this->user && $this->caller && !str_starts_with($key,'ip') ? (array)get_option($nativeKey,[]) : [];
        $deleted = $this->user ? get_user_meta($this->user,$this->flag($key,'deleted'),true) : ($native['deleted'] ?? 0);
        if ($trash && !$this->user && $this->caller && str_starts_with($key,'ip')) {
            $deleted = CM_FIDO_Packet_Users::nativeDeleted($this->caller,(int)substr($key,2));
        }
        if (!$this->review && ((bool)$deleted!==$trash || ($deleted && $this->expired($key,(int)$deleted)))) return false;
        $r['seen'] = $sent || $r['seen'] || !empty($native['read']) || ($this->user && get_user_meta($this->user,$this->flag($key,'read'),true));
        return true;
    }

    private function expired(string $key,int $deleted = 0): bool
    {
        $days = (int)($this->settings['retention']??0);
        $time = $this->user ? (int)get_user_meta($this->user,$this->flag($key,'trashed'),true) : $deleted;
        return $days && $time && $time+$days*DAY_IN_SECONDS<=time();
    }

    /** Find adjacent unread keys during the existing count pass, in merged list order. */
    public function inboxReaderState(array $current, string $mode, string $search, bool $oldest): array
    {
        $here = [$current['stamp'], $current['key']];
        $lower = $higher = null;
        $counts = $this->notificationCounts(
            static function (array $row) use ($here, $mode, $search, &$lower, &$higher): void {
                if ($row['seen'] || !self::matchesFilter($row, $mode, $search)) return;
                $candidate = [$row['stamp'], $row['key']];
                if ($candidate < $here && ($lower === null || $candidate > $lower)) $lower = $candidate;
                if ($candidate > $here && ($higher === null || $candidate < $higher)) $higher = $candidate;
            }
        );
        $keys = [$lower[1] ?? null, $higher[1] ?? null];
        return [self::indicatorTotals($counts), $oldest ? $keys : array_reverse($keys)];
    }

    public function listing(bool $sent=false,int $page=1,string $mode='',string $search='',bool $oldest=false,bool $trash=false): array
    {
        $page = min(10000,max(1,$page));
        return array_slice($this->rows($sent,'',$mode,$search,$oldest,$page*self::PAGE+1,$trash),($page-1)*self::PAGE,self::PAGE+1);
    }

    /** Stream owned rows through the same visibility and read-state rules as the mailbox. */
    public function notificationCounts(?callable $onInboxRow = null): array
    {
        require_once __DIR__.'/class-cm-fido-delivery-overview.php';
        $counts = array_fill_keys(CM_FIDO_Mail_Policy::MODES,['unread'=>0,'waiting'=>0,'pending'=>0]);
        $this->rows(false,'','','',false,0,false,static function (array $row) use (&$counts, $onInboxRow): void {
            if ($onInboxRow) $onInboxRow($row);
            $mode=$row['mode'];
            ++$counts[$mode]['waiting'];
            if (empty($row['seen'])) ++$counts[$mode]['unread'];
        });
        $this->rows(true,'','','',false,0,false,static function (array $row) use (&$counts): void {
            $mode=$row['mode'];
            if (in_array(CM_FIDO_Delivery_Overview::group((string)$row['status']),
                ['pending','active','deferred'],true)) ++$counts[$mode]['pending'];
        });
        return $counts;
    }

    public function indicators(): array
    {
        return self::indicatorTotals($this->notificationCounts());
    }

    public static function indicatorTotals(array $counts): array
    {
        return ['unread'=>array_sum(array_column($counts,'unread')),
            'waiting'=>array_sum(array_column($counts,'waiting')),
            'pending'=>array_sum(array_column($counts,'pending'))];
    }

    public function open(string $key,bool $mark=false,bool $trash=false): array
    {
        if (!preg_match('/^[is][pfialwqg][a-z0-9]+$/D',$key)) throw new RuntimeException('Invalid mail ID.');
        $sent = $key[0]==='s';
        $row = $this->rows($sent,$key,'','',false,1,$trash)[0]??null;
        if (!$row) throw new RuntimeException('Message unavailable.');
        if ($mark && !$this->review && !$sent && !$trash) {
            if ($this->radio && $row['seen'] && !$this->allowed('read_pickup',$row['mode'],$this->accessPort)) {
                throw new RuntimeException('Repeat radio pickup disabled.');
            }
            if ($key[1]==='f') CM_FIDO_Messages::terminal_reader_message(['user_id'=>$this->user,'packet_id'=>$this->user?0:$this->caller],(int)substr($key,2));
            elseif ($key[1]==='l') CM_FIDO_Terminal_Callers::markMailRead($this->caller,(int)substr($key,2));
            elseif (!$this->user && $key[1]==='p') CM_FIDO_Packet_Users::nativeRead($this->caller,(int)substr($key,2));
            elseif (!$this->user && $this->caller) {
                $state = 'cm_fido_box_packet_'.$this->caller.'_'.$key;
                update_option($state,['read'=>1]+(array)get_option($state,[]),false);
            }
            elseif ($this->user) update_user_meta($this->user,$this->flag($key,'read'),1);
        }
        if ($mark) {
            CM_FIDO_Mail_Policy::audit($this->review?'review':'read',$this->user,$key,$this->review);
            if ($this->review && $this->user && !empty($this->settings['notify'])) {
                wp_mail(get_userdata($this->user)->user_email,'Mailbox review','A station administrator reviewed message '.$key.'.');
            }
        }
        return $row;
    }

    public function trash(string $key,bool $restore): void
    {
        if (!$this->review && !$this->user && str_starts_with($key,'ip')) {
            $this->open($key,false,$restore);
            if (!CM_FIDO_Packet_Users::nativeTrash($this->caller,(int)substr($key,2),$restore)) throw new RuntimeException('Message unavailable.');
            return;
        }
        if ($this->review) throw new RuntimeException('Read-only mailbox.');
        if (!$this->user) {
            $this->open($key,false,$restore);
            $state = 'cm_fido_box_packet_'.$this->caller.'_'.$key;
            update_option($state,['deleted'=>$restore ? 0 : time()]+(array)get_option($state,[]),false);
            return;
        }
        $this->open($key,false,$restore);
        foreach (['deleted'=>1,'trashed'=>time()] as $flag=>$value) {
            $name=$this->flag($key,$flag);
            if ($restore) delete_user_meta($this->user,$name);
            else update_user_meta($this->user,$name,$value);
        }
        CM_FIDO_Mail_Policy::audit($restore?'restore':'trash',$this->user,$key);
    }

    public static function destination(array $row): string
    {
        return match ($row['mode']) {
            'Packet'=>$row['peer'].(!empty($row['port']) && $row['route']!==''?'@'.$row['route']:''),
            'FTN'=>$row['peer'].'@'.$row['route'],
            'QWKnet'=>$row['route'].'/'.$row['peer'],
            'Winlink'=>preg_replace('/^SMTP:/i','',$row['peer']),
            default=>$row['peer'],
        };
    }

    private function callerMode(string $mode): bool
    {
        return match ($mode) {
            'Local','FTN' => true,
            'QWKnet' => CM_FIDO_QWKNet::hasAlias('packet:'.$this->caller),
            'Internet' => CM_FIDO_ISP_Mail::allowed(0,$this->caller) !== null,
            'JS8','APRS' => ($sender=CM_FIDO_Terminal_Callers::packetSender($this->caller)) && (class_exists(CM_FIDO_Services::class)
                ? CM_FIDO_Services::allows(strtolower($mode),0,$this->caller,!empty($sender['profile']->permit_email))
                : !empty($sender['profile']->permit_email)),
            'Packet' => !empty(CM_FIDO_Terminal_Callers::packetSender($this->caller)['profile']->permit_email),
            default => false,
        };
    }

    public function modes(array $row,string $action,int $port): array
    {
        if ($this->review || !in_array($action,['reply','forward'],true)) return [];
        $origin = $row['mode'];
        if (!$this->allowed($action,$origin,(int)$row['port'])) return [];
        if ($action==='reply' && $row['key'][0]==='s') return [];
        if (!CM_FIDO_Terminal_Callers::verified($this->user,$this->caller)) {
            return $origin==='Local' && $this->caller && $this->allowed('send','Local') ? ['Local'] : [];
        }
        $result = [];
        foreach (CM_FIDO_Mail_Policy::MODES as $mode) {
            if (!$this->user && !$this->callerMode($mode)) continue;
            if ($mode==='Local' && !$this->caller) continue;
            if ($mode==='Packet' && $origin!=='Packet' && !$port) continue;
            $outPort = in_array($mode,['Packet','APRS','JS8'],true)?$port:0;
            if (!$this->allowed('send',$mode,$outPort)) continue;
            if ($mode!==$origin && !$this->allowed('switch_'.$action,$mode,$outPort)) continue;
            if ($origin==='Internet' && in_array($mode,CM_FIDO_Mail_Policy::RF,true)
                && !$this->allowed('internet_rf',$mode,$outPort)) continue;
            $result[]=$mode;
        }
        return $result;
    }

    public function send(string $key,string $action,string $mode,string $to,int $port,string $text): string
    {
        $this->settings=CM_FIDO_Mail_Policy::settings();
        $r = $this->open($key);
        $mode = $mode ?: $r['mode'];
        if (!$port && $mode===$r['mode']) $port=(int)$r['port'];
        if (!in_array($mode,$this->modes($r,$action,$port),true)) throw new RuntimeException('Delivery not authorized.');
        if ($mode===$r['mode'] && (int)$r['port']!==0 && (int)$r['port']!==$port
            && !$this->allowed('switch_'.$action,$mode,$port)) throw new RuntimeException('Port change not authorized.');
        $to = trim($to);
        if ($to==='' && $action==='reply' && $mode===$r['mode']) $to=self::destination($r);
        if ($to==='' || preg_match('/[\x00-\x1f\x7f]/',$to)) throw new RuntimeException('Enter a destination for the selected mode.');
        $subject = ($action==='reply'?'Re: ':'Fwd: ').$r['subject'];
        $body = trim($text);
        if ($action==='forward') {
            $body=trim($body."\n".CM_FIDO_ANSI::plain($r['body']));
            if (in_array($mode,['JS8','APRS'],true)) $body=preg_replace('/[\r\n]+/',' ',$body);
        }
        return $this->deliver($key,$action,$mode,$to,$port,$subject,$body);
    }

    public function workspaceOwner(): string
    {
        if ($this->review || $this->radio || $this->guest!=='') throw new RuntimeException('Personal mail tools require your interactive account.');
        $caller = CM_FIDO_QWK_State::caller($this->user,$this->caller);
        if (!$caller) throw new RuntimeException('Personal mail tools are unavailable for this account.');
        return $caller['key'];
    }

    public function editorModes(string $operation,string $key,int $port): array
    {
        $this->workspaceOwner();
        $this->settings = CM_FIDO_Mail_Policy::settings();
        if ($operation==='compose') return $this->composeModes($port);
        $row = $this->open($key);
        return $this->modes($row,$operation,$port ?: (int)$row['port']);
    }

    public function checkEditor(array $draft): void
    {
        $modes = $this->editorModes($draft['operation'],$draft['key'],$draft['port']);
        $partial = $draft['operation']==='compose' && $draft['port']===0 && $draft['mode']==='';
        if (($draft['mode']!=='' && !in_array($draft['mode'],$modes,true)) || (!$modes && !$partial)) {
            throw new RuntimeException('Mail operation or delivery mode is not permitted.');
        }
    }

    public function submitEditor(array $draft): string
    {
        $this->checkEditor($draft);
        if ($draft['operation']==='compose') {
            return $this->compose($draft['mode'],$draft['to'],$draft['port'],$draft['subject'],$draft['body']);
        }
        return $this->send($draft['key'],$draft['operation'],$draft['mode'],$draft['to'],$draft['port'],$draft['body']);
    }

    public function composeModes(int $port): array
    {
        if ($this->review || $this->radio || $port < 0) { return []; }
        $verified = CM_FIDO_Terminal_Callers::verified($this->user,$this->caller);
        $modes = [];
        foreach (CM_FIDO_Mail_Policy::MODES as $mode) {
            if (!$this->user && !$this->callerMode($mode)) { continue; }
            if ($mode === 'Local' ? !$this->caller : !$verified) { continue; }
            if (in_array($mode,['Packet','JS8','APRS'],true) !== ($port>0)) { continue; }
            if ($this->allowed('send',$mode,$port)) { $modes[] = $mode; }
        }
        return $modes;
    }

    public function compose(string $mode,string $to,int $port,string $subject,string $body): string
    {
        $this->settings = CM_FIDO_Mail_Policy::settings();
        if (!in_array($mode,$this->composeModes($port),true)) {
            throw new RuntimeException('Delivery not authorized. Check mode and port.');
        }
        if (trim($to)==='' || trim($subject)==='' || strlen($subject)>128 || preg_match('/[[:cntrl:]]/',$to.$subject)) {
            throw new RuntimeException('Check destination and subject.');
        }
        return $this->deliver('','compose',$mode,trim($to),$port,trim($subject),trim($body));
    }

    private function deliver(string $key,string $action,string $mode,string $to,int $port,string $subject,string $body): string
    {
        if ($body==='' || strlen($body)>65536 || str_contains($body,"\0")) throw new RuntimeException('Check message length.');
        $user=$this->user;
        switch ($mode) {
            case 'Packet':
                if (!preg_match('/^([A-Z0-9]{1,10})(?:@([A-Z0-9.#-]{1,128}))?$/iD',$to,$parts)
                    || strtoupper($parts[2]??'')==='JS8') throw new RuntimeException('Use CALL or CALL@BBS.');
                $result=CM_FIDO_Packet_Users::submit_personal($user,$parts[1],$parts[2]??'',$subject,$body,false,[],true,$port,$user ? 0 : $this->caller);
                break;
            case 'Internet':
                if (!CM_FIDO_ISP_Mail::address($to)) throw new RuntimeException('Use an Internet email address.');
                $result=CM_FIDO_Packet_Users::submit_personal($user,'SMTP:'.$to,'',$subject,$body,false,[],!$user,0,$user ? 0 : $this->caller);
                break;
            case 'JS8':
                $result=CM_FIDO_JS8_Web::personal($user,$to,'',$body,false,['js8_port'=>$port,'js8_delivery'=>'direct'],$user ? 0 : $this->caller);
                break;
            case 'APRS':
                $result=CM_FIDO_APRS::enabled() && CM_FIDO_APRS_Messages::queue($user,$to,$body,$port,$user ? 0 : $this->caller);
                break;
            case 'FTN':
                $owner=CM_FIDO_Messages::mailbox_owner($user,$user?0:$this->caller);
                if (!$owner || !preg_match('/^([^@]+)@([^@]+)$/D',$to,$m)) throw new RuntimeException('Use Name@zone:net/node.');
                $reply=$action==='reply' && str_starts_with($key,'if') ? CM_FIDO_Messages::terminal_message($owner,(int)substr($key,2)) : null;
                $result=CM_FIDO_Messages::queue_netmail($owner,['recipient'=>$m[1],'address'=>$m[2],'subject'=>$subject,'body'=>$body],false,$reply);
                break;
            case 'Winlink':
                $result=CM_FIDO_Winlink::mailboxSend($user,$to,$subject,$body);
                break;
            case 'QWKnet':
                $result=CM_FIDO_QWKNet::mailboxSend($user ?: 'packet:'.$this->caller,$to,$subject,$body);
                break;
            case 'Local':
                if (strtoupper($to)!=='SYSOP') throw new RuntimeException('Local mail goes to SYSOP.');
                $result=CM_FIDO_Terminal_Callers::submitMail($this->caller,$subject,$body);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shared terminal and web error text is escaped at the destination as needed.
                if ($result!=='Local personal mail saved.') throw new RuntimeException($result);
                break;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep WP_Error text intact for terminal callers; the web editor escapes it.
        if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
        if (!$result) throw new RuntimeException('Unavailable or invalid destination, port or message. No fallback attempted.');
        CM_FIDO_Mail_Policy::audit($action.'-'.$mode,$user,$key);
        return is_string($result)?$result:'Queued for '.$mode.'.';
    }
}
