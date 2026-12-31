<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Mail permissions are additional gates. They cannot grant a transport credential. */
final class CM_FIDO_Mail_Policy
{
    public const OPTION = 'cm_fido_mail_policy';
    public const MODES = ['Packet','JS8','Internet','FTN','APRS','Winlink','QWKnet','Local'];
    public const RF = ['Packet','JS8','APRS','Winlink'];
    public const RULES = [
        'receive'=>true,'send'=>true,'reply'=>true,'forward'=>true,
        'switch_reply'=>false,'switch_forward'=>false,'pickup'=>true,'read_pickup'=>false,
        'internet_rf'=>false,'guest_store'=>true,'guest_pickup'=>true,'offline'=>true,
        'admin_packet'=>true,'admin_telnet'=>true,'admin_bpq'=>true,'admin_ssh'=>true,
        'separate_password'=>false,
    ];
    public const WARNING = 'Amateur radio transmissions are public and may be monitored. You are responsible for what you transmit.';
    public static function settings(): array
    {
        // The option is non-autoloaded. A resident worker must see changes from wp-admin.
        if (PHP_SAPI === 'cli' && function_exists('wp_cache_delete')) {
            wp_cache_delete(self::OPTION, 'options');
            // Invalidate just our negative-cache entry if a sysop has just enabled policy.
            $absent=wp_cache_get('notoptions','options');
            if (isset($absent[self::OPTION])) {
                unset($absent[self::OPTION]);
                wp_cache_set('notoptions',$absent,'options');
            }
        }
        return (array) get_option(self::OPTION, []);
    }

    public static function emergency(array $s, int $user, int $port): bool
    {
        return ($s['until'] ?? 0) > time() && $user > 0 && $port > 0
            && in_array($user, $s['users'] ?? [], true) && in_array($port, $s['ports'] ?? [], true);
    }

    public static function allows(string $rule, int $user, string $mode = '', int $port = 0, ?array $s = null, int $packet = 0): bool
    {
        if (!isset(self::RULES[$rule])) return false;
        if ($rule==='send' && class_exists(CM_FIDO_Services::class)) {
            $service=['FTN'=>'netmail','Internet'=>'internet','JS8'=>'js8','APRS'=>'aprs'][$mode]??null;
            if ($service && !CM_FIDO_Services::allows($service,$user,$packet)) return false;
        }
        $s ??= self::settings();
        $rules = $s['rules'] ?? [];
        $value = $rules['default'][$rule] ?? self::RULES[$rule];
        $owner = !$user && $packet ? 'packet:'.$packet : 'user:'.$user;
        foreach (['mode:'.$mode, $owner, $owner.':'.$mode] as $scope) {
            $value = $rules[$scope][$rule] ?? $value;
        }
        if ($port && isset($rules['port:'.$port][$rule])) {
            if (!$rules['port:'.$port][$rule]) return false;
            if (!isset($rules[$owner][$rule]) && !isset($rules[$owner.':'.$mode][$rule])) $value = true;
        }
        if (in_array($rule, ['internet_rf','switch_reply','switch_forward','pickup'], true)
            && self::emergency($s, $user, $port)) return true;
        return (bool)$value;
    }

    public static function audit(string $action, int $user, string $key = '', bool $force = false): void
    {
        if (!$force && empty(self::settings()['audit'])) return;
        // Do not log addresses, message text, subjects or credentials.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator-enabled mailbox security audit in the host log.
        error_log(sprintf('cm-fido-mail action=%s actor=%d owner=%d record=%s', sanitize_key($action),
            get_current_user_id(), $user, sanitize_key($key)));
    }

