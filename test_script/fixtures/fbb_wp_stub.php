<?php
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
// Offline receiver stub. Only the bootstrap test enables failure injection.
class wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare($query, ...$args) { return $query; }
    public function get_col($query): array {
        if (strpos($query, 'SHOW COLUMNS') === false) return [];
        return ['record_id','record_type','peer','owner_session','sequence_no','frame_id','state','payload',
            'version','resolution','resolution_note','resolved_by','created_at','updated_at'];
    }
    public function esc_like($text): string { return $text; }
    public function get_var($query) {
        if (strpos($query, 'SHOW TABLES') !== false) return 'wp_cm_fido_fbb_recovery';
        if (strpos($query, 'GET_LOCK') !== false || strpos($query, 'IS_USED_LOCK') !== false) return 1;
        return null;
    }
    public function get_row($query, $output = null) { return null; }
    public function get_results($query, $output = null): array { return []; }
    public function insert($table, $data, $format = null): int {
        if (!defined('FBB_TEST_FIXTURE_ROOT')) return 1;
        $recordType = (string) ($data['record_type'] ?? 'unknown');
        $failCheckpoint = $recordType === 'checkpoint' && is_file(FBB_TEST_FIXTURE_ROOT . '/fail-checkpoint');
        file_put_contents(FBB_TEST_FIXTURE_ROOT . '/db-insert-events.log', $recordType . ':' . ($failCheckpoint ? 'reject' : 'accept') . "\n", FILE_APPEND);
        return $failCheckpoint ? 0 : 1;
    }
    public function query($query) { return 1; }
}
class CM_FIDO_Packet_Bulletins {
    public static function incoming_table(): string { return 'fixture_incoming'; }
}
function get_option($name, $default = false) { return $name === 'cm_fido_fbb_recovery_schema' ? '1' : $default; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
$wpdb = new wpdb();
