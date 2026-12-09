<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-white-pages.php';

function check_white_pages(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    fwrite(STDOUT, 'PASS: ' . $description . "\n");
}

$sample = CM_FIDO_Packet_White_Pages::parse_record(
    'On 260604 MW5RRP/U @ GB7CIP.#32.GBR.EURO zip IO72XJ Hiro Aberystwyth, Wales'
);
check_white_pages($sample !== null && $sample['callsign'] === 'MW5RRP'
    && $sample['home_bbs'] === 'GB7CIP.#32.GBR.EURO'
    && $sample['postal_code'] === 'IO72XJ' && $sample['qth'] === 'Aberystwyth, Wales', 'parse a LinBPQ WP record');

$placeholder = CM_FIDO_Packet_White_Pages::parse_record(
    'On 260605 KC3TDC/U @ N3HYM.#FRD.MD.USA.NOAM zip ? KC3TDC ?'
);
check_white_pages($placeholder !== null && $placeholder['postal_code'] === '' && $placeholder['qth'] === '', 'unknown optional values');
check_white_pages(CM_FIDO_Packet_White_Pages::parse_record('On 260231 MW5RRP/U @ GB7CIP zip ? ? ?') === null, 'reject impossible dates');
check_white_pages(CM_FIDO_Packet_White_Pages::parse_record('On 260604 KC3TDC/U @ N3HYM.#FRD.MD.USA.NOAM z') === null, 'reject a truncated line');

$current = CM_FIDO_Packet_White_Pages::merge(null, $sample, 'KO4YAW-15', 'WP1');
check_white_pages($current['source_bid'] === 'WP1', 'new row retains the BID');
check_white_pages(CM_FIDO_Packet_White_Pages::merge($current, $sample, 'KO4YAW-15', 'WP1') === [], 'duplicate event is idempotent');
$older = array_replace($sample, ['update_date' => '2026-06-03', 'home_bbs' => 'ALT1']);
check_white_pages(CM_FIDO_Packet_White_Pages::merge($current, $older, 'KO4YAW-15', 'WP2') === [], 'older update leaves active values intact');
$candidate = array_replace($sample, ['update_date' => '2026-06-05', 'update_type' => 'G', 'home_bbs' => 'ALT1']);
$changes = CM_FIDO_Packet_White_Pages::merge($current, $candidate, 'KO4YAW-15', 'WP3');
check_white_pages(($changes['candidate_home_bbs'] ?? '') === 'ALT1' && !isset($changes['home_bbs']), 'non-definitive update is staged');
$update = array_replace($candidate, ['update_date' => '2026-06-06', 'update_type' => 'U', 'postal_code' => '', 'name' => '']);
$changes = CM_FIDO_Packet_White_Pages::merge(array_replace($current, $changes), $update, 'KO4YAW-15', 'WP4');
check_white_pages(($changes['home_bbs'] ?? '') === 'ALT1' && $changes['candidate_home_bbs'] === ''
    && !isset($changes['postal_code']) && !isset($changes['name']), 'newer definitive update changes route and preserves known optional fields');

define('ARRAY_A', 'ARRAY_A');
$wpdb = new class {
    public string $prefix = 'test_';
    public string $last_error = '';
    public array $records = [];
    public function prepare(string $sql, string $call): string { return $call; }
    public function get_row(string $call, string $format): ?array { return $this->records[$call] ?? null; }
    public function insert(string $table, array $row): int
    {
        $this->records[$row['callsign']] = $row;
        return 1;
    }
    public function update(string $table, array $row, array $where): int
    {
        $call = $where['callsign'];
        $this->records[$call] = array_replace($this->records[$call], $row);
        return 1;
    }
};
$counts = CM_FIDO_Packet_White_Pages::apply_message(
    "R:260608/0000Z 14732@GB7RJJ.#79.GBR.EURO LinBPQ6.0.25\r\n"
    . "On 260604 KC3TDC/U @ N3HYM.#FRD.MD.USA.NOAM z\r\n"
    . "On 260604 MW5RRP/U @ GB7CIP.#32.GBR.EURO zip IO72XJ Hiro Aberystwyth, Wales\r\n",
    'KO4YAW-15', 'WP5'
);
check_white_pages($counts === ['valid' => 1, 'malformed' => 1]
    && ($wpdb->records['MW5RRP']['home_bbs'] ?? '') === 'GB7CIP.#32.GBR.EURO', 'a valid record after a malformed line is applied');

