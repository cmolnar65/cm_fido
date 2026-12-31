<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Shared human terminal navigation. The dispatcher remains the authority for actions. */
final class CM_FIDO_Terminal_Guide
{
    public const OPTION = 'cm_fido_terminal_guide';
    public const NEWS = 'cm_fido_terminal_news';
    public const PROFILES = ['observer', 'editor', 'coordinator'];

    public static function settings(): array
    {
        if (PHP_SAPI === 'cli') {
            wp_cache_delete(self::OPTION, 'options');
            $missing = wp_cache_get('notoptions','options');
            if (isset($missing[self::OPTION]) || isset($missing[self::NEWS])) {
                unset($missing[self::OPTION],$missing[self::NEWS]);
                wp_cache_set('notoptions',$missing,'options');
            }
        }
        return (array) get_option(self::OPTION, []) + ['enabled'=>true, 'staff'=>[], 'theme'=>'classic'];
    }

    public static function news(): string
    {
        if (PHP_SAPI === 'cli') { wp_cache_delete(self::NEWS,'options'); }
        return (string)get_option(self::NEWS,'');
    }

    public static function grants(string $profile, string $task): bool
    {
        return match ($task) {
            'health' => in_array($profile, ['observer','coordinator'], true),
            'publish' => in_array($profile, ['editor','coordinator'], true),
            default => false,
        };
    }

