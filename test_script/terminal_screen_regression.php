<?php
declare(strict_types=1);

// Reuse the terminal transport and mail fixtures, then add the remaining
// optional feature providers after the legacy regression cases have executed.
require __DIR__ . '/terminal_display_regression.php';

if (!class_exists('CM_FIDO_QWK_State')) {
    final class CM_FIDO_QWK_State {
        public static function caller(int $user, int $packet): ?array { return $user ? ['key' => 'wp:' . $user] : null; }
    }
    final class CM_FIDO_Files {
        public static function terminal_enabled(): bool { return true; }
        public static function begin_visit(array $caller): ?array { return ['since' => '1970-01-01 00:00:00', 'through' => '2026-12-22 00:00:00']; }
        public static function areas(): array { return [
            ['id' => 1, 'name' => 'Public files', 'can_list' => true, 'can_upload' => false],
            ['id' => 2, 'name' => 'Restricted files', 'can_list' => false, 'can_upload' => false],
        ]; }
    }
    final class CM_FIDO_New_Mail {
        public static function scan(int $user, int $packet, bool $all): array { return [
            1 => (object) ['area_tag' => 'TEST', 'network' => 'packet', 'unread' => 3],
        ]; }
    }
    final class CM_FIDO_Door_Settings {
        public static function settings(): array { return [
            'game' => ['enabled' => true, 'title' => 'Test Door', 'shortname' => 'TESTDOOR', 'mode' => 'both'],
            'hidden' => ['enabled' => false, 'title' => 'Disabled Door', 'mode' => 'both'],
        ]; }
        public static function browser_compatible(array $door): bool { return true; }
    }
    final class CM_FIDO_Caller_Settings {
        public static function account(int $user, int $packet): array { return ['Account' => 'Verified']; }
        public static function save(int $user, int $packet, array $changes): bool { $GLOBALS['callerPrefs'][$user] = $changes + ($GLOBALS['callerPrefs'][$user] ?? []); return true; }
        public static function preferences(int $user, int $packet): array { return ($GLOBALS['callerPrefs'][$user] ?? []) + ['display' => 'auto', 'menus' => 'menu']; }
    }
}
CM_FIDO_Terminal_Screens::reload($custom, $general);
$session = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
foreach ([
    'FILES' => ['ART-FILES','File areas'],
    'AREAS' => ['ART-FILE_AREAS','Public files'],
    'BACK' => ['Packet BBS'],
    'DOORS' => ['ART-DOORS','Test Door','DOORS> '],
    'NODE' => ['Packet BBS'],
    'NEWMAIL' => ['ART-NEWMAIL','TEST [Packet] (3 unread)'],
    'SETTINGS' => ['ART-SETTINGS','Automatic display'],
    'BBS' => ['ART-PERSONAL'],
    'QWK' => ['ART-OFFLINE','Download QWK'],
] as $command => $expected) {
    $session->output = '';
    $session->receive($command . "\r");
    foreach ($expected as $needle) {
        check(str_contains($session->output, $needle), $command . ' displays ' . $needle);
    }
    check(!str_contains($session->output, 'Restricted files') && !str_contains($session->output, 'Disabled Door'),
        $command . ' never displays inaccessible entries');
}
$custom['personal']['enabled'] = false;
CM_FIDO_Terminal_Screens::reload($custom, $general);
$disabled = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
$disabled->output = '';
$disabled->receive("BBS\r");
check(!str_contains($disabled->output,'ART-PERSONAL') && !str_contains($disabled->output,'ART-PACKET'), 'Disabled child screen uses native built-in ANSI, not inherited artwork');
CM_FIDO_Terminal_Screens::reload(['node' => ['custom'=>true,'artwork'=>base64_encode('LEGACY'),'text'=>'Legacy native banner']], $general);
check(CM_FIDO_Terminal_Screens::settings('node')['native'], 'Legacy saved Node configurations retain native override');
check(!CM_FIDO_Terminal_Screens::settings('files')['native'], 'Unconfigured screen defaults to no native override');
function sanitize_text_field(string $s): string { return strip_tags($s); }
function sanitize_textarea_field(string $s): string { return strip_tags($s); }
function __(string $s, string $domain = ''): string { return $s; }
function esc_html(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function esc_attr(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function wp_die(string $s, string $title = '', array $args = []): void { throw new RuntimeException($s); }

$export = ['screen'=>'personal','settings'=>CM_FIDO_Terminal_Screens::settings('personal')];
$export['settings']['artwork'] = base64_encode("\x1b[31m{BBS_NAME:24}");
$export['settings']['entries'] = ['L'=>['label'=>'Read your mail'], 'NODE'=>['hide'=>1], 'ARBITRARY'=>['label'=>'Not a command']];
$import = CM_FIDO_Terminal_Screens::import('personal', json_encode($export));
check(isset($import['artwork'], $import['entries']['L']) && !isset($import['entries']['ARBITRARY'], $import['entries']['NODE']),
    'Import validates artwork and restricts menu changes to known commands; return remains available');
$preview = CM_FIDO_Terminal_Screens::preview('personal', $import + CM_FIDO_Terminal_Screens::settings('personal'), ['BBS_NAME'=>'Configured BBS']);
check(str_contains($preview,'Configured BBS') && !str_contains($preview, "\x1b") && str_contains($preview,'Read your mail'),
    'Preview escapes terminal controls and overlays configured entries');
$export['settings']['artwork'] = base64_encode("\x1b]52;bad");
try {
    CM_FIDO_Terminal_Screens::import('personal', json_encode($export));
    check(false, 'Unsafe imported artwork rejected');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'Invalid imported artwork'), 'Unsafe imported artwork rejected');
}
CM_FIDO_Terminal_Screens::reload([], []);