require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-mail-settings.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-bulletins.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-wp-outbound.php';

function get_option(string $option, $default = false)
{
    return $option === CM_FIDO_Packet_Mail_Settings::OPTION_NAME
        ? ['nodecall' => 'KO4YAW-7', 'bbs_appl_call' => 'KO4YAW-1', 'h_route' => '#CO.USA.NOAM']
        : $default;
}

$line = CM_FIDO_Packet_WP_Outbound::record('261208', 'K1ABC', 'KO4YAW.#CO.USA.NOAM');
check_white_pages($line === 'On 261208 K1ABC/U @ KO4YAW.#CO.USA.NOAM zip ? ? ?',
    'outbound records round-trip without optional profile data');

$tag = CM_FIDO_Packet_WP_Outbound::PUBLISH . 'N2NOV';
$destination = 'REMOTE.#NY.USA.NOAM';
$partner = ['callsign' => 'N2NOV', 'enabled' => true, 'fbb_blocked' => true,
    'wp_send' => true, 'wp_destination' => 'WP@' . $destination];
$routes = [['callsign' => 'K9OTHER', 'enabled' => true, 'to_calls' => 'WP'], $partner];
$route = CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P', 'WP', $destination, '', $routes, $tag);
check_white_pages($route['state'] === 'ready_route' && $route['route_peer'] === 'N2NOV',
    'a generated batch is pinned to its authorized forwarding card');
$routes[1]['wp_send'] = false;
$route = CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P', 'WP', $destination, '', $routes, $tag);
check_white_pages($route['state'] === 'awaiting_route' && $route['route_peer'] === '',
    'disabling publication on a card stops already queued batches from using any other card');

$transit = CM_FIDO_Packet_WP_Outbound::TRANSIT;
$routes = [
    ['callsign' => 'K1IN', 'fbb_blocked' => true, 'enabled' => true, 'at_callsign' => 'REMOTE'],
    ['callsign' => 'K2OUT', 'fbb_blocked' => true, 'enabled' => true, 'hr_routes' => '#NY.USA.NOAM'],
    ['callsign' => 'K3WP', 'fbb_blocked' => true, 'enabled' => true, 'to_calls' => 'WP'],
];
$route = CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P', 'WP', $destination, 'K1IN-7', $routes, $transit);
check_white_pages($route['state'] === 'ready_route' && $route['route_peer'] === 'K2OUT',
    'transit follows the addressed system and skips the incoming peer and generic TO WP rules');
$route = CM_FIDO_Packet_Bulletins::resolve_outgoing_route('P', 'WP', $destination, "K1IN-7\nR:261208/0100Z @:REMOTE", $routes, $transit);
check_white_pages($route['state'] === 'deferred' && $route['reason'] === 'route_loop_prevented',
    'visited destinations are suppressed');
check_white_pages(CM_FIDO_Packet_WP_Outbound::is_local('KO4YAW-1.#CO.USA.NOAM'), 'local BBS application address is recognized');

$wpdb = new class {
    public string $prefix = 'test_';
    public int $insert_id = 17;
    public array $message = [];
    public function insert(string $table, array $message): int
    {
        $this->message = $message;
        return 1;
    }
};
$body = "R:261208/0000Z @:K1IN\r\n" . $line . "\r\n";
$raw = "MID: WP1\r\nTO: WP@" . $destination . "\r\nBODY: " . strlen($body) . "\r\n\r\n" . $body;
$id = CM_FIDO_Packet_WP_Outbound::queue_transit('WP1', 'K1IN-7', $destination, 'WP Update', $body, 'K1IN-7', $raw);
[$headers, $relayed] = explode("\r\n\r\n", $wpdb->message['raw_message'], 2);
check_white_pages($id === 17 && $wpdb->message['bid_key'] === 'WP1'
    && str_contains($wpdb->message['route_lines'], 'K1IN-7') && str_ends_with($relayed, $body)
    && str_contains($relayed, '@:KO4YAW.#CO.USA.NOAM') && str_contains($headers, 'BODY: ' . strlen($relayed)),
    'B2 transit keeps its BID and data, records the routing hop, and updates the body length');
