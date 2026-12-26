<?php
declare(strict_types=1);
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/worker/cm-fido-ax25-frame.php';
require_once dirname(__DIR__).'/worker/class-cm-fido-fbb-recovery-db.php';
require_once __DIR__.'/class-cm-fido-axip-spool-control.php';

/** Read-only inventory. Only the maintenance operation may move historical records. */
final class CM_FIDO_AXIP_Inventory
{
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
        $handle = @fopen($root,'r');
        if (!$handle || !flock($handle,($worker ? LOCK_SH : LOCK_EX)|LOCK_NB)) {
            throw new RuntimeException('Stop the AX/IP worker before moving spool files.');
        }
        return $handle;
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
            $free = $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)',$lock));
            self::dbCheck();
            if ((int)$free!==1) return $this->barriers[$peer]='active owner';
        }
        // Do not run schema installation from the read-only CLI or admin view.
        $json=$wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND record_type='checkpoint' AND state<>'resolved' LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(),$peer));
        self::dbCheck();
        $checkpoint=$json===null ? null : json_decode($json,true,64,JSON_THROW_ON_ERROR);
        if ($json!==null && (!is_array($checkpoint) || ($checkpoint['peer'] ?? '')!==$peer)) return 'invalid checkpoint';
        if ($checkpoint && self::incomplete($checkpoint)) return $this->barriers[$peer]='database checkpoint';
        $blocked = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE peer=%s AND
            ((record_type='claim' AND state='claimed') OR (record_type='intent' AND (state='uncertain' OR resolution='do_not_retry'))
            OR (record_type IN ('outbound','restart') AND state<>'resolved')) LIMIT 1",CM_FIDO_FBB_Recovery_DB::table(),$peer));
        self::dbCheck();
        if ($blocked) return $this->barriers[$peer]='pending recovery';
        $pending = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE source_map_peer=%s AND state='receiving' LIMIT 1",
            CM_FIDO_Packet_Bulletins::bids_table(),$peer));
        self::dbCheck();
        return $this->barriers[$peer]=$pending ? 'receiving BID' : '';
    }

    private static function stored(string $bid,string $peer): bool
    {
        global $wpdb;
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
        $claim = $wpdb->get_row($wpdb->prepare("SELECT state,resolution FROM %i WHERE record_type='claim' AND frame_id=%s",
            CM_FIDO_FBB_Recovery_DB::table(),$id),ARRAY_A);
        self::dbCheck();
        if ($claim && $claim['state']!=='resolved') $block = $claim['resolution']==='cleanup_ready' ? 'certified for startup reconciliation' : 'claimed';
        $stored = 0;
        foreach ($bids as $bid) if (self::stored($bid,$peer)) ++$stored;
        $status = $block ?: ($archived ? 'archived' : 'review');
        $restored = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE record_type='audit' AND frame_id=%s AND resolution='restored' LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(),$id));
        self::dbCheck();
        if (!$restored && !$claim && !$block && !$archived && empty($record['processed_at']) && $age>=86400 && in_array($kind,['Node banner','SABM'],true)) $status='archive candidate';
        if ($bids && !$block && !$archived && $stored===count($bids)) $status='storage verified, review frame';
        return compact('id','peer','age','kind','status','stored','digest','archived','block')+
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
        if (is_link($archive) || (!is_dir($archive) && !@mkdir($archive,0700)) || (fileperms($archive)&0077)) return false;
        $from="$root/$id.json";
        $to="$archive/$id.json";
        if ($restore) [$from,$to]=[$to,$from];
        clearstatcache();
        return !is_link($from) && is_file($from) && !is_link($to) && !file_exists($to)
            && @hash_file('sha256',$from)===$digest && @rename($from,$to);
    }

    /** Re-read under both locks. Restore never replays the frame or clears a claim. */
    public static function move(string $root,string $id,string $digest,bool $restore,int $actor,bool $candidateOnly=false): bool
    {
        global $wpdb;
        if ($actor<1) return false;
        $lock=self::lock($root);
        $row=(new self($root))->inspect($id,$restore);
        $peer=$row['peer'];
        if ($row['block'] || $digest!==$row['digest'] || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) return false;
        $transaction=false;
        try {
            $fresh=(new self($root))->inspect($id,$restore,true);
            if ($fresh['block'] || $fresh['digest']!==$digest || ($candidateOnly && $fresh['status']!=='archive candidate')
                || !CM_FIDO_FBB_Recovery_DB::canStartReceiver($peer)) return false;
            $table=CM_FIDO_FBB_Recovery_DB::table();
            $key=hash('sha256',"spool:$root:$id:$digest");
            $action=$restore ? 'restored' : 'archived';
            if ($wpdb->query('START TRANSACTION')===false) return false;
            $transaction=true;
            $now=gmdate('Y-m-d H:i:s');
            // Supersede earlier startup archive decisions so a restore survives restart.
            if ($wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution=%s,version=version+1,
                resolved_by=%d,updated_at=%s WHERE record_id=%s AND record_type='spool' AND payload=%s",
                $table,$action,$actor,$now,$key,$digest))===false) return false;
            if ($wpdb->insert($table,['record_id'=>bin2hex(random_bytes(32)),'record_type'=>'audit','state'=>'resolved',
                'peer'=>$peer,'frame_id'=>$id,'resolution'=>$action,'resolution_note'=>'AX/IP spool maintenance',
                'payload'=>$digest,'resolved_by'=>$actor,'created_at'=>$now,'updated_at'=>$now])!==1
                || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer) || !self::relocate($root,$id,$restore,$digest)) return false;
            if ($wpdb->query('COMMIT')===false) {
                self::relocate($root,$id,!$restore,$digest);
                return false;
            }
            $transaction=false;
            return true;
        } finally {
            if ($transaction) $wpdb->query('ROLLBACK');
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
            fclose($lock);
        }
    }
}
