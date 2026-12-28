<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once dirname(__DIR__).'/worker/cm-fido-ax25-frame.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-fbb-recovery-db.php';
require_once __DIR__.'/class-cm-fido-axip-spool-control.php';

/** Read-only inventory. Only the maintenance operation may move historical records. */
final class CM_FIDO_AXIP_Inventory
{
    public const MAX_FILES=10000;
    public const MAX_BYTES=67108864;
    public const ROOT = '/var/lib/cm-fido-packet/ax25-inbound';
    private array $barriers = [];
    private array $references = [];
    private bool $uncertain = false;

    public function __construct(private string $root)
    {
        if (is_link($root) || !is_dir($root) || !is_readable($root)) throw new RuntimeException('Spool unavailable.');
        $dir = $root.'/.fbb-sessions';
        if (is_link($dir) || (is_dir($dir) && !is_readable($dir))) $this->uncertain = true;
        foreach (glob($dir.'/*.json') ?: [] as $path) {
            $session = is_link($path) ? null : json_decode((string)@file_get_contents($path,false,null,0,4194305),true);
            if (!is_array($session) || !is_string($session['peer'] ?? null) || !is_array($session['pending_queue_ids'] ?? null)) {
                $this->uncertain = true;
                continue;
            }
            foreach ($session['pending_queue_ids'] as $id) $this->references[(string)$id] = true;
            if (self::incomplete($session)) $this->barriers[$session['peer']] = 'file checkpoint';
        }
    }

    private static function incomplete(array $state): bool
    {
        foreach (['pending_queue_ids','proposals','current_proposal','receiving','line_buffer','record_buffer_base64',
            'current_message_base64','binary_payload_base64','restart_header','accepted_indexes'] as $field) {
            if (!empty($state[$field])) return true;
        }
        return !empty($state['active']) && ($state['phase'] ?? '')!=='complete';
    }

