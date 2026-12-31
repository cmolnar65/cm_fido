<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") { exit(1); }
function absint($value): int { return abs((int) $value); }
function wp_unslash($value) { return $value; }

// Exercise the actual prepared queries against an isolated database. SQLite
// supplies the equivalent CONCAT/FIND_IN_SET functions used by these queries.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('CM_FIDO_JS8_MESSAGE_LOG_DIR', sys_get_temp_dir() . '/js8-deposit-' . bin2hex(random_bytes(8)));
require __DIR__ . '/../includes/class-cm-fido-js8-mail.php';
require __DIR__ . '/../includes/class-cm-fido-js8-received.php';
require __DIR__ . '/../includes/class-cm-fido-js8-queries.php';
require __DIR__ . '/../includes/class-cm-fido-packet-users.php';
require __DIR__ . '/../includes/class-cm-fido-packet-bulletins.php';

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
    public string $prefix = '';
    public string $options = 'options';
    public int $insert_id = 0;
    public array $outbox = [];
    public function insert(string $table, array $row): int
    {
        if ($table === CM_FIDO_Packet_Bulletins::outgoing_table()) {
            $this->outbox[] = $row;
        }
        $this->insert_id = 1;
        return 1;
    }
    public string $usermeta = 'usermeta';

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
        $sql = str_replace(['START TRANSACTION', 'INSERT IGNORE', 'BINARY option_value'],
            ['BEGIN', 'INSERT OR IGNORE', 'option_value'], preg_replace('/\s+ON DUPLICATE KEY UPDATE id=id/', '', $sql));
        $this->db->exec($sql);
        $this->insert_id = $this->db->lastInsertRowID();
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

