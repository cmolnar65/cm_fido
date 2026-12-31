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
function update_user_meta(int $user, string $key, string $mode): bool
{
    $GLOBALS['preferences'][$user][$key] = $mode;
    return true;
}

final class CM_FIDO_Packet_Users
{
    public static function terminal_profile(int $user): object
    {
        return (object) ['callsign' => 'N0CALL', 'permit_email' => true, 'expert' => !empty($GLOBALS['expertProfiles'][$user])];
    }
    public static function terminal_reader_rows(int $user, int $before, bool $unread): array
    {
        return readerFixtures($before, $unread);
    }
    public static function terminal_reader_message(int $user, int $id): object
    {
        return (object) ['subject' => 'Private #' . $id, 'from_field' => 'N0PEER', 'to_field' => 'N0CALL',
            'body' => implode("\n", array_map(static fn ($line) => sprintf('Body line %02d', $line), range(1, 80))), 'bid_key' => 'PRIVATE1', 'sent_at' => '2026-12-10 19:00:00'];
    }
}
final class CM_FIDO_Packet_Terminal_Auth
{
    public static function authenticate(string $user, string $password, string $endpoint): array
    {
        return ['user_id' => 1, 'packet_id' => 0, 'callsign' => 'N0CALL', 'expert' => !empty($GLOBALS['expertProfiles'][1])];
    }
}
function user_can(int $user, string $capability): bool { return $user === 9; }

function wp_check_invalid_utf8(string $text, bool $strip): string { return $text; }

final class CM_FIDO_Web_Terminal
{
    public static function callerCanConnect(int $user): bool { return $user > 0; }
}
final class CM_FIDO_Terminal_Callers
{
    public static function enabled(): bool { return false; }
    public static function forWordPress(int $user): ?object { return null; }
    public static function active(?object $identity): bool { return false; }
    public static function verified(int $user, int $packet = 0): bool { return $user > 0; }
}

function readerFixtures(int $before, bool $unread): array
{
    return array_values(array_filter([
        (object) ['id' => 2, 'unread' => true, 'subject' => 'First subject', 'from_field' => 'N0ONE', 'sent_at' => '2026-12-10 19:00:00'],
        (object) ['id' => 1, 'unread' => !$GLOBALS['readerMarkedOne'], 'subject' => 'Second subject', 'from_field' => 'N0TWO',
            'sent_at' => '2026-12-09 19:00:00'],
    ], static fn(object $row): bool => $row->id < $before && (!$unread || $row->unread)));
}

$readerMarkedOne = false;

final class CM_FIDO_Packet_Bulletins
{
    public static function reader_id(int $user, int $packet): int { return $user ?: -$packet; }
    public static function reply_callsign(string $from): string { return ''; }
    public static function terminal_reader_rows(int $user, string $tag, int $before, bool $unread): array
    {
        return readerFixtures($before, $unread);
    }
    public static function terminal_reader_message(int $user, string $tag, int $id): object
    {
        if ($id === 1) {
            $GLOBALS['readerMarkedOne'] = true;
        }
        return (object) ['subject' => 'Bulletin #' . $id, 'from_field' => 'N0PEER', 'to_area' => $tag,
            'body' => "> quoted text with words\n\n    columns   aligned", 'bid_key' => 'BID123',
            'raw_headers' => 'R:20261210 Test', 'sent_at' => '2026-12-10 19:00:00'];
    }
    public static function user_can_compose_bulletins(int $user): bool { return false; }
}

final class CM_FIDO_Packet_Terminal_Data
{
    public static function isSysop(int $user): bool { return $user === 9; }
    public static function sysopHelp(): string { return 'Sysop commands'; }
    public static function bulletinAreaChoices(int $user, int $caller, string $after): array
    {
        return array_map(static fn(int $n): object => (object) [
            'area_tag' => sprintf('BUL%02d', $n), 'unread' => $n === 1 ? 3 : 0, 'total' => 12,
        ], $after === '' ? range(1, 21) : [21]);
    }
    public static function area(int $user, string $argument, string &$selection): string
    {
        $selection = $argument;
        return 'Bulletin area selected: ' . $selection;
    }
    public static function sysop(int $user, string $command, string $argument, string $area): ?string { return null; }
    public static function mail(int $user, string $command, string $argument, string $area): ?string
    {
        return $command === 'R' ? implode("\n", array_map(static fn($i) => "Message line $i", range(1, 25))) : null;
    }
}

final class CM_FIDO_Messages
{
    public static bool $netmailRead = false;
    public static function terminal_inbox(array $owner, int $before): array
    {
        return [(object) ['id'=>12, 'from_name'=>'N0MAIL', 'subject'=>'Private FTN message', 'ftn_date'=>'07 Jun 98 15:03:42']];
    }
    public static function terminal_message(array $owner, int $id): ?object
    {
        return (object) ['from_name'=>'N0MAIL','subject'=>'Private FTN message','origin_address'=>'1:104/125',
            'body'=>'Fixture','ftn_date'=>'07 Jun 98 15:03:42'];
    }
    public static function terminal_reader_rows(array $owner, int $before, bool $unread): array
    {
        return $owner['user_id'] === 1 && $before > 12 && (!$unread || !self::$netmailRead)
            ? [(object) ['id' => 12, 'from_field' => 'N0MAIL', 'subject' => 'Private FTN message',
                'ftn_date' => '07 Jun 98 15:03:42', 'unread' => !self::$netmailRead]] : [];
    }
    public static function terminal_reader_message(array $owner, int $id): ?object
    {
        if ($owner['user_id'] !== 1 || $id !== 12) {
            return null;
        }
        self::$netmailRead = true;
        return (object) ['from_name' => 'N0MAIL', 'to_name' => 'N0CALL', 'subject' => 'Private FTN message',
            'body' => 'NetMail body', 'received_at' => '2026-12-10 19:00:00', 'msgid' => '1:104/125 sample',
            'origin_address' => '1:104/125', 'destination_address' => '1:104/126', 'ftn_date' => '07 Jun 98 15:03:42'];
    }
    public static function canonical_aka(string $aka): ?string { return $aka ?: null; }
    public static function mailbox_owner(int $user, int $packet, bool $pending): array
    {
        return ['user_id' => $user];
    }
}

