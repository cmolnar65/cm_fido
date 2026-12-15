<?php
/** Scripted local BinkP peer fixture. No external sockets or live peer calls. */
define('ABSPATH', __DIR__ . '/');
define('CM_FIDO_BINKP_LIBRARY_ONLY', true);
require dirname(__DIR__) . '/worker/cm-fido-binkp-worker.php';
require dirname(__DIR__) . '/includes/class-cm-fido-tic.php';

final class CM_FIDO_Files
{
    public static string $root;
    public static bool $enabled = true;
    public static bool $storage = true;
    public static bool $fail_pair = false;
    public static int $queued = 0;
    public static bool $feed = true;
    public static bool $auto_create = false;

    public static function enabled(): bool { return self::$enabled; }
    public static function tic_storage(): ?string { return self::$storage ? self::$root : null; }
    public static function tic_feed(string $address): array
    {
        return ['enabled' => self::$feed, 'areas' => self::$auto_create ? [] : ['TESTFILES' => 1], 'auto_create' => self::$auto_create, 'zip_prefixes' => ['ef-'], 'password' => 'tic-fixture'];
    }

    public static function queue_tic(array $tic, string $source, array $payload): array
    {
        check(Local_BinkP_Peer::$got_written, 'receipt must precede pairing');
        check(hash_file('sha256', $source) === $payload['sha'], 'private payload hash mismatch');
        if (self::$fail_pair) {
            throw new RuntimeException('fixture pairing failure');
        }
        check(self::$auto_create ? (!$tic['area'] && $tic['auto_create']) : $tic['area'] === 1, 'unexpected area creation policy');
        return ['status' => 'pending_review', 'file_id' => ++self::$queued];
    }
}

