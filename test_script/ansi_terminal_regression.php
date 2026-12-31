<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-session.php';
require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-data.php';

function check(bool $ok, string $description): void
{
    if (!$ok) throw new RuntimeException($description);
    echo "PASS: $description\n";
}

function wp_check_invalid_utf8(string $text, bool $strip): string
{
    return iconv('UTF-8', 'UTF-8//IGNORE', $text);
}

function get_user_meta(int $user, string $key, bool $single): string
{
    return $key === 'cm_fido_terminal_display_ssh' ? 'ASCII' : '';
}

function fixture(bool $ftn): object
{
    $body = $GLOBALS['art'];
    return (object) [
        'subject' => "Sub\e[999H\u{009b}6n", 'from_name' => 'Peer', 'to_name' => 'Us',
        'author_name' => 'Peer', 'from_field' => 'PEER', 'to_field' => 'US',
        'origin_address' => '1:2/3', 'destination_address' => '1:2/4', 'is_unverified' => true,
        'msgid' => "ID\e[999H", 'ftn_date' => '', 'received_at' => '', 'created_at' => '',
        'raw_headers' => "Trace\e[999H", 'body' => $ftn ? 'stored plain' : $body,
        'ansi_source' => $ftn ? CM_FIDO_ANSI::source("PRIVATE KLUDGE\r".$body, $body) : null,
    ];
}

final class CM_FIDO_Messages
{
    public static function mailbox_owner(): array { return ['user_id'=>1, 'packet_id'=>0]; }
    public static function terminal_reader_rows(): array { return []; }
    public static function terminal_message(): object { return fixture(true); }
    public static function terminal_reader_message(): object { return fixture(true); }
    public static function terminal_audit_message(): object { return fixture(true); }
    public static function canonical_aka(): ?string { return null; }
}
final class CM_FIDO_EchoMail
{
    public static function terminal_area(): object { return (object)['area_tag'=>'TEST']; }
    public static function terminal_reader_rows(): array { return []; }
    public static function terminal_message(): object { return fixture(true); }
    public static function terminal_can_post(): bool { return false; }
}
final class CM_FIDO_Packet_Users
{
    public static function terminal_profile(): object { return (object)['permit_email'=>true]; }
    public static function terminal_reader_rows(): array { return []; }
    public static function terminal_reader_message(): object { return fixture(false); }
    public static function terminal_personal_message(): array
    {
        $row = fixture(false);
        return ['body'=>$row->body, 'subject'=>$row->subject, 'from'=>$row->from_field];
    }
}
final class CM_FIDO_Packet_Bulletins
{
    public static function reader_id(): int { return 1; }
    public static function terminal_reader_rows(): array { return []; }
    public static function terminal_reader_message(): object { return fixture(false); }
    public static function reply_callsign(): string { return 'PEER'; }
}
final class CM_FIDO_Mailbox
{
    public function open(): array { return (array)fixture(true); }
}
final class CM_FIDO_Mailbox_UI
{
    public static function indicatorLine(): string { return 'Inbox'; }
    public static function summary(array $row): string { return $row['subject']; }
}

function session(string $kind, string $transport = 'ssh'): CM_FIDO_Packet_Terminal_Session
{
    $s = new CM_FIDO_Packet_Terminal_Session(['node'=>'NODE','bbs'=>'BBS'], $transport === 'telnet',
        '', $transport === 'radio', false, '', 0, $transport);
    (function () use ($kind) {
        $this->userId = 1;
        $this->loginStage = '';
        $this->fido = in_array($kind, ['echo','netmail','audit'], true);
        $this->mail = !$this->fido;
        $this->fidoArea = $kind === 'echo' ? 'TEST' : '';
        $this->bulletinArea = $kind === 'bulletin' ? 'TEST' : '';
        if ($kind === 'audit') $this->netmailAuditMailbox = [];
        $this->output = '';
    })->call($s);
    return $s;
}

function readMail(object $session, bool $menu = false, string $command = 'R'): string
{
    return (function () use ($menu, $command) {
        $this->output = '';
        $this->menuMode = $menu;
        if (!$this->openReader($command, '1')) {
            if ($menu) throw new RuntimeException('Reader did not open');
            if ($this->fido) $this->dispatchFido($command, '1');
            else $this->dispatchMail($command, '1');
        }
        return $this->output;
    })->call($session);
}

$art = "erased\e[2J\e]0;HOSTILE\x07\e[?25l\e[4;31;44m█é\e[0m";
$styled = CM_FIDO_ANSI::sgr([['█é',1,4,true]]);
foreach (['echo','netmail','personal','bulletin','audit'] as $kind) {
    foreach ($kind === 'audit' ? [false] : [false,true] as $menu) {
        $s = session($kind);
        $out = readMail($s, $menu, $kind === 'personal' ? 'RP' : 'R');
        check(str_contains($out, $styled."\n")
            && !preg_match('/erased|HOSTILE|PRIVATE KLUDGE|stored plain|\x1b\[(?:999H|\?25l)|\x07|\xc2\x9b/', $out)
            && (!in_array($kind,['netmail','audit'],true) || str_contains($out,'Sender verification incomplete.'))
            && ($kind !== 'bulletin' || $menu || str_contains($out,'REPLY 1')),
            $kind . ($menu ? ' reader' : ' command') . ' renders only generated styles and retains notices');
        if ($menu) {
            $s->output = '';
            (function () { $this->readerKey('H'); })->call($s);
            check(!str_contains($s->output, $styled) && !str_contains($s->output, "\e[999H")
                && str_contains($s->output, '[Headers]'), "$kind headers remain plain");
        }
    }
}

