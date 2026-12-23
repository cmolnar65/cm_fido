<?php
/** Pure local file-echo provenance and loop checks; no WordPress DB or network required. */
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/class-cm-fido-files.php';
require dirname(__DIR__) . '/includes/class-cm-fido-file-hatch.php';
require dirname(__DIR__) . '/includes/class-cm-fido-tic.php';

function expect_relay(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

$bytes = 'synthetic file echo';
$policy = ['from' => ['1:999/2'], 'to' => ['1:999/3'], 'areas' => ['FIXTURE' => 1], 'password' => 'inbound-secret', 'domain' => 'fidonet'];
$wire = "Area FIXTURE\r\nOrigin 1:999/1\r\nFrom 1:999/2\r\nTo 1:999/3\r\nFile TEST.BIN\r\nSize " . strlen($bytes)
    . "\r\nCrc " . hash('crc32b', $bytes) . "\r\nPath 1:999/1 1\r\nPath 1:999/2 2\r\nSeenby 1:999/1\r\nSeenby 1:999/2\r\nSeenby 1:999/4\r\nPw inbound-secret\r\n";
$tic = CM_FIDO_TIC::parse($wire, $policy);
$file = ['id' => 12, 'area_id' => 1, 'filename' => 'TEST.BIN', 'description' => 'Fixture', 'byte_count' => strlen($bytes)];
$route = ['local' => '1:999/3.0@fidonet', 'peer' => '1:999/5.0@fidonet', 'tag' => 'FIXTURE', 'password' => 'outbound-secret'];
$job = CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, 3);
$received = CM_FIDO_TIC::parse($job['tic_body'], ['from' => [$route['local']], 'to' => [$route['peer']], 'areas' => ['FIXTURE' => 1], 'password' => 'outbound-secret', 'domain' => 'fidonet']);
expect_relay($received['origin'] === $tic['origin'], 'original origin must survive');
expect_relay(array_slice($received['path'], 0, 2) === $tic['path'] && count($received['path']) === 3, 'append local Path');
expect_relay(!array_diff($tic['seenby'], $received['seenby']), 'retain Seenby');
expect_relay(!str_contains($job['tic_body'], 'inbound-secret'), 'do not leak ingress password');
expect_relay($received['crc'] === $tic['crc'] && $job['payload_sha'] === hash('sha256', $bytes), 'preserve payload identity');
expect_relay(CM_FIDO_Files::relay_loop($tic, '1:999/1@fidonet'), 'origin loop');
expect_relay(CM_FIDO_Files::relay_loop($tic, '1:999/2.0@fidonet'), 'ingress loop');
expect_relay(CM_FIDO_Files::relay_loop($tic, '1:999/4'), 'Seenby loop');
expect_relay(!CM_FIDO_Files::relay_loop($tic, '1:999/4', true), 'explicit rescan may override Seenby only');
expect_relay(CM_FIDO_Files::relay_loop($tic, '1:999/2', true), 'rescan cannot loop to Path or ingress');
expect_relay(!CM_FIDO_Files::relay_loop($tic, $route['peer']), 'new destination allowed');
$retry = CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, 4);
$rescan = CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, 4, 'new-request');
expect_relay($retry['identity_key'] === $job['identity_key'] && $rescan['identity_key'] !== $job['identity_key'], 'stable normal identity and independent rescan');
$tic['replaces'] = 'OLD.BIN';
expect_relay(!str_contains(CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, 4)['tic_body'], 'Replaces '), 'do not relay unapproved replacement');
$tic['approved_replaces'] = 'OLD.BIN';
expect_relay(str_contains(CM_FIDO_File_Hatch::relay($file, $route, $bytes, $tic, 4)['tic_body'], 'Replaces OLD.BIN'), 'relay approved replacement');
expect_relay(CM_FIDO_Files::replacement_pattern('OLD.BIN', false) === 'old.bin', 'Exact replacement remains valid');
expect_relay(CM_FIDO_Files::replacement_pattern('OLD*.BIN', false) === null, 'Wildcard default disabled');
expect_relay(CM_FIDO_Files::replacement_pattern('OLD?.BIN', true) === 'old?.bin', 'Restricted wildcard accepted');
foreach (['*', '*.*', '../OLD*', 'C:\\OLD*', 'OLD%*', 'OLD..*'] as $invalid) {
    expect_relay(CM_FIDO_Files::replacement_pattern($invalid, true) === null, 'Unsafe or non-specific wildcard rejected');
}
echo "File echo relay provenance checks passed.\n";