    public static function tree(string $profile = ''): array
    {
        $menus = [];
        $page = static function (string $id, string $title, array $items, string $default = 'approved') use (&$menus): void {
            $entries = [];
            foreach ($items as $label => $spec) {
                [$target,$access,$help] = array_pad(explode('|',$spec,3),3,'');
                $context = 'node';
                if (str_contains($target, ':')) {
                    [$context,$target] = explode(':',$target,2);
                }
                $type = $target[0] === '@' ? 'menu' : 'command';
                if ($type === 'menu') { $target = substr($target,1); }
                $entries[] = compact('label','type','target','context','help') + ['access'=>$access ?: $default,'key'=>''];
            }
            $menus[$id] = compact('title','entries');
        };
        $page('home','Main Menu', [
            'File Areas'=>'@files|approved', 'Messaging'=>'@messaging|approved', 'Doors'=>'DOORS|approved',
            'Chat'=>'@chat|approved', 'Utilities'=>'@utilities|approved',
            'Combined Inbox'=>'GUIDE IN|approved', 'Settings'=>'@prefs|approved',
            'Application status'=>'STATUS|pending', 'Packet BBS'=>'BBS|pending', 'FidoNet'=>'FIDO|pending', 'Help'=>'@help',
            'Sysop'=>'@ops|'.($profile ? 'approved' : 'sysop'), 'Log Off'=>'BYE',
        ],'any');
        $page('files','File Areas', [
            'Browse areas'=>'FILES','New files'=>'files:NEW','Search files'=>'GUIDE FILE',
            'Upload'=>'files:UPLOAD','My downloads'=>'files:DOWNLOADS','Selected files'=>'files:BATCH LIST','Transfer protocols'=>'@transfer',
        ]);
        $page('messaging','Messaging', [
            'Combined Inbox'=>'@mailbox','Compose'=>'GUIDE WRITE','Sent & Queued'=>'GUIDE SENT',
            'New Public Posts'=>'NEWMAIL','Echomail Areas'=>'@networks','Packet Bulletins'=>'packet:AREAS',
            'Offline Mail'=>'@offline','Mail Tools'=>'@tools',
        ]);
        $page('networks','Echomail Areas',['All areas'=>'fido:AREAS']);
        $page('mailbox','Combined Inbox', [
            'All private mail'=>'GUIDE IN','Netmail'=>'fido:L','Packet Mail'=>'packet:L',
            'JS8'=>'GUIDE IN JS8','Other modes'=>'@modes','Search inbox'=>'GUIDE SEARCH',
        ]);
        $page('modes','Other modes', [
            'APRS messages'=>'GUIDE IN APRS','Internet mail'=>'GUIDE IN Internet',
            'QWKnet'=>'GUIDE IN QWKnet','Local sysop mail'=>'GUIDE IN Local',
        ]);
        $page('tools','Mail Tools', [
            'Drafts'=>'GUIDE DRAFTS','Address book'=>'GUIDE BOOK','Inbox trash'=>'GUIDE TRASH',
            'Sent trash'=>'GUIDE OUTTRASH','Subscriptions'=>'@public','Search sent'=>'GUIDE FINDOUT',
            'Mail command reference'=>'MAIL HELP','Packet BBS'=>'BBS','FidoNet'=>'FIDO',
        ]);
        $page('public','Subscriptions', [
            'Subscriptions and reading'=>'GUIDE AREAS','Scan subscribed areas'=>'NEWMAIL SUBSCRIBED',
            'Scan all areas'=>'NEWMAIL ALL','Unread only'=>'SETTINGS READER unread','Read all'=>'SETTINGS READER all',
        ]);
        $page('offline','Offline Mail', [
            'QWK / REP offline mail'=>'packet:QWK','FidoNet offline mail'=>'fido:QWK','Transfer protocols'=>'@transfer',
        ]);
        $page('chat','Chat', ['Local Chat'=>'CHAT bbs-local','Packet Chat'=>'CHAT','Online users'=>'USERS']);
        $page('utilities','Utilities', [
            'MHeard'=>'MHEARD','Routes'=>'ROUTES','Nodes & Links'=>'@nodes','BBS Directory'=>'BBSLIST',
            'White Pages'=>'GUIDE WP','Radio Tools'=>'@radio','Station news'=>'GUIDE NEWS','Station information'=>'INFO',
        ]);
        $page('nodes','Nodes & Links',['NET/ROM nodes'=>'NODES','Links'=>'LINKS']);
        $page('radio','Radio Tools', [
            'Configured ports'=>'PORTS','Heard stations'=>'MHEARD','NET/ROM nodes'=>'NODES',
            'Routes'=>'ROUTES','Links'=>'LINKS','JS8 activity'=>'JS8 WHOHEARD','APRS stations'=>'APRS',
            'JS8 console by port'=>'GUIDE JS8','Radio commands'=>'JS8 HELP',
            'Connect and monitor help'=>'GUIDE RADIO',
        ]);
        $page('prefs','Settings', [
            'Account and preferences'=>'SETTINGS HELP','Display and prompts'=>'@display',
            'Reading and scans'=>'@reading','File transfers'=>'@transfer','Profile help'=>'GUIDE PROFILE','Change password'=>'PASSWD',
            'Mail notifications'=>'SETTINGS NOTIFY','Account security'=>'ACCOUNT',
        ]);
        $page('display','Display and prompts', [
            'Prompt only'=>'SETTINGS MENUS text','Automatic menus'=>'SETTINGS MENUS menu',
            'Expert help'=>'SETTINGS HELP expert','Normal help'=>'SETTINGS HELP normal',
            'Plain ASCII'=>'SETTINGS DISPLAY ascii','CP437 ANSI'=>'SETTINGS DISPLAY cp437',
            'UTF-8 ANSI'=>'SETTINGS DISPLAY utf8','Automatic encoding'=>'SETTINGS DISPLAY auto',
        ]);
        $page('reading','Reading and scans', [
            'Default to subscriptions'=>'SETTINGS NEWMAIL subscribed','Default to all areas'=>'SETTINGS NEWMAIL all',
            'Show unread'=>'SETTINGS READER unread','Show all'=>'SETTINGS READER all',
            'Quote bulletin replies'=>'SETTINGS QUOTE on','Omit quotes'=>'SETTINGS QUOTE off',
        ]);
        $page('transfer','File transfers',['ZMODEM'=>'SETTINGS PROTOCOL zmodem','YMODEM'=>'SETTINGS PROTOCOL ymodem']);
        $page('help','Help and commands', [
            'Getting around'=>'GUIDE HELP|approved','First-login tour'=>'GUIDE TOUR|approved','Node commands'=>'?',
            'Packet mail commands'=>'packet:?|approved','FidoNet commands'=>'fido:?|approved',
            'Station information'=>'INFO','Text prompts this call'=>'MENU OFF|approved',
            'Online help topics'=>'HELP TOPICS','Personal mail guide'=>'HELP mailbox',
            'Display and BBS flags'=>'HELP display','Operations guide'=>'HELP sysop|sysop', 'Menu guide'=>'HELP menus',
        ],'any');
        $ops = [
            'Worker status'=>'SYSOP WORKERS','User management'=>'@callers',
            'Forwarding and mail'=>'@forward','Radio diagnostics'=>'@radio','Maintenance'=>'@maint',
        ];
        foreach (['health'=>'AX/IP health','publish'=>'Edit station news'] as $task=>$label) {
            $ops[$label] = 'GUIDE '.strtoupper($task).'|'.(self::grants($profile,$task)?'approved':'sysop');
        }
        $page('ops','Sysop',$ops,'sysop');
        $page('callers','User management', [
            'Online users'=>'USERS','User account lookup'=>'GUIDE USER','Edit packet flags'=>'GUIDE FLAGS',
            'Review inbox'=>'GUIDE REVIEW','Review sent mail'=>'GUIDE OUTREVIEW',
        ],'sysop');
        $page('forward','Forwarding and mail', [
            'Packet queue'=>'packet:FWD QUEUE','RMS polling'=>'packet:SHOWRMSPOLL',
            'FidoNet queue'=>'fido:QUEUE','Local netmail review'=>'fido:ALL','AX/IP health'=>'GUIDE HEALTH',
        ],'sysop');
        $page('maint','Maintenance', [
            'Port 1 actions'=>'SYSOP STATUS','Node maintenance'=>'SYSOP HELP',
            'Packet maintenance'=>'packet:SYSOP HELP','FidoNet maintenance'=>'fido:SYSOP HELP',
        ],'sysop');
        return ['enabled'=>true,'menus'=>$menus,'rules'=>array_map(static fn($transport) =>
            ['root'=>'home','access'=>'any','caller'=>'','transport'=>$transport], ['web','ssh','telnet'])];
    }

