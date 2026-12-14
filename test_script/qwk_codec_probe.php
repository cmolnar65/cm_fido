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
    'conference' => 65535, 'reference' => 42, 'public' => true, 'subject' => 'Offline reply',
    'body' => "Café\nSecond line",
], 'REP header, unsigned conference and CP437 body.');
qwk_check(!$replies[1]['public'], 'Explicit private reply cannot become public.');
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
echo "QWK codec checks passed.\n";
