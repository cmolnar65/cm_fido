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
        public static function areas(): array { return [
            ['id' => 1, 'name' => 'Public files', 'can_list' => true],
            ['id' => 2, 'name' => 'Restricted files', 'can_list' => false],
        ]; }
    }
    final class CM_FIDO_New_Mail {
        public static function scan(int $user, int $packet, bool $all): array { return [
            1 => (object) ['area_tag' => 'TEST', 'network' => 'packet', 'unread' => 3],
        ]; }
    }
    final class CM_FIDO_Door_Settings {
        public static function settings(): array { return [
            'game' => ['enabled' => true, 'title' => 'Test Door', 'mode' => 'both'],
            'hidden' => ['enabled' => false, 'title' => 'Disabled Door', 'mode' => 'both'],
        ]; }
        public static function browser_compatible(array $door): bool { return true; }
    }
    final class CM_FIDO_Caller_Settings {
        public static function account(int $user, int $packet): array { return ['Account' => 'Verified']; }
        public static function preferences(int $user, int $packet): array { return ['display' => 'auto', 'menus' => 'menu']; }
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

CM_FIDO_Terminal_Screens::reload($custom, $general);
$loginStation = $station + ['ansi_login' => ['artwork' => "\x1b[31m{BBS_NAME:30} {CALLER_NAME:10}\n\xB3",
    'positions' => CM_FIDO_Telnet_Login_Screen::positions([])]];
$cp = new CM_FIDO_Packet_Terminal_Session($loginStation, true, '', false, false, '', 0, 'telnet');
$cp->receive("\xff\xfb\x18\xff\xfa\x18\x00ANSI-BBS\xff\xf0\xff\xfb\x00\xff\xfd\x00"
    . "\xff\xfb\x1f\xff\xfa\x1f" . pack('nn', 80, 25) . "\xff\xf0");
check(str_contains($cp->output, 'Anything Goes BBS') && str_contains($cp->output, 'Guest') && str_contains($cp->output, "\xb3"),
    'CP437 ANSI login art uses BBS name, guest identity and original character bytes');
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