// The shared display fixture finishes with a saved ASCII Telnet preference.
// This case tests automatic CP437 detection for a caller with no saved choice.
unset($GLOBALS['preferences'][1]['cm_fido_terminal_display_telnet']);
CM_FIDO_Terminal_Screens::reload($custom, $general);
$loginStation = $station + ['ansi_login' => ['artwork' => "\x1b[31m{BBS_NAME:30} {CALLER_NAME:10}\n\xB3",
    'positions' => CM_FIDO_Telnet_Login_Screen::positions([])]];
$cp = new CM_FIDO_Packet_Terminal_Session($loginStation, true, '', false, false, '', 0, 'telnet');
$cp->receive("\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0\xff\xfb\x00\xff\xfd\x00"
    . "\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 25) . "\xff\xf0");
check(str_contains($cp->output, 'Anything Goes BBS') && str_contains($cp->output, 'Guest') && str_contains($cp->output, "\xb3"),
    'CP437 ANSI login art uses BBS name, guest identity and original character bytes');
$cp->output = '';
$cp->receive("test\rpassword\r");
check(str_contains($cp->output,'ART-NODE') && str_contains($cp->output,'Chris'),'CP437 authenticated login draws personalized menu');
$plain = new CM_FIDO_Packet_Terminal_Session($loginStation, true, '', false, false, '', 0, 'telnet');
$plain->receive("\xff\xfb\x18\xff\xfa\x18\x00DUMB\xff\xf0");
check(str_contains($plain->output,'Login: ') && !str_contains($plain->output,'Anything Goes BBS') && !str_contains($plain->output,"\x1b["),
    'Native Telnet login remains unchanged even when artwork is enabled');
$plain->receive("test\rpassword\r");
check(str_contains($plain->output,'Welcome, Chris!') && !str_contains($plain->output,'ART-NODE'), 'Native text login personalizes greeting without ANSI menu bytes');
CM_FIDO_Terminal_Screens::reload([], []);

$alias = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
$alias->receive("DISPLAY UTF8\r");
$alias->output = '';
$alias->receive("DISPLAY TEXT\r");
check(get_user_meta(1, 'cm_fido_terminal_display_web', true) === 'ASCII' && str_contains($alias->output, 'Active: ASCII'),
    'DISPLAY TEXT is an exact persisted alias for DISPLAY ASCII');

$cp->receive("DISPLAY TEXT\r");
$cp->output = '';
$cp->receive("DISPLAY ANSI\r");
check(get_user_meta(1, 'cm_fido_terminal_display_telnet', true) === 'CP437' && str_contains($cp->output, 'Active: CP437'),
    'DISPLAY ANSI selects and persists CP437 on compatible Telnet');
$cp->output = '';
$cp->receive("DISPLAY CP437\r");
check(get_user_meta(1, 'cm_fido_terminal_display_telnet', true) === 'CP437' && str_contains($cp->output, 'Active: CP437'),
    'DISPLAY CP437 remains accepted');
$plain->output = '';
$plain->receive("DISPLAY ANSI\r");
check(str_contains($plain->output, 'Active: ASCII') && !str_contains($plain->output, "\x1b["),
    'DISPLAY ANSI preserves ASCII fallback for incompatible Telnet clients');
$alias->output = '';
$alias->receive("DISPLAY ANSI\r");
check(get_user_meta(1, 'cm_fido_terminal_display_web', true) === 'CP437' && str_contains($alias->output, 'Active: UTF8'),
    'DISPLAY ANSI retains the browser terminal Unicode mapping');

// Bundled screens are resolved at render time; the saved settings remain empty.
$GLOBALS['preferences'] = [];
CM_FIDO_Terminal_Screens::reload([], $general);
foreach (CM_FIDO_Terminal_Screens::registry() as $id => $title) {
    $saved = CM_FIDO_Terminal_Screens::settings($id);
    $resolved = CM_FIDO_Terminal_Screens::graphical($id, $saved);
    $art = base64_decode($resolved['artwork'], true);
    check($saved['artwork'] === '' && $resolved['bundled'] && CM_FIDO_Telnet_Login_Screen::artwork($art) !== null,
        'Bundled 80x25 artwork validates for ' . $title);
}
$stock = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(str_contains($stock->output, '╔') && str_contains($stock->output, 'Anything Goes BBS')
    && str_contains($stock->output, 'Welcome, Chris') && str_contains($stock->output, 'Packet BBS'),
    'Default browser artwork uses configured station and caller name');
foreach ([['BBS','Personal Mail'],['AREAS','Bulletin'],['NODE','Node'],['FIDO','NetMail'],
    ['AREAS','Echomail'],['NODE','Node'],['FILES','Files'],['AREAS','File areas'],
    ['BACK','Node'],['DOORS','Doors'],['NODE','Node'],['NEWMAIL','New Mail'],
    ['SETTINGS','Caller Settings'],['BBS','Personal Mail'],['QWK','Offline']] as [$command,$label]) {
    $stock->output = '';
    $stock->receive($command . "\r");
    check(str_contains($stock->output, '╔') && str_contains($stock->output, 'Welcome, Chris')
        && stripos($stock->output, $label) !== false, 'Bundled navigation: ' . $command . ' / ' . $label);
}
$stock->receive("NODE\r");
$stock->output = '';
$stock->receive("\x1b[8;15;40t");
check(!str_contains($stock->output, '╔') && str_contains($stock->output, 'Packet BBS'), 'Small ANSI window retains original layout');
$stock->receive("\x1b[8;25;80t");
$stock->output = '';
$stock->receive("DISPLAY TEXT\rMENU\r");
check(!str_contains($stock->output, '╔'), 'Native display does not render bundled art');
$login = CM_FIDO_Telnet_Login_Screen::configured(['enabled'=>1, 'artwork'=>'']);
check($login !== null && $login['positions']['login']['row'] === 21 && str_contains($login['artwork'], '{BBS_NAME:75}'),
    'Enabled blank login uses bundled design and default prompt positions');
check(CM_FIDO_Telnet_Login_Screen::configured(['enabled'=>0,'artwork'=>'']) === null, 'Explicitly disabled login remains plain');
CM_FIDO_Terminal_Screens::reload(['node'=>['enabled'=>false]], $general);
$off = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 9, 'web');
check(!str_contains($off->output, '╔') && str_contains($off->output, 'Packet BBS'), 'Per-screen disable retains original menu');
CM_FIDO_Terminal_Screens::reload([], $general);
$loginStation = $station + ['ansi_login'=>$login];
$stockTelnet = new CM_FIDO_Packet_Terminal_Session($loginStation, true, '', false, false, '', 0, 'telnet');
$stockTelnet->receive("\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0\xff\xfb\x00\xff\xfd\x00"
    . "\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 25) . "\xff\xf0");
check(str_contains($stockTelnet->output, "\xc9") && str_contains($stockTelnet->output, 'Anything Goes BBS')
    && str_contains($stockTelnet->output, 'Welcome, Guest') && str_contains($stockTelnet->output, 'Login: '),
    'Bundled CP437 login uses station name, guest greeting and original login prompt');
$stockTelnet->output = '';
$stockTelnet->receive("test\rpassword\r");
check(str_contains($stockTelnet->output, "\xc9") && str_contains($stockTelnet->output, 'Welcome, Chris'),
    'Bundled CP437 authenticated menu uses first name');
$stockTelnet->output = '';
$stockTelnet->receive("CHAT\r");
check(str_contains($stockTelnet->output, "\xc9") && str_contains($stockTelnet->output, 'Welcome, Chris')
    && str_contains($stockTelnet->output, 'CHAT> '), 'Bundled Chat preserves its interactive input');
$stockRf = new CM_FIDO_Packet_Terminal_Session($station, false, '', true, false, '', 0, 'telnet');
$stockRf->receive("test\rpassword\r");
$stockRf->output = '';
$stockRf->receive("?\rBBS\r?\r");
check(!str_contains($stockRf->output, "\x1b[") && str_contains($stockRf->output, 'Anything Goes BBS'),
    'Bundled artwork never reaches RF users');
$stockSysop = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 9, 'web');
foreach (["SYSOP MENU\r"=>"Node > Sysop","BBS\rSYSOP MENU\r"=>"Packet BBS > Personal Mail > Sysop",
    "NODE\rFIDO\rSYSOP MENU\r"=>"FidoNet > NetMail > Sysop"] as $command=>$title) {
    $stockSysop->output = '';
    $stockSysop->receive($command);
    check(str_contains($stockSysop->output, '╔') && str_contains($stockSysop->output, $title)
        && str_contains($stockSysop->output, 'Welcome, N0CALL'), 'Bundled sysop screen: ' . $title);
}

