<?php
// Run with PHP CLI and the zip extension.
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-cm-fido-qwk-codec.php';

function qwk_check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function qwk_rejects(string $archive, string $boardId): void
{
    try {
        CM_FIDO_QWK_Codec::replies($archive, $boardId);
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('Expected the entire REP to be rejected.');
}

qwk_check(CM_FIDO_QWK_Codec::available(), 'PHP ZIP is required.');
$board = 'CMF12345';
// Independently construct the REP header as produced by a classic offline reader.
$header = str_repeat(' ', 128);
$header = substr_replace($header, ' 65535 ', 1, 7);
$header = substr_replace($header, 'Offline reply', 71, 13);
$header = substr_replace($header, ' 42     ', 108, 8);
$header = substr_replace($header, '2     ', 116, 6);
$header = substr_replace($header, "\xe1\xff\xff", 122, 3);
$body = str_pad("Caf\x82\xe3Second line", 128);
$preamble = str_pad($board, 128);
$private = '*' . substr($header, 1);
$zip = CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $header . $body . $private . $body]);
$replies = CM_FIDO_QWK_Codec::replies($zip, $board);
qwk_check($replies[0] === [
    'conference' => 65535, 'reference' => 42, 'public' => true, 'private' => false, 'subject' => 'Offline reply',
    'body' => "Café\nSecond line",
], 'REP header, unsigned conference and CP437 body.');
qwk_check(!$replies[1]['public'] && !$replies[1]['private'], 'Explicit private reply in a public conference cannot be posted.');
$privateZero = substr_replace($private, '      0', 1, 7);
$privateZero = substr_replace($privateZero, "\0\0", 123, 2);
$zip = CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $privateZero . $body]);
$reply = CM_FIDO_QWK_Codec::replies($zip, $board)[0];
qwk_check($reply['private'] && !$reply['public'] && $reply['reference'] === 42, 'Private reply requires conference zero and an explicit parent.');
$noParent = substr_replace($privateZero, '        ', 108, 8);
$zip = CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $noParent . $body]);
qwk_check(!CM_FIDO_QWK_Codec::replies($zip, $board)[0]['private'], 'Unreferenced private message without a destination is rejected.');
$newPrivate = substr_replace($noParent, str_pad('XX9XXX@JS8', 25), 21, 25);
$zip = CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $newPrivate . $body]);
$reply = CM_FIDO_QWK_Codec::replies($zip, $board)[0];
qwk_check($reply['private'] && $reply['reference'] === 0 && $reply['recipient'] === 'XX9XXX@JS8', 'Explicit new private message destination.');

$mismatch = substr_replace($header, "\x10\x00", 123, 2);
$zip = CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $mismatch . $body]);
qwk_check(!CM_FIDO_QWK_Codec::replies($zip, $board)[0]['public'], 'Conflicting conference fields are rejected.');
qwk_rejects(CM_FIDO_QWK_Codec::archive([$board . '.MSG' => $preamble . $header . $body . $header]), $board);
qwk_rejects(CM_FIDO_QWK_Codec::archive([$board . '.MSG' => str_pad('OTHER', 128) . $header . $body]), $board);
qwk_rejects(CM_FIDO_QWK_Codec::archive(['sub/' . $board . '.MSG' => $preamble . $header . $body]), $board);

$message = CM_FIDO_QWK_Codec::message(65535, (object) [
    'message_number' => 42, 'reply_number' => 7, 'sender' => 'KO4YAW', 'subject' => 'Offline export',
    'body' => "Café\r\nSecond line", 'posted_at' => '2026-12-14 15:00:00',
], 1);
qwk_check(strlen($message) === 256 && substr($message, 116, 12) === "     2\xe1\xff\xff\x01\x00 ", 'QWK header and block count.');
qwk_check(rtrim(substr($message, 128)) === "Caf\x82\xe3Second line", 'QWK body encoding.');
qwk_check(bin2hex(CM_FIDO_QWK_Codec::index(2, 65535)) === '00000082ff', 'NDX record pointer and low conference byte.');
$privateMessage = CM_FIDO_QWK_Codec::message(0, (object) [
    'private' => true, 'message_number' => 42, 'reply_number' => 0, 'sender' => 'XX9XXX',
    'recipient' => 'KO4YAW', 'subject' => 'Private export', 'body' => 'PRIVATE',
    'posted_at' => '2026-12-14 15:00:00',
], 1);
qwk_check($privateMessage[0] === '*' && trim(substr($privateMessage, 21, 25)) === 'KO4YAW'
    && substr($privateMessage, 123, 2) === "\0\0", 'QWK private status, recipient and conference.');
