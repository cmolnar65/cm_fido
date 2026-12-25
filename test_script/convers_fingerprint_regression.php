<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
$GLOBALS['fixtureNow'] = 1000000;
$GLOBALS['fixtureTransients'] = [];
function get_transient(string $key)
{
    $row = $GLOBALS['fixtureTransients'][$key] ?? null;
    return is_array($row) && $row['expires'] > $GLOBALS['fixtureNow'] ? $row['value'] : false;
}
function set_transient(string $key, $value, int $ttl): bool
{
    $GLOBALS['fixtureTransients'][$key] = ['value' => $value, 'expires' => $GLOBALS['fixtureNow'] + $ttl];
    return true;
}
require_once __DIR__ . '/../includes/class-cm-fido-packet-chat.php';

$count = 0;
function fingerprint_check(bool $ok, string $label): void
{
    global $count;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $count++;
    echo "PASS: $label\n";
}

fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('KO4YAW', 'General', 'Hello'), 'Unmarked message is not suppressed');
CM_FIDO_Packet_Chat::bridgeMark('KO4YAW', 'General', 'Hello');
fingerprint_check(CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'general', 'Hello'), 'Callsign and topic case normalize');
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'general', 'Different'), 'Different body is not suppressed');
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'other', 'Hello'), 'Different topic is not suppressed');
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('xx9xxx', 'general', 'Hello'), 'Different sender is not suppressed');
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'general', 'Hello', 'XX9XXX'), 'Public and directed marks are distinct');
CM_FIDO_Packet_Chat::bridgeMark('KO4YAW', 'General', 'Hello', 'XX9XXX');
fingerprint_check(CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'general', 'Hello', 'xx9xxx'), 'Directed recipient case normalizes');
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('ko4yaw', 'general', 'Hello', 'XX9XXY'), 'Different recipient is not suppressed');
$GLOBALS['fixtureNow'] += 599;
fingerprint_check(CM_FIDO_Packet_Chat::bridgeSeen('KO4YAW', 'general', 'Hello'), 'Fingerprint remains active before ten minutes');
$GLOBALS['fixtureNow']++;
fingerprint_check(!CM_FIDO_Packet_Chat::bridgeSeen('KO4YAW', 'general', 'Hello'), 'Fingerprint expires after ten minutes');
echo "PASS $count Convers bridge fingerprint checks\n";
