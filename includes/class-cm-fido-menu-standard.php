<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

final class CM_FIDO_Menu_Standard
{
    public const REVISION = 'cm_fido_standard_menus_v1';

    /** Run before settings registration. Keep staff grants, news, identities and authored pages. */
    public static function upgrade(): void
    {
        if ((int)get_option(self::REVISION) >= 2) return;
        // Only the request that won the upgrade lock may clear existing layouts.
        $lock = self::REVISION.'_lock';
        $since = (int)get_option($lock,0);
        if ($since && $since < time()-300) delete_option($lock);
        if (!add_option($lock,time(),'',false)) return;
        try {
            $version = (int)get_option(self::REVISION);
            if (!$version) {
                self::resetMenus();
            } elseif ($version === 1) {
                self::repairFlatEditor();
            }
        } finally {
            delete_option($lock);
        }
    }

    /** A saved copy of the old single-menu draft could survive the first reset. */
    private static function repairFlatEditor(): void
    {
        $screens = (array)get_option('cm_fido_terminal_screens', []);
        $menus = $screens['_trees']['menus'] ?? [];
        if ($menus && (!is_array($menus) || array_keys($menus) !== ['main'])) {
            // A new multi-menu layout was already saved. Keep its associated screens.
            update_option(self::REVISION, 2);
            return;
        }
        if (isset($screens['node']) || isset($screens['_trees']) || isset($screens['tree-main'])) {
            unset($screens['node'], $screens['_trees'], $screens['tree-main']);
            if (!update_option('cm_fido_terminal_screens', $screens, false)) return;
        }
        $guide = (array)get_option('cm_fido_terminal_guide', []);
        if (empty($guide['enabled'])) {
            $guide['enabled'] = true;
            if (!update_option('cm_fido_terminal_guide', $guide, false)) return;
        }
        update_option(self::REVISION, 2);
    }

