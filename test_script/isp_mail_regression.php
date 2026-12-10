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
        'cm_fido_isp_version' => '1',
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