final class CM_FIDO_EchoMail
{
    public static function terminal_areas(array $owner, string $after, int $limit, bool $counts): array
    {
        return [
            (object) ['area_tag' => 'ECHO1', 'display_name' => 'ECHO1', 'subscribed' => true, 'unread' => 2, 'total' => 8],
            (object) ['area_tag' => 'ECHO2', 'display_name' => 'ECHO2', 'subscribed' => false, 'unread' => 0, 'total' => 7],
        ];
    }
    public static function terminal_messages(array $owner, object $area, int $before): array
    {
        return [(object) ['message_number'=>2, 'author_name'=>'Echo Author', 'subject'=>'First subject',
            'unread'=>true, 'ftn_date'=>'03 Jan 98  17:42:51']];
    }
    public static function terminal_reader_rows(array $owner, object $area, int $before, bool $unread): array
    {
        $rows = readerFixtures($before, $unread);
        foreach ($rows as $row) $row->ftn_date = '03 Jan 98  17:42:51';
        return $rows;
    }
    public static function terminal_message(array $owner, object $area, int $id, bool $mark): object
    {
        return (object) ['subject' => 'Echomail #' . $id, 'author_name' => 'Echo Author', 'body' => 'Echo body',
            'created_at' => '2026-12-10 19:00:00', 'ftn_date' => '03 Jan 98  17:42:51', 'msgid' => '1:104/125 abcdef', 'origin_address' => '1:104/125',
            'control_data' => '{"path":["104/125"],"seen_by":["104/126"]}'];
    }
    public static function terminal_can_post(array $owner, object $area): bool { return false; }
    public static function terminal_area(string $tag): object
    {
        return (object) ['area_tag' => $tag];
    }
}

final class CM_FIDO_Packet_Chat
{
    public static array $incoming = [];
    public static array $sent = [];
    public static function enabled(): bool { return true; }
    public static function topic(string $name): string { return $name; }
    public static function actor(int $user, int $packet): string { return 'test'; }
    public static function touch(...$args): bool { return true; }
    public static function messages(...$args): array
    {
        $messages = self::$incoming;
        self::$incoming = [];
        return $messages;
    }
    public static function send(string $actor, string $call, string $topic, string $text): ?string
    {
        self::$sent[] = [$topic, $text];
        return null;
    }
    public static function presence(): array { return []; }
    public static function leave(string $session): void {}
}

final class CM_FIDO_Packet_Terminal_Activity
{
    public static function presence(...$args): bool { return true; }
    public static function leave(string $id): void {}
}

// Exercise the original ANSI layout independently of the bundled theme.
CM_FIDO_Terminal_Screens::reload(['_global' => ['enabled' => false]], []);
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
check(str_contains($telnet->output, "\x1b[36mNode") && str_contains($telnet->output, 'Text commands'),
    'ANSI detection opens a colored Node menu at sign-in');
$telnet->output = '';
$telnet->receive("INFO\r");
check(str_contains($telnet->output, "Caf\x82\xff\xff"), 'Telnet emits CP437 art and doubles literal IAC');
$telnet->receive("DISPLAY UTF8\r");
check(get_user_meta(1, 'cm_fido_terminal_display_telnet', true) === 'UTF8', 'Profile selection is saved for this transport');
$telnet->output = '';
$telnet->receive("BBS\rMENU OFF\rR 1\r");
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

$web->receive("MENU\r");
$web->output = '';
$web->receive("2\r");
check(str_contains($web->output, 'Packet BBS > Bulletin Areas') && str_contains($web->output, 'BUL01'),
    'Packet menu opens the graphical bulletin area list');
$web->output = '';
$web->receive("\x1b[B\r");
check(str_contains($web->output, 'Bulletin area selected: BUL02') && str_contains($web->output, 'Packet BBS > BUL02'),
    'Packet arrow selection invokes the original AREA command and updates the location');
$web->receive("2\r");
$web->output = '';
$web->receive("\x1b[6~\x1b[6~\x1b[B\x1b[B\x1b[B\x1b[B\x1b[B\x1b[B\x1b[B");
check(str_contains($web->output, 'Next page of areas') && str_contains($web->output, 'Text commands'),
    'Large bulletin area lists scroll to additional pages and navigation options');
$web->receive("AREAS MORE\r");
check(str_contains($web->output, 'BUL21'), 'Bulletin area paging requests the next set of areas');
$web->receive("NODE\r2\r");
$web->output = '';
$web->receive("2\r");
check(str_contains($web->output, 'FidoNet > Echomail Areas') && preg_match('/ECHO1 \[S\] +2 +8/', $web->output) === 1 && !str_contains($web->output, 'ECHO1  ECHO1'),
    'FidoNet menu opens a graphical list with subscription status');
