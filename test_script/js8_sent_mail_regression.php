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
function queue_job(string $id, string $command, int $user = 7, string $peer = 'WD5EED'): array {
    $job = ['id'=>$id, 'user'=>$user, 'packet'=>0, 'port'=>7, 'operator'=>'KO4YAW',
        'destination'=>$peer, 'command'=>$command, 'expires'=>2000, 'relay_number'=>'',
        'ack_station'=>'KO4YAW', 'endpoint'=>'ep'];
    $route = ['path'=>['KO4YAW',$peer], 'kind'=>'direct'];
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
$input = 'MSG TO:VE422 Happy Holidays! Testing some new software. 73, Chris KO4YAW';
$normalized = CM_FIDO_JS8_Queries::messageCommand($input);
check_sent($normalized === $input, 'Console accepts and normalizes the VE422 deposit');
$example = queue_job('22222222-2222-4222-8222-222222222222', $normalized, 7, 'KD0MQO');
CM_FIDO_JS8_Queries::observe($example, 'submitted', 1040);
CM_FIDO_JS8_Queries::observe($example, 'started', 1041);
check_sent(count($wpdb->sent) === 3, 'VE422 deposit is not filed before TX completion');
CM_FIDO_JS8_Queries::observe($example, 'ended', 1042);
check_sent(count($wpdb->sent) === 4, 'completed VE422 deposit is filed in Personal Mail');
$row = $wpdb->sent[3];
check_sent($row['from_user_id'] === 7 && $row['to_callsign'] === 'VE422'
    && str_ends_with($row['raw_message'], "\r\n\r\nHappy Holidays! Testing some new software. 73, Chris KO4YAW"),
    'VE422 copy preserves the intended recipient and message');
check_sent($row['state'] === 'sent' && $row['state_detail'] === 'js8_tx_completed'
    && $row['route_peer'] === '' && $row['route_target'] === '',
    'VE422 copy is marked sent via JS8 and has no packet route');
CM_FIDO_JS8_Queries::observe($example, 'ended', 1043);
check_sent(count($wpdb->sent) === 4, 'repeated completion does not duplicate VE422 copy');
$direct = $job;
$direct['id'] = '33333333-3333-4333-8333-333333333333';
$direct['destination'] = 'VE422';
$direct['command'] = 'MSG TEST > TEXT';
check_sent(CM_FIDO_JS8_Queries::messageCommand($direct['command']) === $direct['command'],
    'Console accepts direct MSG containing greater-than text');
check_sent(CM_FIDO_JS8_Sent_Mail::record($direct, 1044)
    && $wpdb->sent[4]['to_callsign'] === 'VE422'
    && str_ends_with($wpdb->sent[4]['raw_message'], 'TEST > TEXT'),
    'direct MSG preserves accepted recipient and text without relay parsing');
$invalid = $job;
$invalid['id'] = '44444444-4444-4444-8444-444444444444';
$invalid['command'] = 'MSG TO:BAD? REJECTED';
check_sent(CM_FIDO_JS8_Queries::messageCommand($invalid['command']) === null
    && !CM_FIDO_JS8_Sent_Mail::record($invalid, 1045) && count($wpdb->sent) === 5,
    'sent-copy parser rejects a deposit the Console rejects');
$mixed = $job;
$mixed['id'] = '55555555-5555-4555-8555-555555555555';
$mixed['command'] = 'msg  to: ve422 Mixed case';
check_sent(CM_FIDO_JS8_Queries::messageCommand($mixed['command']) === 'MSG TO:VE422 Mixed case'
    && CM_FIDO_JS8_Sent_Mail::record($mixed, 1046)
    && $wpdb->sent[5]['to_callsign'] === 'VE422'
    && str_ends_with($wpdb->sent[5]['raw_message'], 'Mixed case'),
    'normalized direct recipient matches Console and retains body');
$relayDeposit = $job;
$relayDeposit['id'] = '66666666-6666-4666-8666-666666666666';
$relayDeposit['command'] = '>W1AW>MSG TO:K0WL RELAY DEPOSIT';
check_sent(CM_FIDO_JS8_Sent_Mail::record($relayDeposit, 1047)
    && $wpdb->sent[6]['to_callsign'] === 'K0WL'
    && str_ends_with($wpdb->sent[6]['raw_message'], 'RELAY DEPOSIT'),
    'relayed deposit keeps final mailbox recipient and message');
echo "PASS JS8 sent-mail regression\n";
