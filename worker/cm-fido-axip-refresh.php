<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !in_array(count($argv),[5,7],true)) exit(2);
require_once __DIR__ . '/cm-fido-axip-worker.php';
cm_fido_axip_load_wordpress($argv[1], $argv[2]);
global $wpdb;
$settings = get_option('cm_fido_settings', null);
$mail = get_option('cm_fido_packet_mail_config', null);
if (!is_array($settings) || !is_array($mail) || $wpdb->last_error !== '') exit(1);
$config = empty($mail['port1']['config_enabled']) ? ['enabled'=>false] : cm_fido_axip_load_config();
if (!empty($config['enabled'])) {
    // A malformed save must never be interpreted as a request to remove a working MAP.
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
    $reader = new CM_FIDO_AX25_FBB_Forwarder('', static fn()=>false, static function () {});
    $row = $reader->selectScheduled($partner,$peer,$routes,array_keys($config['peers']));
    if ($wpdb->last_error !== '') exit(1);
    echo json_encode(compact('key','row'), JSON_THROW_ON_ERROR);
    exit;
}
$startup = CM_FIDO_AXIP_Refresh::startup();
$queued = null;
if ($argv[3] === '1') {
    $reader = new CM_FIDO_AX25_FBB_Forwarder('', static fn()=>false, static function () {});
    $queued = $reader->queuedImmediatePartners($routes);
}
$table = CM_FIDO_FBB_Recovery_DB::table();
$counts = $wpdb->get_results($wpdb->prepare(
    "SELECT record_type,COUNT(*) AS total FROM %i WHERE state IN ('claimed','uncertain') OR resolution='do_not_retry' GROUP BY record_type", $table), ARRAY_A);
if ($wpdb->last_error !== '') exit(1);
$pending = array_column($counts, 'total', 'record_type');
$space = @disk_free_space($argv[4]);
echo json_encode(compact('config','routes','startup','queued','pending','space'), JSON_THROW_ON_ERROR);
