<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
function __(string $text, string $domain): string { return $text; }
function esc_html__(string $text, string $domain): string { return htmlspecialchars($text, ENT_QUOTES); }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_attr($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
function wp_kses_post(string $html): string { return strip_tags($html, "<details><summary><dl><dt><dd>"); }
function esc_url($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
function sanitize_html_class($value): string { return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $value); }
function get_option($key, $default = false) { global $maps; return ['port1' => ['maps' => $maps]]; }
final class CM_FIDO_Packet_Mail_Settings {
    public const OPTION_NAME = 'packet-settings';
    public static function defaults(): array { return ['port1'=>['maps'=>[]]]; }
}
require_once __DIR__.'/../includes/class-cm-fido-menu-standard.php';
function add_query_arg($key,$value,$url) { return $url.'?'.http_build_query([$key=>$value]); }
final class CM_FIDO_BBS_URL { public static function url(string $path=''): string { return '/bbs/' . $path; } }
require __DIR__ . '/../includes/class-cm-fido-messages.php';
function ck_route(bool $pass, string $label): void {
    if (!$pass) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}
function row_for(string $html, string $callsign): string {
    $needle = '<th scope="row">' . $callsign . '</th>';
    $pos = strpos($html, $needle);
    if ($pos === false) throw new RuntimeException('Missing row ' . $callsign);
    $end = strpos($html, '</tr>', $pos);
    return substr($html, $pos, $end - $pos);
}
function render_routes(?array $snapshot, int $now): string {
    $render = new ReflectionMethod(CM_FIDO_Messages::class, 'render_packet_routes_snapshot');
    $render->setAccessible(true);
    ob_start();
    $render->invoke(null, $snapshot, $now);
    return (string) ob_get_clean();
}
$now = 1800000000;
$maps = [];
foreach (['KE0GB-7','WW2HCA-7','K0WL-7','N2MH-7','N2NOV-7','KC2NJV-8'] as $call) {
    $maps[] = ['enabled'=>true, 'protocol'=>'UDP', 'callsign'=>$call];
}
$maps[] = ['enabled'=>false, 'protocol'=>'UDP', 'callsign'=>'N5CTS-11'];
$snapshot = [
    'schema_version'=>8, 'updated_at'=>gmdate('c', $now), 'port'=>1,
    'peers'=>[
        'KE0GB-7'=>['state'=>'disconnected', 'direction'=>'outbound',
            'last_heard'=>gmdate('c', $now - 20), 'route_quality'=>203, 'routed_nodes'=>475,
            'frames_received'=>14, 'accepted_frames_received'=>298, 'retries'=>0,
            'netrom_seen'=>true, 'netrom_outbound_acknowledged'=>true],
        'WW2HCA-7'=>['state'=>'connected', 'direction'=>'inbound',
            'link_type'=>'Node-Node', 'last_heard'=>gmdate('c', $now - 1800),
            'netrom_seen'=>false, 'netrom_outbound_acknowledged'=>true],
        'K0WL-7'=>['state'=>'disconnected', 'direction'=>'outbound',
            'last_heard'=>gmdate('c', $now - 1801)],
        'N2MH-7'=>['state'=>'waiting', 'last_heard'=>''],
        'N2NOV-7'=>['state'=>'connecting', 'direction'=>'outbound',
            'last_heard'=>gmdate('c', $now + 90)],
    ],
];
$html = render_routes($snapshot, $now);
ck_route(str_contains($html, 'bbs_menu=utilities') && !str_contains($html,'Packet station'), 'Routes return to Utilities');
function displayed_calls(string $html): array {
    preg_match_all('/<th scope="row">([^<]+)<\/th>/', $html, $matches);
    return $matches[1];
}
ck_route(displayed_calls($html) === ['WW2HCA-7','KE0GB-7','K0WL-7','N2MH-7','N2NOV-7','KC2NJV-8'],
    'connected first, then recent, older and unheard peers including future or missing observations');
$activity = $snapshot;
$activity['peers']['N2MH-7']['last_heard'] = gmdate('c', $now-1);
ck_route(array_slice(displayed_calls(render_routes($activity, $now)), 0, 3) === ['WW2HCA-7','N2MH-7','KE0GB-7'],
    'recent peers sort newest first while connected peers stay at the top');
ck_route(displayed_calls(render_routes($snapshot, $now+46)) === array_slice(array_column($maps, 'callsign'),0,6),
    'stale snapshot falls back to saved order');
$ke = row_for($html, 'KE0GB-7');
ck_route(str_contains($ke, 'Disconnected') && str_contains($ke, 'Heard within 30 minutes'),
    'disconnected link and recently heard peer are separate');
ck_route(str_contains($ke, 'Last: Outbound') && str_contains($ke, 'Last: NET/ROM received; NET/ROM TX acknowledged'),
    'disconnected link evidence is marked as last connection');
ck_route(str_contains($ke, '>203</td>') && str_contains($ke, '>475</td>')
    && str_contains($ke, '>298</td>'), 'route quality, node and frame counts remain visible');
$ww = row_for($html, 'WW2HCA-7');
ck_route(str_contains($ww, 'Connected') && str_contains($ww, 'Node-Node')
    && str_contains($ww, 'Heard within 30 minutes'), 'connected link and boundary-time activity are shown');
ck_route(str_contains($ww, 'Current: Inbound') && str_contains($ww, 'Current: NET/ROM TX acknowledged'),
    'connected evidence and direction are marked current');
ck_route(str_contains(row_for($html, 'K0WL-7'), 'Last heard over 30 minutes ago'), 'older frame is not described as recent');
ck_route(str_contains(row_for($html, 'N2MH-7'), 'Not heard since worker start'), 'no received frame is distinguished');
$nov = row_for($html, 'N2NOV-7');
ck_route(str_contains($nov, 'Time unavailable') && str_contains($nov, 'Attempt: Outbound'),
    'future time is not recent and connecting direction is an attempt');
ck_route(substr_count(row_for($html, 'KC2NJV-8'), 'Unavailable') >= 2 && str_contains(row_for($html, 'KC2NJV-8'), 'N/A'), 'missing peer state, activity and counters are unavailable');
ck_route(!str_contains($html, 'N5CTS-11'), 'disabled MAP peer remains hidden');
ck_route(str_contains($html, 'outgoing NET/ROM frame is acknowledged'), 'Node-Node explanation includes outbound acknowledgment');
$stale = $snapshot;
ck_route(str_contains($html, 'Independent NODES pacing</strong> · Unavailable'), 'older workers have no implied pacing setting');
$snapshot['nodes_tx'] = ['independent'=>true, 'peers'=>['N2NOV-7'=>[
    'state'=>'sending', 'sent'=>32, 'total'=>48, 'eta'=>$now+87, 'expiry_warning'=>true, 'last_sent'=>$now-10, 'last_complete'=>$now-1300,
    'destinations'=>352, 'completed'=>6, 'failed'=>2, 'interrupted'=>1, 'next'=>$now+12,
]]];
$html = render_routes($snapshot, $now);
$row = row_for($html, 'N2NOV-7');
ck_route(str_contains($html, 'Independent NODES pacing</strong> · Enabled') && str_contains($row, 'Sending · 32/48')
    && str_contains($row, 'Remaining fragments</dt><dd>16</dd>') && str_contains($row, 'Route expiry risk')
    && str_contains($row, gmdate('Y-m-d H:i:s', $now+87))
    && str_contains($row, '352</dd>') && str_contains($row, gmdate('Y-m-d H:i:s', $now+12))
    && str_contains($row, gmdate('Y-m-d H:i:s', $now-1300)) && !str_contains(row_for($html, 'KE0GB-7'), '32/48'),
    'expandable outbound progress, destinations and UTC times belong to the selected MAP');
$snapshot['nodes_tx']['independent'] = false;
ck_route(str_contains(render_routes($snapshot, $now), 'Independent NODES pacing</strong> · Disabled'), 'legacy pacing is explicit');
ck_route(!str_contains(render_routes($snapshot, $now+46), '32/48'), 'stale outbound progress is suppressed');
$stale['updated_at'] = gmdate('c', $now - 46);
$html = render_routes($stale, $now);
ck_route(str_contains($html, 'unavailable or stale') && str_contains(row_for($html, 'KE0GB-7'), 'Unavailable')
    && !str_contains(row_for($html, 'KE0GB-7'), 'Heard within 30 minutes'), 'stale snapshot is not presented as current');
$future = $snapshot;
$future['updated_at'] = gmdate('c', $now + 46);
$html = render_routes($future, $now);
ck_route(str_contains($html, 'unavailable or stale') && str_contains(row_for($html, 'KE0GB-7'), 'Unavailable'),
    'future-dated snapshot beyond clock tolerance is unavailable');
$maps = [];
$html = render_routes(null, $now);
ck_route(str_contains($html, 'colspan="24"') && str_contains($html, 'No enabled UDP or Raw IP MAP peers'),
    'empty table retains correct column span');
echo "PASS Packet Routes regression\n";
