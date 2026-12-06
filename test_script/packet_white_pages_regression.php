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
