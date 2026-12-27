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

function add_settings_error($option, $code, $description): void {
    global $errors;
    $errors[] = $code;
}
$errors = [];
$sanitize = new ReflectionMethod(CM_FIDO_Packet_Mail_Settings::class, 'sanitize_port1');
if (PHP_VERSION_ID < 80100) $sanitize->setAccessible(true);
$fields = ['nodes_gap'=>2, 'nodes_min_quality'=>121, 'nodes_min_lifetime'=>450];
$saved = $sanitize->invoke(null, $fields + ['reconnect_delay'=>300], []);
check_setting(array_intersect_key($saved,$fields) === $fields && !$errors, 'Port 1 stores independent NODES controls');
$bad = $sanitize->invoke(null, ['nodes_gap'=>0,'nodes_min_quality'=>256,'nodes_min_lifetime'=>4500,'reconnect_delay'=>300], $saved);
check_setting(array_intersect_key($bad,$fields) === $fields && count($errors) === 3, 'invalid NODES controls keep last saved settings');

$rows[1]['enabled'] = 1;
ob_start();
$render->invoke(null, $rows);
$sorted = ob_get_clean();
preg_match_all('/\[maps\]\[(\d+)\]\[callsign\]/', $sorted, $indices);
check_setting($indices[1] === ['1','0','2'], 'enabled MAPs come first with original field indices and stable ties');
$rows[1]['address'] = '192.0.2.42';
$post = [1=>$rows[1], 0=>$rows[0], 2=>$rows[2]];
$roundtrip = $sanitize->invoke(null, ['maps'=>$post,'reconnect_delay'=>300], $saved);
check_setting($roundtrip['maps'] === $rows, 'saving an edited MAP restores configuration order and preserves the edit');

$group = new ReflectionMethod(CM_FIDO_Packet_Mail_Settings::class, 'forwarding_display_groups');
if (PHP_VERSION_ID < 80100) $group->setAccessible(true);
$profiles = [(object)['user_id'=>4], (object)['user_id'=>8]];
$partners = [8=>['enabled'=>1]];
$imports = ['bpq:OFF'=>['enabled'=>0], 'bpq:ON'=>['enabled'=>1]];
$groups = $group->invoke(null, $profiles, $partners, $imports);
check_setting(array_keys($groups) === [1,0] && $groups[1][0] === [$profiles[1]] && $groups[0][0] === [$profiles[0]]
    && array_keys($groups[1][1]) === ['bpq:ON'] && array_keys($groups[0][1]) === ['bpq:OFF'],
    'enabled WordPress and imported partners precede disabled cards with identities intact');
