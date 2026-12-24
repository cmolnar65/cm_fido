<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-bbs-url.php';
require_once __DIR__ . '/../includes/class-cm-fido-page-layout.php';
require_once __DIR__ . '/../includes/class-cm-fido-packet-bulletins.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        echo "FAIL: $label\n";
        exit(1);
    }
    echo "PASS: $label\n";
}
final class CM_FIDO_Settings {
    public const OPTION_NAME = 'settings';
    public static function defaults(): array { return []; }
}
final class Redirect extends RuntimeException {}
function home_url(string $path): string { return 'https://example.org' . $path; }
function __(string $text, string $domain): string { return $text; }
function esc_html__(string $text, string $domain): string { return htmlspecialchars($text); }
function esc_attr__(string $text, string $domain): string { return htmlspecialchars($text); }
function esc_url(string $url): string { return htmlspecialchars($url); }
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 27; }
function get_option($name, $default): array { return ['enable_packet_mail' => true]; }
function absint($value): int { return abs((int) $value); }
function check_admin_referer(string $action): void
{
    check($action === 'cm_fido_packet_mark_all_read_4', 'Mark All Read checks the area-bound nonce');
}
function wp_safe_redirect(string $url, int $status): void { throw new Redirect($url, $status); }

$wpdb = new class {
    public string $prefix = 'wp_';
    public array $prepared = [];
    public int $latest = PHP_INT_MAX;
    public int $affected = 30;
    public function prepare(string $sql, ...$args): string
    {
        $values = [];
        $sql = preg_replace_callback('/%[idsf]/', static function (array $match) use (&$args, &$values): string {
            $value = array_shift($args);
            if ($match[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            $values[] = $value;
            return $match[0];
        }, $sql) ?? $sql;
        $this->prepared[$sql] = $values;
        return $sql;
    }
    public function get_var(string $sql)
    {
        if (str_starts_with($sql, 'SELECT area_tag')) {
            return 'TECH';
        }
        check($this->prepared[$sql] === [4, '2026-12-09 00:02:00', 50], 'Navigation uses area, effective date and message number');
        return str_contains($sql, ' > ') && str_contains($sql, ' ASC') ? 56 : null;
    }
    public function query(string $sql): int
    {
        check($this->prepared[$sql] === [27, 27, 4, $this->latest]
            && str_contains($sql, 'r ON r.user_id=%d AND r.bulletin_id=b.id')
            && str_contains($sql, "WHERE b.area_id=%d AND a.enabled=1 AND b.message_type='B' AND b.message_number<=%d AND r.bulletin_id IS NULL")
            && str_contains($sql, 'ON DUPLICATE KEY UPDATE'), 'Bulk read is user- and area-scoped, bounded and safe to repeat');
        return $this->affected;
    }
};
$adjacent = new ReflectionMethod(CM_FIDO_Packet_Bulletins::class, 'adjacent_message_url');
$message = (object) ['message_date_utc' => null, 'received_at' => '2026-12-09 00:02:00', 'message_number' => 50];
$previous = $adjacent->invoke(null, 'TECH', 4, $message, true);
$next = $adjacent->invoke(null, 'TECH', 4, $message, false);
ob_start();
CM_FIDO_Page_Layout::message_navigation($previous, $next);
$nav = ob_get_clean();
check(str_contains($nav, '/TECH/56/') || str_contains($nav, '/tech/56/'), 'Previous links to the newer bulletin in the same area');
check(str_contains($nav, 'aria-disabled="true">Next Message'), 'A missing neighbor renders disabled');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['area_id'] = '4';
try {
    CM_FIDO_Packet_Bulletins::mark_all_read_action();
} catch (Redirect $redirect) {
    check($redirect->getCode() === 303 && strcasecmp($redirect->getMessage(), home_url('/cm-fido/packet/bulletins/tech/')) === 0,
        'Mark All Read returns to the area list');
}
$wpdb->latest = 50;
check(CM_FIDO_Packet_Bulletins::mark_area_read_through(27, 4, 50), 'Read-through applies the specified last message number');
$wpdb->affected = 0;
check(CM_FIDO_Packet_Bulletins::mark_area_read_through(27, 4, 50), 'Repeating an already-read range succeeds with no affected rows');