// Live screenshot regressions: native transport encoding, complete numeric
// shortcuts, menu redraw in place, and expert-mode automatic display policy.
$GLOBALS['preferences'] = $GLOBALS['callerPrefs'] = $GLOBALS['expertProfiles'] = [];
CM_FIDO_Terminal_Screens::reload([], $general);
function negotiatedTerminal(array $station, string $type): CM_FIDO_Packet_Terminal_Session
{
    $session = new CM_FIDO_Packet_Terminal_Session($station, true, '', false, false, '', 0, 'telnet');
    $session->receive("\xff\xfb\x18\xff\xfa\x18\x00" . $type . "\xff\xf0\xff\xfb\x00\xff\xfd\x00"
        . "\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 25) . "\xff\xf0");
    $session->receive("test\rpassword\r");
    return $session;
}
foreach (['ANSI-BBS'=>"\xc9", 'XTERM-256COLOR'=>'╔', 'VT220'=>'╔'] as $type=>$border) {
    $terminal = negotiatedTerminal($loginStation, $type);
    foreach (['ANSI', 'UTF8', 'TEXT', 'ANSI', 'TEXT', 'UTF8'] as $mode) {
        $terminal->output = '';
        $terminal->receive("DISPLAY $mode\r");
        $out = $terminal->output;
        if ($mode === 'TEXT') {
            check(!str_contains($out, '╔') && !str_contains($out, "\xc9") && str_contains($out, 'Packet BBS'),
                "$type TEXT shows native command menu");
        } else {
            $expected = $mode === 'UTF8' ? '╔' : $border;
            check(str_contains($out, $expected) && str_contains($out, 'Welcome, Chris') && str_contains($out, 'Packet BBS'),
                "$type $mode redraws full personalized menu using compatible encoding");
            if ($expected === '╔') {
                check(preg_match('//u', $out) === 1, "$type $mode output is valid UTF-8");
            }
        }
    }
}
$stockSsh = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 0, 'ssh');
$stockSsh->receive("1 80 25\nDISPLAY ANSI\r");
check(str_contains($stockSsh->output,'╔') && preg_match('//u', $stockSsh->output) === 1
    && str_contains($stockSsh->output,'Active: UTF8'), 'SSH ANSI preference renders in UTF-8');
