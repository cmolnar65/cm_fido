<?php
/** Pure local ZMODEM sender/receiver and TAR metadata fixtures; no connections or WordPress database. */
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/worker/class-cm-fido-terminal-download.php';
require dirname(__DIR__) . '/worker/class-cm-fido-terminal-zmodem-upload.php';
require dirname(__DIR__) . '/includes/class-cm-fido-files.php';
require dirname(__DIR__) . '/includes/class-cm-fido-messages.php';

function expect_expanded(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException($label); }
}
function wp_check_invalid_utf8($value, $strip = false) { return preg_match('//u', $value) ? $value : ''; }

function transfer(string $name, string $bytes, int $limit, bool $allow): void
{
    $stream = fopen('php://temp', 'w+b'); fwrite($stream, $bytes); rewind($stream);
    $sender = new CM_FIDO_Terminal_Download('zmodem', $name, $stream, strlen($bytes), 0);
    $receiver = new CM_FIDO_Terminal_Zmodem_Upload(0, $limit, static fn(string $candidate): bool => $allow && $candidate === $name);
    for ($i = 0; $i < 300 && $receiver->result() === null; ++$i) {
        foreach (str_split($receiver->output()) as $byte) { $sender->input($byte, $i / 10); }
        foreach (str_split($sender->output()) as $byte) { $receiver->input($byte, $i / 10); }
        $receiver->tick($i / 10); $sender->tick($i / 10);
    }
    if ($allow && strlen($bytes) <= $limit) {
        expect_expanded($receiver->result() === true && $receiver->archive() === $bytes && $receiver->filename() === $name, 'Binary ZMODEM roundtrip');
        expect_expanded($sender->result() === true, 'Sender confirmed');
    } else {
        expect_expanded($receiver->result() === false && !$receiver->stream(), 'Reject filename or size before publication');
    }
    $receiver->close(); $sender->close();
}
$binary = str_repeat(implode('', array_map('chr', range(0, 255))), 19);
transfer('TEST.REP', $binary, 6000, true);
transfer('TEST.REP', $binary, 100, true);
transfer('TEST.REP', $binary, 6000, false);
$receiver = new CM_FIDO_Terminal_Zmodem_Upload(0, 100, static fn($name) => true);
foreach (str_split(str_repeat("\x18",5)) as $byte) { $receiver->input($byte, 1); }
expect_expanded($receiver->result() === false && !$receiver->stream(), 'Cancel discards stream');

function tar_entry(string $name, string $data): string
{
    $header = str_repeat("\0",512);
    $header = substr_replace($header, str_pad($name, 100, "\0"), 0, 100);
    $header = substr_replace($header, sprintf('%011o', strlen($data)) . "\0", 124, 12);
    $header = substr_replace($header, '        ', 148, 8);
    $header[156] = '0';
    $header = substr_replace($header, "ustar\0", 257, 6);
    $header = substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header))) . "\0 ", 148, 8);
    return $header . str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
}
$tar = tar_entry('one.txt','one') . tar_entry('two.bin','two') . str_repeat("\0",1024);
foreach ([$tar, substr($tar, 0, -1), 'X' . substr($tar, 1)] as $i => $archive) {
    $stream = fopen('php://temp','w+b'); fwrite($stream,$archive); rewind($stream);
    $listing = CM_FIDO_Files::tar_listing($stream, 1, 1); fclose($stream);
    expect_expanded($i === 0 ? ($listing['total'] === 2 && $listing['rows'][0]['name'] === 'two.bin' && !$listing['more']) : $listing === null, 'TAR paging or rejection');
}
foreach (['+TEST','-TEST','+TEST R','%RESCAN TEST 50','%LIST','%QUERY','%HELP'] as $command) {
    expect_expanded(CM_FIDO_Messages::valid_filefix_command($command), 'Valid FileFix command');
}
foreach (['+*','%RESCAN TEST 51','-TEST R','%UNKNOWN','+../TEST'] as $command) {
    expect_expanded(!CM_FIDO_Messages::valid_filefix_command($command), 'Invalid FileFix command');
}
echo "Expanded transfer and FileFix checks passed.\n";

// Synthetic ARJ basic header records (no compression/extraction needed).
function arj_header(string $name, string $payload, bool $main = false): string
{
    $header = str_repeat("\0", 30);
    $header[0] = chr(30);
    $header[6] = chr($main ? 2 : 0);
    $header = substr_replace($header, pack('VV', strlen($payload), strlen($payload)), 12, 8);
    $header .= $name . "\0\0";
    return "\x60\xea" . pack('v', strlen($header)) . $header . pack('V', crc32($header)) . "\0\0" . $payload;
}
$arj = arj_header('test.arj', '', true) . arj_header('one.txt', 'one') . "\x60\xea\0\0";
foreach ([$arj, substr($arj, 0, -1)] as $i => $bytes) {
    $stream = fopen('php://temp', 'w+b'); fwrite($stream, $bytes); rewind($stream);
    $listing = CM_FIDO_Files::arj_listing($stream, 0, 10); fclose($stream);
    expect_expanded($i === 0 ? ($listing['total'] === 1 && $listing['rows'][0]['name'] === 'one.txt' &&
        $listing['rows'][0]['size'] === 3) : $listing === null, 'ARJ metadata and truncation rejection');
}
if (is_executable('/usr/bin/bsdtar') && function_exists('proc_open')) {
    $tmp = tmpfile(); fwrite($tmp, $tar); rewind($tmp);
    $listing = CM_FIDO_Files::libarchive_listing($tmp, 1, 1); fclose($tmp);
    expect_expanded($listing !== null && $listing['total'] === 2 && $listing['rows'][0]['name'] === 'two.bin', 'libarchive metadata paging');
    echo "libarchive listing fixture passed.\n";
} else { echo "SKIP: optional libarchive-tools unavailable.\n"; }
echo "Expanded archive metadata checks passed.\n";