    private static function resetMenus(): void
    {
        delete_option('cm_fido_terminal_screens');
        $guide = (array)get_option('cm_fido_terminal_guide', []);
        $guide['enabled'] = true;
        $guide['theme'] = 'classic';
        update_option('cm_fido_terminal_guide', $guide, false);
        $settings = (array)get_option(CM_FIDO_Settings::OPTION_NAME, []);
        if (!empty($settings['bbs_home_page'])) {
            $settings['bbs_home_page'] = 0;
            update_option(CM_FIDO_Settings::OPTION_NAME, $settings);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate installed caller options for the menu upgrade.
        $keys = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM %i WHERE option_name LIKE %s",
            $wpdb->options, $wpdb->esc_like('cm_fido_caller_settings_').'%'));
        if ($wpdb->last_error) return;
        foreach ($keys as $key) {
            $prefs = get_option($key);
            if (!is_array($prefs)) continue;
            unset($prefs['menus'], $prefs['theme']);
            update_option($key, $prefs, false);
        }
        add_option(self::REVISION, 2);
    }

    public static function labels(): array
    {
        return (array)get_option('cm_fido_echo_zone_names', []) + [1=>'FidoNet',999=>'HealthNet',0=>'Local/Unassigned'];
    }

    public static function label(int $zone): string
    {
        return self::labels()[$zone] ?? 'Zone '.$zone;
    }

    public static function zoneForm(): void
    {
        echo '<details><summary>Echomail network categories</summary><form action="'.esc_url(admin_url('admin-post.php')).'" method="post">';
        wp_nonce_field('cm_fido_echo_zones');
        echo '<input type="hidden" name="action" value="cm_fido_echo_zones"><p><label>One zone and name per line. Use 0 for unassigned areas. Omit a line to restore its default.<br>';
        $lines = [];
        foreach (self::labels() as $id=>$name) $lines[] = $id.' = '.$name;
        echo '<textarea name="zones" rows="6" cols="45">'.esc_textarea(implode("\n",$lines)).'</textarea></label></p>';
        submit_button('Save network names');
        echo '</form></details>';
    }

    public static function saveZones(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer('cm_fido_echo_zones');
        $names = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each zone is validated separately and its label sanitized before saving.
        $raw = wp_unslash($_POST['zones'] ?? null);
        if (!is_string($raw)) wp_die('Missing zone list.');
        foreach (explode("\n", $raw) as $line) {
            if (trim($line)==='') continue;
            if (!preg_match('/^([0-9]{1,5})\s*=\s*([^\p{C}]{1,40})$/uD',trim($line),$m)
                || (int)$m[1]>65535 || isset($names[(int)$m[1]]) || sanitize_text_field($m[2])==='') {
                wp_die('Enter each zone once, from 0 to 65535, with a name up to 40 characters.');
            }
            $names[(int)$m[1]] = sanitize_text_field($m[2]);
        }
        update_option('cm_fido_echo_zone_names', $names);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-echomail&bbs_section=mail'));
        exit;
    }

    public static function url(string $id = 'home'): string
    {
        $home = get_option('permalink_structure') ? CM_FIDO_BBS_URL::url() : home_url('/?cm_fido_route=bbs-home');
        return $id === 'home' ? $home : add_query_arg('bbs_menu', $id, $home);
    }

    public static function back(string $id): string
    {
        $labels = ['home'=>'Main Menu','messaging'=>'Messaging','mailbox'=>'Combined Inbox',
            'modes'=>'Other modes','tools'=>'Mail Tools','files'=>'File Areas','chat'=>'Chat',
            'utilities'=>'Utilities','radio'=>'Radio Tools','help'=>'Help'];
        return '<a class="cm-fido-mail-back" href="'.esc_url(self::url($id)).'">← '.esc_html($labels[$id]).'</a>';
    }

    public static function web(array $settings, bool $contact): void
    {
        $home = self::url();
        $menu = static fn(string $id) => self::url($id);
        $url = static fn(string $path) => CM_FIDO_BBS_URL::url($path.'/');
        $box = static fn(string $folder='in', string $mode='') => CM_FIDO_Mailbox_UI::url(
            ['mailbox'=>$folder] + ($mode ? ['mode'=>$mode] : []));
        $uid = get_current_user_id();
        $packet = !empty($settings['enable_packet_mail']);
        $admin = current_user_can('manage_options');
        $pages = [
            'home'=>['Main Menu','',[
                'File Areas'=>CM_FIDO_Files::enabled() ? $menu('files') : '',
                'Messaging'=>$menu('messaging'),
                'Doors'=>CM_FIDO_Terminal_Callers::verified($uid) && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('doors',$uid)) ? CM_FIDO_Web_Games::url() : '',
                'Chat'=>$packet && CM_FIDO_Packet_Chat::enabled() && (!class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows('chat',$uid)) ? $menu('chat') : '',
                'Utilities'=>$menu('utilities'),
            ]],
            'files'=>['File Areas','home',[
                'Browse areas'=>CM_FIDO_Files::url(), 'New files'=>CM_FIDO_Files::url(['file_new'=>1]),
                'Search files'=>CM_FIDO_Files::url(['file_list'=>1]).'#file-search','Upload by area'=>CM_FIDO_Files::url().'#file-areas',
                'My downloads'=>CM_FIDO_Files::url(['my_downloads'=>1]).'#my-downloads',
                'My submissions'=>CM_FIDO_Files::url(['my_submissions'=>1]).'#file-submissions',
            ]],
            'messaging'=>['Messaging','home',[
                'Combined Inbox'=>$menu('mailbox'), 'Compose'=>$box('compose'), 'Sent & Queued'=>$box('sent'),
                'New Public Posts'=>CM_FIDO_New_Mail::url(),
                'Echomail Areas'=>add_query_arg('network','choose',$url('echomail')),
                'Packet Bulletins'=>$packet ? $url('packet/bulletins') : '',
                'Offline Mail'=>CM_FIDO_QWK_Web::url(), 'Mail Tools'=>$menu('tools'),
            ]],
            'mailbox'=>['Combined Inbox','messaging',[
                'All private mail'=>$box(), 'Netmail'=>$url('netmail'),
                'Packet Mail'=>$packet ? $url('packet/personal') : '', 'JS8'=>$box('in','JS8'),
                'Other modes'=>$menu('modes'),
            ]],
            'modes'=>['Other modes','mailbox',[
                'APRS messages'=>$box('in','APRS'), 'Internet mail'=>$box('in','Internet'),
                'QWKnet'=>$box('in','QWKnet'), 'Local sysop mail'=>$box('in','Local'),
            ]],
            'tools'=>['Mail Tools','messaging',[
                'Drafts'=>$box('drafts'), 'Address book'=>$box('address-book'),
                'Inbox trash'=>$box('trash'), 'Sent trash'=>$box('sent-trash'),
                'Subscriptions'=>add_query_arg('network','all',$url('echomail')),
            ]],
            'chat'=>['Chat','home',[
                'Local Chat'=>add_query_arg('room','bbs-local',$url('packet/chat')), 'Packet Chat'=>$url('packet/chat'),
            ]],
            'utilities'=>['Utilities','home',($packet ? [
                'MHeard'=>$url('packet/mheard'), 'Routes'=>$url('packet/routes'), 'Nodes & Links'=>$url('packet/nodes'),
                'BBS Directory'=>$url('packet/bbs-directory'), 'White Pages'=>$url('packet/white-pages'),
                'Packet Station'=>$url('packet'),
            ] : []) + [
                'Radio Tools'=>$packet || CM_FIDO_APRS::enabled() ? $menu('radio') : '',
                'Web Terminal'=>CM_FIDO_Web_Terminal::enabled() && CM_FIDO_Web_Terminal::callerCanConnect($uid)
                    ? CM_FIDO_Web_Terminal::url() : '',
                'Station news'=>$menu('news'),
            ]],
            'news'=>['Station news','utilities',[]],
            'radio'=>['Radio Tools','utilities',[
                'JS8 map and console'=>$packet && CM_FIDO_JS8_Received::receivePorts() ? $url('packet/js8map') : '',
                'APRS map'=>CM_FIDO_APRS::enabled() ? CM_FIDO_APRS::url() : '',
                'KISS monitor and ports'=>$packet && CM_FIDO_KISS_Port_Settings::ports() ? $url('packet/kiss') : '',
                'Station information'=>$packet ? add_query_arg('from_radio','1',$url('packet')) : '',
            ]],
            'help'=>['Help','home',[
                'Menu guide'=>$url('help/menus'), 'User manual'=>$url('help'), 'Command reference'=>$url('help/commands'),
                'Contact Sysop'=>$contact ? add_query_arg('contact_sysop','1',$home) : '',
            ]],
        ];
        if ($admin) {
            $pages['ops'] = ['Sysop','home',[
                'User management'=>admin_url('admin.php?page=cm-fido-packet-users&bbs_section=users'),
                'Mail queues'=>admin_url('admin.php?page=cm-fido-admin-mail#bbs-delivery-queues'),
                'Forwarding'=>admin_url('admin.php?page=cm-fido-packet-forwarding&bbs_section=mail'),
                'Station status'=>admin_url('admin.php?page=cm-fido-worker-status'),
                'Maintenance'=>admin_url('admin.php?page=cm-fido-admin-maintenance'),
            ]];
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
        $id = isset($_GET['bbs_menu']) && is_string($_GET['bbs_menu']) ? sanitize_key(wp_unslash($_GET['bbs_menu'])) : 'home';
        if (($id==='radio' && !$pages['utilities'][2]['Radio Tools']) || !isset($pages[$id]) || ($id==='files' && !$pages['home'][2]['File Areas'])
            || ($id==='chat' && !$pages['home'][2]['Chat'])) $id = 'home';
        [$title,$parent,$links] = $pages[$id];
        $summary = CM_FIDO_Caller_Notices::line($uid,0,'web',true);
        if ($parent) echo wp_kses_post(self::back($parent));
        echo '<section class="agb-menu"><div class="agb-menu-bar"><strong>'.esc_html($title).'</strong>';
        echo '<a href="'.esc_url($box()).'">Inbox'.($summary!=='' ? ' · '.esc_html($summary) : '').'</a></div>';
        $notes = ['File Areas'=>'Browse and transfer files','Messaging'=>'Private mail and public areas',
            'Doors'=>'Games and applications','Chat'=>'Local and linked rooms','Utilities'=>'Station and radio tools',
            'Local Chat'=>'Stays on this BBS','Packet Chat'=>'May reach other stations','Offline Mail'=>'QWK download and REP upload'];
        if ($id==='news') echo '<p>'.nl2br(esc_html(CM_FIDO_Terminal_Guide::news() ?: 'No station news posted.')).'</p>';
        echo '<nav class="cm-fido-bbs-links" aria-label="'.esc_attr($title).'">';
        $n = 0;
        foreach (array_filter($links) as $label=>$link) {
            echo '<a class="cm-fido-bbs-card" href="'.esc_url($link).'"><small>'.esc_html(sprintf('%02d',++$n)).'</small>'
                .'<span class="cm-fido-bbs-card-title">'.esc_html($label).'</span>';
            if (isset($notes[$label])) echo '<span class="cm-fido-bbs-card-description">'.esc_html($notes[$label]).'</span>';
            echo '</a>';
        }
        echo '</nav><nav class="agb-menu-bar" aria-label="Shortcuts">';
        $shortcuts = $parent ? ['Back'=>$parent==='home' ? $home : $menu($parent),'Main Menu'=>$home] : [];
        $shortcuts += ['Settings'=>CM_FIDO_Caller_Settings::url(),'Help'=>$menu('help'),
            'Sysop'=>$admin ? $menu('ops') : '', 'Log Off'=>wp_logout_url($home)];
        foreach (array_filter($shortcuts) as $label=>$link) {
            echo '<a href="'.esc_url($link).'">'.esc_html($label).'</a>';
        }
        echo '</nav></section>';
    }
}