$s = session('netmail');
(function () {
    $this->guideForm = ['owner'=>1,'packet'=>0,'guest'=>'','keys'=>['if1']];
    $this->guideMail('in','list','1');
})->call($s);
check(str_contains($s->output, $styled) && str_contains($s->output, 'Sender verification incomplete.'),
    'Combined inbox retains the warning when source clears its canvas');

$art = "\e[31m█é\u{00a0}END";
$s = session('echo', 'telnet');
(function () { $this->display = 'CP437'; })->call($s);
$out = readMail($s);
check(!str_contains($out,"\e") && str_contains($out,'???END'), 'Unnegotiated Telnet uses plain ASCII');
(function () { $this->binaryInput = $this->binaryOutput = true; })->call($s);
check(str_contains(readMail($s), "\xdb\x82\xff\xffEND\e[0m\r\n"), 'CP437 Telnet doubles IAC and resets before CRLF');
$s = session('bulletin','radio');
$out = readMail($s);
check(!str_contains($out,"\e") && str_contains($out,"END\r"), 'Radio gets plain text and CR');
$s = session('echo');
(function () { $this->loadDisplayPreference(); })->call($s);
$out = readMail($s);
check(!str_contains($out,"\e") && str_contains($out,'???END'), 'Saved SSH display preference suppresses styles');

$art = "\e[31m" . str_repeat('A', 18) . "\e[32m界B\n\n" . implode("\n",range(10,30));
foreach ([false,true] as $menu) {
    $s = session('echo');
    (function () { $this->resizeDisplay(20, 12); })->call($s);
    $out = readMail($s, $menu);
    check(str_contains($out, CM_FIDO_ANSI::sgr([[str_repeat('A',18),1,0,false],['界',2,0,false]])
        ."\n".CM_FIDO_ANSI::sgr([['B',2,0,false]])."\n".CM_FIDO_ANSI::sgr([])."\n")
        && !str_contains($out, '30'."\e[0m"), 'Narrow page wraps across styles and retains blank rows');
    $s->output = '';
    (function () { foreach (str_split("\e[6~") as $byte) $this->displayInput($byte); })->call($s);
    check(str_contains($s->output, CM_FIDO_ANSI::sgr([['16',2,0,false]])), 'Page down resumes with active color');
}

$art = "\e[9999Cfallback\x07";
foreach ([false,true] as $menu) {
    $out = readMail(session('personal'),$menu);
    check(str_contains($out,'fallback') && !str_contains($out,"\e[9999C") && !str_contains($out,"\x07"),
        'Limited canvas falls back to cleaned text');
}
$art = "plain\n    aligned";
check(str_contains(readMail(session('personal')), $art), 'Ordinary mail keeps its spacing');

$full = str_repeat('█', 80);
$art = "before\e[2J\e[31m" . $full . "X\n" . str_repeat("row\n", 32);
foreach ([false,true] as $menu) {
    $s = session('netmail');
    $out = readMail($s, $menu);
    check(str_contains($out, CM_FIDO_ANSI::sgr([[$full,1,0,false]])."\n".CM_FIDO_ANSI::sgr([['X',1,0,false]]))
        && !str_contains($out,'before') && substr_count($out,"\e[2J") === 1
        && str_contains($out,'Sender verification incomplete.'),
        '80 cells fit exactly, cell 81 wraps, only the local page clears');
    $s->output = '';
    (function () { foreach (str_split("\e[6~") as $byte) $this->displayInput($byte); })->call($s);
    check(str_contains($s->output, 'Sender verification incomplete.') && str_contains($s->output, 'row'),
        'Unverified notice remains pinned after paging');
}

$art = "\e[31m" . str_repeat("A\e[0m\e[31m",80) . "\e]52;c;SECRET\x07\e[?1049h\e[6n\u{009b}999H";
$out = readMail(session('echo'));
check(!str_contains($out, 'SECRET') && !str_contains(preg_replace('/\x1b\[[0-9;]+m/', '', $out), "\e")
    && str_contains($out, str_repeat('A',80)), 'Command output admits SGR only and suppresses OSC, private modes and queries');

$art = str_repeat("\e[31mA\e[32mB", 120) . "\n";
$art = str_repeat($art, 30);
$s = session('echo','web');
(function () { $this->resizeDisplay(240, 50); })->call($s);
$out = readMail($s, true);
check(strlen($out) < 65536 && substr_count($out, str_repeat('AB', 120)) === 30,
    'Dense colors fall back to complete plain rows within the web output queue');

$art = "\e[32m" . str_repeat("A", 80);
$s = session('echo','telnet');
(function () { $this->display = 'CP437'; $this->binaryInput = $this->binaryOutput = true; })->call($s);
check(str_contains(readMail($s), str_repeat('A', 80)."\e[0m\r\n"), 'Full-width Telnet row resets before CRLF');
