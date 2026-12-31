<?php
declare(strict_types=1);

// Exercise the actual prepared queries against an isolated database. SQLite
// supplies the equivalent CONCAT/FIND_IN_SET functions used by these queries.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', sys_get_temp_dir() . '/js8-hb-offer-' . bin2hex(random_bytes(8)));
require __DIR__ . '/../includes/class-cm-fido-js8-mail.php';
require __DIR__ . '/../includes/class-cm-fido-js8-bulletins.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../worker/class-cm-fido-js8-port.php';

function check(bool $result, string $label): void
{
    if (!$result) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . "\n";
}

final class TestDatabase
{
    public SQLite3 $db;
    public string $usermeta = 'usermeta';
    public string $options = 'options';

    public function __construct()
    {
        $this->db = new SQLite3(':memory:');
        $this->db->enableExceptions(true);
        $this->db->createFunction('CONCAT', static fn(...$parts) => implode('', $parts));
        $this->db->createFunction('FIND_IN_SET', static function ($id, $list): int {
            $index = array_search((string) $id, explode(',', $list), true);
            return $index === false ? 0 : $index + 1;
        }, 2);
    }

    public function prepare(string $sql, ...$args): string
    {
        $sql = str_replace('LEFT(mail.bid_key,7)', 'substr(mail.bid_key,1,7)', $sql);
        $i = 0;
        $prepared = preg_replace_callback('/%[isd]/', function ($match) use (&$i, $args): string {
            if (!array_key_exists($i, $args)) {
                throw new RuntimeException('Missing prepared argument');
            }
            $value = $args[$i++];
            return match ($match[0]) {
                '%i' => '"' . str_replace('"', '""', (string) $value) . '"',
                '%d' => (string) (int) $value,
                '%s' => "'" . SQLite3::escapeString((string) $value) . "'",
            };
        }, $sql);
        if ($i !== count($args)) {
            throw new RuntimeException('Extra prepared argument');
        }
        return $prepared;
    }
    public function query(string $sql): int
    {
        $this->db->exec($sql);
        return $this->db->changes();
    }
    public function get_row(string $sql): ?object
    {
        $row = $this->db->query($sql)->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : (object) $row;
    }
    public function get_var(string $sql): mixed { return $this->db->querySingle($sql); }
    public function get_results(string $sql): array
    {
        $result = $this->db->query($sql);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = (object) $row;
        }
        return $rows;
    }
    public function get_col(string $sql): array
    {
        return array_map(static fn($row) => array_values((array) $row)[0], $this->get_results($sql));
    }
}

final class CM_FIDO_Packet_Bulletins
{
    public static function reader_id(int $user, int $packet): int { return $user; }
    public static function deferred_table(): string { return 'mail'; }
    public static function areas_table(): string { return 'areas'; }
    public static function bulletins_table(): string { return 'bulletins'; }
}
final class CM_FIDO_Packet_Users
{
    public static function resolve_personal_recipient(string $call): array
    {
        $user = ['KO4YAW' => 1, 'XX9XXX' => 2][$call] ?? 0;
        return ['user_id' => $user, 'status' => $user ? 'approved' : 'unknown'];
    }
    public static function terminal_profile(int $user): ?object
    {
        $sender=self::approved_sender_for_user($user);
        return $sender['callsign'] ? (object)$sender : null;
    }
    public static function approved_sender_for_user(int $user): array
    {
        return ['callsign' => [1 => 'KO4YAW', 2 => 'XX9XXX'][$user] ?? ''];
    }
    public static function personal_message_body(string $body): string { return $body; }
}
function remove_accents(string $s): string { return $s; }
function home_url(string $path): string { return 'https://example.test' . $path; }
function wp_parse_url(string $url, int $part): mixed { return parse_url($url, $part); }
function current_user_can(string $capability): bool { return $capability === 'manage_options'; }
function check_admin_referer(string $action): void {}
function wp_unslash(mixed $value): mixed { return $value; }
function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function get_current_user_id(): int { return 1; }
function __(string $s, string $domain): string { return $s; }
function set_transient(string $key, mixed $value, int $duration): void {}
function wp_json_encode($data): string { return json_encode($data); }
function get_transient($key) { return false; }
function admin_url(string $url): string { return $url; }
function wp_safe_redirect(string $url, int $code = 302): void { throw new RuntimeException('redirect'); }