$stockWeb = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 9, 'web');
$stockWeb->receive("BBS\rAREA BUL01\r");
check(str_contains($stockWeb->output, '10 Sysop') && str_contains($stockWeb->output, '11 Text commands'),
    'Artwork shows numbers 10 and 11');
$stockWeb->output = '';
$stockWeb->receive("10\r");
check(str_contains($stockWeb->output,'Sysop') && str_contains($stockWeb->output, 'Forwarding queue'),
    'Number 10 plus Enter selects the authorized Sysop screen');
$stockWeb->receive("MENU\r");
$stockWeb->output = '';
$stockWeb->receive("11\r");
check(str_contains($stockWeb->output,'Menu mode off'), 'Number 11 plus Enter selects Text commands');
$stockWeb->output = '';
$stockWeb->receive("DISPLAY ANSI\r");
check(!str_contains($stockWeb->output, '╔'), 'Mode change respects explicit MENU OFF');
$stockWeb->receive("MENU\rDISPLAY TEXT\r");
check(str_contains($stockWeb->output, 'AREAS - List enabled bulletin areas') && str_contains($stockWeb->output,'Active: ASCII'), 'Packet BBS TEXT shows native help');
$stockWeb->output = '';
$stockWeb->receive("DISPLAY UTF8\r");
check(str_contains($stockWeb->output, '╔') && str_contains($stockWeb->output,'Packet BBS > BUL01'), 'TEXT to UTF8 restores same bulletin context');
$stockWeb->receive("AREAS\r");
$stockWeb->output = '';
$stockWeb->receive("DISPLAY ANSI\r");
check(str_contains($stockWeb->output, '╔') && str_contains($stockWeb->output,'Bulletin Areas') && str_contains($stockWeb->output,'BUL01'),
    'Switching graphical encodings preserves an open dynamic area menu');