$web->output = '';
$web->receive("\x1b[B\r");
check(str_contains($web->output, 'FidoNet > ECHO2'), 'Echomail area selection updates the navigation location');
$webMenu = (new ReflectionProperty(CM_FIDO_Packet_Terminal_Session::class, 'menu'))->getValue($web);
$textEntry = array_search('MENU OFF', array_column($webMenu, 1), true);
check($textEntry !== false, 'Text commands is available in the menu');
$web->output = '';
$web->receive(($textEntry + 1) . "\r");
check(str_contains($web->output, 'Menu mode off'), 'Text commands turns menu mode off from a numbered menu');

$telnet->receive("\xff\xfd\x01NODE\rCHAT\r");
check(str_contains($telnet->output, 'Chat > General') && str_ends_with($telnet->output, 'CHAT> '),
    'ANSI Chat opens with topic header and a dedicated prompt');
$telnet->output = '';
$telnet->receive('unfinished');
check(str_ends_with($telnet->output, 'CHAT> unfinished'), 'ANSI Chat echoes draft on its input line');
$nextPoll = new ReflectionProperty(CM_FIDO_Packet_Terminal_Session::class, 'chatNextPoll');
$nextPoll->setAccessible(true);
$nextPoll->setValue($telnet, 0);
CM_FIDO_Packet_Chat::$incoming = [['id' => 1, 'sender' => 'peer', 'label' => 'N0PEER', 'body' => 'Hello']];
$telnet->output = '';
$telnet->tick();
check($telnet->output === "\r\x1b[2K\x1b[36mN0PEER\x1b[0m: Hello\r\nCHAT> unfinished",
    'Incoming ANSI message clears the old prompt and restores the unfinished draft');
$telnet->output = '';
$telnet->receive(" message\r");
check(end(CM_FIDO_Packet_Chat::$sent) === ['general', 'unfinished message']
    && str_ends_with($telnet->output, 'CHAT> '), 'Redrawn draft submits once and clears');
$telnet->receive("/T DX\r/U\r");
check(str_contains($telnet->output, 'Chat > DX') && str_contains($telnet->output, 'Online:'),
    'ANSI topic navigation and user list use the existing commands');

$plain = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 0, 'telnet');
$plain->receive("test\rpassword\rDISPLAY ASCII\r");
$plain->receive("FIDO\rL\rR 12\rAREA ECHO1\rL\rNODE\r");
check(str_contains($plain->output,'12  1998-06-07 15:03  N0MAIL') && str_contains($plain->output,'Origin date: 1998-06-07 15:03'),
    'Plain Telnet Netmail list and reader use the FTN date');
check(str_contains($plain->output, '* 2  1998-01-03 17:42  Echo Author  First subject'),
    'Plain Telnet lists original Echomail date and time with the unread marker');
$plain->output = '';
$plain->receive("CHAT\r");
check($plain->output === "\r\nJoined General. Enter /H for chat commands.\r\nCHAT> ",
    'Plain Telnet Chat keeps the original transcript and prompt bytes');
$plain->output = '';
$plain->receive('draft');
$nextPoll->setValue($plain, 0);
CM_FIDO_Packet_Chat::$incoming = [['id' => 2, 'sender' => 'peer', 'label' => 'N0PEER', 'body' => 'Plain']];
$plain->tick();
check($plain->output === '' && count(CM_FIDO_Packet_Chat::$incoming) === 1,
    'Plain Chat still waits for the current input line before polling');
$plain->receive("\r");
$plain->output = '';
$plain->tick();
check($plain->output === "N0PEER: Plain\r\nCHAT> ", 'Plain Chat message output stays escape-free');

$readerSession = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
$readerSession->output = '';
$readerSession->receive("BBS\rAREA TEST\rL\rU\r");
check($readerSession->browserReaderMode() === 'list', 'Bulletin list asks the browser for immediate reader keys');
check(str_contains($readerSession->output, 'Bulletins > TEST | Unread only')
    && str_contains($readerSession->output, '2026-12-09'), 'ANSI bulletin list shows unread filter and dates');
$readerSession->output = '';
$readerSession->receive("\x1b[B\r");
check($readerSession->browserReaderMode() === 'detail', 'Bulletin detail keeps the browser in immediate-key mode');
check(str_contains($readerSession->output, 'Subject: Bulletin #1') && str_contains($readerSession->output, '    columns   aligned')
    && !str_contains($readerSession->output, 'R Reply'), 'Reader preserves preformatted text and hides unauthorized reply');
$readerSession->output = '';
$readerSession->receive("H");
check(str_contains($readerSession->output, 'BID: BID123') && str_contains($readerSession->output, 'R:20261210 Test'),
    'Bulletin headers show BID and stored routing lines');
$readerSession->output = '';
$readerSession->receive("\x1b[27~");
check(preg_match('/\\x1b\\[7m *1\\s+[^\\r\\n]*Second subject/', $readerSession->output) === 1,
    'Esc restores selected row in the unread snapshot even after marking it read');
$readerSession->output = '';
$readerSession->receive("\x1b[28~");
check(!str_contains($readerSession->output, 'Second subject'), 'Refresh reapplies the unread filter to current read state');
$readerSession->receive("LP\r");
$readerSession->output = '';
$readerSession->receive("\r");
check($readerSession->browserReaderMode() === 'detail', 'Packet Personal Mail uses immediate reader keys');
check(str_contains($readerSession->output, 'Subject: Private #2') && str_contains($readerSession->output, 'R Reply'),
    'Personal list opens the authorized reader with reply available');