    /** The event contains only a receipt identifier and owner. It never contains mail bytes. */
    public static function scan(string $bid,int $owner,int $packet=0): void
    {
        global $wpdb;
        if (empty(self::settings()['scan']) || !preg_match('/^ISP-[a-f0-9]{60}$/iD',$bid) || (!$owner && !$packet)) return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck the committed receipt and its owner at scan time.
        $json=$wpdb->get_var($wpdb->prepare('SELECT attachments FROM %i WHERE bid_key=%s AND recipient_id=%d AND recipient_packet_id=%d',
            CM_FIDO_ISP_Mail::receipts_table(),$bid,$owner,$packet));
        $files=CM_FIDO_ISP_Mail::unpack($json);
        if (!$files) return;
        $status='clean';
        foreach ($files as $file) {
            if (!is_executable('/usr/bin/clamscan') || !function_exists('proc_open')) {
                $status='unavailable';
                break;
            }
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Fixed binary, no shell or user path, bounded input in a separate WP-Cron job.
            $process=proc_open(['/usr/bin/timeout','60','/usr/bin/clamscan','--no-summary','-'],
                [['pipe','r'],['file','/dev/null','w'],['file','/dev/null','w']],$pipes);
            if (!is_resource($process)) { $status='unavailable'; break; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Scanner stdin only, no temporary attachment files.
            $written=@fwrite($pipes[0],$file['data']);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Signal EOF to the scanner.
            fclose($pipes[0]);
            $exit=proc_close($process);
            if ($exit===1) { $status='detected'; break; }
            if ($exit!==0 || $written!==strlen($file['data'])) { $status='unavailable'; break; }
        }
        if ($packet) update_option('cm_fido_packet_scan_'.$packet.'_'.$bid,$status,false);
        else update_user_meta($owner,'_cm_fido_scan_'.$bid,$status);
        self::audit('scan-'.$status,$owner,$bid,true);
    }

    public static function admin(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        $s = self::settings();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only directory link. Saves use a separate nonce.
        $id = is_string($_GET['bbs_user'] ?? null) ? absint(wp_unslash($_GET['bbs_user'])) : 0;
        $scope = $id ? 'user:'.$id : 'default';
        if (isset($_POST['mail_policy'])) {
            check_admin_referer('cm_fido_mail_policy');
            $op = sanitize_key(wp_unslash($_POST['mail_policy']));
            $scope = sanitize_text_field(wp_unslash($_POST['scope'] ?? 'default'));
            if (!preg_match('/^(?:default|(?:user|packet):[1-9][0-9]*(?::[a-zA-Z]+)?|port:[1-9][0-9]*|mode:[a-zA-Z]+)$/D',$scope)) wp_die('Invalid scope.');
            $parts = explode(':',$scope);
            if (($parts[0] === 'mode' || count($parts) === 3) && !in_array(end($parts),self::MODES,true)) wp_die('Unknown mode.');
            if ($op === 'save') {
                $s['rules'][$scope] = [];
                foreach (self::RULES as $name=>$default) {
                    $choice = sanitize_key(wp_unslash($_POST[$name] ?? ''));
                    if (in_array($choice,['yes','no'],true)) $s['rules'][$scope][$name] = $choice === 'yes';
                }
            } elseif ($op === 'emergency') {
                $ids = static fn(string $v): array => array_values(array_filter(array_map('absint',preg_split('/[ ,]+/',trim($v)))));
                $s['ports'] = $ids(sanitize_text_field(wp_unslash($_POST['ports'] ?? '')));
                $s['users'] = $ids(sanitize_text_field(wp_unslash($_POST['users'] ?? '')));
                $minutes = min(1440,absint($_POST['minutes'] ?? 0));
                if ($minutes && (!$s['ports'] || !$s['users'])) wp_die('Specify user IDs and ports.');
                $s['until'] = $minutes ? time()+60*$minutes : 0;
            } elseif ($op === 'options') {
                foreach (['audit','notify','scan'] as $field) $s[$field] = isset($_POST[$field]);
                $s['retention'] = min(3650,absint($_POST['retention'] ?? 0));
            }
            if ($op !== 'load') {
                update_option(self::OPTION,$s,false);
                self::audit($op,get_current_user_id(),$scope,true);
            }
        }
        echo '<div class="wrap"><h1>Personal Mail Security</h1>';
        if (!empty($s['scan']) && !is_executable('/usr/bin/clamscan')) echo '<p role="alert">ClamAV unavailable. Install clamscan and current definitions on the WordPress host.</p>';
        if (($s['until'] ?? 0)>time()) echo '<h2>Emergency operations active until '.esc_html(gmdate('Y-m-d H:i:s',$s['until'])).' UTC</h2>';
        echo '<p>Administrators retain read-only oversight. Opening another mailbox does not mark its messages read.</p>';
        echo '<form method="get" action="'.esc_url(CM_FIDO_BBS_URL::url()).'"><input type="hidden" name="mailbox" value="in"><label>Review user ID <input name="owner" type="number" min="1" required></label> <button>Open mailbox</button></form>';
        echo '<form method="get" action="'.esc_url(CM_FIDO_BBS_URL::url()).'"><input type="hidden" name="mailbox" value="in"><label>Review unlinked caller ID <input name="caller" type="number" min="1" required></label> <button>Open mailbox</button></form>';
        echo '<form method="get" action="'.esc_url(CM_FIDO_BBS_URL::url()).'"><input type="hidden" name="mailbox" value="in"><label>Review guest JS8 callsign <input name="guest" required></label> <button>Open mailbox</button></form>';
        echo '<h2 id="bbs-permissions">Permissions</h2><p>Load a scope before editing. Examples include default, mode:JS8, user:42, user:42:JS8, packet:17, packet:17:Packet and port:7. Port denials take priority. Mode names are case sensitive.</p><p>'.esc_html(implode(', ',self::MODES)).'</p>';
        echo '<form method="post">';
        wp_nonce_field('cm_fido_mail_policy');
        echo '<input name="scope" value="'.esc_attr($scope).'"> <button name="mail_policy" value="load">Load</button></form>';
        echo '<form method="post"><input type="hidden" name="scope" value="'.esc_attr($scope).'">';
        wp_nonce_field('cm_fido_mail_policy');
        foreach (self::RULES as $name=>$default) {
            $choice = $s['rules'][$scope][$name] ?? null;
            echo '<p><label>'.esc_html(ucwords(str_replace('_',' ',$name))).' <select name="'.esc_attr($name).'">';
            foreach ([''=>($scope==='default'? 'Default '.($default?'yes':'no'):'Inherit'),'yes'=>'Yes','no'=>'No'] as $k=>$label) {
                echo '<option value="'.esc_attr($k).'" '.selected($choice===null?'':($choice?'yes':'no'),$k,false).'>'.esc_html($label).'</option>';
            }
            echo '</select></label></p>';
        }
        echo '<button class="button button-primary" name="mail_policy" value="save">Save permissions</button></form>';
        echo '<h2 id="bbs-emergency">Emergency operations</h2><p>Temporarily enable Internet over RF, pickup and mode changes for listed users and ports. Zero minutes ends the override.</p><form method="post">';
        wp_nonce_field('cm_fido_mail_policy');
        foreach (['users','ports'] as $key) echo '<label>'.esc_html(ucfirst($key)).' <input name="'.esc_attr($key).'" value="'.esc_attr(implode(',',$s[$key]??[])).'"></label> ';
        echo '<label>Minutes <input type="number" min="0" max="1440" name="minutes" required></label> <button name="mail_policy" value="emergency">Apply</button></form>';
        echo '<p>Trash retention controls the restore window. Permanent Packet and FTN cleanup follows the existing housekeeping settings. Trashing a pending item does not cancel transmission.</p>';
        echo '<h2 id="bbs-audit">Oversight and maintenance</h2><form method="post">';
        wp_nonce_field('cm_fido_mail_policy');
        foreach (['audit'=>'Access audit in server logs','notify'=>'Notify owner of administrative reads','scan'=>'Queue ISP attachment scans using local clamscan'] as $key=>$label) {
            echo '<p><label><input type="checkbox" name="'.esc_attr($key).'" '.checked(!empty($s[$key]),true,false).'> '.esc_html($label).'</label></p>';
        }
        echo '<label>Deleted mail retention in days (0 keeps in trash) <input type="number" min="0" max="3650" name="retention" value="'.(int)($s['retention']??0).'"></label> <button name="mail_policy" value="options">Save</button></form></div>';
    }
}