$GLOBALS['expertProfiles'][1] = true;
$expert = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(!str_contains($expert->output, '╔') && !str_contains($expert->output, '1 Packet BBS'), 'Expert user starts at command prompt');
foreach (['BBS', 'DISPLAY TEXT', 'DISPLAY ANSI', 'DISPLAY UTF8', '?', 'NODE', 'FIDO', 'NODE'] as $command) {
    $expert->output = '';
    $expert->receive($command . "\r");
    check(!str_contains($expert->output, '╔') && !str_contains($expert->output,'1 Packet BBS'),
        'Expert suppresses automatic artwork after ' . $command);
    if ($command === '?') {
        check(str_contains($expert->output, 'AREAS - List enabled bulletin areas'), 'Expert can request full native help');
    }
}
$expert->output = '';
$expert->receive("MENU\r");
check(str_contains($expert->output, '╔') && str_contains($expert->output, '1 Packet BBS'), 'Expert can explicitly open artwork');
$expert->output = '';
$expert->receive("1\r");
check(!str_contains($expert->output, '╔') && str_contains($expert->output, 'Connected to BBS'), 'Expert can select a menu entry without auto-opening the next menu');
$expert->output = '';
$expert->receive("L\r");
check($expert->browserReaderMode() === 'list', 'Expert retains the explicitly requested ANSI message reader');
$expert->output = '';
$expert->receive("\x1b[27~");
check(!str_contains($expert->output,'╔') && $expert->browserReaderMode() === '', 'Expert returns from reader to command prompt');
$expert->receive("X\r");
check(str_contains($expert->output, 'Expert mode off.'), 'X returns expert session to normal mode');
$expert->output = '';
$expert->receive("NODE\r");
check(str_contains($expert->output,'╔'), 'Normal mode again shows automatic artwork');
$GLOBALS['expertProfiles'][1] = false;
$GLOBALS['callerPrefs'][1] = ['help'=>'expert'];
$preferred = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
check(!str_contains($preferred->output,'╔'), 'Saved Caller Settings expert preference suppresses automatic artwork');
$preferred->receive("SETTINGS HELP normal\rNODE\r");
$preferred->output = '';
$preferred->receive("BBS\r");
check(str_contains($preferred->output,'╔'), 'Saving normal help re-enables automatic menus');
$GLOBALS['callerPrefs'] = $GLOBALS['preferences'] = [];
$GLOBALS['expertProfiles'][1] = true;
$expertTelnet = negotiatedTerminal($loginStation, 'ANSI-BBS');
check(!str_contains($expertTelnet->output,'1 Packet BBS'), 'Telnet login honors legacy Expert account flag');
$expertTelnet->output = '';
$expertTelnet->receive("BBS\rDISPLAY TEXT\r");
check(!str_contains($expertTelnet->output, 'AREAS - List enabled bulletin areas') && str_contains($expertTelnet->output,'Active: ASCII'),
    'Expert text mode retains prompt without automatic help');
