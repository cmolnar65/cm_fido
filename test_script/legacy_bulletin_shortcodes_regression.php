<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('CM_FIDO_URL', 'https://example.org/plugin/');
define('CM_FIDO_VERSION', 'test');
require_once __DIR__ . '/../includes/class-cm-fido-legacy-bulletins.php';

final class CM_FIDO_Settings { public const OPTION_NAME = 'cm_fido'; }
final class CM_FIDO_Packet_Bulletins
{
    public static function areas_table(): string { return 'wp_areas'; }
    public static function bulletins_table(): string { return 'wp_bulletins'; }
}
function get_option(string $key, $default = false)
{
    return match ($key) {
        'cm_fido_legacy_bulletins' => ['enabled' => true, 'groups' => ['TECH.WW']],
        'cm_fido_legacy_bulletins_schema' => '1',
        'cm_fido' => ['enable_packet_mail' => 1],
        default => $default,
    };
}
function add_action(...$args): void {}
function add_shortcode(string $name, $handler): void { $GLOBALS['shortcodes'][$name] = $handler; }
function shortcode_exists(string $name): bool { return isset($GLOBALS['shortcodes'][$name]); }
function wp_enqueue_style(...$args): void {}
function wp_unslash(string $value): string { return $value; }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_url(string $value): string { return esc_html($value); }
function get_permalink(int $id): string { return 'https://example.org/?page_id=' . $id; }
function add_query_arg(array $args, string $url): string { return $url . '&' . http_build_query($args); }
function check(bool $condition, string $label): void
{
    if (!$condition) {
        echo "FAIL: $label\n";
        exit(1);
    }
    echo "PASS: $label\n";
}

$map = CM_FIDO_Legacy_Bulletins::mapping(['TECH.WW', '309', '1_K1ABC', 'Tue, 08 Dec 26 12:01:02 Z']);
check($map !== null && $map['article_number'] === 309 && $map['bid_key'] === '1_K1ABC', 'Legacy mappings retain their group, article number and BID');
check(CM_FIDO_Legacy_Bulletins::mapping(['TECH.WW', '4294967296', '1_K1ABC']) === null, 'New local identifiers cannot overlap imported numbers');

$old = static fn() => 'Old plugin';
$shortcodes = ['ko4yaw_get_bull_groups' => $old];
CM_FIDO_Legacy_Bulletins::shortcodes();
check($shortcodes['ko4yaw_get_bull_groups'] === $old, 'Existing shortcode handler wins during staging');
check(isset($shortcodes['ko4yaw_get_bull_list'], $shortcodes['ko4yaw_get_message']), 'The existing list and reader shortcode names are registered');

$wpdb = new class {
    public string $prefix = 'wp_';
    private array $params = [];

    public function prepare(string $query, ...$params): string
    {
        $values = [];
        $query = preg_replace_callback('/%[idsf]/', static function (array $match) use (&$params, &$values): string {
            $value = array_shift($params);
            if ($match[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            $values[] = $value;
            return $match[0];
        }, $query) ?? $query;
        $this->params = $values;
        return $query;
    }
    public function get_row(string $query): ?object
    {
        check(str_contains($query, "b.message_type='B'") && str_contains($query, 'a.enabled=1'), 'Reader restricts results to eligible bulletins');
        if (str_contains($query, 'm.article_number=%d')) {
            check(str_contains($query, 'b.bid_key=m.bid_key'), 'An old article number looks up the mapped BID rather than Fido numbering');
            return $this->params === ['TECH.WW', 309] ? (object) [
                'from_field' => 'K1ABC', 'subject' => 'Legacy <subject>', 'bid_key' => '1_K1ABC',
                'article_date' => 'Tue, 08 Dec 26 12:01:02 Z', 'posted' => '2026-12-08 12:01:02', 'body' => 'Body <script>',
            ] : null;
        }
        check($this->params === [5, 'TECH.WW'], 'New article IDs resolve only within their public group');
        return null;
    }
};

$_GET = ['groupname' => 'TECH.WW', 'message_id' => '309'];
$html = $shortcodes['ko4yaw_get_message']();
check(str_contains($html, 'Message 309 in TECH.WW') && str_contains($html, 'page_id=16757&amp;groupname=TECH.WW')
    && str_contains($html, '&lt;1_K1ABC&gt;') && str_contains($html, '&lt;script&gt;'), 'The existing reader markup, backlink and escaped article are used');
$_GET['message_id'] = '310';
check(str_contains($shortcodes['ko4yaw_get_message'](), 'unavailable'), 'An unmapped old number never falls back to another article');
$_GET['message_id'] = '4294967301';
$shortcodes['ko4yaw_get_message']();
$_GET['groupname'] = 'PRIVATE.WW';
check(str_contains($shortcodes['ko4yaw_get_message'](), 'No valid group name'), 'Groups outside the public allowlist are rejected');
