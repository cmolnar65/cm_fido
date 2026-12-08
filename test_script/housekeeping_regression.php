<?php
/** Offline retention checks with a fake delivery database and real temporary files. */
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
define('DB_NAME', 'retention_test');
define('DAY_IN_SECONDS', 86400);
require_once dirname(__DIR__) . '/includes/class-cm-fido-housekeeping.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-bulletins.php';
require_once dirname(__DIR__) . '/worker/class-cm-fido-file-retention.php';

final class CM_FIDO_Settings { public const OPTION_NAME = 'settings'; }
final class CM_FIDO_Packet_Mail_Settings
{
    public const OPTION_NAME = 'packet';
    public const FORWARDING_OPTION = 'partners';
    public static function configured_outgoing_routes(?array $cards = null): array { return $cards ?? []; }
}

function update_option(string $key, array $value, bool $autoload): void {}
function maybe_unserialize($value) { return $value === null ? null : unserialize($value, ['allowed_classes' => false]); }

function expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}

final class HousekeepingDatabase
{
    public string $prefix = 'test_';
    public string $options = 'test_options';
    public string $last_error = '';
    public array $queries = [];
    public array $policies = [
        'settings' => ['housekeeping_enabled' => 0, 'enable_packet_mail' => 1],
        'packet' => ['delivery_retention_days' => 30],
        'partners' => [['callsign' => 'HOLD', 'delivery_retention_days' => 0]],
    ];
    public array $states = ['OFFLINE' => 'ready_route', 'HEALTHY' => 'sent', 'ACTIVE' => 'in_transfer', 'HOLD' => 'ready_route'];
    public string $parent = 'ready_route';
    public bool $simulate_claim_race = true;

    private array $prepared = [];

    public function prepare(string $sql, ...$args): string
    {
        $args = count($args) === 1 && is_array($args[0]) ? $args[0] : $args;
        $offset = 0;
        $text = preg_replace_callback('/%[sd]/', static function (array $match) use ($args, &$offset): string {
            $value = $args[$offset++];
            return $match[0] === '%d' ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, $sql);
        $this->prepared[$text] = [$sql, $args];
        return $text;
    }
    public function get_var(string $statement)
    {
        [$sql, $args] = $this->prepared[$statement] ?? [$statement, []];
        if (str_contains($sql, 'option_value')) {
            return serialize($this->policies[$args[0]]);
        }
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
            return '1';
        }
        return '45';
    }
    public function get_col(string $statement): array
    {
        $this->queries[] = $statement;
        return array_values($this->states);
    }
    public function get_results($statement, string $format): array
    {
        $statement = $this->prepared[$statement] ?? $statement;
        $this->queries[] = $statement;
        if (is_array($statement) && str_contains($statement[0], 'SELECT outgoing_id,route_peer,queued_at')) {
            expect(str_contains($statement[0], "state IN ('ready_route','deferred')") && $statement[1][0] === 'HOLD'
                && $statement[1][1] === '', 'delivery scan excludes claims and honors the partner opt-out');
            return $this->states['OFFLINE'] === 'ready_route'
                ? [['outgoing_id' => 45, 'route_peer' => 'OFFLINE', 'queued_at' => '2025-01-01 00:00:00']] : [];
        }
        return [];
    }
    public function query($statement): int
    {
        $statement = $this->prepared[$statement] ?? $statement;
        $this->queries[] = $statement;
        if (is_array($statement) && str_contains($statement[0], "SET state='expired'")) {
            expect(str_contains($statement[0], "state IN ('ready_route','deferred') AND queued_at=%s"),
                'expiration compares the current state and immutable queue timestamp');
            if ($this->simulate_claim_race) {
                $this->states['OFFLINE'] = 'in_transfer';
                return 0;
            }
            $this->states['OFFLINE'] = 'expired';
            return 1;
        }
        if (is_array($statement) && str_contains($statement[0], "state_detail='bulletin_deliveries_expired'")) {
            $this->parent = $statement[1][0];
        }
        return 0;
    }
}