$expertTelnet->output = '';
$expertTelnet->receive("MENU\r");
check(str_contains($expertTelnet->output,'AREAS - List enabled bulletin areas'), 'Explicit MENU works in Expert text mode');
$expertTelnet->output = '';
$expertTelnet->receive("DISPLAY ANSI\rMENU\r");
check(str_contains($expertTelnet->output,"\xc9") && str_contains($expertTelnet->output,'Welcome, Chris'),
    'Expert can request CP437 art after switching modes');
$expertSsh = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 0, 'ssh');
$expertSsh->receive("1 80 25\n");
check(!str_contains($expertSsh->output,'╔'), 'SSH honors Expert on sign-in');
$expertSsh->receive("MENU\r");
check(str_contains($expertSsh->output,'╔'), 'SSH Expert can request Unicode menu');
$GLOBALS['expertProfiles'] = $GLOBALS['callerPrefs'] = $GLOBALS['preferences'] = [];
$screenModes = new CM_FIDO_Packet_Terminal_Session($station, false, '', false, false, '', 1, 'web');
foreach (['FIDO'=>'FidoNet > NetMail','FILES'=>'Files','DOORS'=>'Doors'] as $command=>$title) {
    $screenModes->receive($command . "\r");
    $screenModes->output = '';
    $screenModes->receive("DISPLAY TEXT\r");
    check(str_contains($screenModes->output,'Active: ASCII') && !str_contains($screenModes->output,'╔'), $command . ' switches to text');
    $screenModes->output = '';
    $screenModes->receive("DISPLAY ANSI\r");
    check(str_contains($screenModes->output,'╔') && str_contains($screenModes->output,$title), $command . ' redraws in ANSI after text');
    $screenModes->receive("NODE\rNODE\r");
}