$readerSession->output = '';
$readerSession->receive("N");
check(str_contains($readerSession->output, 'Subject: Private #1'), 'Next follows the active Personal Mail list order');
foreach ([
    ["P", 'Subject: Private #2', 'P selects the previous message'],
    ["\x1b[C", 'Subject: Private #1', 'Right selects the next message'],
    ["\x1bOD", 'Subject: Private #2', 'Left selects the previous message in application cursor mode'],
    [" ", '20/80', 'Space advances by one page'],
    ["\x1b[6~", '39/80', 'Page Down advances by one page'],
    ["\x1b[5~", '20/80', 'Page Up returns to the previous page'],
    ["\x1b[B", '21/80', 'Down advances by one line'],
    ["\x1b[A", '20/80', 'Up goes back by one line'],
] as [$input, $expected, $description]) {
    $readerSession->output = '';
    $readerSession->receive($input);
    check(str_contains($readerSession->output, $expected), $description);
}
$readerSession->receive("BBS\rNODE\rFIDO\rAREA ECHO1\rL\r");
check(str_contains($readerSession->output, '1998-01-03 17:42'), 'Echomail list shows the FTN author clock');
$readerSession->output = '';
$readerSession->receive("\rH");
check(str_contains($readerSession->output, 'Origin date: 1998-01-03 17:42'), 'Echomail reader matches the list');
check(str_contains($readerSession->output, 'Subject: Echomail #2') && str_contains($readerSession->output, 'MSGID: 1:104/125 abcdef')
    && str_contains($readerSession->output, 'PATH: 104/125'), 'Echomail reader shows FTN transport metadata');
check($readerSession->browserReaderMode() === 'detail', 'Echomail uses immediate reader keys');
$readerSession->receive("\x1b[27~\x1b[27~");
check($readerSession->browserReaderMode() === '', 'Leaving the ANSI reader restores browser command input');
$readerSession->receive("NETMAIL\rL\r");
check($readerSession->browserReaderMode() === 'list', 'NetMail uses immediate reader keys');

$themedStation = $station + ['terminal_colors' => ['menu' => '92', 'highlight' => '95', 'information' => 94, 'navigation' => 91]];
$themed = new CM_FIDO_Packet_Terminal_Session($themedStation, false, '', false, false, '', 1, 'web');
check(str_contains($themed->output, "\x1b[94mNode") && str_contains($themed->output, "\x1b[95m\x1b[4m1 Packet BBS")
    && str_contains($themed->output, "\x1b[92m2 FidoNet mail") && str_contains($themed->output, "\x1b[91mArrows"),
    'Four configured ANSI colors are applied to their distinct menu roles');
$themed->output = '';
$themed->receive("INFO\r");
check(str_contains($themed->output, "\x1b[94mCafé") && !str_contains($themed->output, "\x1b[2J"),
    'Information uses its configured color without clearing ordinary command output');
$themed->output = '';
$themed->receive("FIDO\r");
check(str_contains($themed->output, "\x1b[2J\x1b[H\x1b[94m") && str_contains($themed->output, 'FidoNet'),
    'Node to FidoNet clears and draws the destination menu');
$themed->output = '';
$themed->receive("AREA ECHO1\r");
check(str_contains($themed->output, "\x1b[2J\x1b[H") && str_contains($themed->output, 'FidoNet > ECHO1'),
    'Selecting an area clears before its location is drawn');
$themed->receive("NODE\rCHAT\r");
$themed->output = '';
$themed->receive("/B\r");
check(str_contains($themed->output, "\x1b[2J\x1b[H") && str_contains($themed->output, 'Packet BBS'),
    'Leaving Chat redraws the node menu on a cleared screen');
check(CM_FIDO_Terminal_Colors::normalize(['menu' => "\x1b[2J", 'navigation' => 99]) === CM_FIDO_Terminal_Colors::DEFAULTS,
    'Only known palette colors can reach terminal output');

$sysop = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 9, 'web');
check((bool) preg_match('/[1-9] Sysop/', $sysop->output), 'Node menu shows Sysop to an authorized operator');
$sysop->receive("SYSOP MENU\r");
check(str_contains($sysop->output, 'Node > Sysop') && str_contains($sysop->output, 'Port 1 action status'),
    'Node Sysop submenu offers existing maintenance tools');
$sysop->receive("BBS\rSYSOP MENU\r");
check(str_contains($sysop->output, 'Packet BBS > Personal Mail > Sysop') && str_contains($sysop->output, 'Forwarding queue'),
    'Packet BBS Sysop submenu offers forwarding tools');
$sysop->receive("NODE\rFIDO\rSYSOP MENU\r");
check(str_contains($sysop->output, 'FidoNet > NetMail > Sysop') && str_contains($sysop->output, 'Read-only local netmail'),
    'FidoNet Sysop submenu offers queue and mailbox tools');
$sysop->receive("NODE\rCHAT\r/SYSOP\r");
check(str_contains($sysop->output, 'Chat sysop commands:'), 'Chat exposes its authorized Sysop command list');

$caller = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(!preg_match('/[1-9] Sysop/', $caller->output), 'Regular callers do not see the Sysop menu entry');
$caller->receive("SYSOP MENU\r");
check(str_contains($caller->output, 'Sysop access required.') && !str_contains($caller->output, 'Node > Sysop'),
    'Typing the hidden menu command cannot bypass the Sysop check');