    /** A directory lock excludes the running worker from offline maintenance. */
    public static function lock(string $root, bool $worker = false)
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold the native spool lock during recovery checks and same-filesystem archive or restore.
        $handle = @fopen($root,'r');
        if (!$handle || !flock($handle,($worker ? LOCK_SH : LOCK_EX)|LOCK_NB)) {
            throw new RuntimeException('Stop the AX/IP worker before moving spool files.');
        }
        return $handle;
    }

    /** Startup scan with exclusive parent directory ownership. Never delete, move or replay bytes. */
    public static function reconcileLedger(string $root, $lock): array
    {
        global $wpdb;
        $dir = stat($root);
        $held = fstat($lock);
        if (!$dir || !$held || $dir['dev'] !== $held['dev'] || $dir['ino'] !== $held['ino']
            || !is_executable($root) || !flock($lock,LOCK_EX|LOCK_NB)) {
            throw new RuntimeException('Exclusive spool ownership required.');
        }
        $inventory = new self($root);
        $table = CM_FIDO_FBB_Recovery_DB::table();
        $counts = ['present'=>0,'archive_verified'=>0,'missing'=>0,'review'=>0];
        $after = '';
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT record_id,peer,frame_id,payload,state,version FROM %i WHERE record_type='spool'
                 AND state IN ('unclaimed','corrupt') AND record_id>%s ORDER BY record_id LIMIT 256",
                $table,$after),ARRAY_A);
            self::dbCheck();
            foreach ($rows as $row) {
                $after = $row['record_id'];
                $id = $row['frame_id'];
                $digest = $row['payload'];
                if (!hash_equals(hash('sha256',"spool:$root:$id:$digest"),$after)) continue;
                $peer = $row['peer'];
                if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D',$id) || !preg_match('/^[0-9a-f]{64}$/D',$digest)) {
                    ++$counts['review'];
                    continue;
                }
                $live = "$root/$id.json";
                $archive = "$root/.quarantine/$id.json";
                clearstatcache();
                if (is_link($live) || is_link("$root/.quarantine") || is_link($archive)
                    || (file_exists($live) && file_exists($archive))) {
                    ++$counts['review'];
                } elseif (file_exists($live)) {
                    $same = is_file($live) && filesize($live)<=65536 && @hash_file('sha256',$live)===$digest;
                    ++$counts[$same ? 'present' : 'review'];
                } elseif (!file_exists($archive)) {
                    ++$counts['missing'];
                } else {
                    // Only exact private archive evidence can retire an orphan inventory entry.
                    ++$counts['review'];
                    if ($row['state']!=='unclaimed' || (fileperms("$root/.quarantine") & 0077)
                        || !is_file($archive) || filesize($archive)>65536
                        || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) continue;
                    try {
                        try { $verified = $inventory->inspect($id,true,true); }
                        catch (Throwable $error) { continue; }
                        if ($verified['block'] || $verified['peer']!==$peer || $verified['digest']!==$digest
                            || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) continue;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
                        if ($wpdb->update($table,['state'=>'resolved','resolution'=>'archive_verified',
                            'version'=>(int)$row['version']+1,'updated_at'=>gmdate('Y-m-d H:i:s')],
                            ['record_id'=>$after,'version'=>$row['version'],'state'=>'unclaimed','resolution'=>''])===1) {
                            --$counts['review'];
                            ++$counts['archive_verified'];
                        }
                    } finally {
                        CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
                    }
                }
            }
        } while (count($rows)===256);
        return $counts;
    }

    public static function classify(array $record): array
    {
        $bytes = base64_decode((string)$record['frame_base64'],true);
        if (!$bytes || strlen($bytes)>500) throw new RuntimeException('Bad frame.');
        $frame = cm_fido_ax25_inspect_frame($bytes);
        foreach (['source','destination','control','digipeaters'] as $field) {
            if ($frame[$field]!==($record[$field] ?? null)) throw new RuntimeException('Metadata mismatch.');
        }
        $ctrl = $frame['control'];
        $offset = 7*$frame['address_count']+1;
        if ($ctrl & 1) {
            return [($ctrl & 0xef)===0x2f && strlen($bytes)===$offset ? 'SABM' : 'Other control',[]];
        }
        $pid = substr($bytes,$offset,1);
        $data = substr($bytes,$offset+1);
        if ($pid==="\xcf") {
            if (strlen($data)<20) return ['Short NET/ROM',[]];
            if (in_array('L3RTT',[cm_fido_ax25_decode_address(substr($data,0,7)),cm_fido_ax25_decode_address(substr($data,7,7))],true)) {
                return ['NET/ROM RTT signature',[]];
            }
            if ((ord($data[19])&15)!==5) return ['NET/ROM control',[]];
            $data = substr($data,20);
        } elseif ($pid!=="\xf0") return ['Unknown PID',[]];
        if ($data==='' || preg_match('/[^\x09\x0a\x0d\x20-\x7e]/',$data)) return ['Binary or incomplete',[]];
        // Inspect every line before considering a greeting, including SID + FA and FS + FC.
        $bids = [];
        foreach (preg_split('/[\r\n]+/',$data) as $line) {
            $fields = preg_split('/\s+/',trim($line));
            $bid = match (strtoupper($fields[0])) {
                'FA','FB'=>$fields[5] ?? '',
                'FC'=>$fields[2] ?? '',
                default=>'',
            };
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$bid)) $bids[]=strtoupper($bid);
        }
        if ($bids) return ['FBB proposals',$bids];
        if (preg_match('/(?:^|[\r\n])\s*(?:F[A-Z>]|S[BPT]\s|;FW:|\/EX)/i',$data)) return ['FBB or possible mail',[]];
        if (preg_match('/^(?:\[BPQChatServer-|ERCHAT\s)/i',$data)) return ['Chat',[]];
        if (preg_match('/[\r\n]\[|(?:^|[\r\n])S /i',$data)) return ['Mixed application text',[]];
        if (preg_match('/^(?:Welcome to |Connected to |<<Connected to |Enter .INFO.|[A-Z0-9:-]+\} Connected to BBS)/i',$data)
            && preg_match('/[\r\n]$/D',$data)) return ['Node banner',[]];
        if (preg_match('/^\[[^\r\n\]]+-[A-Z0-9]+\$?\]/i',$data)) return ['Mailbox sign-on',[]];
        if (preg_match('/^(?:i|\?|ro)\r$/iD',$data)) return ['Terminal command',[]];
        return ['Other text or fragment',[]];
    }

    private static function dbCheck(): void
    {
        global $wpdb;
        if ($wpdb->last_error!=='') throw new RuntimeException('Recovery lookup failed.');
    }

    private function barrier(string $peer, bool $held): string
    {
        global $wpdb;
        if ($this->uncertain) return 'unreadable checkpoint';
        if (isset($this->barriers[$peer])) return $this->barriers[$peer];
        $lock = CM_FIDO_FBB_Recovery_DB::ownerLockName($peer);
        if (!$held) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
            $free = $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)',$lock));
            self::dbCheck();
            if ((int)$free!==1) return $this->barriers[$peer]='active owner';
        }
        // Do not run schema installation from the read-only CLI or admin view.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $json=$wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND record_type='checkpoint' AND state<>'resolved' LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(),$peer));
        self::dbCheck();
        $checkpoint=$json===null ? null : json_decode($json,true,64,JSON_THROW_ON_ERROR);
        if ($json!==null && (!is_array($checkpoint) || ($checkpoint['peer'] ?? '')!==$peer)) return 'invalid checkpoint';
        if ($checkpoint && self::incomplete($checkpoint)) return $this->barriers[$peer]='database checkpoint';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $blocked = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE peer=%s AND
            ((record_type='claim' AND state='claimed') OR (record_type='intent' AND (state='uncertain' OR resolution='do_not_retry'))
            OR (record_type IN ('outbound','restart') AND state<>'resolved')) LIMIT 1",CM_FIDO_FBB_Recovery_DB::table(),$peer));
        self::dbCheck();
        if ($blocked) return $this->barriers[$peer]='pending recovery';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $pending = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE source_map_peer=%s AND state='receiving' LIMIT 1",
            CM_FIDO_Packet_Bulletins::bids_table(),$peer));
        self::dbCheck();
        return $this->barriers[$peer]=$pending ? 'receiving BID' : '';
    }

    private static function stored(string $bid,string $peer): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $row = $wpdb->get_row($wpdb->prepare('SELECT storage_type,storage_id,source_map_peer FROM %i WHERE bid_key=%s',
            CM_FIDO_Packet_Bulletins::bids_table(),$bid),ARRAY_A);
        self::dbCheck();
        if (!$row || $row['source_map_peer']!==$peer || !$row['storage_id']) return false;
        $table = match ($row['storage_type']) {
            'bulletin'=>CM_FIDO_Packet_Bulletins::bulletins_table(),
            'incoming'=>CM_FIDO_Packet_Bulletins::incoming_table(),
            'deferred'=>CM_FIDO_Packet_Bulletins::deferred_table(),
            'quarantine'=>CM_FIDO_Packet_Bulletins::quarantine_table(),
            default=>null,
        };
        if (!$table) return false;
        $field = $row['storage_type']==='quarantine' ? 'bid' : 'bid_key';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $found = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d AND %i=%s',$table,$row['storage_id'],$field,$bid));
        self::dbCheck();
        return (bool)$found;
    }

    public function inspect(string $id,bool $archived=false,bool $held=false): array
    {
        global $wpdb;
        if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D',$id)) throw new RuntimeException('Invalid frame ID.');
        $dir = $this->root.($archived ? '/.quarantine' : '');
        $path = "$dir/$id.json";
        if (is_link($dir) || is_link($path) || !is_file($path)) throw new RuntimeException('Unsafe spool file.');
        $bytes = @file_get_contents($path,false,null,0,65537);
        if (!$bytes || strlen($bytes)>65536) throw new RuntimeException('Invalid record size.');
        $record = json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        if (!isset($record['frame_base64']) || !is_string($record['frame_base64'])) throw new RuntimeException('Missing frame.');
        $peer = $record['peer_callsign'] ?? '';
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]|-1[0-5])?$/D',$peer)) throw new RuntimeException('Invalid peer.');
        [$kind,$bids] = self::classify($record);
        $digest = hash('sha256',$bytes);
        $age = max(0,time()-(strtotime($record['received_at'] ?? '') ?: time()));
        $block = isset($this->references[$id]) ? 'pending frame' : $this->barrier($peer,$held);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $claim = $wpdb->get_row($wpdb->prepare("SELECT state,resolution FROM %i WHERE record_type='claim' AND frame_id=%s",
            CM_FIDO_FBB_Recovery_DB::table(),$id),ARRAY_A);
        self::dbCheck();
        if ($claim && $claim['state']!=='resolved') $block = $claim['resolution']==='cleanup_ready' ? 'certified for startup reconciliation' : 'claimed';
        $stored = 0;
        foreach ($bids as $bid) if (self::stored($bid,$peer)) ++$stored;
        $status = $block ?: ($archived ? 'archived' : 'review');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $restored = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE record_type='audit' AND frame_id=%s AND resolution='restored' LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(),$id));
        self::dbCheck();
        if (!$restored && !$claim && !$block && !$archived && empty($record['processed_at']) && $age>=86400 && in_array($kind,['Node banner','SABM'],true)) $status='archive candidate';
        if ($bids && !$block && !$archived && $stored===count($bids)) $status='storage verified, review frame';
        $eligible = !$restored && !$claim && !$block && !$archived && empty($record['processed_at']) && $age>=86400;
        $protocol = '';
        if ($eligible) {
            $raw = base64_decode($record['frame_base64'],true);
            $offset = 7*(2+count($record['digipeaters']));
            $ctrl = ord($raw[$offset]) & 0xef;
            if (strlen($raw)===$offset+1 && in_array($ctrl,[0x2f,0x43,0x63,0x0f],true)) {
                $protocol = 'empty link control';
            } elseif (($ctrl & 1)===0) {
                $pid=substr($raw,$offset+1,1);
                $text=substr($raw,$offset+2);
                if ($pid==="\xcf" && strlen($text)>20 && ord($text[19])===5 && ord($text[14])>0
                    && cm_fido_ax25_decode_address(substr($text,0,7)) && cm_fido_ax25_decode_address(substr($text,7,7))) {
                    $text=substr($text,20);
                } elseif ($pid!=="\xf0") $text='';
                // Require the entire command menu, including its terminator. A banner prefix is insufficient.
                $commands='(?:BBS|CONNECT|BYE|INFO|NODES|ROUTES|PORTS|USERS|MHEARD|GAMES|CHAT|SYSOP|RMS|DXA)';
                if ($kind==='Node banner' && preg_match('/^(?:(?:Connected to|Welcome to) [A-Z0-9:-]+ [a-zA-Z ,]{1,80}\r?Commands: *\r|<<Connected to [A-Z0-9-]+>> *\rEnter \'INFO\' for connection information or select from the menu below:\r[A-Z0-9:-]+} )BBS(?:,? '.$commands.'){3,20}(?: \(port #\))?\r$/D',$text)) $protocol='node command menu';
                if (preg_match('/^Welcome to [A-Z0-9-]+ - [A-R]{2}\d\d[a-x]{2}\d\d - \? for help\. *\r$/D',$text)) $protocol='locator greeting';
                if (preg_match('/^\[BPQ-[0-9.]+-[A-Z0-9]+\$\]\rHello [a-zA-Z ]{1,60}\. Latest Message is \d+, Last listed is \d+\rde [A-Z0-9-]+>\r$/D',$text)) $protocol='mailbox counters and prompt';
                if (preg_match('/^\[[A-Za-z0-9.]+-[A-Za-z0-9.-]+-[A-Za-z0-9]+\$\]\r>\r$/D',$text)) $protocol='SID and prompt';
                if ($kind==='Node banner' && preg_match('/^(?:Welcome to|Connected to) [A-Z0-9:-]{1,20}(?: node)?\r$/iD',$text)) $protocol='single greeting';
            }
        }
        if ($status==='archive candidate' && !$protocol) $status='review';
        return compact('eligible','protocol','id','peer','age','kind','status','stored','digest','archived','block')+
            ['proposals'=>count($bids),'source'=>$record['source'],'destination'=>$record['destination']];
    }

    public function rows(bool $archived=false,int $offset=0,int $limit=0,string $after=''): Generator
    {
        $dir=$this->root.($archived ? '/.quarantine' : '');
        if (is_link($dir)) throw new RuntimeException('Unsafe directory.');
        $paths=array_filter(glob($dir.'/*.json') ?: [],static fn($file)=>preg_match('/^\d{14}-[a-f0-9]{16}\.json$/D',basename($file)));
        if ($after !== '') {
            $paths=array_filter($paths,static fn($file)=>strcmp(basename($file,'.json'),$after)>0);
        }
        foreach (array_slice($paths,$offset,$limit ?: null) as $file) {
            $id = basename($file,'.json');
            if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D',$id)) continue;
            try { $row=$this->inspect($id,$archived); }
            catch (Throwable $error) { $row=['id'=>$id,'status'=>'invalid or unavailable','block'=>'review']; }
            yield $row;
        }
    }

    /** Only newly staged, unclaimed sign-on frames reach this parent callback. */
    public static function abandon(string $root,string $id,string $peer): int
    {
        if (!preg_match('/^\d{14}-[a-f0-9]{16}$/D',$id)) return 0;
        $path = "$root/$id.json";
        if (is_link($path) || !is_file($path)) return 0;
        $bytes = @file_get_contents($path,false,null,0,65537);
        if (!$bytes || strlen($bytes)>65536) return 0;
        try {
            $row=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
            if (($row['peer_callsign'] ?? '')!==$peer || self::classify($row)[0]!=='Node banner') return 0;
            return self::relocate($root,$id,false,hash('sha256',$bytes)) ? strlen($bytes) : 0;
        } catch (Throwable $e) { return 0; }
    }

    private static function relocate(string $root,string $id,bool $restore,string $digest): bool
    {
        $archive="$root/.quarantine";
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Hold the native spool lock during recovery checks and same-filesystem archive or restore.
        if (is_link($archive) || (!is_dir($archive) && !@mkdir($archive,0700)) || (fileperms($archive)&0077)) return false;
        $from="$root/$id.json";
        $to="$archive/$id.json";
        if ($restore) [$from,$to]=[$to,$from];
        clearstatcache();
        return !is_link($from) && is_file($from) && !is_link($to) && !file_exists($to)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Hold the native spool lock during recovery checks and same-filesystem archive or restore.
            && @hash_file('sha256',$from)===$digest && @rename($from,$to);
    }

    public static function audited(string $frame,string $digest,bool $restore,string $job): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
        $done=$wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE record_type='audit' AND frame_id=%s
            AND payload=%s AND resolution=%s AND resolution_note=%s LIMIT 1",CM_FIDO_FBB_Recovery_DB::table(),
            $frame,$digest,$restore ? 'restored' : 'archived','AX/IP spool maintenance '.$job));
        self::dbCheck();
        return (bool)$done;
    }

    private static function holdsSpoolLock(string $root, $lock): bool
    {
        $dir = stat($root);
        $held = fstat($lock);
        return $dir && $held && $dir['dev'] === $held['dev'] && $dir['ino'] === $held['ino']
            && flock($lock, LOCK_EX | LOCK_NB);
    }

    /** Delete only unchanged archived files, with the job and operator recorded before unlink. */
    public static function deleteArchived(string $root, string $id, string $digest, int $actor, $lock, string $job): bool
    {
        global $wpdb;
        $archive = "$root/.quarantine";
        if ($actor < 1 || !self::holdsSpoolLock($root, $lock) || is_link($archive)
            || !is_dir($archive) || (fileperms($archive) & 0077)) return false;
        $row = (new self($root))->inspect($id, true);
        $peer = $row['peer'];
        if ($row['block'] || $row['digest'] !== $digest || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) return false;
        $transaction = false;
        try {
            $fresh = (new self($root))->inspect($id, true, true);
            $path = "$archive/$id.json";
            if ($fresh['block'] || $fresh['peer'] !== $peer || $fresh['digest'] !== $digest
                || file_exists("$root/$id.json") || is_link("$root/$id.json")) return false;
            $now = gmdate('Y-m-d H:i:s');
            $table = CM_FIDO_FBB_Recovery_DB::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tie the spool decision and audit to the same database connection and peer lock.
            if ($wpdb->query('START TRANSACTION') === false) return false;
            $transaction = true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The verified archive supersedes the original pending spool inventory entry.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution='archive_delete_approved',
                resolved_by=%d,updated_at=%s,version=version+1 WHERE record_id=%s AND record_type='spool' AND state='unclaimed' AND payload=%s",
                $table, $actor, $now, hash('sha256', "spool:$root:$id:$digest"), $digest)) === false) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Keep an auditable authorization under the peer lock before deleting bytes.
            if ($wpdb->insert($table, ['record_id'=>bin2hex(random_bytes(32)),
                'record_type'=>'audit','state'=>'resolved','peer'=>$peer,'frame_id'=>$id,'resolution'=>'archive_delete_approved',
                'resolution_note'=>'AX/IP spool delete '.$job,'payload'=>$digest,'resolved_by'=>$actor,
                'created_at'=>$now,'updated_at'=>$now]) !== 1 || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit the audit before unlinking the confirmed archive.
            if ($wpdb->query('COMMIT') === false) return false;
            $transaction = false;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the exact digest-checked archived frame under both native locks.
            return !is_link($archive) && !is_link($path) && is_file($path) && @hash_file('sha256', $path) === $digest && @unlink($path);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An incomplete authorization leaves the archive in place.
            if ($transaction) $wpdb->query('ROLLBACK');
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
        }
    }

    public static function auditedDeletion(string $root, string $frame, string $digest, string $job): bool
    {
        global $wpdb;
        $archive = "$root/.quarantine";
        $path = "$archive/$frame.json";
        if (is_link($archive) || !is_dir($archive) || is_link($path) || file_exists($path)) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the specific deletion authorization before resuming an interrupted job.
        $approved = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE record_type='audit' AND frame_id=%s
            AND payload=%s AND resolution='archive_delete_approved' AND resolution_note=%s LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(), $frame, $digest, 'AX/IP spool delete '.$job));
        self::dbCheck();
        return (bool) $approved;
    }

    /** Re-read under both locks. Restore never replays the frame or clears a claim. */
    public static function move(string $root,string $id,string $digest,bool $restore,int $actor,bool $candidateOnly=false,$parentLock=null,bool $strict=false,string $job=''): bool
    {
        global $wpdb;
        if ($actor<1) return false;
        $lock=$parentLock ?? self::lock($root);
        if ($parentLock !== null && !self::holdsSpoolLock($root, $lock)) return false;
        $row=(new self($root))->inspect($id,$restore);
        $peer=$row['peer'];
        if ($row['block'] || $digest!==$row['digest'] || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) return false;
        $transaction=false;
        try {
            $fresh=(new self($root))->inspect($id,$restore,true);
            if (($strict && !$restore && !$fresh['protocol']) || $fresh['block'] || $fresh['digest']!==$digest || ($candidateOnly && $fresh['status']!=='archive candidate')
                || !CM_FIDO_FBB_Recovery_DB::canStartReceiver($peer)) return false;
            $table=CM_FIDO_FBB_Recovery_DB::table();
            $key=hash('sha256',"spool:$root:$id:$digest");
            $action=$restore ? 'restored' : 'archived';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            if ($wpdb->query('START TRANSACTION')===false) return false;
            $transaction=true;
            $now=gmdate('Y-m-d H:i:s');
            // Supersede earlier startup archive decisions so a restore survives restart.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck live claims, storage and recovery holds before allowing a spool move.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution=%s,version=version+1,
                resolved_by=%d,updated_at=%s WHERE record_id=%s AND record_type='spool' AND payload=%s",
                $table,$action,$actor,$now,$key,$digest))===false) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Recheck live claims, storage and recovery holds before allowing a spool move.
            if ($wpdb->insert($table,['record_id'=>bin2hex(random_bytes(32)),'record_type'=>'audit','state'=>'resolved',
                'peer'=>$peer,'frame_id'=>$id,'resolution'=>$action,'resolution_note'=>trim('AX/IP spool maintenance '.$job),
                'payload'=>$digest,'resolved_by'=>$actor,'created_at'=>$now,'updated_at'=>$now])!==1
                || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer) || !self::relocate($root,$id,$restore,$digest)) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            if ($wpdb->query('COMMIT')===false) {
                self::relocate($root,$id,!$restore,$digest);
                return false;
            }
            $transaction=false;
            return true;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            if ($transaction) $wpdb->query('ROLLBACK');
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Hold the native spool lock during recovery checks and same-filesystem archive or restore.
            if ($parentLock===null) fclose($lock);
        }
    }
}
