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
    help_check(str_contains(help_render(''), 'help/game/') && str_contains(help_render('game'), 'GAME NEW SOLO')
        && str_contains(help_render('game'), esc_url(CM_FIDO_Fleet_Web::url())), 'Find Signal Fleet and open the lobby');
    help_check(str_contains(help_render('commands'), '[node] HELP GAME')
        && str_contains(CM_FIDO_Help_Registry::terminal('topics', $staff, get_current_user_id()), 'game - Signal Fleet'),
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
