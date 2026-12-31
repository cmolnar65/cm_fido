<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) { exit(2); }
chdir(dirname(__DIR__));
$_SERVER['SERVER_NAME']='localhost';
$_SERVER['HTTP_HOST']='localhost';
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['REQUEST_URI']='/cm-fido/?mailbox=in';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once 'includes/class-cm-fido-admin-navigation.php';

$packetEnabled = true;
add_filter('pre_option_cm_fido_settings',static function () use (&$packetEnabled): array { return ['enable_packet_mail'=>$packetEnabled]; });
add_filter('pre_option_cm_fido_kiss_ports',static fn(): array => [7=>['driver'=>'js8','enabled'=>1]]);

function help_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}

function help_render(string $slug): string
{
    ob_start();
    CM_FIDO_Browser_Help::render($slug);
    return ob_get_clean();
}

if (getenv('BBS_TEST_HELP_HTML')) {
    wp_set_current_user(0);
    $_GET['help_search'] = $argv[2] ?? '';
    echo help_render($argv[1] ?? '');
    exit;
}

$admin = (int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0];
foreach ([false, true] as $staff) {
    wp_set_current_user($staff ? $admin : 0);
    $topics = CM_FIDO_Help_Registry::topics($staff);
    $index = help_render('');
    foreach ($topics as $slug=>$entry) {
        $html = help_render($slug);
        $url = esc_url(CM_FIDO_BBS_URL::url("help/$slug/"));
        help_check(str_contains($index, $url) && str_contains($html, esc_html($entry['title']))
            && str_contains(CM_FIDO_Help_Registry::terminal($slug,$staff), $entry['title'])
            && !preg_match('/Packet Ports|Packet BBS Forwarding/', $html), "Current topic $slug");
        foreach (array_merge(["help/$slug/"], array_keys($entry['links'] ?? [])) as $path) {
            $route = CM_FIDO_BBS_URL::slug().'/'.explode('?', $path, 2)[0];
            $registered = false;
            foreach ($wp_rewrite->extra_rules_top as $pattern=>$destination) {
                if (str_contains($destination, 'cm_fido_') && preg_match('#'.$pattern.'#', $route)) {
                    $registered = true;
                    break;
                }
            }
            help_check($registered, "Registered WordPress route for $path");
            if (str_starts_with($path, '?')) {
                help_check(in_array($path,['?caller_files=1','?mailbox=in','?mailbox=sent','?mailbox=address-book',
                    '?mailbox=drafts','?offline_mail=1'],true), "Known home action $path");
            }
        }
        foreach ($entry['related'] as $target) {
            help_check(isset($topics[$target]) && str_contains($html, esc_url(CM_FIDO_BBS_URL::url("help/$target/"))), "$slug links to $target");
        }
    }
    help_check(str_contains(help_render('sysop'),'GUIDE REVIEW') === $staff, 'Direct sysop topic access');
    $native = help_render('native');
    foreach ([CM_FIDO_Native_Help::NODE_HELP, ...CM_FIDO_Native_Help::MAIL_HELP] as $line) {
        help_check(str_contains($native,esc_html($line)), 'Native command text '.substr($line,0,20));
    }
    $commands = $topics['commands']['commands'];
    help_check(str_contains($commands['[node] GUIDE BOOK'],'Main Menu > Messaging > Mail Tools > Address book'), 'Full nested terminal command path');
    help_check(str_contains(help_render('menus'),'Sysop opens User management')===$staff, 'Menu guide respects sysop visibility');
    help_check(str_contains(help_render('packet-bulletins'),'Messaging &gt; Packet Bulletins')
        && str_contains(CM_FIDO_Help_Registry::terminal('packet-bulletins',$staff),'Messaging > Packet Bulletins'), 'Matching bulletin paths');
    help_check(str_contains(help_render('fidonet'),'echomail/?network=choose'), 'Network chooser from manual');
    help_check(str_contains(CM_FIDO_Help_Registry::terminal('menus',$staff),'BACK goes up')
        && !str_contains(CM_FIDO_Help_Registry::terminal('menus',$staff),'parent link'), 'Terminal menu guide uses terminal controls');
    foreach (CM_FIDO_Terminal_Guide::tree()['menus'] as $menu) {
        foreach ($menu['entries'] as $item) {
            if ($item['type'] !== 'command') continue;
            $name = $item['target'];
            $key = '['.$item['context'].'] '.$name;
            if (!$staff && $item['access']==='sysop') continue;
            help_check(isset($commands[$key]), "Command index covers $key");
            if (str_starts_with($name,'GUIDE ')) {
                $manual = $topics;
                unset($manual['commands']);
                help_check((bool)CM_FIDO_Help_Registry::search($manual,$name), "Guide article covers $name");
            }
            if (str_starts_with($name,'HELP ')) help_check($name==='HELP TOPICS' || isset($topics[substr($name,5)]), "Menu destination $name");
        }
    }
    $_GET['help_search']='Signal Fleet';
    help_check(str_contains(help_render(''), 'help/game/') && str_contains(help_render('game'), 'help/game-fleet/') && str_contains(help_render('game-fleet'), 'GAME NEW SOLO')
        && str_contains(help_render('game-fleet'), esc_url(CM_FIDO_Fleet_Web::url())), 'Find Signal Fleet and open the lobby');
    help_check(str_contains(help_render('commands'), '[node] HELP GAME')
        && str_contains(CM_FIDO_Help_Registry::terminal('topics', $staff, get_current_user_id()), 'game fleet - Signal Fleet'),
        'Signal Fleet appears in the command index and terminal topics');
    $_GET['help_search']='guide outreview';
    help_check(str_contains(help_render(''),'help/sysop/')===$staff, 'Role-specific web search');
    $_GET['help_search']='@ALLCALL cooldown';
    help_check(str_contains(help_render(''),'help/js8-status/') && !str_contains(help_render(''),'help/doors/'), 'Filtered web results');
    $_GET['help_search']='"><script>alert(1)</script>nonexistent';
    $html=help_render('');
    help_check(!str_contains($html,'<script>') && str_contains($html,'No matches'), 'Escaped empty result');
    unset($_GET['help_search']);
}
$base = ['enabled'=>true, 'mode'=>'ansi', 'minutes'=>17, 'driver'=>'stdio', 'encoding'=>'UTF8',
    'program'=>'private/launcher', 'arguments'=>['PRIVATE_ARG']];