    public static function save(array $post): void
    {
        $staff = [];
        foreach (preg_split('/\R/', trim((string)($post['staff'] ?? ''))) as $line) {
            if (trim($line) === '') { continue; }
            [$id,$profile] = array_pad(preg_split('/\s+/', trim($line),2),2,'');
            if (!ctype_digit($id) || !get_userdata((int)$id) || isset($staff[(int)$id])
                || !in_array($profile,self::PROFILES,true)) { wp_die('Check the staff IDs and profile names.'); }
            $staff[(int)$id] = $profile;
        }
        $news = sanitize_textarea_field($post['news'] ?? '');
        if (strlen($news)>4096 || !in_array($post['theme']??'', ['classic','amber','green'],true)) {
            wp_die('Check theme and news length.');
        }
        update_option(self::NEWS,$news,false);
        update_option(self::OPTION, compact('staff') + ['enabled'=>isset($post['enabled']),'theme'=>$post['theme']],false);
    }

    public static function admin(): void
    {
        $s = self::settings();
        echo '<details><summary id="guide"><strong>Shared main menu, station news and staff</strong></summary><form method="post">';
        wp_nonce_field('cm_fido_terminal_screens');
        echo '<input type="hidden" name="screen" value="_guide"><label><input type="checkbox" name="enabled" value="1" '
            .checked($s['enabled'],true,false).'> Use shared main menu on Web, SSH and Telnet when no custom tree or Node screen is active</label>';
        echo '<p><label>Menu color <select name="theme">';
        foreach (['classic','amber','green'] as $theme) {
            echo '<option '.selected($theme,$s['theme'],false).'>'.esc_html($theme).'</option>';
        }
        echo '</select></label></p><label>Station news (4096 bytes)<textarea class="large-text" rows="5" name="news">'.esc_textarea(self::news()).'</textarea></label>';
        echo '<p>Use one WordPress user ID and profile per line, e.g. 42 observer. Observer reads AX/IP counters, editor publishes news, coordinator can do both. No mailbox or worker controls are delegated.</p>';
        $lines = [];
        foreach ($s['staff'] as $id=>$profile) { $lines[] = $id.' '.$profile; }
        echo '<label>Staff<textarea name="staff" rows="3" class="large-text">'.esc_textarea(implode("\n",$lines)).'</textarea></label>';
        submit_button('Save terminal defaults');
        echo '</form><h3>Built-in navigation preview</h3><p>Native service availability and user permissions are checked again at selection.</p>';
        foreach (['guest','pending','approved','sysop',...self::PROFILES] as $role) {
            $tree = self::tree(in_array($role,self::PROFILES,true)?$role:'');
            $caller = [$role=>true,'approved'=>!in_array($role,['guest','pending'],true)];
            echo '<details><summary>'.esc_html(ucfirst($role)).'</summary>';
            $pending = ['home'];
            foreach ($tree['menus'] as $key=>$menu) {
                if (!in_array($key,$pending,true)) { continue; }
                $labels = [];
                foreach ($menu['entries'] as $entry) {
                    if (!CM_FIDO_Menu_Trees::allowed($entry['access'],$caller)) { continue; }
                    $labels[] = $entry['label'];
                    if ($entry['type']==='menu') { $pending[] = $entry['target']; }
                }
                echo '<p><strong>'.esc_html($menu['title']).'</strong> &mdash; '.esc_html(implode(' / ',$labels)).'</p>';
            }
            echo '</details>';
        }
        echo '</details>';
    }
}
