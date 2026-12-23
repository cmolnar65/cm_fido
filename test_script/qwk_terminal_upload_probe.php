<?php
// Focused offline YMODEM receiver fixture; no network or WordPress database.
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-cm-fido-qwk-codec.php';
require dirname(__DIR__) . '/worker/class-cm-fido-terminal-upload.php';

function receive_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function receive_block(int $seq, string $data, int $size = 128): string
{
    $data = str_pad($data, $size, "\0");
    $crc = 0;
    foreach (str_split($data) as $byte) {
        $crc ^= ord($byte) << 8;
        for ($i = 0; $i < 8; $i++) {
            $crc = (($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1)) & 65535;
        }
    }
    return ($size === 128 ? "\x01" : "\x02") . chr($seq) . chr(255 - $seq) . $data . pack('n', $crc);
}
function receive_feed(CM_FIDO_Terminal_Upload $receiver, string $data): string
{
    foreach (str_split($data) as $byte) {
        $receiver->input($byte, 1.0);
    }
    return $receiver->output();
}
$r = new CM_FIDO_Terminal_Upload(0.0);
receive_check($r->output() === 'C', 'CRC request');
$data = str_repeat('a', 129);
receive_check(receive_feed($r, receive_block(0, "BOARD.REP\0" . strlen($data) . ' 0')) === "\x06C", 'Metadata accepted');
$first = receive_block(1, substr($data, 0, 128));
receive_check(receive_feed($r, substr_replace($first, "\x00", -1, 1)) === "\x15", 'Bad CRC rejected');
receive_check(receive_feed($r, $first) === "\x06", 'Data ACK');
receive_check(receive_feed($r, $first) === "\x06", 'Duplicate data ACK without duplicate bytes');
receive_check(receive_feed($r, receive_block(2, substr($data, 128))) === "\x06", 'Last data ACK');
receive_check(receive_feed($r, "\x04") === "\x15", 'First EOT');
receive_check(receive_feed($r, "\x04") === "\x06C", 'Second EOT');
receive_check(receive_feed($r, receive_block(0, '')) === "\x06", 'Empty final block accepted');
receive_check($r->result() === true && $r->archive() === $data, 'Exact completed archive');

$r = new CM_FIDO_Terminal_Upload(0.0);
receive_feed($r, receive_block(0, "BOARD.REP\0" . (CM_FIDO_QWK_Codec::MAX_BYTES + 1)));
receive_check($r->result() === false && $r->archive() === '', 'Oversized upload rejected');
$r = new CM_FIDO_Terminal_Upload(0.0);
receive_feed($r, receive_block(0, "BOARD.REP\0" . strlen($data)));
receive_feed($r, "\x18\x18");
receive_check($r->result() === false && $r->archive() === '', 'Canceled upload discarded');
$r = new CM_FIDO_Terminal_Upload(0.0);
$r->tick(601.0);
receive_check($r->result() === false, 'Transfer deadline');
// The shared receiver also handles a caller file with a supplied size and filename policy.
require dirname(__DIR__) . '/includes/class-cm-fido-files.php';
$validateName = static fn(string $name): bool => CM_FIDO_Files::valid_filename($name);
$r = new CM_FIDO_Terminal_Upload(0.0, 128, $validateName);
$r->output();
receive_check(receive_feed($r, receive_block(0, "README.TXT\0" . "4 0")) === "\x06C", 'Generic file metadata');
receive_check(receive_feed($r, receive_block(1, 'DATA')) === "\x06", 'Generic file data');
receive_feed($r, "\x04\x04");
receive_feed($r, receive_block(0, ''));
$stream = $r->stream();
receive_check($r->result() === true && $r->filename() === 'README.TXT' && is_resource($stream)
    && stream_get_contents($stream) === 'DATA', 'Completed generic stream keeps exact bytes and name');
$r->close();
foreach (['../BAD.TXT', 'CON', 'BAD.', 'BAD/NAME.ZIP', 'BAD\NAME.ZIP'] as $bad) {
    $r = new CM_FIDO_Terminal_Upload(0.0, 128, $validateName);
    receive_feed($r, receive_block(0, $bad . "\0" . "4"));
    receive_check($r->result() === false && !$r->stream(), 'Reject unsafe file name');
}
$r = new CM_FIDO_Terminal_Upload(0.0, 128, $validateName);
receive_feed($r, receive_block(0, "BIG.ZIP\0" . "129"));
receive_check($r->result() === false && !$r->stream(), 'Reject declared file above area limit');
echo "Terminal REP and caller-file receiver checks passed.\n";
