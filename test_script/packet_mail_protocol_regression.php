<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-cm-fido-isp-mail.php';
require_once __DIR__ . '/../worker/class-cm-fido-mail-session.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        echo "FAIL: {$label}\n";
        exit(1);
    }
    echo "PASS: {$label}\n";
}

final class Transcript
{
    public $context;
    public static string $input;
    public static string $output;
    public function stream_open($path, $mode, $options, &$opened): bool { return true; }
    public function stream_read(int $count): string
    {
        $line = substr(self::$input, 0, min($count, (strpos(self::$input, "\n") ?: 0) + 1));
        self::$input = substr(self::$input, strlen($line));
        return $line;
    }
    public function stream_write(string $data): int
    {
        self::$output .= $data;
        return strlen($data);
    }
    public function stream_eof(): bool { return self::$input === ''; }
    public function stream_stat(): array { return []; }
}
stream_wrapper_register('mailtest', Transcript::class);

final class WP_Error {}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_authenticate(string $name, string $pass): object
{
    return $name === 'reader' && $pass === 'test-pass' ? (object) ['ID' => 9] : new WP_Error();
}
function get_current_blog_id(): int { return 1; }
final class CM_FIDO_Packet_Users
{
    public static array $read = [];
    public static array $deleted = [];
    public static array $queued = [];
    public static array $attachments = [];

    public static function terminal_profile(int $user): ?object
    {
        return $user === 9 ? (object) ['permit_email' => 1, 'callsign' => 'K1ABC'] : null;
    }
    public static function pop_ids(int $user): array { return $user === 9 ? [42, 44] : []; }
    public static function pop_message(int $user, int $id): ?array
    {
        return $user === 9 && in_array($id, [42, 44], true)
            ? ['from' => 'K2XYZ', 'subject' => 'Packet test', 'body' => '.original', 'received_at' => '2026-12-09 01:00:00'] : null;
    }
    public static function pop_mark_read(int $user, int $id): void { self::$read[] = [$user, $id]; }
    public static function pop_delete(int $user, int $id): bool
    {
        self::$deleted[] = [$user, $id];
        return true;
    }
    public static function submit_personal(int $user, string $call, string $route, string $subject, string $body, bool $js8 = false, array $attachments = []): string
    {
        self::$queued[] = [$user, $call, $route, $subject, $body];
        self::$attachments[] = $attachments;
        return 'Queued';
    }
}

// Use the real ISP codec and authorization. Only WordPress settings/storage are simulated.
final class CM_FIDO_Settings { public const OPTION_NAME = 'cm_fido'; }
$fixtureIspAuthorized = false;
function get_option(string $name, $default = false)
{
    return match ($name) {
        CM_FIDO_Settings::OPTION_NAME => ['enable_packet_mail' => true],
        'cm_fido_isp_settings' => ['enabled' => $GLOBALS['fixtureIspAuthorized'],
            'smtp' => ['enabled' => true], 'send_calls' => ['K1ABC']],
        default => $default,
    };
}

function transact(string $protocol, string $input): string
{
    Transcript::$input = $input;
    Transcript::$output = '';
    $stream = fopen('mailtest://session', 'r+');
    $session = new CM_FIDO_Mail_Session($stream, 'packet.example.org', sys_get_temp_dir());
    $session->$protocol();
    fclose($stream);
    return Transcript::$output;
}

$pop = "USER reader\r\nPASS test-pass\r\n";
$result = transact('pop', $pop . "STAT\r\nUIDL\r\nTOP 1 0\r\nRETR 2\r\nDELE 1\r\n");
check(str_contains($result, '+OK mailbox ready') && str_contains($result, '+OK 2 '), 'POP opens only the authenticated inbox');
check(str_contains($result, "1 packet-42\r\n2 packet-44"), 'POP UIDLs use stable packet IDs');
check(CM_FIDO_Packet_Users::$read === [[9, 44]], 'RETR marks read while TOP leaves read state intact');
check(CM_FIDO_Packet_Users::$deleted === [], 'Disconnect without QUIT discards POP deletion marks');
transact('pop', $pop . "DELE 1\r\nRSET\r\nDELE 2\r\nQUIT\r\n");
check(CM_FIDO_Packet_Users::$deleted === [[9, 44]], 'QUIT commits only deletions still marked after RSET');

$auth = base64_encode("\0reader\0test-pass");
$result = transact('smtp', "EHLO client\r\nMAIL FROM:<K1ABC@packet.example.org>\r\nAUTH PLAIN {$auth}\r\n"
    . "MAIL FROM:<OTHER@packet.example.org>\r\nMAIL FROM:<K1ABC@packet.example.org> SIZE=300\r\n"
    . "RCPT TO:<someone@external.example>\r\nRCPT TO:<K2XYZ+BBS.CO.USA@packet.example.org>\r\n"
    . "DATA\r\nSubject: Test\r\nContent-Type: text/plain\r\n\r\n..hello\r\n.\r\nQUIT\r\n");
check(str_contains($result, '530 ') && str_contains($result, '553 ') && str_contains($result, '550 '),
    'SMTP refuses unauthenticated submissions, spoofed senders and external domains');
check(str_contains($result, '250 2.0.0') && CM_FIDO_Packet_Users::$queued === [[9, 'K2XYZ', 'BBS.CO.USA', 'Test', ".hello\r\n"]],
    'SMTP removes dot stuffing and queues mail with the authenticated ID and packet route');
check(CM_FIDO_Mail_Wire::decode("Subject: Test\r\nContent-Type: text/html\r\n\r\n<p>HTML</p>") === null,
    'HTML-only mail is rejected');
$alternative = "Subject: Test\r\nContent-Type: multipart/alternative;\r\n boundary=\"Example\"\r\n\r\n"
    . "--Example\r\nContent-Type: text/plain\r\nContent-Transfer-Encoding: base64\r\n\r\n"
    . base64_encode('plain part') . "\r\n--Example\r\nContent-Type: text/html\r\n\r\nHTML\r\n--Example--\r\n";
check(CM_FIDO_Mail_Wire::decode($alternative) === ['Test', 'plain part'], 'Alternative messages use the plain-text part');

$fixtureIspAuthorized = true;
$result = transact('smtp', "EHLO client\r\nAUTH PLAIN {$auth}\r\nMAIL FROM:<K1ABC@packet.example.org>\r\n"
    . "RCPT TO:<External@outside.example>\r\nDATA\r\nSubject: ISP test\r\n\r\nHello\r\n.\r\nQUIT\r\n");
check(str_contains($result, '250 2.0.0') && CM_FIDO_Packet_Users::$queued[1] === [9, 'SMTP:External@outside.example', '', 'ISP test', "Hello\r\n"],
    'Explicit ISP authorization sends a foreign domain through the Internet route');

$attachment = ['name' => 'test.bin', 'data' => "\0\xff\r\n"];
$message = CM_FIDO_Mail_Wire::encode([
    'from' => 'K1ABC', 'subject' => 'ISP attachment', 'body' => 'Binary fixture',
    'received_at' => '2026-12-09 01:00:00', 'attachments' => [$attachment],
], 43, 'K1ABC', 'packet.example.org');
$result = transact('smtp', "EHLO client\r\nAUTH PLAIN {$auth}\r\nMAIL FROM:<K1ABC@packet.example.org>\r\n"
    . "RCPT TO:<External@outside.example>\r\nDATA\r\n" . $message . ".\r\nQUIT\r\n");
check(str_contains($result, '250 2.0.0') && CM_FIDO_Packet_Users::$attachments[2] === [$attachment],
    'Authorized ISP SMTP preserves attachment bytes through the actual MIME codec');