foreach ([1, 9] as $user) {
    $logout = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', $user, 'web');
    $logoutMenu = (new ReflectionProperty(CM_FIDO_Packet_Terminal_Session::class, 'menu'))->getValue($logout);
    $item = count($logoutMenu);
    check(strpos($logout->output, $item . ' Logout') > strpos($logout->output, 'Text commands')
        && strpos($logout->output, $item . ' Logout') < strpos($logout->output, 'Arrows + Enter'),
        'Logout is the final Node menu choice for user ' . $user);
    $logout->output = '';
    $logout->receive($user === 1 ? "\x1b[A\r" : (string) $item);
    check($logout->closing && str_contains($logout->output, '73'), 'Node menu Logout closes the session for user ' . $user);
}

$wire = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 0, 'telnet');
$wire->receive("test\rpassword\rDISPLAY UTF8\r");
$wire->receive("\x1b[B\r");
check(str_contains($wire->output, 'FidoNet > NetMail') && str_contains($wire->output, 'List NetMail'),
    'Entering FidoNet names the NetMail inbox');
$wire->output = '';
$wire->receive("\r");
$wire->receive("\n");
check(substr_count($wire->output, "\x1b[2J") === 1 && str_contains($wire->output, 'Private FTN message')
    && str_contains($wire->output, '1998-06-07 15:03') && str_contains($wire->output, 'All messages') && !str_contains($wire->output, 'Subject:'),
    'Consecutive Enter keys and a split CRLF open one NetMail list');
$wire->output = '';
$wire->receive("\r");
check(str_contains($wire->output, 'NetMail body') && str_contains($wire->output, 'Origin date: 1998-06-07 15:03') && CM_FIDO_Messages::$netmailRead,
    'Opening owned NetMail shows the body and marks it read');
$wire->receive("\x1b[27~U");
check(str_contains($wire->output, 'Unread only') && str_contains($wire->output, 'No unread messages. Press U to show all.')
    && str_contains($wire->output, 'U Switch to All'), 'The NetMail filter and empty unread state are explicit');
$wire->receive("NODE\rBBS\rAREA BPQ\r");
$wire->output = '';
$wire->receive('1');
$wire->receive("\r");
$wire->receive("\n");
check(substr_count($wire->output, "\x1b[2J") === 1 && str_contains($wire->output, 'Bulletins > BPQ | All messages')
    && str_contains($wire->output, 'First subject') && !str_contains($wire->output, 'Subject:'),
    'A bulletin shortcut with a split trailing Enter opens exactly one list');
$wire->receive("AREAS\r");
check(preg_match('/BUL01 +3 +12/', $wire->output) === 1 && preg_match('/BUL02 +0 +12/', $wire->output) === 1,
    'Packet Bulletin area counts align in the wide list');
