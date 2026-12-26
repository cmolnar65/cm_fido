<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
function sanitize_text_field(string $value): string { return trim($value); }
function esc_attr($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_attr__(string $value, string $domain = ''): string { return esc_attr($value); }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_html__(string $value, string $domain = ''): string { return esc_html($value); }
function __(string $value, string $domain = ''): string { return $value; }
function checked($value, $expected = true, bool $echo = true): string { return $value == $expected ? ' checked="checked"' : ''; }
function selected($value, $expected = true, bool $echo = true): string { return $value == $expected ? ' selected="selected"' : ''; }
require_once dirname(__DIR__) . '/includes/class-cm-fido-packet-mail-settings.php';
function check_setting(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
$clean = new ReflectionMethod(CM_FIDO_Packet_Mail_Settings::class, 'clean_maps');
$render = new ReflectionMethod(CM_FIDO_Packet_Mail_Settings::class, 'render_maps');
if (PHP_VERSION_ID < 80100) { $clean->setAccessible(true); $render->setAccessible(true); }
$rows = $clean->invoke(null, [
    ['callsign' => 'N0AAA', 'address' => '192.0.2.1', 'protocol' => 'UDP', 'persistent_link' => '1'],
    ['callsign' => 'N0BBB', 'address' => '192.0.2.2', 'protocol' => 'UDP'],
    ['callsign' => 'N0CCC', 'address' => '192.0.2.3', 'protocol' => 'UDP', 'persistent_link' => '2'],
]);
check_setting($rows[0]['persistent_link'] === 1, 'per-peer opt-in is saved');
check_setting($rows[1]['persistent_link'] === 0, 'existing MAP without opt-in remains disabled');
check_setting($rows[2]['persistent_link'] === 0, 'invalid checkbox value does not enable persistence');
ob_start();
$render->invoke(null, $rows);
$html = (string) ob_get_clean();
check_setting(strpos($html, 'Maintain link') !== false, 'MAP table labels the option');
check_setting(strpos($html, 'name="cm_fido_packet_mail_config[port1][maps][0][persistent_link]" value="1" checked="checked"') !== false,
    'MAP table renders the enabled checkbox');
echo "PASS: AX/IP persistent-link settings checks\n";