final class CM_FIDO_Messages
{
    public static int $imports = 0;
    public static function import_packet(...$args): array
    {
        ++self::$imports;
        return ['status' => 'imported', 'imported' => 1];
    }
}
final class CM_FIDO_EchoMail
{
    public static int $imports = 0;
    public static function import_packet(...$args): array
    {
        ++self::$imports;
        return ['status' => 'imported', 'imported' => 1];
    }
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function command_frame(int $id, string $body = ''): string
{
    return pack('n', 0x8000 | (1 + strlen($body))) . chr($id) . $body;
}
function file_frames(string $name, string $content, ?int $size = null): string
{
    return command_frame(CM_FIDO_BINKP_FILE, $name . ' ' . ($size ?? strlen($content)) . ' 123 0')
        . pack('n', strlen($content)) . $content;
}

/** Supplies a challenge response from the worker greeting, then scripted wire frames. */
final class Local_BinkP_Peer
{
    public $context;
    public static string $written = '';
    public static string $offers = '';
    public static string $addresses = '1:104/126@fidonet';
    public static bool $secure = true;
    public static bool $fail_got = false;
    public static bool $got_written = false;
    private ?string $input = null;
    public function stream_open(...$args): bool { return true; }
    public function stream_set_option(...$args): bool { return true; }
    public function stream_write(string $bytes): int
    {
        if (strlen($bytes) >= 3 && (ord($bytes[0]) & 0x80) && ord($bytes[2]) === CM_FIDO_BINKP_GOT) {
            if (self::$fail_got) {
                return 0;
            }
            self::$got_written = true;
        }
        self::$written .= $bytes;
        return strlen($bytes);
    }
    public function stream_read(int $count): string
    {
        if ($this->input === null) {
            check(preg_match('/OPT CRAM-MD5-([a-f0-9]{32})/', self::$written, $m) === 1, 'missing CRAM challenge');
            $pwd = self::$secure ? 'CRAM-MD5-' . hash_hmac('md5', hex2bin($m[1]), 'session-fixture') : '-';
            $this->input = command_frame(CM_FIDO_BINKP_ADR, self::$addresses)
                . command_frame(CM_FIDO_BINKP_PWD, $pwd) . self::$offers;
        }
        // Avoid PHP retaining unread wrapper bytes when the duplex worker writes a reply.
        $count = min(1, $count);
        $next = substr($this->input, 0, $count);
        $this->input = substr($this->input, strlen($next));
        return $next;
    }
    public function stream_eof(): bool { return $this->input === ''; }
}

function exchange(array $system, string $offers, bool $complete = true): array
{
    Local_BinkP_Peer::$written = '';
    Local_BinkP_Peer::$got_written = false;
    Local_BinkP_Peer::$offers = $offers . ($complete ? command_frame(CM_FIDO_BINKP_EOB) : '');
    $stream = fopen('localbinkp://peer', 'r+');
    $log = CM_FIDO_Files::$root . '/fixture.jsonl';
    cm_fido_binkp_handle_client($stream, $system, ['timeout' => 1, 'log' => $log, 'syslog' => false]);
    $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $event = json_decode(end($lines), true, 32, JSON_THROW_ON_ERROR);
    $frames = fopen('php://temp', 'w+b');
    fwrite($frames, Local_BinkP_Peer::$written);
    rewind($frames);
    $seen = [];
    while (ftell($frames) < strlen(Local_BinkP_Peer::$written)) {
        $frame = cm_fido_binkp_read_frame($frames);
        if (in_array($frame['id'], [CM_FIDO_BINKP_GOT, CM_FIDO_BINKP_SKIP], true)) {
            $seen[explode(' ', $frame['argument'])[0]] = $frame['id'];
        }
    }
    fclose($frames);
    return [$event, $seen];
}

function tic(string $name, string $bytes, string $from = '1:104/126'): string
{
    return "Area TESTFILES\r\nOrigin 1:104/126\r\nFrom $from\r\nTo 1:104/125\r\nFile $name\r\n"
        . 'Size ' . strlen($bytes) . "\r\nCrc " . hash('crc32b', $bytes)
        . "\r\nPath 1:104/126 123\r\nSeenby 1:104/126\r\nPw tic-fixture\r\n";
}
function packet(string $body): string
{
    $header = str_repeat("\0", 58);
    foreach ([0 => 126, 2 => 125, 18 => 2, 20 => 104, 22 => 104, 34 => 1, 36 => 1] as $offset => $value) {
        $header = substr_replace($header, pack('v', $value), $offset, 2);
    }
    return $header . "\x02\0" . str_repeat("\0", 32) . "Sysop\0Fixture\0Test\0" . $body . "\0\0\0";
}
function clean_fixture(string $directory): void
{
    foreach (scandir($directory) as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $directory . '/' . $name;
        is_dir($path) ? clean_fixture($path) : unlink($path);
    }
    rmdir($directory);
}

stream_wrapper_register('localbinkp', Local_BinkP_Peer::class);
$root = sys_get_temp_dir() . '/cm-fido-binkp-tic-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir($root . '/inbound', 0700);
CM_FIDO_Files::$root = $root;
$peer = '1:104/126@fidonet';
$system = [
    'akas' => ['1:104/125@fidonet'], 'receive_directory' => $root . '/inbound', 'session_files' => 10,
    'accept_unauthenticated_netmail' => true, 'bbs_name' => 'Fixture', 'sysop_name' => 'Test',
    'location' => 'Local', 'ndl' => '', 'phn' => '', 'version' => 'fixture',
    'peers' => [$peer => ['address' => $peer, 'enabled' => true, 'binkp_password' => 'session-fixture', 'packet_password' => '']],
];
try {
    $payload = '123456789';
    $announcement = tic('TEST.BIN', $payload);
    CM_FIDO_Files::$feed = false;
    [, $acks] = exchange($system, file_frames('ONE.TIC', $announcement) . file_frames('TEST.BIN', $payload));
    check($acks === ['ONE.TIC' => CM_FIDO_BINKP_SKIP, 'TEST.BIN' => CM_FIDO_BINKP_SKIP], 'disabled feed accepted files');
    CM_FIDO_Files::$feed = true;
    Local_BinkP_Peer::$secure = false;
    [, $acks] = exchange($system, file_frames('ONE.TIC', $announcement));
    check($acks['ONE.TIC'] === CM_FIDO_BINKP_SKIP, 'unsecured feed accepted a TIC');
    Local_BinkP_Peer::$secure = true;

    $alias = '1:104/127@fidonet';
    $ambiguous = $system;
    $ambiguous['peers'][$alias] = ['address' => $alias] + $system['peers'][$peer];
    Local_BinkP_Peer::$addresses = $peer . ' ' . $alias;
    [, $acks] = exchange($ambiguous, file_frames('ONE.TIC', $announcement));
    check($acks['ONE.TIC'] === CM_FIDO_BINKP_SKIP, 'ambiguous authenticated link admitted a TIC');
    Local_BinkP_Peer::$addresses = $peer;

    $limited = ['session_files' => 1] + $system;
    [$event, $acks] = exchange($limited, file_frames('ONE.TIC', $announcement) . file_frames('TEST.BIN', $payload));
    check($acks === ['ONE.TIC' => CM_FIDO_BINKP_GOT, 'TEST.BIN' => CM_FIDO_BINKP_SKIP], 'session file limit changed');
    check($event['received_files'][0]['file_echo_status'] === 'waiting_payload', 'missing waiting receipt');
    [$event, $acks] = exchange($system, file_frames('TEST.BIN', '12', strlen($payload)), false);
    check($acks === [] && $event['result'] === 'error' && CM_FIDO_Files::$queued === 0, 'interrupted object was accepted');
    check((glob($root . '/inbound/*.part') ?: []) === [], 'partial file survived');
    [$event, $acks] = exchange($system, file_frames('TEST.BIN', $payload));
    check($acks['TEST.BIN'] === CM_FIDO_BINKP_GOT && CM_FIDO_Files::$queued === 1, 'retry did not pair across sessions');
    [$event, $acks] = exchange($system, file_frames('TEST.BIN', $payload));
    check($event['received_files'][0]['duplicate_offer'] && CM_FIDO_Files::$queued === 1, 'reoffer duplicated catalog queue');

    $zip = new ZipArchive();
    check($zip->open($root . '/mail.zip', ZipArchive::CREATE) === true, 'fixture requires ZipArchive');
    $zip->addFromString('ECHO.PKT', packet("AREA:TEST\rFixture echo"));
    $zip->close();
    $bundle = file_get_contents($root . '/mail.zip');
    $zip->open($root . '/payload.zip', ZipArchive::CREATE);
    $zip->addFromString('README.TXT', 'file echo payload');
    $zip->close();
    $zip_payload = file_get_contents($root . '/payload.zip');
    [$event, $acks] = exchange($system, file_frames('EF-1.ZIP', $zip_payload) . file_frames('MAIL.ZIP', $bundle)
        . file_frames('MAIL.MO0', $bundle) . file_frames('NET.PKT', packet('Fixture netmail')));
    check($acks === ['EF-1.ZIP' => CM_FIDO_BINKP_GOT, 'MAIL.ZIP' => CM_FIDO_BINKP_GOT,
        'MAIL.MO0' => CM_FIDO_BINKP_GOT, 'NET.PKT' => CM_FIDO_BINKP_GOT], 'mixed batch failed');
    check($event['received_files'][0]['file_echo_status'] === 'waiting_tic'
        && $event['received_files'][1]['bundle_packets'][0]['echo_message_count'] === 1
        && $event['received_files'][2]['bundle_packets'][0]['echo_message_count'] === 1
        && $event['received_files'][3]['message_count'] === 1
        && CM_FIDO_Messages::$imports === 3 && CM_FIDO_EchoMail::$imports === 3, 'mail import dispatch changed');

    CM_FIDO_Files::$fail_pair = true;
    [$event, $acks] = exchange($system, file_frames('ZIP.TIC', tic('EF-1.ZIP', $zip_payload)));
    check($acks['ZIP.TIC'] === CM_FIDO_BINKP_GOT && !empty($event['received_files'][0]['processing_error']),
        'pair failure revoked a committed transport receipt');
    CM_FIDO_Files::$fail_pair = false;
    [$event, $acks] = exchange($system, file_frames('ZIP.TIC', tic('EF-1.ZIP', $zip_payload)));
    check($event['received_files'][0]['file_echo_status'] === 'pending_review' && CM_FIDO_Files::$queued === 2,
        'durable TIC did not recover from processing error');
    [$event, $acks] = exchange($system, file_frames('BAD.TIC', tic('TEST.BIN', $payload, '1:104/999')));
    check($acks['BAD.TIC'] === CM_FIDO_BINKP_GOT && $event['received_files'][0]['file_echo_status'] === 'invalid',
        'unauthorized TIC bypassed validation');
    Local_BinkP_Peer::$fail_got = true;
    [$event, $acks] = exchange($system, file_frames('LOST.TIC', tic('LOST.BIN', $payload)));
    check($event['result'] === 'error' && !isset($acks['LOST.TIC']), 'fixture did not simulate lost receipt');
    Local_BinkP_Peer::$fail_got = false;
    [$event, $acks] = exchange($system, file_frames('LOST.BIN', $payload));
    check($event['received_files'][0]['file_echo_status'] === 'paired' && CM_FIDO_Files::$queued === 3,
        'receipt lost on disconnect did not leave a recoverable TIC');

    $quota_fixture = $root . '/tic-inbox/' . str_repeat('a', 64) . '.json';
    file_put_contents($quota_fixture, json_encode([
        'link' => 'binkp-' . substr(hash('sha256', $peer), 0, 24),
        'type' => 'payload', 'wire' => 'quota.bin', 'status' => 'waiting_tic',
        'time' => time(), 'bytes' => 50 * 1024 * 1024,
    ], JSON_THROW_ON_ERROR));
    [, $acks] = exchange($system, file_frames('QUOTA.BIN', $payload) . file_frames('AFTER.PKT', packet('Fixture')));
    check($acks === ['QUOTA.BIN' => CM_FIDO_BINKP_SKIP, 'AFTER.PKT' => CM_FIDO_BINKP_GOT],
        'file echo quota disrupted mail processing');
    unlink($quota_fixture);

    CM_FIDO_Files::$storage = false;
    [$event, $acks] = exchange($system, file_frames('DISK.BIN', $payload) . file_frames('MORE.PKT', packet('Fixture')));
    check($acks === ['DISK.BIN' => CM_FIDO_BINKP_SKIP, 'MORE.PKT' => CM_FIDO_BINKP_GOT],
        'unavailable file storage disrupted mail processing');

    CM_FIDO_Files::$storage = true;
    CM_FIDO_Files::$auto_create = true;
    [$event, $acks] = exchange($system, file_frames('AUTO.TIC', tic('AUTO.BIN', $payload)));
    check($acks['AUTO.TIC'] === CM_FIDO_BINKP_GOT && $event['received_files'][0]['file_echo_status'] === 'waiting_payload',
        'auto-create-only link did not admit an unmapped TIC');
    [$event, $acks] = exchange($system, file_frames('AUTO.BIN', $payload));
    check($event['received_files'][0]['file_echo_status'] === 'paired' && CM_FIDO_Files::$queued === 4,
        'auto-create-only link did not pair an unmapped TIC');

    check(!str_contains(file_get_contents($root . '/fixture.jsonl'), 'tic-fixture'), 'TIC password leaked');
    echo "Local BinkP peer fixtures passed.\n";
} finally {
    clean_fixture($root);
}
