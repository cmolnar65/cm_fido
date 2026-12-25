<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
function wp_json_encode($value) { return json_encode($value); }
function wp_rand($min, $max) { static $n = 1000000; return ++$n; }
function wp_is_uuid($id, $version = 4) { return is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $id) === 1; }
function get_transient($key) { global $transients; return $transients[$key] ?? false; }
function set_transient($key, $value, $ttl) { global $transients; $transients[$key] = $value; }
class CM_FIDO_Packet_Bulletins { public static function outgoing_table(): string { return 'outgoing'; } }
class SentMailDB {
    public string $options = 'options';
    public string $last_error = '';
    public ?string $raw = null;
    public array $sent = [];
    public bool $failInsert = false;
    public function prepare($sql, ...$args) { return [$sql, $args]; }
    public function get_var($query) {
        if (str_contains($query[0], 'option_value')) return $this->raw;
        foreach ($this->sent as $row) {
            if ($row['bid_key'] === $query[1][1] && $row['from_user_id'] === $query[1][2]
                && $row['state_detail'] === $query[1][3]) return 1;
        }
        return null;
    }
    public function query($query) {
        if (str_starts_with($query[0], 'INSERT')) { $this->raw ??= '[]'; return 1; }
        if (str_starts_with($query[0], 'UPDATE')) {
            [$table, $next, $option, $prior] = $query[1];
            if ($this->raw !== $prior) return 0;
            $this->raw = $next; return 1;
        }
        throw new RuntimeException('Unexpected query');
    }
    public function insert($table, $row) {
        if ($this->failInsert) return false;
        foreach ($this->sent as $prior) if ($prior['bid_key'] === $row['bid_key']) return false;
        $this->sent[] = $row; return 1;
    }
}
$wpdb = new SentMailDB();
$transients = [];
require __DIR__ . '/../includes/class-cm-fido-js8-queries.php';
function check_sent($condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function queue_job(string $id, string $command, int $user = 7): array {
    $job = ['id'=>$id, 'user'=>$user, 'packet'=>0, 'port'=>7, 'operator'=>'KO4YAW',
        'destination'=>'WD5EED', 'command'=>$command, 'expires'=>2000, 'relay_number'=>'',
        'ack_station'=>'KO4YAW', 'endpoint'=>'ep'];
    $route = ['path'=>['KO4YAW','WD5EED'], 'kind'=>'direct'];
    $number = CM_FIDO_JS8_Relay_Outbox::add($job, $route, 1000);
    check_sent($number !== null, 'tracking queued');
    $job['relay_number'] = $number;
    check_sent(CM_FIDO_JS8_Relay_Outbox::update($id, 'SUBMITTING', 1001), 'tracking submitting');
    return $job;
}
$id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$job = queue_job($id, 'MSG TEST MESSAGE');
CM_FIDO_JS8_Queries::observe($job, 'submitted', 1002);
CM_FIDO_JS8_Queries::observe($job, 'started', 1003);
check_sent(count($wpdb->sent) === 0, 'start alone does not save');
CM_FIDO_JS8_Queries::observe($job, 'ended', 1010);
check_sent(count($wpdb->sent) === 1, 'TX completion saves one message');
$row = $wpdb->sent[0];
check_sent($row['from_user_id'] === 7 && $row['from_callsign'] === 'KO4YAW' && $row['to_callsign'] === 'WD5EED', 'sender and recipient belong to caller');
check_sent(str_ends_with($row['raw_message'], "\r\n\r\nTEST MESSAGE"), 'message body retained');
check_sent($row['state'] === 'sent' && $row['state_detail'] === 'js8_tx_completed'
    && $row['route_peer'] === '' && $row['route_target'] === '', 'completed JS8 copy has no packet route');
CM_FIDO_JS8_Queries::observe($job, 'ended', 1011);
check_sent(CM_FIDO_JS8_Sent_Mail::record($job, 1012) && count($wpdb->sent) === 1, 'duplicate completion is idempotent');
$ack = CM_FIDO_JS8_Relay_Outbox::observeResponse(7, 'ep', 'KO4YAW', 'WD5EED', 'ACK', 1020, 1020, true);
check_sent($ack === 'matched:' . $id && count($wpdb->sent) === 1, 'possible ACK does not create another copy');
$fail = queue_job('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'MSG NEVER SENT');
CM_FIDO_JS8_Queries::observe($fail, 'submitted', 1021);
CM_FIDO_JS8_Queries::observe($fail, 'skipped', 1022, 'cancelled');
check_sent(count($wpdb->sent) === 1, 'failed transmission is not saved as sent');
$query = queue_job('cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'SNR?');
CM_FIDO_JS8_Queries::observe($query, 'submitted', 1023);
CM_FIDO_JS8_Queries::observe($query, 'started', 1024);
CM_FIDO_JS8_Queries::observe($query, 'ended', 1025);
check_sent(count($wpdb->sent) === 1, 'station query is not saved as mail');
$deposit = $job;
$deposit['id'] = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
$deposit['command'] = 'MSG TO:W1AW TEST DEPOSIT';
check_sent(CM_FIDO_JS8_Sent_Mail::record($deposit, 1030), 'addressed deposit saved');
check_sent($wpdb->sent[1]['to_callsign'] === 'W1AW' && str_ends_with($wpdb->sent[1]['raw_message'], 'TEST DEPOSIT'), 'deposit uses final recipient and body');
$group = $job;
$group['id'] = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
$group['group_destination'] = true;
check_sent(!CM_FIDO_JS8_Sent_Mail::record($group, 1031) && count($wpdb->sent) === 2, 'group traffic is not filed as personal mail');
$relay = $job;
$relay['id'] = 'ffffffff-ffff-4fff-8fff-ffffffffffff';
$relay['command'] = '>W1AW>MSG RELAYED BODY';
check_sent(CM_FIDO_JS8_Sent_Mail::record($relay, 1032), 'relayed message saved');
check_sent($wpdb->sent[2]['to_callsign'] === 'W1AW' && str_ends_with($wpdb->sent[2]['raw_message'], 'RELAYED BODY'), 'relay records final station and body');
$noOwner = $job;
$noOwner['id'] = '11111111-1111-4111-8111-111111111111';
$noOwner['user'] = 0;
check_sent(!CM_FIDO_JS8_Sent_Mail::record($noOwner, 1033) && count($wpdb->sent) === 3, 'unlinked terminal caller does not get another account copy');
echo "PASS JS8 sent-mail regression\n";
