<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);

require_once __DIR__ . '/../includes/class-cm-fido-packet-mail-settings.php';
require_once __DIR__ . '/../worker/cm-fido-telnet-worker.php';

function get_option(string $key, $default = []) { return $GLOBALS['saved'] ?? $default; }
function sanitize_text_field(string $value): string { return trim($value); }
function __($value, $domain): string { return $value; }
function add_settings_error(...$args): void {}

function verify(bool $pass, string $label): void
{
    if (!$pass) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$default = CM_FIDO_Packet_Mail_Settings::defaults();
$saved = $default;
$saved['port2']['tcpport'] = 12345;
$saved['port2']['cmspass'] = 'existing';
$updated = CM_FIDO_Packet_Mail_Settings::sanitize(['settings_section' => 'terminal', 'port2' => [
    'tcpport' => '2222', 'cmspass' => 'forged', 'maxsessions' => '13',
    'web_terminal' => '1', 'terminal_colors' => ['menu' => '92'],
]]);
verify($updated['port2']['tcpport'] === 12345 && $updated['port2']['cmspass'] === 'existing'
    && $updated['port2']['maxsessions'] === 13 && $updated['port2']['web_terminal'] === 1
    && $updated['port2']['terminal_colors']['menu'] === 92 && $updated['port1'] === $default['port1'],
    'Terminal save changes session settings without changing Port 2 listeners, CMS, or Port 1');
$saved = $updated;
$updated = CM_FIDO_Packet_Mail_Settings::sanitize(['settings_section' => 'port2', 'port2' => [
    'tcpport' => '13990', 'sshprt' => '8022', 'fbbport' => '8011', 'port_id' => 'Telnet',
    'cmscall' => '', 'maxsessions' => '1', 'terminal_colors' => ['menu' => '31'],
]]);
verify($updated['port2']['tcpport'] === 13990 && $updated['port2']['maxsessions'] === 13
    && $updated['port2']['web_terminal'] === 1 && $updated['port2']['terminal_colors']['menu'] === 92,
    'Port 2 save changes listener settings without changing terminal settings');

$existing = fopen('php://temp', 'r+');
$ssh = fopen('php://temp', 'r+');
$old = ['telnet' => $existing, 'ssh' => $ssh];
$address = 'tcp://127.0.0.1:12345';
[$updated, $bound] = cm_fido_telnet_listeners(['bpqterm' => $address], $old, ['telnet' => $address]);
verify($updated === ['ssh' => $ssh, 'bpqterm' => $existing] && $bound === ['bpqterm' => $address],
    'Reload reuses a bound endpoint when swapping roles and preserves the SSH bridge');
try {
    cm_fido_telnet_listeners(['telnet' => $address, 'web' => $address], $updated, $bound);
    verify(false, 'Duplicate listener rejects the proposed configuration');
} catch (RuntimeException $error) {
    verify(is_resource($existing) && is_resource($ssh), 'Failed listener reload preserves original sockets');
}
fclose($existing);
fclose($ssh);