$wire->receive("\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 40, 25) . "\xff\xf0AREAS\r");
check(preg_match('/BUL01 +\[Unread\]/', $wire->output) === 1, 'Narrow area lists show an aligned unread marker');

foreach ([[true, false], [false, true]] as [$packet, $monitor]) {
    $session = new CM_FIDO_Packet_Terminal_Session($station, false, '', $packet, $monitor, '', 0, 'telnet');
    $session->receive("test\rpassword\r");
    if ($monitor) {
        $session->receive("BPQTermTCP\r");
    }
    $session->receive("CHAT\r/B\rBBS\rMENU\rDISPLAY UTF8\r");
    check(!str_contains($session->output, "\x1b") && !str_contains($session->output, 'Arrows + Enter')
        && !str_contains($session->output, 'DISPLAY ASCII')
        && str_contains($session->output, 'Joined General.'), $packet ? 'AX/IP remains on the packet path' : 'BPQTermTCP remains on the monitor path');
}

final class CM_FIDO_KISS_Port_Settings
{
    public static function liveStatus(): array { return []; }
    public static function js8StateDirectory(): string { return '/nonexistent-js8-fixture'; }
    public static function ports(): array
    {
        return [7 => ['enabled' => true, 'driver' => ($GLOBALS['fixture_js8_driver'] ?? 'js8'), 'js8_console_local_time' => !empty($GLOBALS['fixture_js8_local_time'])]];
    }
}

$monitor = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 1, 'telnet');
$monitor->receive("\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 24) . "\xff\xf0");
$monitor->receive("DISPLAY UTF8\rMON 7\r");
check($monitor->monitorPorts() === [7] && str_contains($monitor->output, "\x1b[1;12r")
    && str_contains($monitor->output, 'MON 7 (UTC)'), 'MON sets the upper scroll region and a separate monitor pane');

$snapshot = ['generation' => 'test-monitor', 'latest' => 0, 'events' => []];
$monitor->monitor($snapshot, 7);
$snapshot['latest'] = 1;
$snapshot['events'][] = ['seq' => 1, 'time' => 1, 'js8' => 'RX.ACTIVITY N0PEER'];
$monitor->output = '';
$monitor->monitor($snapshot, 7);
check(str_contains($monitor->output, "\x1b7") && str_contains($monitor->output, "\x1b8")
    && str_contains($monitor->output, 'RX.ACTIVITY N0PEER'), 'New monitor activity preserves the upper pane cursor');

foreach (['BBS', 'AREAS', 'CLR', 'NODE', 'FIDO', 'CLR', 'NODE'] as $command) {
    $monitor->output = '';
    $monitor->receive($command . "\r");
    check($monitor->monitorPorts() === [7] && str_contains($monitor->output, 'MON 7 (UTC)')
        && str_contains($monitor->output, 'RX.ACTIVITY N0PEER'), 'Monitor and history persist after ' . $command);
}

$door = (new ReflectionClass(CM_FIDO_Terminal_Door::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($monitor, 'doorsMenu'))->setValue($monitor, true);
(new ReflectionProperty($monitor, 'door'))->setValue($monitor, $door);
(new ReflectionMethod($monitor, 'suspendMonitorPane'))->invoke($monitor);
$monitor->output = '';
$snapshot['latest'] = 2;
$snapshot['events'][] = ['seq' => 2, 'time' => 2, 'js8' => 'RX.ACTIVITY DURING DOOR'];
$monitor->monitor($snapshot, 7);
check($monitor->output === '', 'The monitor does not write into the running door');
(new ReflectionProperty($door, 'finished'))->setValue($door, true);
(new ReflectionMethod($monitor, 'tickDoor'))->invoke($monitor);
check(str_contains($monitor->output, 'RX.ACTIVITY DURING DOOR') && str_ends_with($monitor->output, 'DOORS> '),
    'Returning from a door restores the pane and activity received while it ran');

$monitor->receive("NODE\r");
(new ReflectionProperty($monitor, 'binaryInput'))->setValue($monitor, true);
(new ReflectionProperty($monitor, 'binaryOutput'))->setValue($monitor, true);
$stream = fopen('php://temp', 'w+b');
$monitor->output = '';
(new ReflectionMethod($monitor, 'beginDownload'))->invoke($monitor, 'ymodem', 'test.txt', $stream, 0);
check(str_contains($monitor->output, "\x1b[r") && !str_contains($monitor->output, 'MON 7 (UTC)'),
    'A binary download suspends the monitor pane');
$monitor->output = '';
$snapshot['latest'] = 3;
$snapshot['events'][] = ['seq' => 3, 'time' => 3, 'js8' => 'RX.ACTIVITY DURING DOWNLOAD'];
$monitor->monitor($snapshot, 7);
check($monitor->output === '', 'Binary download output contains no monitor bytes');
$monitor->receive("\x18\x18");
check(str_contains($monitor->output, 'RX.ACTIVITY DURING DOWNLOAD') && str_contains($monitor->output, 'File transfer did not complete.'),
    'Canceling a transfer restores the pane and its recent activity');

$monitor->output = '';
$monitor->receive("\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 40, 8) . "\xff\xf0");
check(str_contains($monitor->output, "\x1b[1;6r") && str_contains($monitor->output, "\x1b[8;1H"),
    'Resize keeps both panes within an eight-row viewport');
$monitor->output = '';
$monitor->receive("MON OFF\r");
check($monitor->monitorPorts() === [] && str_contains($monitor->output, "\x1b[r")
    && str_contains($monitor->output, 'Monitor off.') && !str_contains($monitor->output, 'MON 7 (UTC)'),
    'MON OFF unsubscribes and restores the full terminal scroll region');

// Real Console entry and snapshot rendering, in ANSI and plain-text modes.
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__); }
require_once __DIR__ . '/../includes/class-cm-fido-js8-received.php';
// The separate group regression drives the real queue and worker; this stub
// verifies the actual terminal dispatcher passes the explicit group permission.
final class CM_FIDO_JS8_Queries
{
    public static array $last = [];
    public static function station(): string { return 'KO4YAW'; }
    public static function request(int $user, int $packet, int $port, string $destination, string $query, bool $fromConsole = false, ?string &$id = null, bool $allowGroup = false, int $blogNumber = 0, ?string &$relayNumber = null, bool $terminal = false, bool $web = false, bool $personal = false, bool $repost = false): ?string
    {
        self::$last = [$user, $port, $destination, $query, $fromConsole, $allowGroup];
        if (str_starts_with($destination, '@') && !$allowGroup) {
            return 'Group mailbox helper unavailable.';
        }
        $id = 'fixture';
        return null;
    }
}
function wp_timezone_string(): string { return 'America/Denver'; }
function wp_date(string $format, int $timestamp): string {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(wp_timezone_string()))->format($format);
}
foreach ([false, true] as $localTime) {
$GLOBALS['fixture_js8_local_time'] = $localTime;
foreach (['UTF8','ASCII'] as $display) {
    $console = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 1, 'telnet');
    $console->receive("\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 24) . "\xff\xf0");
    $console->receive("DISPLAY " . $display . "\rJS8 CONSOLE 7\r");
    check($console->monitorPorts() === [7] && str_contains($console->output, 'JS8 Console 7 (' . ($localTime ? 'local time: America/Denver' : 'UTC') . ')'), 'JS8 Console opens in ' . $display);
    $console->output = '';
    $console->monitor(['generation'=>'hb-test','latest'=>2,'events'=>[
        ['seq'=>1,'time'=>1,'js8'=>'TX requested (scheduled) KO4YAW: @HB HEARTBEAT DM79'],
        ['seq'=>2,'time'=>2,'js8'=>'HB possible TX.START (scheduled): KO4YAW: @HB HEARTBEAT DM79']
    ]], 7);
    check(str_contains($console->output, 'TX requested (scheduled)') && !str_contains($console->output, 'HB possible TX.START'),
        'DEBUG OFF preserves heartbeat request but hides raw TX observation in ' . $display);
    check(str_contains($console->output, ($localTime ? '17:00:01' : '00:00:01') . ' JS8 7'), 'Console uses selected timezone');
    $console->receive("DEBUG ON\r");
    $console->output = '';
    $console->monitor(['generation'=>'hb-test','latest'=>3,'events'=>[
        ['seq'=>3,'time'=>1,'js8'=>'HB possible TX.START (scheduled): KO4YAW: @HB HEARTBEAT DM79']
    ]], 7);
    check(str_contains($console->output, 'HB possible TX.START'),
        'DEBUG ON displays raw heartbeat TX observation in ' . $display);
    check(str_contains($console->output, ($localTime ? '17:00:01' : '00:00:01') . ' JS8 7'), 'DEBUG output uses selected timezone');
    $console->output = '';
    $console->monitor(['generation'=>'hb-test','latest'=>4,'events'=>[
        ['seq'=>4,'time'=>2,'js8'=>'JS8Modem observation (complete, unverified): WB7TSQ: KO4YAW HEARTBEAT SNR -16']
    ]], 7);
    check(str_contains($console->output, 'WB7TSQ: KO4YAW HEARTBEAT SNR -16')
        && str_contains($console->output, 'complete, unverified'), 'JS8Modem heartbeat observation appears in the existing console');
    $console->receive("DEBUG OFF\r");
    $console->output = '';
    $console->receive("HELP\r");
    check(str_contains($console->output, '@MYGROUP SNR?'), 'Standard console HELP includes group syntax');
    $console->output = '';
    $console->receive("HEARDGROUPS 40M\r");
    check(str_contains($console->output,'No matching heard groups'), 'Standard caller can run read-only group discovery command');
    $console->receive("HEARDGROUP @MYGROUP\r");
    check(str_contains($console->output,'No matching heard groups'), 'Standard caller can run group detail command');
    $console->output = '';
    $console->receive("@MYGROUP SNR?\r");
    check(CM_FIDO_JS8_Queries::$last === [1,7,'@MYGROUP','SNR?',true,true]
        && str_contains($console->output,'JS8 transmission queued for @MYGROUP'), 'Standard console dispatch allows group queries');
    $console->receive("@MYGROUP MSG HELLO THERE\r");
    check(CM_FIDO_JS8_Queries::$last === [1,7,'@MYGROUP','MSG HELLO THERE',true,true], 'Standard console group MSG dispatch');
    $console->receive("MAILBOX @MYGROUP\r");
    check(CM_FIDO_JS8_Queries::$last === [1,7,'@MYGROUP','MSG HELLO THERE',true,true]
        && str_contains($console->output,'MAILBOX requires an individual station callsign.'), 'Group mailbox helper remains individual-only');
    $console->output = '';
    $console->receive("FREQ 14078000\r");
    check(str_contains($console->output, 'Sysop access required.'), 'Non-sysop radio command denied rather than sent as RF text');
    $console->output = '';
    $console->monitor(['generation'=>'hb-test','latest'=>5,'events'=>[
        ['seq'=>5,'time'=>3,'js8_control'=>['user'=>9,'line'=>'RIG STATUS','message'=>'PRIVATE RIG RESULT']]
    ]],7);
    check(!str_contains($console->output, 'PRIVATE RIG RESULT'), 'Non-sysop cannot read control result');
    $console->receive("EXIT\r");
}
}
unset($GLOBALS['fixture_js8_local_time']);
// Exercise the existing console with observations from each supported backend.
foreach (['js8', 'js8net', 'js8modem'] as $driver) {
    $GLOBALS['fixture_js8_driver'] = $driver;
    $GLOBALS['preferences'][1]['cm_fido_js8_debug'] = 'on';
    $GLOBALS['preferences'][1]['cm_fido_js8_showhb'] = 'on';
    $console = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 1, 'telnet');
    $console->receive("\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 24) . "\xff\xf0");
    $console->receive("DISPLAY UTF8\rJS8 CONSOLE 7\r");
    $console->output = '';
    $line = $driver === 'js8modem'
        ? 'JS8Modem observation (complete, unverified): WB7TSQ: KO4YAW HEARTBEAT SNR -16'
        : 'RX.DIRECTED WB7TSQ: KO4YAW HEARTBEAT SNR -16';
    $console->monitor(['generation'=>'driver-display','latest'=>1,'events'=>[
        ['seq'=>1,'time'=>2,'js8'=>$line]
    ]], 7);
    check(str_contains($console->output, 'WB7TSQ: KO4YAW HEARTBEAT SNR -16'),
        "$driver heartbeat response displays in the existing JS8 Console");
    if ($driver === 'js8modem') {
        check(str_contains($console->output, 'complete, unverified'), 'JS8Modem console retains unverified label');
    }
    $console->receive("DEBUG OFF\r");
    $console->output = '';
    $line = $driver === 'js8modem'
        ? 'JS8Modem observation (complete, unverified): N0XYZ: KO4YAW HEARTBEAT SNR -12'
        : 'RX.DIRECTED N0XYZ: KO4YAW HEARTBEAT SNR -12';
    $console->monitor(['generation'=>'driver-display','latest'=>2,'events'=>[
        ['seq'=>2,'time'=>3,'js8'=>$line]
    ]], 7);
    check(str_contains($console->output, 'N0XYZ: KO4YAW HEARTBEAT SNR -12'),
        "$driver heartbeat displays with DEBUG OFF");
    if ($driver !== 'js8modem') {
        $console->receive("SHOWHB OFF\r");
        $console->output = '';
        $console->monitor(['generation'=>'driver-display','latest'=>3,'events'=>[
            ['seq'=>3,'time'=>4,'js8'=>'RX.DIRECTED K9AAA: KO4YAW HEARTBEAT SNR -11']
        ]], 7);
        check(!str_contains($console->output, 'K9AAA: KO4YAW'), "$driver SHOWHB OFF still hides routine heartbeat replies");
    }
    $console->receive("EXIT\r");
}
unset($GLOBALS['fixture_js8_driver']);
 
