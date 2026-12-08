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