$networkRow = (object) ['message_number' => 7, 'sender' => 'Remote User', 'subject' => 'Network post',
    'body' => "NETWORK\nBODY", 'reply_number' => 0, 'posted_at' => '2026-12-22 00:00:00'];
$networkRecord = CM_FIDO_QWK_Codec::network_reply(100, $networkRow, '<test@mybbs>');
qwk_check((int) trim(substr($networkRecord, 1, 7)) === 100 && substr($networkRecord, 123, 2) === pack('v', 100),
    'QWKnet REP conference fields');
$hubPacket = CM_FIDO_QWK_Codec::archive(['MESSAGES.DAT' => str_pad('Hub packet', 128) . $networkRecord, 'CONTROL.DAT' => 'control']);
$network = CM_FIDO_QWK_Codec::network_messages($hubPacket);
qwk_check(count($network) === 1 && $network[0]['conference'] === 100 && $network[0]['msgid'] === '<test@mybbs>'
    && $network[0]['body'] === "NETWORK\nBODY", 'Network QWK archive decode and message ID preservation.');
echo "QWK codec checks passed.\n";

// Synchronet extended network messages, private mail and voting fixtures.
$extended = (object) ['sender' => 'Remote User', 'subject' => 'A lengthy UTF-8 subject 日本語',
    'body' => "漢字 and Café\nSecond line", 'posted_at' => '2026-12-22 00:00:00'];
$encoded = CM_FIDO_QWK_Codec::network_record(100, $extended, '<utf8@mybbs>', 128, true);
$privateRow = (object) ['private' => true, 'sender' => 'Remote User', 'recipient' => 'Local User',
    'subject' => 'Private', 'body' => 'Private message', 'posted_at' => '2026-12-22 00:00:00'];
$encodedPrivate = CM_FIDO_QWK_Codec::network_record(0, $privateRow, '<private@mybbs>', 128 + strlen($encoded['record']), true);
$event = ['kind' => 'vote', 'msgid' => '<vote@mybbs>', 'fields' => ['conference' => '100', 'sender' => 'Remote User',
    'in-reply-to' => '<poll@mybbs>', 'upvote' => 'true']];
$encodedVote = CM_FIDO_QWK_Codec::voting_record(100, $event, 128 + strlen($encoded['record']) + strlen($encodedPrivate['record']), true);
$packet = CM_FIDO_QWK_Codec::archive(['HUB.MSG' => str_pad('HUB', 128) . $encoded['record'] . $encodedPrivate['record'] . $encodedVote['record'],
    'HEADERS.DAT' => $encoded['headers'] . $encodedPrivate['headers'], 'VOTING.DAT' => $encodedVote['voting'], 'TEST.TXT' => 'fixture']);
$records = CM_FIDO_QWK_Codec::network_messages($packet, 'HUB', true, true);
qwk_check(count($records) === 3 && $records[0]['body'] === $extended->body && $records[0]['subject'] === $extended->subject,
    'UTF-8 and extended subject round trip');
qwk_check($records[1]['private'] && $records[1]['recipient'] === 'Local User' && $records[2]['vote'] === $event, 'Private and voting records isolated');
$rejected = false;
try { CM_FIDO_QWK_Codec::network_messages($packet, 'HUB'); } catch (RuntimeException $e) { $rejected = true; }
qwk_check($rejected && CM_FIDO_QWK_Codec::network_members($packet)['TEST.TXT'] === 'fixture', 'Disabled private/voting and file preservation');
echo "Extended federation codec checks passed.\n";