// Custom screen regression, using the same live command dispatch fixtures.
function get_userdata(int $id): object
{
    return (object) ['first_name' => $id === 1 ? "Chris" : '', 'user_login' => 'operator' . $id];
}
$custom = [];
foreach (CM_FIDO_Terminal_Screens::registry() as $id => $title) {
    $custom[$id] = ['custom' => true, 'enabled' => true, 'native' => false,
        'artwork' => base64_encode('ART-' . strtoupper($id) . ' {BBS_NAME:24} {CALLER_NAME:12}')];
}
$general = ['bbs_name' => 'Anything Goes BBS', 'sysop_name' => 'Chris Molnar'];
CM_FIDO_Terminal_Screens::reload($custom, $general);
$customCaller = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(str_contains($customCaller->output, 'ART-NODE Anything Goes BBS') && str_contains($customCaller->output, 'Chris'),
    'ANSI Node artwork uses configured BBS name and authenticated first name');
$customCaller->output = '';
$customCaller->receive("BBS\r");
check(str_contains($customCaller->output, 'ART-PERSONAL'), 'Personal Mail selects its own artwork');
$customCaller->output = '';
$customCaller->receive("AREAS\r");
check(str_contains($customCaller->output, 'ART-BULLETIN_AREAS') && str_contains($customCaller->output, 'Unread 3 / Total 12'),
    'Bulletin area artwork retains dynamic counts');
