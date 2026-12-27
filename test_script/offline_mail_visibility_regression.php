<?php
declare(strict_types=1);
// Disposable WordPress only. Connection-local tables isolate mailbox fixtures.
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
require getenv('CM_FIDO_TEST_WP_ROOT') . '/wp-load.php';

function offline_check(bool $ok, string $label): void
{
    global $wpdb;
    if (!$ok || $wpdb->last_error !== '') throw new RuntimeException('FAIL: ' . $label . ' ' . $wpdb->last_error);
    echo "PASS: $label\n";
}
global $wpdb;
$user = (int) (get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0] ?? 0);
offline_check($user > 0, 'disposable administrator');
$prefix = $wpdb->prefix . 'cm_fido_';
$packet = $prefix . 'packet_';
$messages = CM_FIDO_Packet_Bulletins::deferred_table();
$netmail = $prefix . 'netmail';
foreach ([$packet.'users', $packet.'callsigns', $messages, $netmail, $wpdb->usermeta] as $table) {
    $schema = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
    offline_check($schema && str_starts_with($schema[1], 'CREATE TABLE ') && false !== $wpdb->query('CREATE TEMPORARY TABLE ' . substr($schema[1], strlen('CREATE TABLE '))), 'temporary '.$table);
}
offline_check(false !== $wpdb->insert($wpdb->usermeta, [
    'user_id' => $user,
    'meta_key' => $wpdb->prefix . 'capabilities',
    'meta_value' => serialize(['subscriber' => true]),
]), 'temporary subscriber permissions');
$now = gmdate('Y-m-d H:i:s');
$wpdb->insert($packet.'users',['user_id'=>$user,'callsign'=>'K1ABC','approval_status'=>'approved','updated_at'=>$now]);
$wpdb->insert($packet.'callsigns',['user_id'=>$user,'callsign'=>'K1ABC','callsign_key'=>'K1ABC','claim_status'=>'active','created_at'=>$now]);
offline_check((bool)CM_FIDO_Packet_Users::terminal_profile($user), 'approved test mailbox');
$id = random_int(100000000, 900000000);
foreach ([$user,$user+1] as $offset=>$owner) {
    $wpdb->insert($messages,['id'=>$id+$offset,'bid_key'=>'TEST'.$offset,'message_type'=>'P','raw_headers'=>'',
        'raw_message'=>'test','received_at'=>$now,'recipient_user_id'=>$owner,'recipient_status'=>'approved']);
    $wpdb->insert($netmail,['id'=>$id+$offset,'recipient_user_id'=>$owner,'body'=>'test','received_at'=>$now,
        'dedupe_key'=>hash('sha256',(string)$owner),'packet_sha256'=>hash('sha256','packet')]);
}
$owner = ['user_id'=>$user,'packet_id'=>0];
offline_check(array_map('intval',array_column(CM_FIDO_Messages::offline_netmail_batch($owner,0),'id'))===[$id],'FTN recipient isolation');
offline_check(CM_FIDO_Messages::offline_netmail_mark($owner,$id) && !CM_FIDO_Messages::offline_netmail_mark($owner,$id+1),'FTN owner-only read confirmation');
offline_check(CM_FIDO_Messages::offline_netmail_batch($owner,0)===[], 'read FTN omitted');
$batch = static fn()=>CM_FIDO_Packet_Users::offline_personal_batch($user,0);
$visible = static fn()=>CM_FIDO_Packet_Users::offline_personal_visible($user,$id);
offline_check(array_map('intval',array_column($batch(),'id'))===[$id] && $visible(),'packet recipient isolation');
foreach (['read', 'deleted'] as $flag) {
    offline_check(false !== $wpdb->insert($wpdb->usermeta, [
        'user_id' => $user,
        'meta_key' => '_cm_fido_personal_' . $flag . '_' . $id,
        'meta_value' => '1',
    ]), 'set temporary ' . $flag . ' flag');
    offline_check($batch() === [] && $visible() === ($flag === 'read'), 'respect packet ' . $flag . ' flag immediately');
}