$wpdb = new TestDatabase();
$wpdb->db->exec("CREATE TABLE mail (id INTEGER PRIMARY KEY, message_type TEXT, recipient_user_id INT, recipient_status TEXT,
recipient_callsign TEXT, js8_port INT, js8_guest_until TEXT, state TEXT, raw_message TEXT, from_field TEXT);
CREATE TABLE options (option_name TEXT PRIMARY KEY, option_value TEXT);
CREATE TABLE usermeta (umeta_id INTEGER PRIMARY KEY, user_id INT, meta_key TEXT, meta_value TEXT);
CREATE TABLE areas (id INTEGER PRIMARY KEY, area_tag TEXT, enabled INT, js8_enabled INT);
CREATE TABLE bulletins (id INTEGER PRIMARY KEY, area_id INT, message_number INT, subject TEXT, body TEXT, message_type TEXT,
message_date_utc TEXT, received_at TEXT);");
$now = strtotime('2026-12-19 15:30:00 UTC');
$wpdb->db->exec("INSERT INTO mail VALUES
(1,'P',1,'approved','KO4YAW',7,NULL,'delivered_local','ONE','XX9XXX'),
(2,'P',1,'approved','KO4YAW',0,NULL,'delivered_local','NON JS8','XX9XXX'),
(3,'P',1,'approved','KO4YAW',7,NULL,'delivered_local','DELETED','XX9XXX'),
(4,'P',1,'approved','KO4YAW',7,NULL,'delivered_local','READ','XX9XXX'),
(5,'P',2,'approved','XX9XXX',7,NULL,'delivered_local','OTHER OWNER','KO4YAW'),
(6,'G',0,'js8_guest','ZZ9ZZ',7,'2026-12-20 00:00:00','js8_guest','GUEST','XX9XXX'),
(7,'G',0,'js8_guest','ZZ9ZZ',7,'2026-12-18 00:00:00','js8_guest','EXPIRED','XX9XXX'),
(8,'G',0,'js8_guest','KO4YAW',7,'2026-12-20 00:00:00','js8_guest','PROMOTED','XX9XXX'),
(9,'P',1,'pending','KO4YAW',7,NULL,'delivered_local','UNAPPROVED','XX9XXX'),
(10,'P',1,'approved','KO4YAW',7,NULL,'delivered_local','GROUP COPY','XX9XXX');
ALTER TABLE mail ADD COLUMN bid_key TEXT NOT NULL DEFAULT 'FIXTURE';
UPDATE mail SET bid_key='JS8GRP-FIXTURE' WHERE id=10;
INSERT INTO usermeta(user_id,meta_key,meta_value) VALUES
(1,'_cm_fido_personal_deleted_3','1'),(1,'_cm_fido_personal_read_4','1'),
(2,'_cm_fido_personal_deleted_1','1');");
$list = static fn(string $call): string => CM_FIDO_JS8_Mail::query(['kind'=>'list','from'=>$call], $now);
$get = static fn(string $call, int $id): string => CM_FIDO_JS8_Mail::query(['kind'=>'get','from'=>$call,'id'=>$id], $now);
check($list('KO4YAW') === 'KO4YAW YES MSG ID 1 +1', 'JS8-only unread list promotes eligible guest and excludes deleted, read, and other owners');
check(CM_FIDO_JS8_Mail::heartbeatOfferId('KO4YAW',$now)===1,'heartbeat offers oldest eligible JS8 ID');
check(CM_FIDO_JS8_Mail::heartbeatOfferId('ZZ9ZZ',$now)===6 && CM_FIDO_JS8_Mail::heartbeatOfferId('ZZ9XX',$now)===0,'heartbeat guest eligibility and empty inbox');
check(CM_FIDO_JS8_Mail::heartbeatOfferId('@HB',$now)===0,'heartbeat rejects group recipient');
check($get('KO4YAW', 1) === 'KO4YAW MSG ONE FROM XX9XXX NEXT MSG ID 8', 'Next message skips deleted/read and non-JS8 mail');
check($get('KO4YAW', 2) === 'KO4YAW NO', 'JS8-only mode excludes non-JS8 retrieval');
check($get('KO4YAW', 3) === 'KO4YAW NO', 'Deleted messages cannot be retrieved');
check(str_starts_with($get('KO4YAW', 4), 'KO4YAW MSG READ'), 'Explicit retrieval of read mail remains allowed');
check($get('KO4YAW', 5) === 'KO4YAW NO' && $get('KO4YAW', 9) === 'KO4YAW NO', 'Other recipient and unapproved mail inaccessible');
check($get('KO4YAW', 10) === 'KO4YAW NO', 'Group Personal Mail copy not exposed through individual RF pickup');
check($list('ZZ9ZZ') === 'ZZ9ZZ YES MSG ID 6' && $get('ZZ9ZZ', 7) === 'ZZ9ZZ NO', 'Guest list excludes expired mail');
check($get('ZZ9ZZ', 1) === 'ZZ9ZZ NO' && $get('ZZ9ZZ', 5) === 'ZZ9ZZ NO', 'Guest cannot retrieve verified private mail');
$wpdb->query("INSERT INTO usermeta(user_id,meta_key,meta_value) VALUES(1,'_cm_fido_js8_pickup','all')");
check($list('KO4YAW') === 'KO4YAW YES MSG ID 1 +2' && str_starts_with($get('KO4YAW', 2), 'KO4YAW MSG NON JS8'), 'All mode includes eligible non-JS8 mail');
$wpdb->query("INSERT INTO usermeta(user_id,meta_key,meta_value) VALUES(1,'_cm_fido_personal_read_1','1')");
check(CM_FIDO_JS8_Mail::heartbeatOfferId('KO4YAW',$now)===2,'ALL heartbeat offers oldest non-JS8 unread ID');
$wpdb->query("UPDATE usermeta SET meta_value='js8' WHERE meta_key='_cm_fido_js8_pickup'");
check(CM_FIDO_JS8_Mail::heartbeatOfferId('KO4YAW',$now)===8,'live JS8 preference excludes ordinary mail and read/deleted IDs');
$wpdb->query("UPDATE usermeta SET meta_value='off' WHERE meta_key='_cm_fido_js8_pickup'");
check($list('KO4YAW') === 'KO4YAW NO' && $get('KO4YAW', 1) === 'KO4YAW NO', 'Off preference immediately blocks pickup');


check(CM_FIDO_JS8_Mail::heartbeatOfferId('KO4YAW',$now)===0,'OFF preference suppresses heartbeat offer');
$card=['portnum'=>7,'driver'=>'js8','listen_only'=>false,'enabled'=>1,'js8_mail'=>true,'js8_auto_reply'=>true,'station_query_callsign'=>'TEST1'];
$worker=new CM_FIDO_JS8_Port($card,[],[],'TEST1',7);
$socket=fopen('php://temp','w+');
$set=static fn($name,$value)=>(new ReflectionProperty($worker,$name))->setValue($worker,$value);
$set('socket',$socket);
$set('mailEnabled',true);
$checks=['STATION.CONFIG'=>['params'=>['TX_ENABLED'=>true,'CAN_HB'=>true,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false,'AUTO_REPLY'=>false]],
    'STATION.CALLSIGN'=>['value'=>'TEST1'],'RIG.PTT_STATUS'=>['params'=>['PTT'=>false]],'TX.QUEUE_DEPTH'=>['params'=>['DEPTH'=>0]],'TX.TEXT'=>['value'=>'']];
$complete=new ReflectionMethod($worker,'completeHeartbeat');
$reply=static function(array $saved,array $ready) use($worker,$set,$socket,$complete,$now): array {
    ftruncate($socket,0);rewind($socket);
    $set('checks',$ready);
    $set('job',['kind'=>'reply','call'=>'KO4YAW','snr'=>-13,'expires'=>$now+20]);
    $complete->invoke($worker,$now,$saved);
    rewind($socket);
    return json_decode(stream_get_contents($socket),true);
};
try {
    check(($reply($card,$checks)['value']??'')==='KO4YAW HEARTBEAT SNR -13','OFF leaves ordinary heartbeat response');
    $wpdb->query("UPDATE usermeta SET meta_value='all' WHERE meta_key='_cm_fido_js8_pickup'");
    $wire=$reply($card,$checks);
    check($wire['type']==='TX.SEND_MESSAGE' && $wire['value']==='KO4YAW HEARTBEAT SNR -13 MSG ID 2','one modem request with exact compatible format');
    $path=CM_FIDO_JS8_MESSAGE_LOG_DIR.'/port-7-js8-'.gmdate('Y-m-d',$now).'.jsonl';
    $rows=array_map(static fn($line)=>json_decode(json_decode($line,true)['record'],true),file($path));
    $record=end($rows);
    check($record['kind']==='tx.submitted' && $record['origin']==='heartbeat-mail-offer' && $record['mail_id']==='2' && $record['to']==='KO4YAW','persistent offered ID and destination');
    check(CM_FIDO_JS8_Mail::heartbeatOfferId('KO4YAW',$now)===2,'HB advertisement does not consume or mark message read');
    check(($reply(array_replace($card,['js8_mail'=>false]),$checks)['value']??'')==='KO4YAW HEARTBEAT SNR -13','port mail disabled suppresses offer');
    $native=$checks; $native['STATION.CONFIG']['params']['AUTO_REPLY']=true;
    check(($reply($card,$native)['value']??'')==='KO4YAW HEARTBEAT SNR -13','native AUTO suppresses BBS mailbox offer');
    check(($reply(array_replace($card,['station_query_callsign'=>'OTHER1']),$checks)['value']??'')==='KO4YAW HEARTBEAT SNR -13','identity mismatch suppresses offer');
} finally {
    fclose($socket);
    foreach(glob(CM_FIDO_JS8_MESSAGE_LOG_DIR.'/*.jsonl')?:[] as $file) { unlink($file); }
    if(is_dir(CM_FIDO_JS8_MESSAGE_LOG_DIR)) { rmdir(CM_FIDO_JS8_MESSAGE_LOG_DIR); }
}

$wpdb->db->exec("INSERT INTO areas VALUES (1,'TEST',1,1),(2,'PRIVATE',1,0),(3,'DISABLED',0,1),(4,'OTHER',1,1);
INSERT INTO bulletins VALUES
(11,1,1,'LOW ID','BODY','B','2026-12-18 00:00:00','2026-12-19 00:00:00'),
(12,1,2,'NEW','BODY','B','2026-12-19 00:00:00','2026-12-19 00:00:00'),
(13,1,3,'SAME DATE','BODY','B','2026-12-19 00:00:00','2026-12-19 00:00:00'),
(14,2,1,'PRIVATE','BODY','B','2026-12-19 00:00:00','2026-12-19 00:00:00'),
(15,3,1,'DISABLED','BODY','B','2026-12-19 00:00:00','2026-12-19 00:00:00'),
(16,4,1,'OTHER','BODY','B',NULL,'2026-12-19 00:00:00'),
(17,1,4,'NOT BULLETIN','BODY','P','2026-12-19 00:00:00','2026-12-19 00:00:00');");
check(CM_FIDO_JS8_Bulletins::article(14, true) === null && CM_FIDO_JS8_Bulletins::article(14, false)->id === 14,
    'RF access restriction does not remove ordinary web article access');
check(CM_FIDO_JS8_Bulletins::article(15, false) === null && CM_FIDO_JS8_Bulletins::article(17, true) === null,
    'Disabled areas and non-bulletins excluded');
$reply = static fn(string $input): string => CM_FIDO_JS8_Bulletins::reply('XX9XXX', CM_FIDO_JS8_Bulletins::query($input));
check($reply('BULL TEST?') === 'XX9XXX BULL 13 SAME DATE / 12 NEW / 11 LOW ID', 'Area listing sorts date and ID, excludes other areas');
check($reply('BULL TEST BEFORE 13?') === 'XX9XXX BULL 12 NEW / 11 LOW ID', 'Pagination includes same-date lower IDs and older dates');
check($reply('BULL TEST BEFORE 16?') === 'XX9XXX BULL NOT AVAILABLE', 'An anchor from another area is rejected');
check($reply('BULL?') === 'XX9XXX BULL 16 OTHER / 13 SAME DATE / 12 NEW / MORE', 'Cross-area listing uses receive-date fallback and reports more');
check($reply('BULL 14?') === 'XX9XXX BULL NOT AVAILABLE', 'Unapproved radio area article is not available');

require_once __DIR__ . '/../includes/class-cm-fido-js8-queries.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-session.php';
final class CM_FIDO_APRS { public const OPTION_NAME = 'aprs'; }
final class CM_FIDO_Settings { public const OPTION_NAME = 'general'; }
final class CM_FIDO_Packet_Mail_Settings { public const OPTION_NAME = 'packet'; }
require_once __DIR__ . '/../includes/class-cm-fido-rf-beacon.php';
function get_option(string $key, mixed $default = false): mixed
{
    if ($key === 'aprs') { return ['weather_file' => $GLOBALS['sampleFile']]; }
    if ($key === 'general') { return ['enable_packet_mail'=>true]; }
    return $key === 'packet' ? ['nodecall' => 'KO4YAW-7'] : $default;
}
final class CM_FIDO_Packet_Terminal_Data
{
    public static function isSysop(int $user): bool { return $user === 1; }
}
final class CM_FIDO_Terminal_Callers
{
    public static function forWordPress(int $user): ?object { return null; }
    public static function verified(int $user, int $packet): bool { return true; }
}
final class CM_FIDO_KISS_Port_Settings
{
    public static array $status = [];
    public static function ports(): array
    {
        return [7 => ['enabled'=>true, 'driver'=>'js8', 'host'=>'localhost', 'tcpport'=>2442, 'channel'=>0,
            'listen_only'=>true, 'js8_mail'=>true, 'js8_station_info'=>'Test site', 'js8_weather_reply'=>true]];
    }
    public static function liveStatus(): array { return self::$status; }
    public static function js8StateDirectory(): string { return CM_FIDO_JS8_MESSAGE_LOG_DIR; }
}
$session = new CM_FIDO_Packet_Terminal_Session([], false);
$user = new ReflectionProperty($session, 'userId');
$user->setValue($session, 1);
(new ReflectionProperty($session, 'js8Console'))->setValue($session, ['port'=>7]);
$dispatch = new ReflectionMethod($session, 'dispatchJs8Console');
$console = static function(string $input) use ($session, $dispatch): string {
    $session->output = '';
    $dispatch->invoke($session, $input);
    return trim(str_replace('JS8 7> ', '', $session->output));
};
$prefix = '[LOCAL KO4YAW] ';
$expected = $prefix . (new ReflectionMethod($worker, 'queryResponse'))->invoke($worker,
    ['call'=>'KO4YAW', 'command'=>'BULL', 'bulletin'=>CM_FIDO_JS8_Bulletins::query('BULL?')], time(), []);
check($console('ko4yaw bulls?') === $expected && $console('KO4YAW BULL?') === $expected, 'Local listing matches RF on a listen-only port');
check($console('KO4YAW BULL 14?') === $prefix . 'KO4YAW BULL NOT AVAILABLE', 'Local reads enforce JS8 area access');
check($console('KO4YAW INFO?') === $prefix . 'KO4YAW INFO TEST SITE' &&
    $console('KO4YAW AGN?') === $prefix . 'KO4YAW INFO TEST SITE', 'Local repeat uses the console reply');
check(str_contains($console('KO4YAW HEARING?'), 'unavailable'), 'Missing worker snapshot is explicit');
$card = CM_FIDO_KISS_Port_Settings::ports()[7] + ['portnum'=>7];
$radio = new CM_FIDO_JS8_Port($card, [], [], 'KO4YAW', 7);
$stream = fopen('php://temp', 'w+');
(new ReflectionProperty($radio, 'socket'))->setValue($radio, $stream);
$radio->heartbeatTick(time(), $card, false);
$event = new ReflectionMethod($radio, 'handleRadioEvent');
rewind($stream);
while (($line = fgets($stream)) !== false) {
    $request = json_decode($line, true);
    if (!str_contains($request['type'], '.GET_')) {
        throw new RuntimeException('Unexpected modem write ' . $request['type']);
    }
    $type = str_replace('.GET_', '.', $request['type']);
    $value = ['STATION.CALLSIGN'=>'KO4YAW', 'STATION.GRID'=>'DM79', 'STATION.STATUS'=>'Ready'][$type] ?? '';
    if ($value !== '' || $type === 'RIG.FREQ') {
        $event->invoke($radio, ['type'=>$type, 'params'=>['_ID'=>$request['params']['_ID'], 'DIAL'=>14078000],
            'value'=>$value], time());
    }
}
$event->invoke($radio, ['type'=>'RX.ACTIVITY', 'params'=>['FROM'=>'XX9XXX','DIAL'=>14078000,'SNR'=>-12]], time()-122);
CM_FIDO_KISS_Port_Settings::$status = [7 => $radio->status()];
fclose($stream);
check($console('KO4YAW STATUS?') === $prefix . 'KO4YAW STATUS READY', 'Read-only poll supplies station status without TX');
check($console('KO4YAW GRID?') === $prefix . 'KO4YAW GRID DM79' &&
    $console('KO4YAW HEARING?') === $prefix . 'KO4YAW HEARING XX9XXX' &&
    $console('KO4YAW QUERY CALL XX9XXX?') === $prefix . 'KO4YAW YES -12 (2M)', 'Modem fields and current-band observations');
CM_FIDO_KISS_Port_Settings::$status[7]['dial_time'] = time() - 60;
check(str_contains($console('KO4YAW HEARING?'), 'unavailable'), 'Stale dial cannot supply a hearing reply');
check($console('MAILBOX KO4YAW') === $prefix . $list('KO4YAW') &&
    $console('KO4YAW QUERY MSG 5') === $prefix . 'KO4YAW NO', 'Mailbox shortcut and recipient isolation');
check(str_contains($console('KO4YAW SNR?'), 'No received RF') && str_contains($console('KO4YAW UNKNOWN'), 'No automatic reply')
    && str_contains($console('KO4YAW MSG TO:XX9XXX TEST'), 'No message stored'), 'No synthetic RF readings, fallback TX or deposit');
check($console('BLOG QUERY KO4YAW') === $prefix . 'No permitted microblog reply.', 'Local blog shortcut respects disabled sharing');
$sampleFile = tempnam(sys_get_temp_dir(), 'js8wx');
try {
    file_put_contents($sampleFile, '298/002g004t046P000h40b10160L000');
    check(str_starts_with($console('KO4YAW WX?'), $prefix . 'KO4YAW WX OBS '), 'Local weather uses the shared weather formatter');
} finally {
    unlink($sampleFile);
}
$user->setValue($session, 2);
check(str_contains($console('KO4YAW BULLS?'), 'Sysop access required'), 'Ordinary user denied local preview');
check(str_contains($console('XX9XXX BULL?'), 'Enter a remote callsign'), 'Caller cannot address their own callsign as a remote destination');
check(str_contains($console('XX8XXX BULL?'), 'available transmit-enabled JS8 port'), 'Remote destination cannot transmit through a listen-only port');

$_POST = ['complete'=>'1','areas'=>['2','4','4']];
try { CM_FIDO_JS8_Bulletins::save(); } catch (RuntimeException $e) {
    if ($e->getMessage() !== 'redirect') { throw $e; }
}
check((int) $wpdb->get_var('SELECT js8_enabled FROM areas WHERE id=1') === 0
    && (int) $wpdb->get_var('SELECT js8_enabled FROM areas WHERE id=2') === 1
    && (int) $wpdb->get_var('SELECT js8_enabled FROM areas WHERE id=3') === 1
    && (int) $wpdb->get_var('SELECT js8_enabled FROM areas WHERE id=4') === 1, 'Bound selection updates only enabled areas and deduplicates IDs');
$_POST = ['complete'=>'1'];
try { CM_FIDO_JS8_Bulletins::save(); } catch (RuntimeException $e) {
    if ($e->getMessage() !== 'redirect') { throw $e; }
}
check((int) $wpdb->get_var('SELECT COUNT(*) FROM areas WHERE enabled=1 AND js8_enabled=1') === 0, 'Empty selection disables all enabled areas');
