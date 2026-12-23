<?php
declare(strict_types=1);

// Targeted offline menu-tree validation; no WordPress, connections, or door launches.
require_once __DIR__ . '/../includes/class-cm-fido-terminal-screens.php';
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../includes/class-cm-fido-door-settings.php';
$checks = 0;
function check_tree(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    ++$checks; echo "PASS $label\n";
}
$defaults = CM_FIDO_Menu_Trees::defaults();
check_tree(CM_FIDO_Menu_Trees::validate($defaults) !== null && !$defaults['enabled'], 'valid disabled defaults');
$config = $defaults;
$config['enabled'] = true;
$link = ['label'=>'Communications','type'=>'menu','target'=>'comms','key'=>'M','access'=>'any','help'=>'Open communications'];
$config['menus']['main']['entries'][] = $link;
$config['menus']['comms'] = ['title'=>'Communications','entries'=>[['label'=>'Mail','type'=>'command','target'=>'BBS','key'=>'B','access'=>'approved','help'=>'Read mail']]];
$config['rules'] = [['caller'=>'wp:15','access'=>'verified','transport'=>'ssh','root'=>'comms'], ...$defaults['rules']];
check_tree(CM_FIDO_Menu_Trees::validate($config) !== null, 'valid root, link, command and profile');
$caller=['ids'=>['wp:15'],'transport'=>'ssh','approved'=>true,'verified'=>true];
check_tree(CM_FIDO_Menu_Trees::root($config,$caller)==='comms','first matching specific profile');
$caller['transport']='web';
check_tree(CM_FIDO_Menu_Trees::root($config,$caller)==='main','transport fallback');
$config['rules'] = array_slice($config['rules'],0,1);
check_tree(CM_FIDO_Menu_Trees::root($config,$caller)==='','unmatched caller retains built-in navigation');
check_tree(!CM_FIDO_Menu_Trees::allowed('sysop',$caller),'presentation access does not grant sysop');
$bad=$config; $bad['menus']['comms']['entries'][] = array_replace($link,['target'=>'main']);
check_tree(CM_FIDO_Menu_Trees::validate($bad)===null,'circular menu rejected');
$bad=$config; $bad['menus']['main']['entries'][] = array_replace($link,['target'=>'missing']);
check_tree(CM_FIDO_Menu_Trees::validate($bad)===null,'dangling link rejected');
$bad=$config; $bad['menus']['main']['entries'][] = $link;
check_tree(CM_FIDO_Menu_Trees::validate($bad)===null,'duplicate shortcut rejected');
$bad=$config; $bad['menus']['comms']['entries'][0]['target']="INFO\rBYE";
check_tree(CM_FIDO_Menu_Trees::validate($bad)===null,'multi-command injection rejected');
$bad=$config; $bad['rules'][0]['root']='missing';
check_tree(CM_FIDO_Menu_Trees::validate($bad)===null,'invalid root rejected');
CM_FIDO_Terminal_Screens::reload([CM_FIDO_Menu_Trees::KEY=>$config]);
check_tree(isset(CM_FIDO_Terminal_Screens::registry()['tree-comms']),'custom menu has artwork card');
$native=['driver'=>'stdio','program'=>'example/play','browser_access'=>true];
check_tree(!CM_FIDO_Door_Settings::browser_compatible($native),'old non-Tic-Tac-Toe opt-in does not activate');
check_tree(CM_FIDO_Door_Settings::browser_compatible($native+['browser_verified'=>true]),'confirmed native door allowed');
check_tree(CM_FIDO_Door_Settings::browser_compatible(['driver'=>'stdio','program'=>'tic-tac-toe/play.php','browser_access'=>true]),'existing Tic-Tac-Toe preserved');
check_tree(!CM_FIDO_Door_Settings::browser_compatible(['driver'=>'stdio','program'=>'example/play','browser_verified'=>true]),'confirmation without opt-in denied');
check_tree(CM_FIDO_Door_Settings::browser_compatible(['driver'=>'usurper','program'=>'usurper-reborn/UsurperReborn','browser_access'=>true,'browser_verified'=>true]),'confirmed Usurper allowed');
echo "$checks targeted menu/door checks passed.\n";