$wpdb = new HousekeepingDatabase();
expect(CM_FIDO_Housekeeping::run() === null && !$wpdb->queries, 'disabled housekeeping makes no changes');
$result = CM_FIDO_Housekeeping::run(true);
expect($result['counts']['packet_deliveries_expired'] === 1 && $wpdb->states['OFFLINE'] === 'ready_route',
    'the preview reports a candidate without expiring it');
$wpdb->policies['settings']['housekeeping_enabled'] = 1;
$result = CM_FIDO_Housekeeping::run();
expect($result['counts']['packet_deliveries_expired'] === 0 && $wpdb->states['OFFLINE'] === 'in_transfer',
    'a claim acquired after preview wins over expiration');

$wpdb->simulate_claim_race = false;
$wpdb->states['OFFLINE'] = 'ready_route';
$result = CM_FIDO_Housekeeping::run();
expect($result['counts']['packet_deliveries_expired'] === 1 && $wpdb->states === [
    'OFFLINE' => 'expired', 'HEALTHY' => 'sent', 'ACTIVE' => 'in_transfer', 'HOLD' => 'ready_route',
] && $wpdb->parent === 'ready_route', 'one expiration preserves acknowledged, live and opted-out deliveries');

$wpdb->states['OFFLINE'] = 'ready_route';
$wpdb->states['ACTIVE'] = $wpdb->states['HOLD'] = 'sent';
CM_FIDO_Housekeeping::run();
expect($wpdb->parent === 'completed', 'mixed expiration and acknowledgment settles the parent without marking it sent');

$wpdb->policies['packet'] += ['packet_retention_messages' => 10, 'packet_retention_days' => 30, 'bid_retention_days' => 90];
$wpdb->policies['settings'] += ['ftn_retention_messages' => 20, 'ftn_retention_days' => 60];
$wpdb->queries = [];
CM_FIDO_Housekeeping::run(true);
$queries = implode("\n", array_map(static function ($statement): string {
    return is_array($statement) ? $statement[0] : $statement;
}, $wpdb->queries));
expect(str_contains($queries, ' AND EXISTS (SELECT 1 FROM test_cm_fido_packet_bulletins n') && str_contains($queries, 'm.created_at < ') && str_contains($queries, 'n.area_id <=> m.area_id')
    && str_contains($queries, 'LIMIT 1 OFFSET 9') && str_contains($queries, 'LIMIT 1 OFFSET 19'),
    'both retention protections combine with AND using the newest quota per area');
expect(str_contains($queries, 'FROM test_cm_fido_outbox m') && str_contains($queries, "d.status NOT IN ('sent','cancelled')"),
    'FidoNet covers the actual sent outbox table and protects outstanding echo delivery');
expect(str_contains($queries, 'test_cm_fido_packet_message_quarantine') && str_contains($queries, "state NOT IN ('receiving','pending_toss')"),
    'BID cleanup excludes live and quarantined references');

$directory = sys_get_temp_dir() . '/cm-fido-retention-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    $log = $directory . '/test.jsonl';
    $now = time();
    $old = json_encode(['started_at' => gmdate('c', $now - 9 * DAY_IN_SECONDS)]) . "\n";
    $new = json_encode(['started_at' => gmdate('c', $now)]) . "\n";
    expect(CM_FIDO_File_Retention::append($log, $old . "unparsed\n" . $new)
        && CM_FIDO_File_Retention::prune_log($log, 7, ['started_at'], $now)
        && file_get_contents($log) === "unparsed\n" . $new, 'file log pruning preserves fresh and unknown records');
    $part = $directory . '/.cm-fido-20260101000000-0123456789abcdef.part';
    $packet = $directory . '/inbound-20260101000000-0123456789abcdef.pkt';
    file_put_contents($part, 'partial');
    file_put_contents($packet, 'preserve for recovery');
    touch($part, $now - 9 * DAY_IN_SECONDS);
    touch($packet, $now - 9 * DAY_IN_SECONDS);
    expect(CM_FIDO_File_Retention::prune_binkp_partials($directory, 7, $now) === 1 && is_file($packet),
        'spool retention removes only an abandoned recognized temporary file');
} finally {
    foreach (glob($directory . '/{*,.cm-fido-*}', GLOB_BRACE) ?: [] as $path) {
        unlink($path);
    }
    rmdir($directory);
}
