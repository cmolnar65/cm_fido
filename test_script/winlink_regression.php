<?php
declare(strict_types=1);
require_once __DIR__ . '/../worker/class-cm-fido-winlink-b2.php';
require_once __DIR__ . '/../worker/class-cm-fido-winlink-gateway.php';
require_once __DIR__ . '/../worker/class-cm-fido-fbb-encoder.php';

function verify(bool $ok, string $label): void
{
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        exit(1);
    }
}

final class WinlinkFixtureStream
{
    public $context;
    public static string $input = '';
    public static string $output = '';
    public function stream_open($path, $mode, $options, &$openedPath): bool { return true; }
    public function stream_eof(): bool { return self::$input === ''; }
    public function stream_set_option($option, $one, $two): bool { return true; }

    public function stream_read(int $count): string
    {
        $bytes = substr(self::$input, 0, min(9, $count));
        self::$input = substr(self::$input, strlen($bytes));
        return $bytes;
    }

    public function stream_write(string $bytes): int
    {
        self::$output .= $bytes;
        return strlen($bytes);
    }
}

stream_wrapper_register('winlinkfixture', WinlinkFixtureStream::class);
verify(CM_FIDO_Winlink_B2::response('12345678', 'Fixture') === '49363819', 'challenge response agrees with LinBPQ seed and integer conversion');
$raw = "MID: FIXTURE\r\nFrom: SMTP:test.invalid\r\nTo: N0AAA\r\nTo: N0BBB\r\nCc: N0CCC-2\r\nBody: 0\r\nFile: 3 fixture.bin\r\n\r\n\r\n\0\xffA\r\n";
$parsed = CM_FIDO_Winlink_B2::envelope($raw, 'FIXTURE');
verify($parsed['headers']['TO'] === ['N0AAA', 'N0BBB'] && $parsed['files'][0]['data'] === "\0\xffA", 'repeated recipients and binary attachments survive parsing');
verify(CM_FIDO_Winlink_B2::addressedTo($parsed['headers'], 'N0CCC', [0, 2])
    && !CM_FIDO_Winlink_B2::addressedTo($parsed['headers'], 'N0CCC', [0])
    && !CM_FIDO_Winlink_B2::addressedTo($parsed['headers'], 'N0XXX', [0]), 'addresses are confined to the base callsign and configured SSIDs');
try {
    CM_FIDO_Winlink_B2::envelope(substr($raw, 0, -4), 'FIXTURE');
    verify(false, 'truncated attachment rejected');
} catch (RuntimeException $error) {
    verify(true, 'truncated attachment rejected');
}

$payload = (new CM_FIDO_FBB_Encoder())->encode($raw, true, true);
$block = 'FC EM FIXTURE ' . strlen($raw) . ' ' . strlen($payload) . " 0\r";
$intro = "Callsign :\rPassword :\r[WL2K-5.0-B2FWIHJM$]\r;PQ: 12345678\rCMS>";
$header = "X\0" . sprintf('%06d', 0) . "\0";
$bytes = "\1" . chr(strlen($header)) . $header . "\2" . chr(strlen($payload)) . $payload
    . "\4" . chr(CM_FIDO_Winlink_B2::checksum($payload));
foreach ([true, false] as $persistent) {
    WinlinkFixtureStream::$input = $intro . "\r" . $block . sprintf("F> %02X\r", CM_FIDO_Winlink_B2::checksum($block)) . $bytes . "FQ\r";
    WinlinkFixtureStream::$output = '';
    $stream = fopen('winlinkfixture://poll', 'r+');
    $poll = new CM_FIDO_Winlink_Poll($stream);
    $accepted = false;
    try {
        $accepted = $poll->receive('N0AAA', 'Fixture', [0], static fn(string $mid): bool => false,
            static fn(string $mid, string $envelope): bool => $persistent && $mid === 'FIXTURE' && $envelope === $raw) === 1;
    } catch (RuntimeException $error) {
        if ($persistent) {
            throw $error;
        }
    }
    $out = WinlinkFixtureStream::$output;
    verify($accepted === $persistent && str_contains($out, ";PR: 49363819\r")
        && str_contains($out, "FS +\r") && str_ends_with($out, "FF\r") === $persistent,
        $persistent ? 'poll authenticates and acknowledges after durable storage'
            : 'failed storage prevents transfer acknowledgment');
    fclose($stream);
}

WinlinkFixtureStream::$input = "Callsign :\r;SQ: 12345678\r\0\xffB";
WinlinkFixtureStream::$output = '';
$relay = new CM_FIDO_Winlink_Gateway(fopen('winlinkfixture://gateway', 'r+'), 'N0AAA', 'N0HUB', 'Fixture', false);
$relayed = '';
for ($i = 0; $i < 8; ++$i) {
    try {
        $relayed .= $relay->tick(true);
    } catch (RuntimeException $closed) {
        break;
    }
}
verify(WinlinkFixtureStream::$output === "N0AAA N0HUB\r;SR: 49363819 0 0\r" && $relayed === "\0\xffB",
    'gateway identity and challenge stay distinct from client data');
