<?php
declare(strict_types=1);
// CLI only. Usage: php axip-partner-report.php WP_ROOT SERVER_NAME [CALL ...]
if (PHP_SAPI !== 'cli') exit;
// The standard worker installer supplies both values in a systemd drop-in.
if ($argc === 1 && function_exists('exec')) {
    $lines = [];
    exec('systemctl show cm-fido-axip.service --property=Environment --value', $lines, $status);
    if ($status === 0) {
        $environment = implode(' ', $lines);
        if (preg_match('/(?:^| )WP_ROOT=(\/[^\s"]+)/', $environment, $root)
            && preg_match('/(?:^| )WP_SERVER_NAME=([a-zA-Z0-9.-]+)/', $environment, $host)) {
            $argv = [$argv[0], $root[1], $host[1]];
        }
        unset($lines, $environment);
    }
}
if (count($argv) < 3 || !is_file($argv[1].'/wp-load.php')) {
    fwrite(STDERR, "Usage: php axip-partner-report.php WP_ROOT SERVER_NAME [CALL ...]\n");
    exit(2);
}
$targets = array_slice($argv, 3) ?: ['N5CTS-11','N2MH-7','KE0GB-7','KC2NJV-8','KO4YAW-15'];
$bases = [];
foreach ($targets as $call) {
    if (!preg_match('/^[a-z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/iD', $call)) exit(2);
    $bases[] = strtoupper(explode('-', $call)[0]);
}
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = $argv[2];
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTPS'] = 'on';
// Avoid scheduling cron during a diagnostic bootstrap.
if (!defined('DOING_CRON')) define('DOING_CRON', true);
ob_start();
require $argv[1].'/wp-load.php';
ob_end_clean();
if (!class_exists('CM_FIDO_Packet_Mail_Settings')) {
    fwrite(STDERR, "Anything Goes BBS must be active.\n");
    exit(1);
}
global $wpdb;
$settings = get_option('cm_fido_packet_mail_config', []);
$port = $settings['port1'] ?? [];
$matches = static fn($call) => in_array(strtoupper(explode('-', trim($call))[0]), $bases, true);
$pick = static fn($row, $keys) => array_intersect_key($row, array_flip(explode(' ', $keys)));
$report = ['utc'=>gmdate('c'), 'requested'=>$targets, 'udp_ports'=>array_column($port['udp_ports'] ?? [], 'port'),
    'maps'=>[], 'partners'=>[], 'recovery'=>[]];
foreach ($port['maps'] ?? [] as $map) {
    if (!$matches($map['callsign'] ?? '')) continue;
    $safe = $pick($map, 'enabled callsign address protocol port source_port no_update keepalive netrom_crosslink persistent_link');
    if (!preg_match('/^[a-z0-9.:%_-]+$/iD', $safe['address'] ?? '')) $safe['address'] = '[omitted]';
    $report['maps'][] = $safe;
}
foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $route) {
    $commands = [];
    $include = $matches($route['callsign']);
    foreach (preg_split('/[\r\n|]+/', $route['connect_script'] ?? '') as $line) {
        $line = strtoupper(trim($line));
        if ($line === '' || in_array($line[0], [';', '#'], true)) continue;
        if (preg_match('/^(?:C|CONNECT) +(?:\d{1,3} +)?([A-Z0-9]{1,6}(?:-\d{1,2})?)$/D', $line, $m)) {
            $include = $include || $matches($m[1]);
            $commands[] = $line;
        } elseif (preg_match('/^(?:BBS|SKIPPROMPT|TEXTFORWARDING|DELAY +\d{1,2}|MSGTYPE +[BPTR]{1,4})$/D', $line)) {
            $commands[] = $line;
        } else {
            $commands[] = str_starts_with($line, 'EXPECT ') ? 'EXPECT [omitted]' : '[omitted]';
        }
    }
    if ($include) $report['partners'][] = $pick($route, 'callsign enabled interval reverse_interval request_reverse send_new_without_poll fbb_blocked allow_binary use_b1 use_b2 netrom_mailbox times incoming_timeout prompt_timeout reverse_timeout retry_cooldown personal_only bulletins_by_distribution forward_received_bulletins') + ['script'=>$commands];
}
$table = $wpdb->prefix.'cm_fido_fbb_recovery';
$wpdb->suppress_errors(true);
$sql = "SELECT peer,record_type,state,resolution,COUNT(*) AS records,MIN(created_at) AS oldest_utc,MAX(updated_at) AS latest_utc
    FROM %i WHERE SUBSTRING_INDEX(peer,'-',1) IN (".implode(',',array_fill(0,count($bases),'%s')).")
    GROUP BY peer,record_type,state,resolution ORDER BY latest_utc DESC";
$report['recovery'] = $wpdb->get_results($wpdb->prepare($sql, $table, ...$bases), ARRAY_A);
if ($wpdb->last_error) {
    $report['recovery'] = 'Recovery table unavailable';
} else {
    $sql = "SELECT peer,record_type,state,CASE WHEN record_type='outbound' THEN frame_id ELSE '' END AS outbound_bid,
        created_at,updated_at FROM %i WHERE state<>'resolved' AND SUBSTRING_INDEX(peer,'-',1) IN ("
        .implode(',',array_fill(0,count($bases),'%s')).") ORDER BY updated_at DESC LIMIT 50";
    $report['unresolved_latest_50'] = $wpdb->get_results($wpdb->prepare($sql, $table, ...$bases), ARRAY_A);
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