$customCaller->receive("AREA BUL01\r");
check(str_contains($customCaller->output, 'ART-BULLETINS'), 'Bulletin context uses its own artwork');
$customCaller->output = '';
$customCaller->receive("NODE\rFIDO\r");
check(str_contains($customCaller->output, 'ART-NETMAIL'), 'NetMail selects its own artwork');
$customCaller->output = '';
$customCaller->receive("AREAS\r");
check(str_contains($customCaller->output, 'ART-ECHO_AREAS') && str_contains($customCaller->output, 'Unread 2 / Total 8'),
    'Echomail area artwork retains dynamic counts');
$customCaller->receive("AREA ECHO1\r");
check(str_contains($customCaller->output, 'ART-ECHOMAIL'), 'EchoMail selects its own artwork');
$customCaller->output = '';
$customCaller->receive("NODE\rCHAT\r");
check(str_contains($customCaller->output, 'ART-CHAT') && str_contains($customCaller->output, 'CHAT> '),
    'Chat displays optional artwork without replacing the chat prompt');
$customCaller->receive("/B\r");
$customCaller->output = '';
$customCaller->receive("DISPLAY ASCII\r");
$customCaller->output = '';
$customCaller->receive("MENU\r");
check(!str_contains($customCaller->output, 'ART-') && !str_contains($customCaller->output, "\x1b[2J"), 'ASCII selection bypasses artwork');
$customCaller->receive("DISPLAY UTF8\rMENU\r");
$customCaller->output = '';
$customCaller->receive("\x1b[8;15;40t");
check(!str_contains($customCaller->output, 'ART-') && str_contains($customCaller->output, 'Packet BBS'), 'Resize drops artwork and retains built-in ANSI menu');
$customCaller->receive("\x1b[8;25;80t");
$customCaller->output = '';
$customCaller->receive("MENU OFF\r");
check(!str_contains($customCaller->output, 'ART-'), 'MENU OFF bypasses artwork');
$rf = new CM_FIDO_Packet_Terminal_Session($station, false, '', true, false, '', 0, 'telnet');
$rf->receive("test\rpassword\r");
$rf->output = '';
$rf->receive("?\rBBS\r?\r");
check(!str_contains($rf->output, 'ART-') && !str_contains($rf->output, "\x1b[") && str_contains($rf->output, 'Anything Goes BBS'),
    'RF retains text commands and uses configured BBS name');
$customSysop = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 9, 'web');
$customSysop->receive("SYSOP MENU\r");
check(str_contains($customSysop->output, 'ART-NODE_SYSOP') && str_contains($customSysop->output, 'N0CALL'), 'Sysop artwork uses callsign fallback');
$customSysop->output = '';
$customSysop->receive("BBS\rSYSOP MENU\r");
check(str_contains($customSysop->output, 'ART-PACKET_SYSOP'), 'Packet Sysop independent artwork');
$customSysop->output = '';
$customSysop->receive("NODE\rFIDO\rSYSOP MENU\r");
check(str_contains($customSysop->output, 'ART-FIDO_SYSOP'), 'Fido Sysop independent artwork');
$customCaller = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
$customCaller->output = '';
$customCaller->receive("SYSOP MENU\r");
check(!str_contains($customCaller->output, 'ART-NODE_SYSOP') && str_contains($customCaller->output, 'Sysop access required'),
    'Custom screen cannot bypass sysop authorization');
CM_FIDO_Terminal_Screens::reload(['_global' => ['enabled' => false]] + $custom, $general);
$disabled = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(!str_contains($disabled->output, 'ART-'), 'Global ANSI opt-out falls back to default menu');
check(CM_FIDO_Terminal_Screens::substitute('{CALLER_NAME:5}', ['CALLER_NAME' => "Jo\x1b\n"]) === 'Jo   ',
    'Placeholder values cannot inject control characters and respect field width');
CM_FIDO_Terminal_Screens::reload([], []);
