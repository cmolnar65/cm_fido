<?php
declare(strict_types=1);

require_once __DIR__ . '/../worker/class-cm-fido-packet-terminal-session.php';

function check(bool $ok, string $description): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $description\n");
        exit(1);
    }
    echo "PASS: $description\n";
}

function get_user_meta(int $user, string $key, bool $single): string
{
    return $GLOBALS['preferences'][$user][$key] ?? '';
}
function update_user_meta(int $user, string $key, string $mode): void
{
    $GLOBALS['preferences'][$user][$key] = $mode;
}

final class CM_FIDO_Packet_Users
{
    public static function terminal_profile(int $user): object
    {
        return (object) ['callsign' => 'N0CALL'];
    }
}
final class CM_FIDO_Packet_Terminal_Auth
{
    public static function authenticate(string $user, string $password, string $endpoint): array
    {
        return ['user_id' => 1, 'packet_id' => 0, 'callsign' => 'N0CALL', 'expert' => false];
    }
}
final class CM_FIDO_Packet_Terminal_Data
{
    public static function isSysop(int $user): bool { return false; }
    public static function sysop(int $user, string $command, string $argument, string $area): ?string { return null; }
    public static function mail(int $user, string $command, string $argument, string $area): ?string
    {
        return $command === 'R' ? implode("\n", array_map(static fn($i) => "Message line $i", range(1, 25))) : null;
    }
}

final class CM_FIDO_Packet_Chat
{
    public static function enabled(): bool { return true; }
    public static function topic(string $name): string { return $name; }
    public static function actor(int $user, int $packet): string { return 'test'; }
    public static function touch(...$args): bool { return true; }
    public static function messages(...$args): array { return []; }
    public static function presence(): array { return []; }
    public static function leave(string $session): void {}
}

$station = ['bbs' => "Café", 'node' => 'NODE:N0CALL', 'welcome' => '', 'info' => "Café "];
$telnet = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 0, 'telnet');
check(str_contains($telnet->output, "\xff\xfd\x1f\xff\xfb\x00\xff\xfd\x00"), 'Telnet offers NAWS and bidirectional BINARY');
foreach (str_split("\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0\xff\xfb\x00\xff\xfd\x00"
    . "\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 40, 15) . "\xff\xf0") as $byte) {
    $telnet->receive($byte);
}
$telnet->receive("test\rpassword\r");
check($telnet->terminalType() === 'ANSI-BBS' && str_contains($telnet->output, str_repeat("\xc4", 38)),
    'Split negotiation selects CP437 and sets the window width');
$telnet->output = '';
$telnet->receive("INFO\r");
check(str_contains($telnet->output, "Caf\x82\xff\xff"), 'Telnet emits CP437 art and doubles literal IAC');
$telnet->receive("DISPLAY UTF8\r");
check(get_user_meta(1, 'cm_fido_terminal_display_telnet', true) === 'UTF8', 'Profile selection is saved for this transport');
$telnet->output = '';
$telnet->receive("BBS\rR 1\r");
check(str_contains($telnet->output, 'Lines 1-11 of 25'), 'ANSI reader paginates using the reported height');
$telnet->output = '';
$telnet->receive("\x1b[");
$telnet->receive('6~');
check(str_contains($telnet->output, 'Lines 12-22 of 25'), 'Split Page Down advances the reader');

$ssh = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 0, 'ssh');
$ssh->receive("1 80 25\nMENU\r");
check(str_contains($ssh->output, str_repeat('─', 78)) && str_contains($ssh->output, 'Packet BBS'),
    'SSH PTY starts with UTF-8 and 80-column graphics');
$ssh->output = '';
$ssh->receive("\x1b[8;15;40t");
$ssh->receive("\x1b[B\x1b[A\r");
check(str_contains($ssh->output, str_repeat('─', 38)) && str_contains($ssh->output, 'Connected to BBS'),
    'SSH resize and arrows drive the menu');
$web = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
$web->output = '';
$web->receive("\x1b[8;18;55t");
$web->receive("MENU\r1\r");
check(str_contains($web->output, str_repeat('─', 53)) && str_contains($web->output, 'Connected to BBS')
    && str_ends_with($web->output, 'de Café> '), 'Browser resize and numeric shortcut preserve the BBS prompt');

$web->output = '';
$web->receive("4\r3\r");
check(str_ends_with($web->output, 'CHAT> '), 'Numeric choices return to node and enter Chat');
$web->output = '';
$web->receive("/B\r");
check(str_contains($web->output, '1 Packet BBS') && !str_contains($web->output, 'CHAT> '),
    'Leaving Chat restores the active node menu');
$web->output = '';
$web->receive("INFO\r");
check(str_contains($web->output, "Café ") && str_contains($web->output, '1 Packet BBS'),
    'A typed command preserves its output and reoffers the menu');
$web->output = '';
$web->receive("MENU OFF\rCHAT\r/B\rBBS\r");
check(!str_contains($web->output, 'Arrows + Enter') && str_ends_with($web->output, 'de Café> '),
    'Menu mode stays off after Chat and entering BBS');

foreach ([[true, false], [false, true]] as [$packet, $monitor]) {
    $session = new CM_FIDO_Packet_Terminal_Session($station, false, '', $packet, $monitor, '', 0, 'telnet');
    $session->receive("test\rpassword\r");
    if ($monitor) {
        $session->receive("BPQTermTCP\r");
    }
    $session->receive("BBS\rMENU\rDISPLAY UTF8\r");
    check(!str_contains($session->output, "\x1b") && !str_contains($session->output, 'Arrows + Enter')
        && !str_contains($session->output, 'DISPLAY ASCII'), $packet ? 'AX/IP remains on the packet path' : 'BPQTermTCP remains on the monitor path');
}
