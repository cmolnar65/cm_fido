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
function get_user_by(string $field, string $value): ?object { return $GLOBALS['testWebUsers'][$value] ?? null; }
function get_option(string $key, $default = false) { return $GLOBALS['testOptions'][$key] ?? $default; }
function get_transient(string $key) { return $GLOBALS['testTransients'][$key] ?? false; }
function set_transient(string $key, $value, int $duration): void { $GLOBALS['testTransients'][$key] = $value; }
function current_time(string $format, bool $utc): string { return '2026-12-10 19:00:00'; }
function user_can(int $id, string $capability): bool
{
    return ($id === 4 && $capability === 'manage_options') || ($id === 70 && $capability === 'read');
}

final class CM_FIDO_Packet_Users
{
    public static function has_approved_profile(int $user): bool { return false; }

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
        $values = [];
        $sql = preg_replace_callback('/%[idsf]/', static function (array $match) use (&$args, &$values): string {
            $value = array_shift($args);
            if ($match[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            $values[] = $value;
            return $match[0];
        }, $sql) ?? $sql;
        return [$sql, $values];
    }

    public function get_row(array $query): ?object
    {
        [$sql, $args] = $query;
        if (str_contains($sql, 'from_sysop=1')) {
            $message = $this->mail[$args[1]] ?? null;
            return $message && $message->caller_id === $args[0] && $message->from_sysop ? $message : null;
        }
        foreach ($this->identities as $row) {
            foreach (['id' => 'id=%d', 'caller_login' => 'caller_login=%s', 'callsign_key' => 'callsign_key=%s', 'wordpress_user_id' => 'wordpress_user_id=%d'] as $field => $needle) {
                if (str_contains($sql, $needle) && $row->$field === $args[0]) {
                    return $row;
                }
            }
        }
        return null;
    }

    public function query(array $query): int
    {
        [$sql,$args] = $query;
        if (!str_contains($sql,'SET read_at=')) return 0;
        [$stamp,$caller,$id] = $args;
        $row = $this->mail[$id] ?? null;
        if (!$row || $row->caller_id!==$caller || !$row->from_sysop || isset($row->read_at)) return 0;
        $row->read_at = $stamp;
        return 1;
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

verify(CM_FIDO_Terminal_Callers::applicationField('password', 'Test1234') === 'Test1234',
    'The default accepts eight characters with uppercase, lowercase, and a number');
foreach (['Test123', 'test1234', 'TEST1234', 'TestTest', 'Test123!', 'Test 123', str_repeat('a', 72) . 'A1'] as $invalid) {
    verify(CM_FIDO_Terminal_Callers::applicationField('password', $invalid) === null,
        'New caller policy rejects invalid password ' . $invalid);
}
$testOptions[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION] = 10;
verify(CM_FIDO_Terminal_Callers::applicationField('password', 'Test1234') === null
    && CM_FIDO_Terminal_Callers::applicationField('password', 'Test123456') === 'Test123456'
    && str_contains(CM_FIDO_Terminal_Callers::applicationFields()['password'], '10-72'),
    'The configured minimum updates validation and the prompt');
foreach ([
    ['Aa123456789', 'at least 12'],
    ['Aa' . str_repeat('1', 71), 'at most 72'],
    ['NoSpaces 1234', 'spaces'],
    ['Special!1234', 'special characters'],
    ['lowercase123', 'uppercase'],
    ['UPPERCASE123', 'lowercase'],
    ['MissingDigit', 'digit'],
] as [$candidate, $reason]) {
    $error = CM_FIDO_Terminal_Callers::passwordError($candidate, $candidate, true);
    verify(str_contains($error, $reason) && !str_contains($error, $candidate) && !str_contains($error, 'confirmation'),
        'Account password reports only the failed rule for ' . $reason);
}
verify(CM_FIDO_Terminal_Callers::passwordError('ValidPass123', 'ValidPass124', true)
    === 'The new password and confirmation do not match.', 'Confirmation mismatch has a distinct message');
verify(CM_FIDO_Terminal_Callers::passwordError('ValidPass123', 'ValidPass123', true) === ''
    && CM_FIDO_Terminal_Callers::passwordError('Aa' . str_repeat('1', 70), null, true) === '', 'Account password boundaries accepted');
$testOptions[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION] = 15;
verify(str_contains(CM_FIDO_Terminal_Callers::passwordError('ValidPass123', null, true), 'at least 15'),
    'A higher station minimum appears in the password error');
unset($testOptions[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION]);

$wpdb = new CallerDatabase();
$create = new ReflectionMethod(CM_FIDO_Terminal_Callers::class, 'createApplication');
$_POST = ['full_name' => 'New Caller', 'login' => 'firstcaller', 'password' => 'Test1234',
    'email' => 'caller@example.org', 'postal_code' => '80012', 'qth' => 'Aurora'];
verify($create->invoke(null, $_POST) === '', 'A caller without a callsign or Home BBS can apply');
$row = $wpdb->identities[1];
verify($row->callsign === '' && $row->home_bbs === '' && $row->caller_state === 'pending'
    && $row->approved === 0 && password_verify($_POST['password'], $row->caller_password_hash),
    'Application creates a pending packet identity with a password hash and no WordPress user');
$_POST['callsign'] = 'N0CLA';
verify($create->invoke(null, $_POST) !== '' && count($wpdb->identities) === 1,
    'An existing WordPress packet claim cannot be used in a terminal application');
$testOptions[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION] = 12;
$login = CM_FIDO_Packet_Terminal_Auth::authenticate('firstcaller', 'Test1234', 'test');
unset($testOptions[CM_FIDO_Terminal_Callers::PASSWORD_MIN_OPTION]);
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
    && str_ends_with($signup->output, 'Email (optional, Enter to skip): '), 'NEW collects details at the terminal and retries invalid fields');
$secret = 'NeverEcho987';
$signup->output = '';
$signup->receive("second@example.org\r80012\rAurora\r\r\r{$secret}\rmismatch-password\r");
verify(str_contains($signup->output, 'Confirm password: ***') && !str_contains($signup->output, $secret) && !str_contains($signup->output, 'mismatch-password')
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
$registered->wordpress_user_id = 70;
$testWebUsers['secondcaller'] = (object) ['ID' => 70, 'user_login' => 'secondcaller'];
$linked = CM_FIDO_Packet_Terminal_Auth::authenticate('secondcaller', $secret, '192.0.2.77');
verify(($linked['user_id'] ?? null) === 70 && ($linked['packet_id'] ?? null) === $registered->id,
    'Linking preserves the terminal password and returns the shared BBS identity');
verify(!CM_FIDO_Terminal_Callers::verified(70), 'A linked pending caller remains pending on the web');
$registered->caller_state = 'approved';
$registered->approved = 1;
verify(CM_FIDO_Terminal_Callers::verified(70) && $registered->callsign === '',
    'BBS approval is shared and leaves an optional callsign blank');
$registered->caller_state = 'pending';
$registered->approved = 0;
$registered->wordpress_user_id = 0;
unset($testWebUsers['secondcaller']);
$cancel = new CM_FIDO_Packet_Terminal_Session(['node' => 'TEST', 'bbs' => 'TEST'], true, '192.0.2.11');
$cancel->receive("NEW\rCancelled Caller\r/ABORT\r");
verify(count($wpdb->identities) === 2 && str_ends_with($cancel->output, 'Login: '), 'Cancelling signup leaves no account');
$testTransients['cm_fido_caller_apply_' . hash('sha256', '192.0.2.10')] = 8;
verify(str_contains(CM_FIDO_Terminal_Callers::submitApplication([], '192.0.2.10'), 'Too many application attempts'),
    'Terminal and HTTPS applications share the source rate limit');

$art = "\x1b[36mAnything Goes\x1b[0m\r\n\xc4\xff";
$sauce = str_pad('SAUCE00', 128, "\0");
verify(CM_FIDO_Telnet_Login_Screen::artwork($art . "\x1a" . $sauce)
    === str_replace("\r\n", "\n", $art), 'Artwork upload strips SAUCE and normalizes newlines');
foreach (["\x1b]52;clipboard\x07", "\x1b[6n", "\x1b[26;1H", "\x1b[?25l"] as $control) {
    verify(CM_FIDO_Telnet_Login_Screen::artwork('Unsafe' . $control) === null,
        'Artwork rejects terminal controls outside the display allowlist');
}
verify(CM_FIDO_Telnet_Login_Screen::positions(['login' => ['row' => 23]]) === null
    && CM_FIDO_Telnet_Login_Screen::positions(['new' => ['column' => 80]]) === null,
    'Prompt coordinates prevent overlap and overflow');
$artStation = ['node' => 'TEST', 'bbs' => 'TEST', 'welcome' => '', 'ansi_login' => CM_FIDO_Telnet_Login_Screen::configured([
    'enabled' => 1, 'artwork' => base64_encode($art),
    'positions' => ['login' => ['row' => 10, 'column' => 5], 'password' => ['row' => 12, 'column' => 7], 'new' => ['row' => 15, 'column' => 9]],
])];
$newTelnet = static fn() => new CM_FIDO_Packet_Terminal_Session($artStation, true, '192.0.2.12', false, false, '', 0, 'telnet');
$ansi = $newTelnet();
verify(!str_contains($ansi->output, 'Login:'), 'Configured login queues Telnet negotiation before the prompt');
$negotiate = "\xff\xfd\x01\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0"
    . "\xff\xfb\x00\xff\xfd\x00\xff\xfb\x1f";
foreach (str_split($negotiate) as $byte) {
    $ansi->receive($byte);
}
verify(!str_contains($ansi->output, 'Login:') && str_contains($ansi->output, "\xff\xfa\x18\x01\xff\xf0"),
    'After terminal-type and BINARY negotiation, the screen waits for the window dimensions');
$ansi->receive("\xff\xfa\x1f" . pack('nn', 80, 25) . "\xff\xf0");
verify(str_contains($ansi->output, "Anything Goes\x1b[0m\r\n\xc4\xff\xff")
    && str_contains($ansi->output, "\x1b[15;9H\x1b[KUse NEW for a new user.")
    && str_ends_with($ansi->output, "\x1b[10;5H\x1b[KLogin: "),
    'ANSI art and the independently positioned NEW and Login prompts appear after negotiation');
$ansi->output = '';
$ansi->receive("firstcaller\rwrong-password");
verify(str_ends_with($ansi->output, 'Password: ' . str_repeat('*', 14)), 'Login shows a star for each password character');
$ansi->receive("\x7fd");
verify(str_ends_with($ansi->output, "\x08 \x08*"), 'Backspace edits the mask without showing the replacement');
verify(str_contains($ansi->output, "\x1b[12;7H\x1b[KPassword: ") && !str_contains($ansi->output, 'wrong-password'),
    'Password is positioned and never echoed by the server');
$ansi->receive("\r");
verify(str_contains($ansi->output, str_repeat("\x08 \x08", 6)), 'Enter reduces fourteen stars to eight');
verify(str_contains($ansi->output, 'Login incorrect.') && str_ends_with($ansi->output, "\x1b[10;5H\x1b[KLogin: "),
    'A failed password returns to the positioned login');
$ansi->receive("NEW\r");
verify(str_ends_with($ansi->output, 'Full name: '), 'NEW launches the in-terminal application from ANSI login');

$small = $newTelnet();
$small->receive($negotiate . "\xff\xfa\x1f" . pack('nn', 79, 24) . "\xff\xf0");
verify(!str_contains($small->output, "\x1b") && str_ends_with($small->output, 'Login: '),
    'A window smaller than 80 by 25 receives the plain prompt');
$plain = $newTelnet();
$plain->receive("\xff\xfc\x18");
verify(!str_contains($plain->output, "\x1b") && str_ends_with($plain->output, 'Login: '),
    'A client declining terminal type receives the plain prompt');
$plain->receive("\xff\xfd\x01firstcaller\rxyz\r");
verify(str_contains($plain->output, "Login: firstcaller\r\nPassword: ********\r\n") && !str_contains($plain->output, 'xyz'),
    'Plain login keeps the username visible and pads a short password mask on Enter');
$silent = $newTelnet();
(new ReflectionProperty($silent, 'ansiLoginUntil'))->setValue($silent, microtime(true) - 1);
$silent->tick();
verify(!str_contains($silent->output, "\x1b") && str_ends_with($silent->output, 'Login: '),
    'Silent terminals reach the plain prompt at the negotiation deadline');
$early = $newTelnet();
$early->receive("firstcaller\r");
verify(str_contains($early->output, 'Login: ') && str_ends_with($early->output, 'Password: '),
    'Early input gets the plain login and preserves the username');
$radio = new CM_FIDO_Packet_Terminal_Session($artStation, false, '', true, false, '', 0, 'telnet');
verify(!str_contains($radio->output, "\x1b") && str_ends_with($radio->output, 'Login: '),
    'AX/IP never receives the configured artwork or negotiation delay');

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
    && isset($wpdb->mail[2]->read_at)
    && CM_FIDO_Terminal_Callers::mail(2, 2) === null,
    'Sysop reply is visible only to its packet mailbox owner');

$row->caller_state = 'approved';
$row->approved = 1;
verify(CM_FIDO_Messages::mailbox_owner(0, 1) === ['user_id' => 0, 'packet_id' => 1],
    'Approval enables the original packet mailbox without switching identities');
$row->caller_state = 'rejected';
$row->approved = 0;
verify(CM_FIDO_Packet_Terminal_Auth::authenticate('firstcaller', 'Test1234', 'test') === null,
    'Revocation blocks further sign-in');
$dispatch->invoke($session, 'R 2');
verify($session->closing && str_contains($session->output, 'Terminal access is unavailable.'),
    'Revocation also closes an existing terminal session on its next command');
