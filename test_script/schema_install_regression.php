<?php
/** Isolated installer fixture: no live WordPress site or database is touched. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
$root = sys_get_temp_dir() . '/agb-schema-' . bin2hex(random_bytes(6));
mkdir($root . '/wp-admin/includes', 0700, true);
file_put_contents($root . '/wp-admin/includes/upgrade.php', '<?php // fixture');
define('ABSPATH', $root . '/');
define('ARRAY_A', 'ARRAY_A');
$options = [];
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; return true; }
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function dbDelta($sql) {
    global $wpdb;
    ++$wpdb->calls;
    preg_match('/CREATE TABLE\s+(\w+)\s*\(/i', $sql, $m);
    $table = $m[1];
    if ($wpdb->blocked === $table) { return ['pretend success']; }
    $fields = $keys = [];
    foreach (explode("\n", $sql) as $line) {
        $line = trim($line);
        if (preg_match('/^(PRIMARY KEY|UNIQUE KEY|KEY)\s*(\w+)?\s*\((.*)\),?$/i', $line, $k)) {
            foreach (explode(',', $k[3]) as $i => $part) {
                preg_match('/^\s*(\w+)(?:\((\d+)\))?\s*$/', $part, $p);
                $keys[] = ['Key_name' => $k[1] === 'PRIMARY KEY' ? 'PRIMARY' : $k[2],
                    'Non_unique' => $k[1] === 'KEY' ? '1' : '0', 'Seq_in_index' => (string) ($i + 1),
                    'Column_name' => $p[1], 'Sub_part' => $p[2] ?? null];
            }
        } elseif (preg_match('/^\s*(\w+)\s+\w+\s*.*$/', $line, $c) && $c[1] !== 'CREATE') {
            $fields[] = ['Field' => $c[1]];
        }
    }
    $wpdb->tables[$table] = ['columns' => $fields, 'indexes' => $keys];
    return ['pretend success'];
}
final class SchemaFixtureDB {
    public string $prefix = 'custom_';
    public string $last_error = '';
    public bool $suppressed = false;
    public int $calls = 0;
    public ?string $blocked = null;
    public array $tables = [];
    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function suppress_errors($value) { $previous = $this->suppressed; $this->suppressed = $value; return $previous; }
    public function prepare($query, $table) { return str_replace('%i', $table, $query); }
    public function get_results($query, $format) {
        preg_match('/SHOW (COLUMNS|INDEX) FROM (\w+)/', $query, $m);
        $this->last_error = isset($this->tables[$m[2]]) ? '' : 'missing fixture table';
        return $this->tables[$m[2]][$m[1] === 'COLUMNS' ? 'columns' : 'indexes'] ?? null;
    }
}
$wpdb = new SchemaFixtureDB();
require __DIR__ . '/../includes/class-cm-fido-schema.php';
require __DIR__ . '/../includes/class-cm-fido-nodelist.php';
require __DIR__ . '/../includes/class-cm-fido-packet-users.php';
$count = 0;
function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    ++$GLOBALS['count'];
}
try {
    $n = new ReflectionClass(CM_FIDO_Nodelist::class);
    $nodeOption = $n->getConstant('SCHEMA_OPTION_NAME');
    $nodeVersion = $n->getConstant('SCHEMA_VERSION');
    $nodeTable = $n->getMethod('table_name')->invoke(null);
    $wpdb->blocked = $nodeTable;
    CM_FIDO_Nodelist::maybe_install();
    check(get_option($nodeOption) === false, 'failed creation must not set nodelist version');
    check(!$wpdb->suppressed, 'error suppression restored on failure');
    update_option($nodeOption, $nodeVersion);
    CM_FIDO_Nodelist::maybe_install();
    check(get_option($nodeOption) === false, 'legacy false success marker invalidated');
    $wpdb->blocked = null;
    CM_FIDO_Nodelist::maybe_install();
    check(CM_FIDO_Schema::current($nodeOption, $nodeVersion), 'nodelist retries and certifies schema');
    $calls = $wpdb->calls;
    CM_FIDO_Nodelist::maybe_install();
    check($wpdb->calls === $calls, 'certified schemas not reinstalled every request');
    delete_option($nodeOption . '_verified');
    CM_FIDO_Nodelist::maybe_install();
    check($wpdb->calls === $calls && CM_FIDO_Schema::current($nodeOption, $nodeVersion), 'healthy legacy schema verified without DDL');
    delete_option($nodeOption . '_verified');
    array_pop($wpdb->tables[$nodeTable]['indexes']);
    $wpdb->blocked = $nodeTable;
    CM_FIDO_Nodelist::maybe_install();
    check(get_option($nodeOption) === false, 'missing required index invalidates version');
    $wpdb->blocked = null;
    CM_FIDO_Nodelist::maybe_install();
    check(CM_FIDO_Schema::current($nodeOption, $nodeVersion), 'missing index repaired');

    $u = new ReflectionClass(CM_FIDO_Packet_Users::class);
    $userOption = $u->getConstant('DB_VERSION_OPTION');
    $userVersion = $u->getConstant('DB_VERSION');
    $install = $u->getMethod('install_tables');
    $profiles = $u->getMethod('profiles_table')->invoke(null);
    $callsigns = $u->getMethod('callsigns_table')->invoke(null);
    $wpdb->blocked = $callsigns;
    $install->invoke(null);
    check(isset($wpdb->tables[$profiles]) && get_option($userOption) === false, 'partially installed packet user tables not certified');
    $wpdb->blocked = null;
    $install->invoke(null);
    check(CM_FIDO_Schema::current($userOption, $userVersion), 'packet user retry verifies both tables');
    delete_option($userOption . '_verified');
    $wpdb->tables[$callsigns]['columns'] = array_slice($wpdb->tables[$callsigns]['columns'], 1);
    $wpdb->blocked = $callsigns;
    $install->invoke(null);
    check(get_option($userOption) === false, 'missing column invalidates existing version');
    $wpdb->blocked = null;
    $install->invoke(null);
    check(CM_FIDO_Schema::current($userOption, $userVersion), 'partial columns recover');
    echo "PASS $count schema installation checks\n";
} finally {
    unlink($root . '/wp-admin/includes/upgrade.php');
    rmdir($root . '/wp-admin/includes');
    rmdir($root . '/wp-admin');
    rmdir($root);
}