class WP_Error {
    public function __construct(public string $code, public string $message) {}
    public function get_error_message(): string { return $this->message; }
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function __(string $s, string $domain): string { return $s; }
function wp_generate_uuid4(): string { static $n=0; return sprintf('aaaaaaaa-bbbb-4ccc-8ddd-%012d', ++$n); }
function wp_rand($min, $max): int { return $min; }
function wp_generate_password(...$args): string { return '1234567890'; }
function sanitize_text_field(string $s): string { return trim($s); }
function current_time(...$args): string { return gmdate('Y-m-d H:i:s'); }
function wp_json_encode($data): string { return json_encode($data); }
function set_transient(...$args): void {}
function get_option(...$args): array { return ['enable_packet_mail'=>true, 'nodecall'=>'KO4YAW-7']; }
class CM_FIDO_Settings {
    const OPTION_NAME = 'general';
    static function defaults(): array { return []; }
}
class CM_FIDO_Packet_Mail_Settings {
    const OPTION_NAME = 'packet';
    static function configured_outgoing_routes(): array {
        return [['enabled'=>true,'callsign'=>'W7FAA','to_calls'=>'KC6QIU']];
    }
}
class CM_FIDO_Terminal_Callers {
    static function forWordPress($id) { return null; }
    static function verified($user, $packet = 0): bool { return in_array($user,[1,2],true); }
}
class CM_FIDO_KISS_Port_Settings {
    static bool $enabled = true;
    static function ports(): array {
        return [7=>['driver'=>'js8','enabled'=>true,'js8_mail'=>self::$enabled,'js8_guest_limit'=>2]];
    }
    static function liveStatus(): array { return []; }
}
class CM_FIDO_RF_Beacon {
    static function choices(...$args): array { return ['heartbeat'=>true]; }
    static function endpoint($port): string { return 'offline'; }
}
$wpdb = new TestDatabase();
$db = $wpdb->db;
$db->createFunction('GET_LOCK', static fn(...$args)=>1);
$db->createFunction('RELEASE_LOCK', static fn(...$args)=>1);
$db->createFunction('SUBSTRING_INDEX', static fn($s)=>explode(' ', $s)[0]);
$db->exec("CREATE TABLE cm_fido_packet_users(user_id,callsign,approval_status,permit_email,allow_sending_bulls);
INSERT INTO cm_fido_packet_users VALUES (1,'KO4YAW','approved',1,0),(2,'XX9XXX','approved',0,0);
CREATE TABLE cm_fido_packet_callsigns(user_id,callsign,callsign_key,claim_status);
INSERT INTO cm_fido_packet_callsigns VALUES (1,'KO4YAW','KO4YAW','active'),(2,'XX9XXX','XX9XXX','active');
CREATE TABLE cm_fido_packet_deferred_messages(id INTEGER PRIMARY KEY,bid_key UNIQUE,message_type,from_field,to_field,subject,message_date,raw_headers,raw_message,
at_route,source_bbs,recipient_user_id,recipient_packet_id,recipient_callsign,recipient_status,state,received_at,processed_at,js8_port,js8_ack,js8_guest_until);
CREATE TABLE usermeta(umeta_id INTEGER PRIMARY KEY,user_id,meta_key,meta_value);
CREATE TABLE options(option_name UNIQUE,option_value,autoload);
CREATE TABLE cm_fido_packet_message_bids(bid_key);
CREATE TABLE cm_fido_packet_outgoing_messages(id,state,state_detail);");
$console = static fn($line,$user=1)=>CM_FIDO_JS8_Mail::consoleDeposit($line,$user,0,7);
$web = static fn($to,$flag=false,$route='',$user=1)=>CM_FIDO_Packet_Users::submit_personal($user,$to,$route,'Subject','Web test',$flag);
$offer = static fn($call)=>CM_FIDO_JS8_Mail::heartbeatOfferId($call,time());
$query = static fn($call,$id=0)=>CM_FIDO_JS8_Mail::query(['from'=>$call,'kind'=>$id?'get':'list','id'=>$id],time());
check(str_contains($console('MSG TO:XX9XXX Hello'),'ID 1.'),'console verified');
check(str_contains($console('MSG TO: KC6QIU Guest'),'ID 2.'),'console spaced guest');
check(str_contains($web('xx9xxx@js8'),'ID 3.'),'suffix alone');
check(str_contains($web('KC6QIU',true),'ID 4.'),'checkbox alone with configured Packet route');
check(str_contains($web('XX9XXX@JS8',true),'ID 5.'),'both selectors');
check($offer('XX9XXX')===1 && $query('XX9XXX')==='XX9XXX YES MSG ID 1 +2' && $offer('XX9XXX')===1,'oldest ID stays unread');
check(str_contains($query('XX9XXX',3),'MSG WEB TEST FROM KO4YAW') && $query('KC6QIU',3)==='KC6QIU NO','verified retrieval and isolation');
check($offer('KC6QIU')===2 && str_contains($query('KC6QIU',4),'MSG WEB TEST'),'guest listing and retrieval');
$db->exec("INSERT INTO usermeta VALUES(1,2,'_cm_fido_js8_pickup','off')");
check($offer('XX9XXX')===0 && $query('XX9XXX',1)==='XX9XXX NO','disabled pickup');
$db->exec("UPDATE usermeta SET meta_value='all'");
check($offer('XX9XXX')===1 && str_contains($query('XX9XXX',1),'HELLO'),'all pickup');
check(is_wp_error($web('KC6QIU@JS8')),'guest limit');
check(is_wp_error($web('KC6QIU@JS8',false,'W7FAA')) && is_wp_error($web('BAD@JS8')),'route conflict and bad callsign');
check(is_wp_error($web('XX9XXX@JS8',false,'',2)) && str_contains($console('MSG TO:XX9XXX TEST',2),'not authorized'),'permissions');
check(str_contains($console('MSG TO:XX9XXX '.str_repeat('X',161)),'160') && str_contains($console('MSG TO:'),'160'),'invalid input');
CM_FIDO_KISS_Port_Settings::$enabled=false;
check(is_wp_error($web('KC6QIU@JS8')) && is_wp_error($web('KC6QIU',true)),'disabled never falls back');
CM_FIDO_KISS_Port_Settings::$enabled=true;
check($db->querySingle("SELECT COUNT(*) FROM cm_fido_packet_deferred_messages WHERE js8_ack=0 AND js8_port=7 AND state IN ('js8_guest','delivered_local') AND recipient_callsign IN ('XX9XXX','KC6QIU')")===5 && !$wpdb->outbox && !$db->querySingle('SELECT COUNT(*) FROM options'),'no Packet outbox, modem or ACK jobs');
$logs=glob(CM_FIDO_JS8_MESSAGE_LOG_DIR.'/*.jsonl');
$rows=[];
foreach ($logs as $file) {
    foreach (file($file) as $line) {
        $rows[]=json_decode(json_decode($line,true)['record'],true);
    }
    unlink($file);
}
rmdir(CM_FIDO_JS8_MESSAGE_LOG_DIR);
check(end($rows)['reason']==='js8_disabled','disabled mail rejection logged');
check($rows[0]['origin']==='console-js8-pickup' && $rows[2]['origin']==='web-js8-pickup' && $rows[2]['mail_id']==='3' && $rows[2]['text']==='WEB TEST' && $rows[5]['reason']==='guest_limit','persistent storage records');
check(!is_wp_error($web('KC6QIU')) && count($wpdb->outbox)===1 && $wpdb->outbox[0]['route_peer']==='W7FAA' && $wpdb->outbox[0]['state']==='ready_route','ordinary Packet route');
check($console('W7FAA MSG TO:KC6QIU Hello')===null && CM_FIDO_JS8_Queries::request(1,0,7,'W7FAA','MSG TO:KC6QIU Hello',true)===null
    && str_contains($db->querySingle("SELECT option_value FROM options WHERE option_name='cm_fido_js8_relay_outbox'"),'"destination":"W7FAA","command":"MSG TO:KC6QIU Hello"'),'remote console command keeps RF queue syntax');
