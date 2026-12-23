<?php
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('CM_FIDO_ISP_SEND_CALLS', ['K1ABC']);
define('HOUR_IN_SECONDS', 3600);
require_once __DIR__ . '/../includes/class-cm-fido-isp-mail.php';
require_once __DIR__ . '/../worker/class-cm-fido-mail-wire.php';
require_once __DIR__ . '/../worker/class-cm-fido-isp-pop.php';

function check(bool $result, string $label): void
{
    if (!$result) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

final class CM_FIDO_Settings { public const OPTION_NAME = 'cm_fido'; }
final class CM_FIDO_Packet_Users
{
    public static function resolve_personal_recipient(string $call): array
    {
        return match ($call) {
            'K1ABC' => ['callsign' => $call, 'user_id' => 1, 'status' => 'approved'],
            'K2XYZ' => ['callsign' => $call, 'user_id' => 2, 'status' => 'approved'],
            default => ['callsign' => $call, 'user_id' => 0, 'status' => 'unmapped'],
        };
    }
    public static function terminal_profile(int $user): ?object
    {
        return match ($user) {
            1 => (object) ['callsign' => 'K1ABC', 'permit_email' => 1],
            2 => (object) ['callsign' => 'K2XYZ', 'permit_email' => 1],
            default => null,
        };
    }
}
final class WP_Error { public function __construct(string $code, string $message) {} }
function __(string $text, string $domain): string { return $text; }
$isp_settings_fixture = null;
function get_option(string $option, $default = false): mixed
{
    global $isp_settings_fixture;
    return match ($option) {
        'cm_fido_isp_version' => '2',
        'cm_fido_isp_version_verified' => '1:2',
        'cm_fido_isp_settings' => $isp_settings_fixture ?? $default,
        default => ['enable_packet_mail' => true],
    };
}

putenv('ISP_SMTP_HOST');
putenv('ISP_POP_HOST');
check(!CM_FIDO_ISP_Settings::workerConfig()['enabled'], 'a new site with no provider settings is disabled');
putenv('ISP_SMTP_HOST=smtp.example.org');
check(CM_FIDO_ISP_Settings::workerConfig()['smtp']['enabled'], 'an unsaved card retains legacy provider configuration');
$isp_settings_fixture = ['enabled' => false, 'pop' => ['enabled' => false], 'smtp' => ['enabled' => true]];
check(!CM_FIDO_ISP_Settings::workerConfig()['enabled'] && CM_FIDO_ISP_Settings::senderCalls() === [],
    'a saved disabled card overrides the environment and legacy sender list');
$isp_settings_fixture['enabled'] = true;
$isp_settings_fixture['send_calls'] = ['K2XYZ'];
$managed = CM_FIDO_ISP_Settings::workerConfig();
check(!CM_FIDO_ISP_Settings::ready('smtp', $managed['smtp']) && CM_FIDO_ISP_Settings::senderCalls() === ['K2XYZ'],
    'incomplete managed SMTP is skipped and the WordPress sender list replaces the legacy list');
check(CM_FIDO_ISP_Settings::port('smtp', ['tls' => 'implicit']) === 465
    && CM_FIDO_ISP_Settings::port('smtp', ['tls' => 'starttls']) === 587
    && CM_FIDO_ISP_Settings::port('pop', []) === 995
    && CM_FIDO_ISP_Settings::port('pop', ['port' => '65536']) === false,
    'provider ports default by direction and TLS mode and reject out-of-range ports');
$isp_settings_fixture = null;
putenv('ISP_SMTP_HOST');
$wpdb = new class {
    public string $prefix = 'wp_';
    public int $count = 0;
    public array $rows = [];
    public function prepare($sql, ...$args): string { return $sql; }
    public function get_var(string $sql): int
    {
        return str_contains($sql, 'LOCK(') ? 1 : $this->count;
    }
    public function insert(string $table, array $row): int
    {
        $this->rows[] = $row;
        return 1;
    }
};

check(CM_FIDO_ISP_Mail::queue(2, 'person@example.org', 'Test', 'A message') instanceof WP_Error
    && $wpdb->rows === [], 'An approved user still needs explicit ISP authorization');
check(CM_FIDO_ISP_Mail::queue(1, "person@example.org\r\nBcc: other@example.org", 'Test', 'Body') instanceof WP_Error,
    'Invalid envelope data is rejected');
check(is_string(CM_FIDO_ISP_Mail::queue(1, 'person@example.org', 'Test', 'A message'))
    && $wpdb->rows[0]['user_id'] === 1 && $wpdb->rows[0]['callsign'] === 'K1ABC',
    'Authorized ISP mail is queued with the authenticated identity');
$wpdb->count = 20;
check(CM_FIDO_ISP_Mail::queue(1, 'person@example.org', 'Test', 'A message') instanceof WP_Error,
    'ISP submission enforces its per-user rate limit');

$key = CM_FIDO_ISP_Mail::receipt_key('POP.example.org', 995, 'one', 'abc');
check(strlen($key) === 64 && $key === CM_FIDO_ISP_Mail::receipt_key('pop.example.org', 995, 'one', 'abc')
    && $key !== CM_FIDO_ISP_Mail::receipt_key('pop.example.org', 995, 'two', 'abc'),
    'UIDL receipts are stable and scoped by provider mailbox');
$record = ['from' => 'sender@outside.example', 'subject' => 'Test', 'body' => 'Body', 'received_at' => '2026-12-09 12:00:00'];
check(!str_contains(CM_FIDO_Mail_Wire::encode($record, 12, 'K1ABC', 'packet.example.org'), 'sender@outside.example')
    && str_contains(CM_FIDO_Mail_Wire::encode($record + ['isp' => true], 12, 'K1ABC', 'packet.example.org'), 'From: sender@outside.example'),
    'Only marked ISP imports expose the external reply address');

final class ProviderTranscript
{
    public $context;
    public static string $input = '';
    public static string $output = '';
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
stream_wrapper_register('isptest', ProviderTranscript::class);
ProviderTranscript::$input = "+OK ready\r\n+OK logged in\r\n+OK\r\n1 first\r\n.\r\n+OK 1 30\r\n+OK\r\nSubject: Notice\r\n\r\n..line\r\n.\r\n+OK marked\r\n+OK committed\r\n";
$stream = fopen('isptest://mailbox', 'r+');
$class = new ReflectionClass(CM_FIDO_ISP_POP::class);
$pop = $class->newInstanceWithoutConstructor();
$class->getProperty('stream')->setValue($pop, $stream);
$pop->login('account', 'password');
check($pop->uidls() === [1 => 'first'] && $pop->size(1) === 30, 'Provider POP3 reads UIDL and message size');
$data = $pop->retrieve(1, 65);
$decoded = CM_FIDO_Mail_Wire::decode($data, true);
check($decoded === ['Notice', ".line\r\n", ['subject' => 'Notice']], 'Provider POP3 unstuffs the payload for MIME decoding');
check($pop->delete(1), 'Provider acknowledges the explicit delete command');
$pop->quit();
check(str_ends_with(ProviderTranscript::$output, "DELE 1\r\nQUIT\r\n"), 'Provider deletion is finalized by a separate QUIT');
fclose($stream);

$routes = CM_FIDO_ISP_Settings::parse_routes("one@example.org K1ABC\r\nTWO@example.org K2XYZ");
$shared = ['shared' => true, 'routes' => $routes, 'delivery_header' => 'delivered-to', 'recipient' => 'K1ABC'];
check($routes === ['one@example.org' => 'K1ABC', 'two@example.org' => 'K2XYZ']
    && CM_FIDO_ISP_Settings::parse_routes("one@example.org K1ABC\nONE@example.org K2XYZ") === null,
    'shared mapping normalizes addresses and rejects duplicate aliases');
check(CM_FIDO_ISP_Settings::route($shared, ['delivered-to' => '<TWO@example.org>', 'to' => 'one@example.org'])['user_id'] === 2,
    'shared mode routes by provider envelope, not visible To');
check(CM_FIDO_ISP_Settings::route($shared, ['to' => 'one@example.org']) === null
    && CM_FIDO_ISP_Settings::route($shared, ['delivered-to' => 'one@example.org, two@example.org']) === null
    && CM_FIDO_ISP_Settings::route($shared, ['delivered-to' => 'unknown@example.org']) === null,
    'missing, ambiguous and unknown envelope recipients never use the dedicated fallback');
check(CM_FIDO_ISP_Settings::route(['recipient' => 'K1ABC'], [])['user_id'] === 1,
    'dedicated inbound mode retains the original single recipient');
$files = [['name' => '../test.bin', 'data' => "\0\xff\r\n"], ['name' => 'notes.txt', 'data' => 'hello']];
$packed = CM_FIDO_ISP_Mail::pack($files);
check($packed !== null && CM_FIDO_ISP_Mail::unpack($packed)[0]['data'] === $files[0]['data']
    && !str_contains(CM_FIDO_ISP_Mail::unpack($packed)[0]['name'], '/'),
    'private attachment encoding round trips binary data with safe names');
check(CM_FIDO_ISP_Mail::pack([['name' => 'large', 'data' => str_repeat('x', 1048577)]]) === null
    && CM_FIDO_ISP_Mail::pack(array_fill(0, 4, $files[0])) === null,
    'attachment byte and count limits are enforced');
$fixture = "From: sender@example.org\r\nDelivered-To: two@example.org\r\nSubject: Test\r\n"
    . "Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
    . "--outer\r\nContent-Type: multipart/alternative; boundary=inner\r\n\r\n"
    . "--inner\r\nContent-Type: text/plain\r\n\r\nHello\r\n"
    . "--inner\r\nContent-Type: text/html\r\n\r\n<b>Hello</b>\r\n--inner--\r\n"
    . "--outer\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename*=UTF-8''test.bin\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode($files[0]['data']) . "\r\n--outer--\r\n";
$decoded = CM_FIDO_Mail_Wire::decode_isp($fixture);
check($decoded !== null && $decoded[1] === 'Hello' && $decoded[3] === [['name' => 'test.bin', 'data' => $files[0]['data']]],
    'nested mixed and alternative MIME decodes plain text and binary attachment');
$duplicate = CM_FIDO_Mail_Wire::decode_isp(str_replace('Delivered-To: two@example.org',
    "Delivered-To: one@example.org\r\nDelivered-To: two@example.org", $fixture));
check($duplicate !== null && CM_FIDO_ISP_Settings::route($shared, $duplicate[2]) === null,
    'duplicate provider delivery headers fail closed');
check(CM_FIDO_Mail_Wire::decode_isp(str_replace('--outer--', '--bad--', $fixture)) === null,
    'incomplete MIME cannot be imported or acknowledged');
check(CM_FIDO_Mail_Wire::decode($fixture) === null, 'ordinary Packet SMTP still rejects attachment mail');
$wire = CM_FIDO_Mail_Wire::encode($record + ['isp' => true, 'attachments' => $files], 12, 'K1ABC', 'packet.example.org');
$decoded = CM_FIDO_Mail_Wire::decode_isp($wire);
check($decoded !== null && $decoded[1] === $record['body'] && $decoded[3] === CM_FIDO_ISP_Mail::unpack($packed),
    'POP3S MIME reconstruction preserves body and attachment bytes');
$empty = ['name' => 'empty.bin', 'data' => ''];
$wire = CM_FIDO_Mail_Wire::encode(array_replace($record, ['body' => '', 'isp' => true, 'attachments' => [$empty]]), 13, 'K1ABC', 'packet.example.org');
$decoded = CM_FIDO_Mail_Wire::decode_isp($wire);
check($decoded !== null && $decoded[1] === '[Attachments only]' && $decoded[3] === [$empty],
    'MIME reconstruction preserves an empty attachment and attachment-only message');
$wpdb->count = 0;
check(is_string(CM_FIDO_ISP_Mail::queue(1, 'person@example.org', 'Attachments', 'Body', $files))
    && CM_FIDO_ISP_Mail::unpack(end($wpdb->rows)['attachments']) === CM_FIDO_ISP_Mail::unpack($packed),
    'authorized SMTP submission queues private attachment bytes');
