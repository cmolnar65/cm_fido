<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
if (!in_array(count($argv),[5,7],true)) exit(2);
$started = hrtime(true);
require_once __DIR__ . '/cm-fido-axip-worker.php';
cm_fido_axip_load_wordpress($argv[1], $argv[2]);
global $wpdb;
if ($argv[3] === 'maintenance' && count($argv) === 5) {
    $cursor = max(0,(int)$argv[4]);
    // Run the bounded recovery pass outside the link event loop.
    $alerts = CM_FIDO_AXIP_Outbound::recoverOffers([], 8);
    CM_FIDO_Packet_NTS_Operations::alertBatch($cursor,time(),static function (array $event) use (&$alerts) {
        $alerts[] = $event;
    });
    if ($wpdb->last_error !== '') exit(1);
    echo json_encode(compact('alerts','cursor'), JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[3] === 'status') {
    $bytes = stream_get_contents(STDIN,4194305);
    if ($bytes === false || strlen($bytes)>4194304) exit(1);
    if ($bytes !== '') {
        $snapshot = json_decode($bytes,true);
        if (!is_array($snapshot['axip'] ?? null) || !is_int($snapshot['published_at'] ?? null)
            || abs(time()-$snapshot['published_at'])>20) exit(1);
        if (isset($snapshot['runtime']) && is_array($snapshot['runtime'])) {
            update_option('cm_fido_packet_forwarding_runtime',$snapshot['runtime'],false);
            if ($wpdb->last_error !== '') exit(1);
            unset($snapshot['runtime']);
        }
        update_option('cm_fido_packet_forwarding_status',$snapshot,false);
        if ($wpdb->last_error !== '') exit(1);
    }
    $requested = CM_FIDO_Packet_Sysop::pendingNodeAction() !== null;
    if ($wpdb->last_error !== '') exit(1);
    echo json_encode(compact('requested'));
    exit;
}
$settings = get_option('cm_fido_settings', null);
$mail = get_option('cm_fido_packet_mail_config', null);
if (!is_array($settings) || !is_array($mail) || !is_array($mail['port1'] ?? null)
    || !in_array($mail['port1']['config_enabled'] ?? null,[true,false,1,0,'1','0'],true) || $wpdb->last_error !== '') exit(1);
$config = empty($mail['port1']['config_enabled']) ? ['enabled'=>false] : cm_fido_axip_load_config();
if (!empty($config['enabled'])) {
    // A malformed save must never be interpreted as a request to remove a working MAP.
    if (!is_array($mail['port1']['maps'] ?? null) || !is_array($mail['port1']['udp_ports'] ?? null)) exit(1);
    $expected = array_filter($mail['port1']['maps'] ?? [], static fn($map) => !empty($map['enabled']));
    if (count($expected) !== count($config['peers']) || !cm_fido_axip_callsign($config['nodecall'])) exit(1);
    foreach ($mail['port1']['udp_ports'] ?? [] as $listener) {
        if (!filter_var($listener['port'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]])) exit(1);
    }
}
$routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes(CM_FIDO_Packet_Mail_Settings::fresh_forwarding_partners());
if ($wpdb->last_error !== '') exit(1);
if ($argv[3] === 'select' && count($argv) === 7) {
    [, , , , $partner, $peer, $key] = $argv;
    if ($key !== CM_FIDO_AXIP_Selection::key($partner,$peer,$routes) || !isset($config['peers'][$peer])) exit(1);
    $events = [];
    $reader = new CM_FIDO_AX25_FBB_Forwarder('', static fn()=>false, static function (array $event) use (&$events): void {
        $events[] = $event;
    });
    $row = $reader->selectScheduled($partner,$peer,$routes,array_keys($config['peers']),true);
    if ($wpdb->last_error !== '') exit(1);
    // The selected row can contain arbitrary binary B2 attachments.
    if ($row) {
        foreach (['raw_message','raw_headers','subject'] as $field) {
            if (isset($row->$field)) $row->$field = base64_encode((string)$row->$field);
        }
    }
    echo json_encode(compact('key','row','events'), JSON_THROW_ON_ERROR);
    exit;
}
$eligible = CM_FIDO_AXIP_Inbound_FBB::eligibleMaps(array_keys($config['peers'] ?? []),$routes);
if ($wpdb->last_error !== '') exit(1);
$startup = CM_FIDO_AXIP_Refresh::startup();
$recipients = [];
if (!empty($config['enabled']) && !empty($mail['beacon_mail_port1']) && (int)($mail['beacon_mail_interval'] ?? 10) > 0) {
    $recipients = CM_FIDO_Mail_For::pendingRecipients();
    if ($wpdb->last_error !== '') exit(1);
}
$queued = null;
if ($argv[3] === '1') {
    $reader = new CM_FIDO_AX25_FBB_Forwarder('', static fn()=>false, static function () {});
    $queued = $reader->queuedImmediatePartners($routes);
}
$table = CM_FIDO_FBB_Recovery_DB::table();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Publish current queue counts from the isolated AX/IP refresh process.
$counts = $wpdb->get_results($wpdb->prepare(
    "SELECT record_type,COUNT(*) AS total FROM %i WHERE state IN ('claimed','held','uncertain','offered','payload','queued','link_ack','remote_ack','corrupt','unclaimed') OR resolution='do_not_retry' GROUP BY record_type", $table), ARRAY_A);
if ($wpdb->last_error !== '') exit(1);
$pending = array_column($counts, 'total', 'record_type');
$space = @disk_free_space($argv[4]);
$reader_ms = round((hrtime(true)-$started)/1e6,1);
echo json_encode(compact('eligible','reader_ms','recipients','config','routes','startup','queued','pending','space'), JSON_THROW_ON_ERROR);
