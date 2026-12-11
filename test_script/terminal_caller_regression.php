<?php
declare(strict_types=1);

define('ABSPATH', __DIR__);
define('HOUR_IN_SECONDS', 3600);
require_once __DIR__ . '/../includes/class-cm-fido-bpq-import.php';
require_once __DIR__ . '/../includes/class-cm-fido-messages.php';
require_once __DIR__ . '/../includes/class-cm-fido-terminal-callers.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-auth.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-session.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-data.php';

function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function wp_unslash(string $value): string { return $value; }
function is_email(string $value): bool { return filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
function get_user_by(string $field, string $value): ?object { return null; }
function get_option(string $key, $default = false) { return $GLOBALS['testOptions'][$key] ?? $default; }
function get_transient(string $key) { return $GLOBALS['testTransients'][$key] ?? false; }
function set_transient(string $key, $value, int $duration): void { $GLOBALS['testTransients'][$key] = $value; }
function current_time(string $format, bool $utc): string { return '2026-12-10 19:00:00'; }
function user_can(int $id, string $capability): bool { return $id === 4 && $capability === 'manage_options'; }

final class CM_FIDO_Packet_Users
{
    public static function resolve_personal_recipient(string $call): array
    {
        return ['user_id' => $call === 'N0CLA' ? 12 : 0];
    }
}

final class CallerDatabase
{
    public string $prefix = 'test_';
    public array $identities = [];
    public array $mail = [];

    public function prepare(string $sql, ...$args): array
    {
        return [$sql, $args];
    }

    public function get_row(array $query): ?object
    {
        [$sql, $args] = $query;
        if (str_contains($sql, 'from_sysop=1')) {
            $message = $this->mail[$args[1]] ?? null;
            return $message && $message->caller_id === $args[0] && $message->from_sysop ? $message : null;
        }
        foreach ($this->identities as $row) {
            foreach (['id' => 'id=%d', 'caller_login' => 'caller_login=%s', 'callsign_key' => 'callsign_key=%s'] as $field => $needle) {
                if (str_contains($sql, $needle) && $row->$field === $args[0]) {
                    return $row;
                }
            }
        }
        return null;
    }

    public function get_var(array $query): int { return 0; }

    public function insert(string $table, array $data): int
    {
        if ($table === 'test_cm_fido_bpq_users') {
            $id = count($this->identities) + 1;
            $this->identities[$id] = (object) ($data + ['id' => $id, 'wordpress_user_id' => 0]);
        } else {
            $this->mail[count($this->mail) + 1] = (object) $data;
        }
        return 1;
    }
}

function verify(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$wpdb = new CallerDatabase();
$create = new ReflectionMethod(CM_FIDO_Terminal_Callers::class, 'createApplication');
$_POST = ['full_name' => 'New Caller', 'login' => 'firstcaller', 'password' => 'valid-test-passphrase',
    'email' => 'caller@example.org', 'postal_code' => '80012', 'qth' => 'Aurora'];
verify($create->invoke(null, $_POST) === '', 'A caller without a callsign or Home BBS can apply');
$row = $wpdb->identities[1];
verify($row->callsign === '' && $row->home_bbs === '' && $row->caller_state === 'pending'
    && $row->approved === 0 && password_verify($_POST['password'], $row->caller_password_hash),
    'Application creates a pending packet identity with a password hash and no WordPress user');
$_POST['callsign'] = 'N0CLA';
verify($create->invoke(null, $_POST) !== '' && count($wpdb->identities) === 1,
    'An existing WordPress packet claim cannot be used in a terminal application');
$login = CM_FIDO_Packet_Terminal_Auth::authenticate('firstcaller', 'valid-test-passphrase', 'test');
verify(($login['terminal_caller'] ?? false) && $login['packet_id'] === 1 && $login['user_id'] === 0,
    'Pending caller authenticates by username as a dedicated packet mailbox owner');
verify(CM_FIDO_Packet_Terminal_Auth::authenticate('firstcaller', 'wrong-password', 'test') === null,
    'Pending authentication still requires the correct credential');
verify(CM_FIDO_Messages::mailbox_owner(0, 1) === null
    && CM_FIDO_Messages::mailbox_owner(0, 1, true) === ['user_id' => 0, 'packet_id' => 1],
    'Pending allowance is explicit and returns only the caller’s own FidoNet mailbox');

$testOptions['cm_fido_terminal_applications'] = true;
$signup = new CM_FIDO_Packet_Terminal_Session(
    ['node' => 'TEST', 'bbs' => 'TEST', 'welcome' => ''], true, '192.0.2.10', false, false, '', 0, 'telnet'
);
verify(str_contains($signup->output, 'Enter NEW'), 'Enabled Telnet signup is advertised at login');
$signup->output = '';
$signup->receive("\xff\xfd\x01NEW\rTerminal Caller\rsecondcaller\rinvalid\r");
verify(str_contains($signup->output, 'Full name: ') && str_contains($signup->output, 'Invalid entry.')
    && str_ends_with($signup->output, 'Email: '), 'NEW collects details at the terminal and retries invalid fields');
$secret = 'never-echo-this-password';
$signup->output = '';
$signup->receive("second@example.org\r80012\rAurora\r\r\r{$secret}\rmismatch-password\r");
verify(!str_contains($signup->output, $secret) && !str_contains($signup->output, 'mismatch-password')
    && str_contains($signup->output, 'Passwords did not match') && count($wpdb->identities) === 1,
    'Password entry and confirmation stay hidden, and a mismatch creates no identity');
$signup->receive("{$secret}\r{$secret}\r");
$registered = $wpdb->identities[2];
verify($registered->caller_state === 'pending' && $registered->approved === 0 && $registered->wordpress_user_id === 0
    && $registered->caller_email === 'second@example.org' && $registered->caller_requested_call === ''
    && password_verify($secret, $registered->caller_password_hash) && !str_contains($signup->output, $secret),
    'Terminal signup saves a pending packet identity with optional fields blank and a hashed password');
$signup->output = '';
$signup->receive("secondcaller\r{$secret}\rSTATUS\r");
verify(!str_contains($signup->output, $secret) && str_contains(strtolower($signup->output), 'pending'),
    'New terminal caller can sign in immediately and see pending status');
$cancel = new CM_FIDO_Packet_Terminal_Session(['node' => 'TEST', 'bbs' => 'TEST'], true, '192.0.2.11');
$cancel->receive("NEW\rCancelled Caller\r/ABORT\r");
verify(count($wpdb->identities) === 2 && str_ends_with($cancel->output, 'Login: '), 'Cancelling signup leaves no account');
$testTransients['cm_fido_caller_apply_' . hash('sha256', '192.0.2.10')] = 8;
verify(str_contains(CM_FIDO_Terminal_Callers::submitApplication([], '192.0.2.10'), 'Too many application attempts'),
    'Terminal and HTTPS applications share the source rate limit');

$session = new CM_FIDO_Packet_Terminal_Session(['node' => 'TEST', 'bbs' => 'TEST']);
foreach (['packetId' => 1, 'terminalCaller' => true, 'loginStage' => ''] as $property => $value) {
    (new ReflectionProperty($session, $property))->setValue($session, $value);
}
$dispatch = new ReflectionMethod($session, 'dispatch');
$compose = new ReflectionMethod($session, 'composeInput');
$dispatch->invoke($session, 'FIDO');
$dispatch->invoke($session, 'S');
verify(str_contains($session->output, 'read-only while your application is pending'), 'Pending caller cannot compose netmail');
$dispatch->invoke($session, 'NODE');
$dispatch->invoke($session, 'CHAT');
$dispatch->invoke($session, 'CONNECT N0ABC');
verify(str_contains($session->output, 'Approval pending'), 'Pending caller cannot initiate Chat or another station connection');
$dispatch->invoke($session, 'BBS');
$dispatch->invoke($session, 'SP N0ABC');
verify((new ReflectionProperty($session, 'draft'))->getValue($session) === null, 'Pending caller cannot address personal mail to arbitrary users');
$dispatch->invoke($session, 'SP SYSOP');
$compose->invoke($session, 'Private question');
$compose->invoke($session, 'May I use this BBS?');
$compose->invoke($session, '/EX');
verify(count($wpdb->mail) === 1 && $wpdb->mail[1]->caller_id === 1 && !$wpdb->mail[1]->from_sysop,
    'SP SYSOP stores a private local personal message under the authenticated caller');
verify(CM_FIDO_Terminal_Callers::mail(1, 1) === null, 'The inbox only displays replies written by the sysop');
verify(CM_FIDO_Terminal_Callers::submitMail(1, 'Reply', 'Welcome', 9) === 'Personal mail is unavailable.',
    'A non-sysop cannot send an administrative reply');
verify(CM_FIDO_Terminal_Callers::submitMail(1, 'Reply', 'Welcome', 4) === 'Local personal mail saved.'
    && CM_FIDO_Terminal_Callers::mail(1, 2)?->body === 'Welcome'
    && CM_FIDO_Terminal_Callers::mail(2, 2) === null,
    'Sysop reply is visible only to its packet mailbox owner');

$row->caller_state = 'approved';
$row->approved = 1;
verify(CM_FIDO_Messages::mailbox_owner(0, 1) === ['user_id' => 0, 'packet_id' => 1],
    'Approval enables the original packet mailbox without switching identities');
$row->caller_state = 'rejected';
$row->approved = 0;
verify(CM_FIDO_Packet_Terminal_Auth::authenticate('firstcaller', 'valid-test-passphrase', 'test') === null,
    'Revocation blocks further sign-in');
$dispatch->invoke($session, 'R 2');
verify($session->closing && str_contains($session->output, 'Terminal access is unavailable.'),
    'Revocation also closes an existing terminal session on its next command');
