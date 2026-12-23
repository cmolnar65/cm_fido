<?php
declare(strict_types=1);

require dirname(__DIR__) . '/worker/class-cm-fido-terminal-download.php';

function check_download(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function download_fixture(string $protocol): CM_FIDO_Terminal_Download
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, "123456789");
    rewind($stream);
    return new CM_FIDO_Terminal_Download($protocol, 'TEST.QWK', $stream, 9, 1);
}

function download_input(CM_FIDO_Terminal_Download $sender, string $bytes): void
{
    foreach (str_split($bytes) as $byte) {
        $sender->input($byte, 2);
    }
}

function download_hex(string $frame): string
{
    return "**\x18B" . $frame . "\r\x8a";
}

$y = download_fixture('ymodem');
download_input($y, 'C');
$metadata = $y->output();
check_download(strlen($metadata) === 133 && substr($metadata, 0, 14) === "\x01\0\xffTEST.QWK\0" . "9\0", 'YMODEM filename and file length');
download_input($y, "\x15");
check_download($y->output() === $metadata, 'YMODEM negative acknowledgment retransmits the same block');
download_input($y, "\x06C");
$data = $y->output();
check_download(substr($data, 0, 12) === "\x01\x01\xfe123456789", 'YMODEM begins with data block one');
download_input($y, "\x06");
check_download($y->output() === "\x04" && $y->result() === null, 'YMODEM data ACK does not complete the transfer');
download_input($y, "\x15");
check_download($y->output() === "\x04", 'YMODEM EOT retry');
download_input($y, "\x06C");
check_download(strlen($y->output()) === 133 && $y->result() === null, 'YMODEM waits for final batch ACK');
download_input($y, "\x06");
check_download($y->result() === true, 'YMODEM confirms the batch');

$z = download_fixture('zmodem');
check_download($z->output() === "**\x18B00000000000000\r\x8a\x11", 'ZMODEM initiates a receiver handshake');
download_input($z, download_hex('01000000000000'));
check_download($z->output() === '', 'ZMODEM ignores a corrupt header CRC');
download_input($z, download_hex('0100000000aa51'));
check_download(str_contains($z->output(), 'TEST.QWK'), 'ZMODEM sends file metadata');
download_input($z, download_hex('0900000000a87c'));
check_download(str_contains($z->output(), '123456789'), 'ZMODEM sends data from the requested position');
download_input($z, download_hex('03090000001da5'));
check_download($z->output() !== '' && $z->result() === null, 'ZMODEM data ACK does not complete the transfer');
download_input($z, download_hex('0100000000aa51'));
check_download($z->output() === "**\x18B0800000000022d\r\x8a" && $z->result() === null, 'ZMODEM waits for receiver ZFIN');
download_input($z, download_hex('0800000000022d'));
check_download($z->output() === 'OO' && $z->result() === true, 'ZMODEM confirms the file and closes the session');

$cancel = download_fixture('ymodem');
download_input($cancel, "C\x18\x18\x06");
check_download($cancel->result() === false, 'Cancellation followed by an ACK cannot confirm the file');
$timeout = download_fixture('ymodem');
$timeout->tick(61);
check_download($timeout->result() === false, 'A receiver that never starts times out');
function batch_fixture(string $protocol, int &$confirmed): CM_FIDO_Terminal_Download
{
    $first = fopen('php://memory', 'w+b');
    fwrite($first, '123456789');
    rewind($first);
    $offered = false;
    return new CM_FIDO_Terminal_Download($protocol, 'FIRST.BIN', $first, 9, 1,
        static function () use (&$offered) {
            if ($offered) {
                return null;
            }
            $offered = true;
            $second = fopen('php://memory', 'w+b');
            fwrite($second, 'abcdefghi');
            rewind($second);
            return ['stream' => $second, 'filename' => 'SECOND.BIN', 'length' => 9];
        },
        static function () use (&$confirmed): bool {
            ++$confirmed;
            return true;
        }
    );
}
$confirmed = 0;
$y = batch_fixture('ymodem', $confirmed);
download_input($y, 'C');
check_download(str_contains($y->output(), 'FIRST.BIN'), 'YMODEM first metadata');
download_input($y, "\x06C");
check_download(str_contains($y->output(), '123456789'), 'YMODEM first file');
download_input($y, "\x06");
check_download($y->output() === "\x04" && $confirmed === 0, 'YMODEM waits for first EOT receipt');
download_input($y, "\x06C");
check_download($confirmed === 1 && str_contains($y->output(), 'SECOND.BIN'), 'YMODEM second metadata in same session');
download_input($y, "\x06C");
check_download(str_contains($y->output(), 'abcdefghi'), 'YMODEM second file');
download_input($y, "\x06");
$y->output();
download_input($y, "\x06C");
check_download($confirmed === 2 && strlen($y->output()) === 133 && $y->result() === null, 'YMODEM final batch terminator after two receipts');
download_input($y, "\x06");
check_download($y->result() === true, 'YMODEM batch finished');

$confirmed = 0;
$z = batch_fixture('zmodem', $confirmed);
$z->output();
download_input($z, download_hex('0100000000aa51'));
check_download(str_contains($z->output(), 'FIRST.BIN'), 'ZMODEM first metadata');
download_input($z, download_hex('0900000000a87c'));
check_download(str_contains($z->output(), '123456789'), 'ZMODEM first file');
download_input($z, download_hex('03090000001da5'));
$z->output();
download_input($z, download_hex('0100000000aa51'));
check_download($confirmed === 1 && str_contains($z->output(), 'SECOND.BIN'), 'ZMODEM second file in same session');
download_input($z, download_hex('0900000000a87c'));
check_download(str_contains($z->output(), 'abcdefghi'), 'ZMODEM second file data');
download_input($z, download_hex('03090000001da5'));
$z->output();
download_input($z, download_hex('0100000000aa51'));
check_download($confirmed === 2 && $z->output() === "**\x18B0800000000022d\r\x8a", 'ZMODEM final handshake after two receipts');
download_input($z, download_hex('0800000000022d'));
check_download($z->result() === true, 'ZMODEM batch finished');

$confirmed = 0;
$y = batch_fixture('ymodem', $confirmed);
download_input($y, "C\x06C\x06\x06C\x18\x18");
check_download($y->result() === false && $confirmed === 1, 'Cancellation after first file preserves only confirmed receipt');
echo "YMODEM and ZMODEM single-file and batch sender checks passed.\n";