$relay->close();

$checkpoints = [];
$checkpoint = static function (string $id, ?string $bytes) use (&$checkpoints): string {
    if ($bytes === null) {
        return $checkpoints[$id] ?? '';
    }
    $checkpoints[$id] = $bytes;
    return '';
};
$split = 24;
$prefix = substr($payload, 0, $split);
$opening = $intro . "\r" . $block . sprintf("F> %02X\r", CM_FIDO_Winlink_B2::checksum($block));
WinlinkFixtureStream::$input = $opening . "\x01" . chr(strlen($header)) . $header . "\x02" . chr($split) . $prefix;
WinlinkFixtureStream::$output = '';
try {
    (new CM_FIDO_Winlink_Poll(fopen('winlinkfixture://cut', 'r+')))->receive('N0AAA', 'Fixture', [0],
        static fn(string $mid): bool => false, static fn(): bool => false, $checkpoint);
    verify(false, 'connection interruption detected');
} catch (RuntimeException $error) {
    verify(in_array($prefix, $checkpoints, true) && !str_ends_with(WinlinkFixtureStream::$output, "FF\r"),
        'disconnect saves only a complete data record and withholds acknowledgment');
}
$repeated = substr($payload, 0, 6);
$remaining = substr($payload, $split);
$restartHeader = "X\0" . sprintf('%06d', $split) . "\0";
WinlinkFixtureStream::$input = $opening . "\x01" . chr(strlen($restartHeader)) . $restartHeader
    . "\x02\x06" . $repeated . "\x02" . chr(strlen($remaining)) . $remaining
    . "\x04" . chr(CM_FIDO_Winlink_B2::checksum($repeated . $remaining)) . "FQ\r";
WinlinkFixtureStream::$output = '';
$received = (new CM_FIDO_Winlink_Poll(fopen('winlinkfixture://resume', 'r+')))->receive('N0AAA', 'Fixture', [0],
    static fn(string $mid): bool => false, static fn(string $mid, string $body): bool => $body === $raw, $checkpoint);
verify($received === 1 && str_contains(WinlinkFixtureStream::$output, "FS !24\r") && !array_filter($checkpoints),
    'new session resumes from its saved offset and clears the checkpoint after storage');

WinlinkFixtureStream::$input = $intro . "\rFS !24\rFF\rFQ\r";
WinlinkFixtureStream::$output = '';
$state = '';
(new CM_FIDO_Winlink_Poll(fopen('winlinkfixture://outbound', 'r+')))->receive('N0AAA', 'Fixture', [0],
    static fn(string $mid): bool => false, static fn(): bool => false, null,
    ['mid' => 'FIXTURE', 'size' => strlen($raw), 'subject' => 'X', 'payload' => $payload],
    static function (string $result) use (&$state): void { $state = $result; });
verify($state === 'sent' && str_contains(WinlinkFixtureStream::$output, $block)
    && str_contains(WinlinkFixtureStream::$output, "\x02\x06" . $repeated . "\x02" . chr(strlen($remaining)) . $remaining),
    'outbound B2F sends only the requested suffix and waits for transfer acknowledgment');

require_once __DIR__ . '/../worker/class-cm-fido-winlink-relay-sync.php';
[$proposal, $sync] = CM_FIDO_Winlink_Relay_Sync::transaction('FIXTURE', $raw, 'N0HUB');
verify((bool) preg_match('/^TR AddMessage_FIXTURE ([0-9]+) ([0-9]+) ([0-9]+) True\r$/D', $proposal, $sizes)
    && (int) $sizes[1] === strlen($sync), 'Relay SYNC reports the compressed transaction length');
$decoded = (new CM_FIDO_FBB_Decoder())->decode($sync, false, true, (int) $sizes[2] + (int) $sizes[3]);
verify(str_contains(substr($decoded, 0, (int) $sizes[2]), '<MessageId>FIXTURE</MessageId>')
    && str_contains(substr($decoded, (int) $sizes[2]), base64_encode("\0\xffA")), 'Relay SYNC includes metadata, recipients and attachment content');
WinlinkFixtureStream::$input = "POSYNCHELLO PEER\rOK\rOK\rOK\r";
WinlinkFixtureStream::$output = '';
$syncStream = fopen('winlinkfixture://sync', 'r+');
stream_set_chunk_size($syncStream, 1);
verify(CM_FIDO_Winlink_Relay_Sync::submit($syncStream, 'N0HUB', $proposal, $sync) === 'relay_accepted'
    && WinlinkFixtureStream::$output === "POSYNCLOGON N0HUB\r" . $proposal . $sync . "BYE\r",
    'Relay SYNC requires both acknowledgments');