$cards = [
    'door-0000000000000001'=>['title'=>'Tic-Tac-Toe', 'program'=>'tic-tac-toe/play.php', 'browser_access'=>true] + $base,
    'usurper-reborn'=>['title'=>'Usurper Reborn', 'driver'=>'usurper'] + $base,
    'door-0000000000000002'=>['title'=>'Star Run', 'help'=>'Press Z to jump.'] + $base,
    'door-0000000000000003'=>['title'=>'Star-Run', 'mode'=>'text'] + $base,
    'door-0000000000000004'=>['title'=>'Hidden title', 'enabled'=>false] + $base,
    'door-0000000000000005'=>['title'=>'Fleet'] + $base,
];
CM_FIDO_Door_Settings::reload(['doors'=>$cards]);
wp_set_current_user(0);
$directory = help_render('game');
$first = CM_FIDO_Help_Registry::terminal('GAME', false, 0);
$second = CM_FIDO_Help_Registry::terminal('GAME 2', false, 0);
help_check(str_contains($first,'HELP GAME 2 for more') && str_contains($second,'HELP GAME DOORFLEET'), 'Directory pagination and reserved keys');
foreach (['fleet'=>'GAME NEW SOLO','tictactoe'=>'squares','usurper'=>'character','starrun'=>'Press Z to jump.',
    'starrun-2'=>'plain text only','doorfleet'=>'ANSI only'] as $key=>$expected) {
    $command = 'HELP GAME '.strtoupper($key);
    $article = help_render('game-'.$key);
    $terminal = CM_FIDO_Help_Registry::terminal('GAME '.$key, false, 0);
    help_check(str_contains($directory, 'help/game-'.$key.'/') && str_contains($directory, $command)
        && str_contains($first.$second, $command) && str_contains($terminal, $expected)
        && str_contains($article, $expected), "Directory and guide $key");
    help_check(!preg_match('/private\/launcher|PRIVATE_ARG|Hidden title/', $article.$terminal.$directory.$first.$second), "Private settings excluded for $key");
}
help_check(str_contains(help_render('game-tictactoe'), 'Web Terminal') && !str_contains(help_render('game-usurper'), 'Web Terminal'),
    'Browser compatibility follows door settings');
$cards['door-0000000000000001']['shortname'] = 'xo';
$cards['door-0000000000000002']['shortname'] = 'RUN-1';
CM_FIDO_Door_Settings::reload(['doors'=>$cards]);
$names = CM_FIDO_Door_Settings::gameNames();
help_check($names['XO'] === $names['TICTACTOE'] && $names['USURPER'] === 'usurper-reborn'
    && $names['RUN-1'] === 'door-0000000000000002' && !isset($names['HIDDENTITLE']), 'Enabled games have stable named launch targets');
help_check(str_contains(help_render('game'), 'HELP GAME RUN-1') && str_contains(help_render('game-run-1'), 'Enter GAME RUN-1')
    && str_contains(CM_FIDO_Help_Registry::terminal('game tictactoe', false), 'Enter GAME XO')
    && str_contains(CM_FIDO_Help_Registry::terminal('game run-1', false), 'Press Z'), 'Custom names and standard aliases agree with help');
CM_FIDO_Door_Settings::reload(['doors'=>[]]);
help_check(!str_contains(help_render('game'), 'Tic-Tac-Toe') && str_contains(help_render('game'), 'Signal Fleet')
    && str_contains(CM_FIDO_Help_Registry::terminal('game usurper', false), 'Game not listed')
    && str_contains(help_render('game-starrun'), 'Help topic not found'), 'Disabled or removed games leave no stale guides');
$packetEnabled=false;
wp_set_current_user(0);
help_check(str_contains(help_render('js8-status'),'JS8 is disabled') && !str_contains(help_render('js8-status'),'RIG.GET_HEALTH')
    && str_contains(CM_FIDO_Help_Registry::terminal('js8-status',false,0),'JS8 is disabled'),
    'Web and terminal explain disabled services without showing their commands');
$packetEnabled=true;
add_filter('pre_option_cm_fido_mail_policy',static fn()=>['rules'=>['default'=>['receive'=>false,'offline'=>false]]]);
wp_set_current_user($admin);
help_check(str_contains(help_render('access'),'receive blocked by station policy')
    && str_contains(CM_FIDO_Help_Registry::terminal('access',true,$admin),'receive blocked by station policy')
    && str_contains(help_render('offline-mail'),'Station policy blocks offline mail'),
    'Current mailbox permissions are shared by web and terminal help');
$sections=CM_FIDO_Help_Registry::sections();
help_check(array_keys($sections)===array_keys((new ReflectionClass(CM_FIDO_Admin_Navigation::class))->getConstant('SECTIONS')), 'All admin sections');
foreach ($sections as $key=>$section) {
    array_shift($section);
    help_check(!array_diff($section,array_keys($topics)), "Admin links for $key");
}
