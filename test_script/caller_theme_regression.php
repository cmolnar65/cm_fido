<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !getenv('CM_FIDO_TEST_WP_ROOT')) exit(2);
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/cm-fido/';
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/user.php';
require_once __DIR__.'/../worker/class-cm-fido-packet-terminal-data.php';
require_once __DIR__.'/../worker/class-cm-fido-packet-terminal-auth.php';
require_once __DIR__.'/../worker/class-cm-fido-packet-terminal-session.php';
if (($argv[1] ?? '') === 'web') {
    wp_set_current_user((int) ($argv[2] ?? 0));
    CM_FIDO_Caller_Settings::web();
}
add_filter('pre_option_cm_fido_terminal_guide', static fn()=>['enabled'=>true,'theme'=>'amber','staff'=>[]]);
$station=['node'=>'TEST','callsign'=>'TEST','welcome'=>'','alias'=>'TEST','nodecall'=>'TEST','bbs'=>'TEST',
    'terminal_colors'=>['menu'=>35]];
$id1=0; $id2=0;
$check=static function(bool $pass,string $label): void {
    if (!$pass) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
};
$pref=static fn(int $id)=>CM_FIDO_Caller_Settings::preferences($id,0);
$session=static function(int $id, string $transport='web') use ($station) {
    $s=new CM_FIDO_Packet_Terminal_Session($station,$transport==='telnet','',false,false,'',0,$transport);
    (new ReflectionProperty($s,'userId'))->setValue($s,$id);
    (new ReflectionProperty($s,'awaitingIdentity'))->setValue($s,false);
    if ($transport==='telnet') {
        (new ReflectionProperty($s,'loginStage'))->setValue($s,'');
        (new ReflectionProperty($s,'display'))->setValue($s,'CP437');
        (new ReflectionProperty($s,'binaryInput'))->setValue($s,true);
        (new ReflectionProperty($s,'binaryOutput'))->setValue($s,true);
    }
    (new ReflectionMethod($s,'greet'))->invoke($s);
    return $s;
};
$menuColor=static fn($s)=>(new ReflectionProperty($s,'terminalColors'))->getValue($s)['menu'];
try {
    $id1=wp_create_user('theme_fixture_'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)),'fixture1@example.invalid');
    $id2=wp_create_user('theme_fixture_'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)),'fixture2@example.invalid');
    $check(is_int($id1) && is_int($id2), 'Disposable callers created');
    $check(($pref($id1)['theme'] ?? 'default')==='default' && $menuColor($session($id1))===93,
        'New caller inherits station amber');
    $one=$session($id1);
    $one->output='';
    $one->receive("SETTINGS THEME GREEN\r");
    $check(($pref($id1)['theme'] ?? '')==='green' && $menuColor($one)===92,
        'Terminal saves and immediately applies green');
    $check($menuColor($session($id1))===92 && $menuColor($session($id2))===93,
        'Preference survives reconnect and remains caller-specific');
    foreach (['web','ssh','telnet'] as $transport) {
        $check($menuColor($session($id1,$transport))===92,
            strtoupper($transport).' reconnect applies saved green');
    }
    $process=proc_open(['php',__FILE__,'web',(string)$id1], [1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $web=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit=proc_close($process);
    $check($exit===0 && str_contains($web,'<select name="theme">')
        && preg_match('/<option value="green"[^>]*selected/', $web)===1,
        'Web Caller Settings shows the saved terminal theme');
    $two=$session($id2);
    $two->receive("SETTINGS THEME CLASSIC\r");
    $check($menuColor($two)===35 && ($pref($id2)['theme'] ?? '')==='classic',
        'Classic restores configured base color');
    $two->receive("SETTINGS THEME DEFAULT\r");
    $check($menuColor($two)===93 && ($pref($id2)['theme'] ?? '')==='default',
        'Station Default restores amber');
    $check(!CM_FIDO_Caller_Settings::save($id1,0,['theme'=>'invalid'])
        && ($pref($id1)['theme'] ?? '')==='green', 'Invalid theme rejected without changing saved preference');
    $check(($pref($id1)['theme'] ?? '')==='green' && ($pref($id2)['theme'] ?? '')==='default',
        'One caller cannot change another caller theme');
} finally {
    foreach ([$id1,$id2] as $id) {
        if (is_int($id) && $id>0) {
            delete_option('cm_fido_caller_settings_wp_'.$id);
            wp_delete_user($id);
        }
    }
}
