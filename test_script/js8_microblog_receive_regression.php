<?php
/** Isolated SQLite-backed parser/storage/worker fixture. No RF or live WordPress. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
if (!class_exists('SQLite3')) {
    fwrite(STDERR, "This offline fixture requires the PHP SQLite3 extension.\n");
    exit(1);
}
// Never consult the installed worker's private state or archives.
$state = sys_get_temp_dir() . '/cm-fido-microblog-test-' . bin2hex(random_bytes(8));
define('CM_FIDO_JS8_STATE_DIR', $state);
define('CM_FIDO_RADIO_ARCHIVE_DIR', $state . '/archive');
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', $state . '/message-log');
function __($s,$d='') { return $s; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function wp_html_excerpt($s,$n) { return substr($s,0,$n); }
function wp_json_encode($v) { return json_encode($v); }
class WP_Error { public function __construct(public $code, public $message) {} }
$options = ['cm_fido_js8_microblog_receive'=>'1','general'=>['enable_packet_mail'=>true],
    'cm_fido_packet_mail_config'=>['nodecall'=>'KO4YAW-7']];
function get_option($key,$default=false) { return $GLOBALS['options'][$key] ?? $default; }
class CM_FIDO_Settings { const OPTION_NAME='general'; }
class CM_FIDO_Packet_Mail_Settings { const OPTION_NAME='cm_fido_packet_mail_config'; }
class CM_FIDO_Packet_Bulletins {
    public static function bulletin_reads_table(): string { return 'reads'; }
    public static function user_can_compose_bulletins(int $user): bool { return $user===1; }
    public static function areas_table(): string { return 'areas'; }
    public static function bulletins_table(): string { return 'bulletins'; }
}
class CM_FIDO_JS8_Queries {
    public static function observe(...$args): void {}
    public static function operator($user,$packet): string { return $user===1 ? 'KO4YAW' : ''; }
    public static function stationCall(array $settings): string { return explode('-', strtoupper(trim((string) ($settings['nodecall'] ?? ''))), 2)[0]; }
    public static function station(): string { return self::stationCall(get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, [])); }
    public static function ports(): array { return []; }
}
require __DIR__ . '/../includes/class-cm-fido-kiss-port-settings.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../includes/class-cm-fido-js8-relay-outbox.php';
require __DIR__ . '/../includes/class-cm-fido-js8-tx-queue.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';

final class MicroblogDB
{
    public SQLite3 $db;
    public string $options = 'options';
    public bool $failInsert = false;
    public int $insert_id = 0;
    public function __construct() {
        $this->db = new SQLite3(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec('CREATE TABLE reads (bulletin_id INTEGER,user_id INTEGER)');
        $this->db->exec('CREATE TABLE options (option_name TEXT PRIMARY KEY,option_value TEXT)');
        $this->db->exec('CREATE TABLE areas (id INTEGER PRIMARY KEY,area_tag TEXT UNIQUE,display_name TEXT,enabled INTEGER,js8_enabled INTEGER,next_message_number INTEGER,created_at TEXT,updated_at TEXT)');
        $this->db->exec('CREATE TABLE bulletins (id INTEGER PRIMARY KEY,area_id INTEGER,message_number INTEGER,bid_key TEXT UNIQUE,message_type TEXT,from_field TEXT,to_area TEXT,at_route TEXT,subject TEXT,message_date TEXT,message_date_utc TEXT,message_date_source TEXT,body TEXT,raw_headers TEXT,raw_message BLOB,source_map_peer TEXT,source_bbs TEXT,received_at TEXT,created_at TEXT,UNIQUE(area_id,message_number))');
    }
    public function prepare(string $sql,...$args): string {
        $i=0;
        $result=preg_replace_callback('/%[isd]/',static function($m) use (&$i,$args) {
            $v=$args[$i++];
            return match($m[0]) { '%i'=>'"'.str_replace('"','""',(string)$v).'"','%d'=>(string)(int)$v, '%s'=>"'".SQLite3::escapeString((string)$v)."'" };
        },$sql);
        if ($i!==count($args)) throw new RuntimeException('placeholder mismatch');
        return $result;
    }
    private function translate(string $sql): string {
        return str_replace(['START TRANSACTION','INSERT IGNORE',' FOR UPDATE'],['BEGIN IMMEDIATE','INSERT OR IGNORE',''],$sql);
    }
    public function query(string $sql): int {
        $this->db->exec($this->translate($sql)); return $this->db->changes();
    }
    public function get_row(string $sql): ?object {
        $r=$this->db->query($this->translate($sql))->fetchArray(SQLITE3_ASSOC);
        return $r===false?null:(object)$r;
    }
    public function get_results(string $sql): array {
        $result=$this->db->query($this->translate($sql)); $rows=[];
        while ($row=$result->fetchArray(SQLITE3_ASSOC)) $rows[]=(object)$row;
        return $rows;
    }
    public function get_var(string $sql): mixed { return $this->db->querySingle($this->translate($sql)); }
    public function update(string $table,array $data,array $where): int {
        $set=implode(',',array_map(static fn($k)=>'"'.$k.'"=%s',array_keys($data)));
        $cond=implode(' AND ',array_map(static fn($k)=>'"'.$k.'"=%s',array_keys($where)));
        return $this->query($this->prepare('UPDATE %i SET '.$set.' WHERE '.$cond,$table,...array_merge(array_values($data),array_values($where))));
    }
    public function insert(string $table,array $data): int|false {
        if ($this->failInsert) return false;
        $cols=implode(',',array_keys($data));
        $written=$this->query($this->prepare('INSERT INTO %i ('.$cols.') VALUES ('.implode(',',array_fill(0,count($data),'%s')).')',$table,...array_values($data)));
        $this->insert_id=$this->db->lastInsertRowID(); return $written;
    }
}
$wpdb = new MicroblogDB();
$count=0;
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['count'];
}
$now=1797800000;
$time=$now-60;
$code=CM_FIDO_JS8_Microblog::encodeTime($time);
check(is_string($code) && strtr((string)$time,'1234567890','ABCDEFGHIJ')===$code,'reference timestamp vector');
check(CM_FIDO_JS8_Microblog::decodeTime($code,$now)===$time,'reference timestamp round trip');
check(CM_FIDO_JS8_Microblog::decodeTime('JABCDEFGHI',$now)===null && CM_FIDO_JS8_Microblog::decodeTime(CM_FIDO_JS8_Microblog::encodeTime($now+301),$now)===null,'reject malformed and excessive future timestamp');
$frame=static fn(string $payload,string $from='W8NAL',string $to='@BLOG',string $type='RX.DIRECTED',string $command=' '): array =>
    ['type'=>$type,'value'=>$payload,'params'=>['FROM'=>$from,'TO'=>$to,'CMD'=>$command,'TEXT'=>$to.'  '.$payload.' ♢','DIAL'=>7078000,'OFFSET'=>906,'FREQ'=>7078906,'SPEED'=>0]];
$parse=static fn(array $f)=>CM_FIDO_JS8_Microblog::event($f,'@BLOG','KO4YAW',$now);
$post=$parse($frame("POST $code GOOD EVENING"));
check($post!==null && $post['author']==='W8NAL' && $post['sender']==='W8NAL','original broadcast');
check(CM_FIDO_JS8_Microblog::encodePost('W8NAL','W8NAL',$time,'GOOD EVENING')==="POST $code GOOD EVENING",'original post encoder');
check(CM_FIDO_JS8_Microblog::encodePost('W8NAL','K9ROB',$time,'GOOD EVENING')==="POST W8NAL $code GOOD EVENING",'relay encoder');
check(CM_FIDO_JS8_Microblog::encodePost('W8NAL','K9ROB',$time,'BAD..TEXT')===null,'encoder rejects incomplete marker');
$relay=$parse($frame("POST W8NAL  $code GOOD EVENING",'K9ROB','KO4YAW'));
check($relay!==null && $relay['author']==='W8NAL' && $relay['sender']==='K9ROB','reference directed third-party reply with extra whitespace');
check($parse($frame("POST $code GOOD EVENING",'W8NAL','KO4YAW'))!==null,'directed original reply');
foreach ([$frame('POST?'),$frame("POST $code HELLO",'W8NAL','@OTHER'),$frame("POST $code HELLO",'KO4YAW'),
    $frame("POST $code HELLO",'W8NAL','@BLOG','RX.ACTIVITY'),$frame("POST $code HELLO",'W8NAL','@BLOG','RX.DIRECTED','MSG'),
    $frame("POST $code SOME..TEXT"),$frame("POST $code"),$frame("POST $code ".str_repeat('A',1025)),
    $frame("POST INVALIDABC HI"),$frame("POST $code HELLO",'INVALID'),
    array_replace_recursive($frame("POST $code HELLO"),['params'=>['TEXT'=>"@BLOG POST $code NO EOT"]])] as $bad) {
    check($parse($bad)===null,'reject invalid/partial/unrelated input');
}
check(CM_FIDO_JS8_Microblog::bid($post)===CM_FIDO_JS8_Microblog::bid($relay),'same identity across sender/group/direct destination');
check(CM_FIDO_JS8_Microblog::store($post,7,$now)==='unavailable','no RF-created area');
check(CM_FIDO_JS8_Microblog::ensureArea() && CM_FIDO_JS8_Microblog::ensureArea(),'idempotent admin area setup');
check((int)$wpdb->get_var('SELECT js8_enabled FROM areas')===0,'ordinary JS8 read remains opt-in');
check(CM_FIDO_JS8_Microblog::store($post,7,$now)==='stored','first bulletin stored');
$row=$wpdb->get_row('SELECT * FROM bulletins');
check($row->to_area==='MICROBLOG' && $row->body==='GOOD EVENING' && $row->from_field==='W8NAL','normal bulletin record');
check($row->message_date_utc===gmdate('Y-m-d H:i:s',$time) && $row->received_at===gmdate('Y-m-d H:i:s',$now),'separate source and receive dates');
check(str_contains($row->raw_headers,'X-JS8-Port: 7') && str_contains($row->raw_headers,'X-JS8-Band: 40m') && str_contains($row->raw_headers,'unverified RF claim'),'provenance');
check(CM_FIDO_JS8_Microblog::store($relay,8,$now)==='duplicate','cross-port repeated/relayed post ignored');
check(CM_FIDO_JS8_Microblog::store(array_replace($relay,['body'=>'CHANGED']),8,$now)==='conflict','same identity conflicting text ignored');
check((int)$wpdb->get_var('SELECT next_message_number FROM areas')===2,'duplicates do not consume area number');
$new=$parse($frame('POST '.CM_FIDO_JS8_Microblog::encodeTime($time+1).' NEW POST'));
$wpdb->failInsert=true;
check(CM_FIDO_JS8_Microblog::store($new,7,$now)==='error' && (int)$wpdb->get_var('SELECT next_message_number FROM areas')===2,'failed insert rolls back numbering');
$wpdb->failInsert=false;
check(CM_FIDO_JS8_Microblog::store($new,7,$now)==='stored','new timestamp receives new bulletin');
$wpdb->query('UPDATE areas SET enabled=0');
check(!CM_FIDO_JS8_Microblog::ensureArea() && CM_FIDO_JS8_Microblog::store($post,7,$now)==='unavailable','disabled existing area preserved');
$wpdb->query('UPDATE areas SET enabled=1');
$sanitize=new ReflectionMethod(CM_FIDO_KISS_Port_Settings::class,'sanitize');
$form=['driver'=>'js8','host'=>'localhost','id'=>'RF','portnum'=>'7','js8_tcpport'=>'2442','enabled'=>'1','js8_listen_only'=>'1'];
$card=$sanitize->invoke(null,$form);
check($card['js8_auto_enabled'] && $card['js8_allcall'] && $card['js8_allcall_call']
    && $card['js8_allcall_msgs'] && $card['js8_allcall_cooldown'] === 30, 'AUTO and ALLCALL defaults');
$disabled=$sanitize->invoke(null,$form+['js8_auto_enabled'=>'0','js8_allcall'=>'0','js8_allcall_cooldown'=>'45']);
$preserved=$sanitize->invoke(null,$form,$disabled);
check(!$preserved['js8_auto_enabled'] && !$preserved['js8_allcall'] && $preserved['js8_allcall_cooldown']===45,
    'port saves preserve explicit AUTO and ALLCALL opt-outs');
check(is_array($card) && !$card['js8_microblog_receive'] && $card['js8_microblog_group']==='@BLOG','port defaults off @BLOG');
$warnings = [];
$invalid = $sanitize->invokeArgs(null, [$form+['js8_microblog_group'=>'@ALLCALL'], $card, &$warnings]);
check(is_array($invalid) && $invalid['js8_microblog_group']==='@BLOG'
    && str_contains(implode(' ', $warnings), 'microblog group'), 'reserved group rejected with field-specific warning and valid group retained');
$card=$sanitize->invoke(null,$form+['js8_microblog_receive'=>'1','js8_microblog_group'=>'@blog']);
check($card['js8_microblog_receive'] && $card['js8_microblog_group']==='@BLOG' && $card['listen_only'],'save port opt-in, normalized group and listen-only');
$worker=new CM_FIDO_JS8_Port($card,[],[],'KO4YAW',7);
$read=new ReflectionMethod($worker,'receive');
$read->invoke($worker,json_encode(['type'=>'RX.ACTIVITY','value'=>'W8NAL: TEST','params'=>[]]),$now);
$read->invoke($worker,json_encode(['type'=>'RX.DIRECTED','value'=>'W8NAL: TEST','params'=>[]]),$now);
check($worker->status()['received_frames']===1,'JS8Call counts activity, not directed command duplicates');
$third=$frame('POST '.CM_FIDO_JS8_Microblog::encodeTime($time+2).' THIRD POST');
$read->invoke($worker,json_encode($third),$now);
check((int)$wpdb->get_var('SELECT COUNT(*) FROM bulletins')===2,'worker starts fail closed');
$worker->heartbeatTick($now,$card+['microblog_area_enabled'=>false],false);
$read->invoke($worker,json_encode($third),$now);
check((int)$wpdb->get_var('SELECT COUNT(*) FROM bulletins')===2,'master opt-out blocks receive');
$worker->heartbeatTick($now,$card+['microblog_area_enabled'=>true],false);
$read->invoke($worker,json_encode($third),$now);
check((int)$wpdb->get_var('SELECT COUNT(*) FROM bulletins')===3,'worker stores in Listen only');
check(str_contains(implode("\n",array_column($worker->monitor()['events'],'js8')),'Microblog stored: W8NAL'),'console storage result');
$worker->heartbeatTick($now,array_replace($card,['js8_microblog_receive'=>false,'microblog_area_enabled'=>true]),false);
$read->invoke($worker,json_encode($frame('POST '.CM_FIDO_JS8_Microblog::encodeTime($time+3).' FOURTH POST')),$now);
check((int)$wpdb->get_var('SELECT COUNT(*) FROM bulletins')===3,'live per-port opt-out');
check(!$card['js8_microblog_announce'] && !$card['js8_microblog_direct_reply'] && !$card['js8_microblog_group_reply'] && !$card['js8_microblog_share_other'],'new flags opt in');
check(str_contains(CM_FIDO_JS8_Microblog::publish(2,0,0,'NO'),'requires'),'unapproved publisher rejected');
check(str_contains(CM_FIDO_JS8_Microblog::publish(1,0,0,str_repeat('A',121)),'120'),'overlong post rejected');
check(str_contains(CM_FIDO_JS8_Microblog::publish(1,0,0,"BAD\nTEXT"),'120'),'multiline rejected');
check(str_contains(CM_FIDO_JS8_Microblog::publish(1,0,0,'hello from BBS'),'saved locally'),'verified local publish even with no port');
$local=CM_FIDO_JS8_Microblog::rows(1,'KO4YAW',false,0,true)[0];
check($local->body==='HELLO FROM BBS' && $local->source_map_peer==='@LOCALBLOG','wire uppercase and trusted origin');
check(count(CM_FIDO_JS8_Microblog::rows(1,'W8NAL'))===3,'author filter');
$wpdb->query('INSERT INTO reads VALUES ('.(int)$local->id.',1)');
check(count(CM_FIDO_JS8_Microblog::rows(1,'KO4YAW',true))===0,'unread filter');
$direct=CM_FIDO_JS8_Microblog::queryEvent($frame('POST?','W8NAL','KO4YAW'),'@BLOG','KO4YAW');
$group=CM_FIDO_JS8_Microblog::queryEvent($frame('POST? W8NAL','K9ROB'),'@BLOG','KO4YAW');
check($direct['author']==='KO4YAW' && !$direct['group_query'],'direct latest query');
check($group['author']==='W8NAL' && $group['group_query'],'named group query');
check(CM_FIDO_JS8_Microblog::queryEvent($frame('POST?','W8NAL','@OTHER'),'@BLOG','KO4YAW')===null,'unrelated group ignored');
check(CM_FIDO_JS8_Microblog::queryEvent($frame('POST? BAD','W8NAL','@BLOG'),'@BLOG','KO4YAW')===null,'invalid author ignored');
$tx=array_replace($card,['listen_only'=>false,'microblog_area_enabled'=>true,'js8_microblog_direct_reply'=>true,'js8_microblog_group_reply'=>true,'js8_microblog_announce'=>true]);
check(CM_FIDO_JS8_Microblog::replyAllowed($tx,7,$direct,'KO4YAW'),'direct opt in');
check(!CM_FIDO_JS8_Microblog::replyAllowed($tx,7,$group,'KO4YAW'),'named other blocked by default');
$tx['js8_microblog_share_other']=true;
check(CM_FIDO_JS8_Microblog::replyAllowed($tx,7,$group,'KO4YAW'),'explicit named other sharing');
check(str_starts_with(CM_FIDO_JS8_Microblog::reply($direct,'KO4YAW'),'W8NAL POST '),'own reply wire format');
check(str_starts_with(CM_FIDO_JS8_Microblog::reply($group,'KO4YAW'),'K9ROB POST W8NAL '),'named reply wire format');
$payload=CM_FIDO_JS8_Microblog::payload($local,'KO4YAW');
check(CM_FIDO_JS8_Microblog::announcementAllowed($tx,7,(int)$local->message_number,'KO4YAW','@BLOG',$payload),'authorized local announcement');
check(!CM_FIDO_JS8_Microblog::announcementAllowed($tx,7,(int)$local->message_number,'KO4YAW','@BLOG','POST forged'),'reject changed payload');
$wpdb->query("INSERT INTO options VALUES ('cm_fido_js8_blog_hold_7','1')");
check(!CM_FIDO_JS8_Microblog::replyAllowed($tx,7,$direct,'KO4YAW') && !CM_FIDO_JS8_Microblog::announcementAllowed($tx,7,(int)$local->message_number,'KO4YAW','@BLOG',$payload),'hold blocks replies and announcement');
$wpdb->query('DELETE FROM options');
check(!CM_FIDO_JS8_Microblog::replyAllowed(array_replace($tx,['listen_only'=>true]),7,$direct,'KO4YAW'),'listen-only blocks replies');
$txWorker=new CM_FIDO_JS8_Port($tx,[],[],'KO4YAW',7);
$txWorker->heartbeatTick($now,$tx,false);
$receiveQuery=new ReflectionMethod($txWorker,'receiveQuery');
$getBlog=new ReflectionProperty($txWorker,'blogQuery');
$incoming=$frame('POST? W8NAL','K9ROB');
$incoming['params']['SNR']=-10;
$receiveQuery->invoke($txWorker,$incoming,$incoming['params'],$now);
$pending=$getBlog->getValue($txWorker);
check($pending['command']==='BLOG' && $pending['not_before'] >= $now+15 && $pending['not_before'] <= $now+45,'worker group reply waits one to three normal slots');
check((new ReflectionProperty($txWorker,'query'))->getValue($txWorker)===null,'blog reply does not occupy ordinary query slot');
$txWorker->heartbeatTick($now+1,array_replace($tx,['js8_microblog_group_reply'=>false]),false);
check($getBlog->getValue($txWorker)===null,'disable group reply cancels pending request');
$receiveQuery->invoke($txWorker,$incoming,$incoming['params'],$now+2);
check($getBlog->getValue($txWorker)===null,'group reply rate limit');
// JS8Net phases A-D: no sockets, hardware, or live WordPress.
require __DIR__ . '/../worker/class-cm-fido-js8net-port.php';
$prior = array_replace($card, ['listen_only'=>0,'js8_heartbeat_interval'=>15,
    'js8_console_local_time'=>true,'js8_response_owner'=>'bbs','js8_response_confirmation'=>'old-endpoint',
    'js8_relay'=>array_replace($card['js8_relay'], ['from'=>true,'forward'=>true,'native_off'=>true])]);
$netForm=['driver'=>'js8net','host'=>'192.168.2.200','id'=>'RF','portnum'=>'7','js8net_tcpport'=>'18081','enabled'=>'1'];
$warnings=[];
$net=$sanitize->invokeArgs(null,[$netForm,$prior,&$warnings]);
check(is_array($net) && $net['listen_only'] && !$net['js8_saved_listen_only'] && $net['js8_heartbeat_interval']===15
    && $net['js8_relay']===$prior['js8_relay'] && $net['js8_microblog_receive'] && !isset($net['js8_response_confirmation']),
    'switch to JS8Net preserves saved policy, forces RX, drops endpoint attestation');
$warnings=[];
$back=$sanitize->invokeArgs(null,[$form,$net,&$warnings]);
check(is_array($back) && !$back['listen_only'] && $back['js8_heartbeat_interval']===15 &&
    $back['js8_microblog_receive'] && $back['js8_response_owner']==='conservative'
    && !$back['js8_relay']['from'] && $back['js8_restore_relay']['forward']
    && !isset($back['js8_response_confirmation']),'return to JS8Call restores preferences but needs fresh consent');
check(CM_FIDO_JS8_Groups::endpoint($net)!==CM_FIDO_JS8_Groups::endpoint(array_replace($net,['driver'=>'js8'])),
    'backend-specific group snapshots');
$at=strtotime('2026-12-23 12:00:20 UTC');
$evt=static fn(string $data,int $bits,int $utc,int $freq=1500,int $mode=0): array =>
    ['type'=>'decoded','data'=>$data,'frame_type'=>$bits,'utc'=>$utc,'frequency'=>$freq,'mode'=>$mode,'snr'=>-12];
$norm=static fn(array $e): ?array => CM_FIDO_JS8Net_Receive::frame($e,7078000,$at);
$join=new CM_FIDO_JS8Net_Receive();
check($join->push($norm($evt('W8NAL @BLOG POST',1,120000)),$at)===null,'first frame not complete');
$assembled=$join->push($norm($evt('ABCDEFGHIA HELLO',2,120015,1501)),$at);
check($assembled['observation_only'] && $assembled['params']['FROM']==='W8NAL'
    && $assembled['params']['TEXT']==='@BLOG POST ABCDEFGHIA HELLO','contiguous, drift-tolerant assembly');
check(CM_FIDO_JS8_Microblog::event($assembled,'@BLOG','KO4YAW',$at)===null,'unverified assembly cannot create blog bulletin');
check($join->push($norm($evt('ABCDEFGHIA HELLO',2,120015,1501)),$at)===null,'duplicate last frame ignored');
$join->clear();
check($join->push($norm($evt('W8NAL @BLOG POST',1,115930)),$at)===null &&
    $join->push($norm($evt('MISSING',2,120015)),$at)===null,'missing slots cannot assemble');
$join->clear();
check($join->push($norm($evt('W8NAL @BLOG POST',1,120000,1498)),$at)===null &&
    $join->push($norm($evt('K9ROB @BLOG POST',1,120000,1502)),$at)===null &&
    $join->push($norm($evt('AMBIGUOUS',2,120015,1500)),$at)===null,'ambiguous drift rejected');
check(CM_FIDO_JS8Net_Receive::slot(235959,strtotime('2026-12-24 00:00:03 UTC'))===strtotime('2026-12-23 23:59:59 UTC'),'UTC midnight');
check($norm($evt("BAD\nTEXT",3,120015))===null,'reject control characters');
$nw=new CM_FIDO_JS8Net_Port($net,[],[],'KO4YAW');
$rx=new ReflectionMethod($nw,'receive');
$inject=static fn(array $e)=>$rx->invoke($nw,json_encode($e),$at);
$inject(['type'=>'hello','callsign'=>'KO4YAW','grid'=>'DM79','history'=>[$evt('W8NAL: @HB HEARTBEAT FM19',3,120000)],'rig'=>['online'=>true]]);
check(!$nw->supportsTransmit() && $nw->status()['listen_only'] && !$nw->stations(),'hello history never replayed');
check($nw->status()['received_frames']===0,'JS8Net history does not count as live receive');
$inject(['type'=>'rig_state','online'=>true,'rx_frequency'=>7078000,'ptt'=>false]);
$inject($evt('W8NAL: @HB HEARTBEAT FM19',3,120015));
check($nw->status()['received_frames']===1,'JS8Net counts a normalized live frame');
check(count($nw->stations())===1 && array_values($nw->stations())[0]['grid']==='FM19','heartbeat populates map');
$inject($evt('K9ROB @BLOG POST',1,120000,1700));
$inject($evt($code.' PASSIVE',2,120015,1700));
check(count($nw->groups($at-3600,$at)['rows'])===1 && count($nw->activity($at-3600))===2,'passive group and activity snapshots');
check($nw->status()['beacon_types']===[] && str_contains(implode(' ',array_column($nw->monitor()['events'],'js8')),'observation only'),
    'no TX capability and monitor labels assembly');
echo "PASS $count microblog receive and publish checks\n";
