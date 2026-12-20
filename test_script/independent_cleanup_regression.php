<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', __DIR__);
$options = [];
$salt = 'original-wp-auth-salt';
function get_option(string $name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function add_option(string $name, $value, $unused = '', $autoload = false): bool {
    if (array_key_exists($name, $GLOBALS['options'])) { return false; }
    $GLOBALS['options'][$name] = $value;
    return true;
}
function wp_unslash($value): string { return stripslashes($value); }
function wp_salt($scheme): string { return $GLOBALS['salt']; }
function __($text, $domain = '') { return $text; }
class CM_FIDO_BPQ_Import { public static function users_table(): string { return 'wp_cm_fido_bpq_users'; } }
class FixtureDB {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    public bool $fail = false;
    public array $tables = [];
    public function prepare($sql, ...$args): array { return [$sql, $args]; }
    public function esc_like($name): string { return $name; }
    public function get_var($q) {
        $this->last_error = $this->fail ? 'fixture error' : '';
        return array_key_exists($q[1][0], $this->tables) ? $q[1][0] : null;
    }
    public function get_col($q): array {
        [$sql, $args] = $q;
        if (str_contains($sql, 'DISTINCT')) { return $this->tables[$args[1]][$args[0]] ?? []; }
        return array_values(array_filter($this->tables[$args[1]][$args[0]] ?? [], static fn($id) => $id > $args[3]));
    }
}
function check(bool $condition, string $name): void {
    if (!$condition) { echo "FAIL: $name\n"; exit(1); }
    echo "PASS: $name\n";
}
require_once __DIR__ . '/../includes/class-cm-fido-packet-chat.php';
require_once __DIR__ . '/../includes/class-cm-fido-plain-text.php';
require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-rules.php';
require_once __DIR__ . '/../worker/wordpress-bootstrap-guard.php';
$wpdb = new FixtureDB();
$wpActor = hash_hmac('sha256', 'wp:9', $salt);
$bpqActor = hash_hmac('sha256', 'bpq:9', $salt);
$sessionActor = hash_hmac('sha256', 'wp:11', $salt);
$wpdb->tables = [
    'wp_users' => ['ID' => [9, 11, 12]],
    'wp_cm_fido_bpq_users' => ['id' => [9, 11]],
    'wp_cm_fido_chat_profiles' => ['actor' => [$wpActor, $bpqActor]],
    'wp_cm_fido_chat_sessions' => ['actor' => [$sessionActor]],
    'wp_cm_fido_chat_messages' => ['sender' => [$wpActor], 'recipient' => [$sessionActor]],
];
$wpdb->fail = true;
check(!CM_FIDO_Packet_Chat::migrateIdentities() && $options === [], 'Database error does not publish an incomplete migration');
$wpdb->fail = false;
check(CM_FIDO_Packet_Chat::migrateIdentities(), 'Existing profile and presence IDs migrated');
check(CM_FIDO_Packet_Chat::actor(9) === $wpActor && CM_FIDO_Packet_Chat::actor(0, 9) === $bpqActor, 'WP and BPQ profiles retain distinct existing IDs');
check(CM_FIDO_Packet_Chat::actor(11) === $sessionActor, 'Active session and direct message IDs preserved');
$before = CM_FIDO_Packet_Chat::actor(12);
check($before !== hash_hmac('sha256', 'wp:12', $salt), 'New identity does not use WP auth salt');
check(!str_contains(serialize($options), $salt), 'Raw WP salt not persisted');
$salt = 'rotated-wp-salt';
check(CM_FIDO_Packet_Chat::actor(9) === $wpActor && CM_FIDO_Packet_Chat::actor(0, 9) === $bpqActor && CM_FIDO_Packet_Chat::actor(12) === $before, 'All actors stable after salt rotation');
check(CM_FIDO_Packet_Chat::actor(12) !== CM_FIDO_Packet_Chat::actor(0, 12), 'WP and BPQ namespaces distinct');
$old = $options;
check(CM_FIDO_Packet_Chat::migrateIdentities() && $options === $old, 'Migration idempotent');
check(CM_FIDO_Plain_Text::valid("HELLO <CALL> 50%\r\nCafé\t73"), 'Valid plain message content accepted without rewriting');
check(!CM_FIDO_Plain_Text::valid("A\0B") && !CM_FIDO_Plain_Text::valid("A\x1bB") && !CM_FIDO_Plain_Text::valid("\xff"), 'Binary controls and invalid UTF-8 rejected');
check(!CM_FIDO_Plain_Text::valid("header\nextra", false), 'Single-line header rejects newline');
check(CM_FIDO_Packet_Mail_Rules::parse("# <note> café\n* K1OLD * HOLD")[1] === [], 'Plain UTF-8 rule comments accepted');
check(CM_FIDO_Packet_Mail_Rules::parse("# comment\x00\n* K1OLD * HOLD")[1] !== [], 'Invalid hidden rule comment rejected');
$root = sys_get_temp_dir() . '/cm-fido-root-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/custom/deep/plugin/worker', 0700, true)) { throw new RuntimeException('fixture mkdir failed'); }
file_put_contents($root . '/wp-load.php', "<?php\n");
check(cm_fido_worker_wp_root($root) === realpath($root), 'Explicit WP path supported');
check(cm_fido_worker_wp_root('', $root . '/custom/deep/plugin/worker') === realpath($root), 'Find nonstandard ancestor WP root');
check(cm_fido_worker_wp_root($root . '/custom', $root . '/custom/deep/plugin/worker') === null, 'Invalid explicit root fails closed');
unlink($root . '/wp-load.php');
foreach (['/custom/deep/plugin/worker','/custom/deep/plugin','/custom/deep','/custom',''] as $suffix) { rmdir($root . $suffix); }
require_once __DIR__ . '/../includes/class-cm-fido-radio-archive.php';
$validate = new ReflectionMethod(CM_FIDO_Radio_Archive::class, 'privateDirectory');
$validate->setAccessible(true);
check($validate->invoke(null, ABSPATH . '/not-created-yet', true) === null, 'Archive cannot create a path inside WordPress');
check($validate->invoke(null, sys_get_temp_dir() . '/private-new-archive', true) !== null, 'Private archive directory can be created');
check($validate->invoke(null, sys_get_temp_dir() . '/../private-new-archive', true) === null, 'Archive rejects path traversal');

// WordPress slashes server variables. A document root containing a literal
// apostrophe must not be mistaken for a different, non-public directory.
$documentRoot = sys_get_temp_dir() . "/cm-fido-web-'root-" . bin2hex(random_bytes(8));
mkdir($documentRoot, 0700);
$previousRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
try {
    $_SERVER['DOCUMENT_ROOT'] = addslashes($documentRoot);
    check($validate->invoke(null, $documentRoot . '/archive', true) === null, 'Slashed document root is correctly resolved and rejected');
    $_SERVER['DOCUMENT_ROOT'] = "invalid\0root";
    check($validate->invoke(null, sys_get_temp_dir() . '/private-new-archive', true) === null, 'Invalid document root fails closed');
} finally {
    if ($previousRoot === null) { unset($_SERVER['DOCUMENT_ROOT']); } else { $_SERVER['DOCUMENT_ROOT'] = $previousRoot; }
    rmdir($documentRoot);
}
