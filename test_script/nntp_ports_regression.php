<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
require_once dirname(__DIR__) . '/includes/class-cm-fido-nntp-settings.php';

function expect(bool $ok, string $label): void
{
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        exit(1);
    }
}

$spec = CM_FIDO_NNTP_Settings::listeners(['port' => 1119, 'tls_port' => 1563, 'remote' => 1]);
expect($spec[0]['bind'] === '127.0.0.1' && $spec[1]['bind'] === '0.0.0.0' && $spec[1]['tls'],
    'save and worker use the same safe bind addresses');
expect(CM_FIDO_NNTP_Settings::listeners(['port' => 0, 'tls_port' => 0, 'remote' => 0]) === [],
    'disabled ports are not probed');
expect(!CM_FIDO_NNTP_Settings::portAccessible(array_replace($spec[0], ['port' => 65536]), []),
    'invalid port numbers are rejected before socket operations');
$custom = CM_FIDO_NNTP_Settings::listeners([
    'port' => 1119, 'tls_port' => 1563, 'bind' => '192.0.2.20', 'tls_bind' => '::',
]);
expect($custom[0]['endpoint'] === '192.0.2.20:1119' && $custom[0]['probe'] === '192.0.2.20:1119',
    'a specific address is used for both bind and accessibility checks');
expect($custom[1]['endpoint'] === '[::]:1563' && $custom[1]['probe'] === '[::1]:1563',
    'IPv6 endpoints are bracketed and the wildcard is probed over local IPv6');
$socket = @stream_socket_server('tcp://127.0.0.1:0', $code, $error);
$bound = $socket === false ? '' : stream_socket_get_name($socket, false);
if (!is_string($bound) || !preg_match('/^127\.0\.0\.1:([1-9][0-9]*)$/D', $bound, $match)) {
    if (is_resource($socket)) {
        fclose($socket);
    }
    echo "SKIP: Local TCP sockets unavailable in this PHP runtime.\n";
    exit;
}
$port = (int) $match[1];
$listener = CM_FIDO_NNTP_Settings::listeners(['port' => $port, 'tls_port' => 0, 'remote' => 0])[0];
try {
    expect(!CM_FIDO_NNTP_Settings::portAccessible($listener, []), 'an unrelated listener is rejected');
    expect(!CM_FIDO_NNTP_Settings::portAccessible($listener, ['listeners' => [$listener['label']]]),
        'a status entry without a live NNTP greeting is rejected');
} finally {
    fclose($socket);
}
expect(CM_FIDO_NNTP_Settings::portAccessible($listener, []), 'a free and locally reachable port is accepted');
