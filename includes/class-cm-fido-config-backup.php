<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Explicit-field configuration backup with preview, concurrency guard and audit. */
final class CM_FIDO_Config_Backup
{
    private const FORMAT = 'anything-goes-bbs-settings-v1';
    private const EXPORT = 'cm_fido_export_configuration';
    private const PREVIEW = 'cm_fido_preview_configuration';
    private const APPLY = 'cm_fido_apply_configuration';
    private const AUDIT = 'cm_fido_config_restore_audit';

    public static function init(): void
    {
        add_action('admin_post_'.self::EXPORT,[self::class,'download']);
        add_action('admin_post_'.self::PREVIEW,[self::class,'upload']);
        add_action('admin_post_'.self::APPLY,[self::class,'restore']);
    }

    private static function pick(array $source,array $keys): array
    {
        return array_intersect_key($source,array_flip($keys));
    }

    public static function sections(): array
    {
        $station = (array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $packet = (array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        $port2 = (array)($packet['port2'] ?? []);
        $alerts = (array)get_option(CM_FIDO_Station_Alerts::OPTION,[]);
        $appearance = self::pick($port2,['tcpport','fbbport','sshprt','terminal_colors']);
        foreach (['tcpport','fbbport','sshprt'] as $key) if (isset($appearance[$key])) $appearance[$key]=(int)$appearance[$key];
        if (isset($appearance['terminal_colors'])) {
            $appearance['terminal_colors']=CM_FIDO_Terminal_Colors::normalize((array)$appearance['terminal_colors']);
        }
        return [
            'station_identity'=>self::pick($station,['bbs_name','sysop_name','primary_aka','additional_akas','location_city','location_state','location_country']),
            'packet_identity'=>self::pick($packet,['nodecall','nodealias','mapcomment','ctext','idmsg','infomsg','sysop_call']),
            'terminal_appearance'=>$appearance,
            'operational_alerts'=>self::pick($alerts,['enabled','queue_depth','failed_deliveries','repeat_minutes']),
        ];
    }

    public static function document(): array
    {
        return [
            'format'=>self::FORMAT,
            'created_utc'=>gmdate('c'),
            'source_build'=>CM_FIDO_Build::display(),
            'sections'=>self::sections(),
            'inventory'=>CM_FIDO_Support_Bundle::safeConfiguration(
                (array)get_option(CM_FIDO_Settings::OPTION_NAME,[]),
                (array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]),
                CM_FIDO_KISS_Port_Settings::ports())['radio_ports'],
            'restore_note'=>'Only the four named sections can be restored. Credentials, radio endpoints, routes and private content are excluded.',
        ];
    }

    public static function validate(array $document): array
    {
        if (($document['format'] ?? '')!==self::FORMAT || !is_array($document['sections'] ?? null)) {
            throw new RuntimeException('Unsupported configuration backup format.');
        }
        if (!is_string($document['created_utc'] ?? null) || strlen($document['created_utc'])>40) {
            throw new RuntimeException('Invalid backup timestamp.');
        }
        $allowed = [
            'station_identity'=>['bbs_name','sysop_name','primary_aka','additional_akas','location_city','location_state','location_country'],
            'packet_identity'=>['nodecall','nodealias','mapcomment','ctext','idmsg','infomsg','sysop_call'],
            'terminal_appearance'=>['tcpport','fbbport','sshprt','terminal_colors'],
            'operational_alerts'=>['enabled','queue_depth','failed_deliveries','repeat_minutes'],
        ];
        $sections = [];
        foreach ($document['sections'] as $group=>$values) {
            if (!isset($allowed[$group]) || !is_array($values) || array_diff(array_keys($values),$allowed[$group])) {
                throw new RuntimeException('Backup includes an unsupported section or field.');
            }
            $sections[$group] = [];
            foreach ($values as $key=>$value) {
                if ($group==='terminal_appearance' && $key==='terminal_colors') {
                    if (!is_array($value) || array_diff(array_keys($value),array_keys(CM_FIDO_Terminal_Colors::DEFAULTS))) {
                        throw new RuntimeException('Invalid terminal colors.');
                    }
                    $normalized = CM_FIDO_Terminal_Colors::normalize($value);
                    if (count($value)!==count($normalized) || $normalized!=$value) throw new RuntimeException('Invalid terminal color values.');
                    $sections[$group][$key]=$normalized;
                } elseif ($group==='terminal_appearance' || $group==='operational_alerts') {
                    if (!is_int($value) && !is_bool($value)) throw new RuntimeException('Invalid numeric setting.');
                    $sections[$group][$key]=$value;
                } else {
                    if (!is_string($value) || strlen($value)>4096 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$value)) {
                        throw new RuntimeException('Invalid text setting.');
                    }
                    $limit = ['nodecall'=>9,'nodealias'=>10,'mapcomment'=>250,'ctext'=>511,
                        'idmsg'=>511,'infomsg'=>2047,'sysop_call'=>32][$key] ?? 4096;
                    $clean = in_array($key,['ctext','idmsg','infomsg','additional_akas'],true)
                        ? sanitize_textarea_field($value) : sanitize_text_field($value);
                    if ($clean!==$value || strlen($value)>$limit) throw new RuntimeException('Unsafe or oversized text setting.');
                    if ($key==='primary_aka' && $value!=='' && !preg_match('/^[0-9]+:[0-9]+\/[0-9]+(?:\.[0-9]+)?(?:@[A-Za-z0-9.-]+)?$/D',$value)) {
                        throw new RuntimeException('Invalid primary FTN address.');
                    }
                    if ($key==='sysop_call' && $value!==strtoupper($value)) throw new RuntimeException('Invalid sysop callsign.');
                    if ($key==='additional_akas') {
                        foreach (explode("\n",$value) as $aka) {
                            if ($aka!=='' && !preg_match('/^[0-9]+:[0-9]+\/[0-9]+(?:\.[0-9]+)?(?:@[A-Za-z0-9.-]+)?$/D',$aka)) {
                                throw new RuntimeException('Invalid additional FTN address.');
                            }
                        }
                    }
                    $sections[$group][$key]=$value;
                }
            }
        }
        $ports = $sections['terminal_appearance'] ?? [];
        $numbers = [];
        foreach (['tcpport','fbbport','sshprt'] as $key) {
            if (!isset($ports[$key])) continue;
            if (!is_int($ports[$key]) || $ports[$key]<1 || $ports[$key]>65535 || in_array($ports[$key],$numbers,true)) {
                throw new RuntimeException('Invalid or duplicate terminal listener port.');
            }
            $numbers[]=$ports[$key];
        }
        if (isset($sections['operational_alerts'])) {
            $alerts = $sections['operational_alerts'];
            if (isset($alerts['enabled']) && !is_bool($alerts['enabled'])) throw new RuntimeException('Invalid alert switch.');
            foreach (['queue_depth'=>[1,100000],'failed_deliveries'=>[1,10000],'repeat_minutes'=>[15,1440]] as $key=>[$min,$max]) {
                if (isset($alerts[$key]) && (!is_int($alerts[$key]) || $alerts[$key]<$min || $alerts[$key]>$max)) {
                    throw new RuntimeException('Invalid alert threshold.');
                }
            }
        }
        return $sections;
    }

    public static function merge(array $current,array $values): array
    {
        return array_replace($current,$values);
    }

    public static function apply(array $sections,array $selected,array &$changed=[]): array
    {
        foreach ($selected as $group) {
            if (!isset($sections[$group]) || !$sections[$group]) continue;
            $option = match($group) {
                'station_identity'=>CM_FIDO_Settings::OPTION_NAME,
                'packet_identity','terminal_appearance'=>CM_FIDO_Packet_Mail_Settings::OPTION_NAME,
                'operational_alerts'=>CM_FIDO_Station_Alerts::OPTION,
                default=>throw new RuntimeException('Unsupported restore section.'),
            };
            $current = (array)get_option($option,[]);
            $merged = $group==='terminal_appearance'
                ? self::merge($current,['port2'=>self::merge((array)($current['port2'] ?? [])
                    + (array)(CM_FIDO_Packet_Mail_Settings::defaults()['port2'] ?? []),$sections[$group])])
                : self::merge($current,$sections[$group]);
            if ($group==='terminal_appearance') {
                $port2=(array)($merged['port2'] ?? []);
                $listeners=array_map(static fn($key)=>(int)($port2[$key] ?? 0),['tcpport','fbbport','sshprt']);
                if (count(array_unique($listeners))!==3 || min($listeners)<1 || max($listeners)>65535) {
                    throw new RuntimeException('Restored Port 2 listeners conflict with current settings.');
                }
            }
            if ($group==='packet_identity' && isset($sections[$group]['nodecall'])
                && $sections[$group]['nodecall']!==($current['nodecall'] ?? '')) {
                $merged['js8_station_revision']=(int)($current['js8_station_revision'] ?? 0)+1;
            }
            if ($merged===$current) continue;
            if (!update_option($option,$merged,false)) throw new RuntimeException('Could not save configuration section '.$group.'.');
            $changed[]=$group;
        }
        if (in_array('operational_alerts',$changed,true)) CM_FIDO_Station_Alerts::schedule();
        return $changed;
    }

    public static function download(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::EXPORT);
        $json=wp_json_encode(self::document(),JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) wp_die('Cannot encode configuration backup.');
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="anything-goes-bbs-settings-'.gmdate('Ymd-His').'.json"');
        echo $json."\n";
        exit;
    }

    public static function upload(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::PREVIEW);
        $file = $_FILES['backup'] ?? [];
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK
            || (int)($file['size'] ?? 0)>262144 || !is_uploaded_file($file['tmp_name'] ?? '')) {
            wp_die('Choose a valid backup JSON file up to 256 KB.');
        }
        $raw=file_get_contents($file['tmp_name'],false,null,0,262145);
        $doc=is_string($raw) ? json_decode($raw,true) : null;
        try { $sections=self::validate(is_array($doc)?$doc:[]); }
        catch (RuntimeException $e) { wp_die(esc_html($e->getMessage())); }
        $token=bin2hex(random_bytes(16));
        set_transient('cm_fido_restore_'.$token,['sections'=>$sections,'before'=>self::fingerprint(),
            'created_utc'=>(string)($doc['created_utc'] ?? '')],15*MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-admin-maintenance&restore_preview='.$token.'#bbs-config-backup'));
        exit;
    }

    public static function fingerprint(): string
    {
        return hash('sha256',(string)wp_json_encode(self::sections()));
    }

    private static function audit(array $preview,array $selected,array $changed,string $status): void
    {
        $history=(array)get_option(self::AUDIT,[]);
        $history[]=['at_utc'=>gmdate('c'),'administrator'=>get_current_user_id(),
            'selected'=>$selected,'changed'=>$changed,'status'=>$status,
            'source_utc'=>$preview['created_utc'],'before_sha256'=>$preview['before'],
            'after_sha256'=>self::fingerprint()];
        update_option(self::AUDIT,array_slice($history,-20),false);
    }

    public static function restore(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::APPLY);
        $token=is_string($_POST['restore_token'] ?? null) ? sanitize_key(wp_unslash($_POST['restore_token'])) : '';
        $preview=preg_match('/^[a-f0-9]{32}$/D',$token) ? get_transient('cm_fido_restore_'.$token) : false;
        if (!is_array($preview) || !hash_equals((string)$preview['before'],self::fingerprint())) {
            wp_die('Restore preview expired or current settings changed. Upload the backup again.', '', ['response'=>409]);
        }
        $requested=is_array($_POST['restore_sections'] ?? null) ? array_keys($_POST['restore_sections']) : [];
        $selected=array_values(array_intersect(array_keys($preview['sections']),$requested));
        if (!$selected) wp_die('Select at least one section to restore.');
        $changed=[];
        try { self::apply($preview['sections'],$selected,$changed); }
        catch (RuntimeException $e) {
            self::audit($preview,$selected,$changed,'partial_failure');
            delete_transient('cm_fido_restore_'.$token);
            wp_die(esc_html($e->getMessage()).' Review current settings before retrying.', '', ['response'=>409]);
        }
        self::audit($preview,$selected,$changed,'complete');
        delete_transient('cm_fido_restore_'.$token);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-admin-maintenance&restore_done=1#bbs-config-backup'));
        exit;
    }

    public static function render(): void
    {
        echo '<h2 id="bbs-config-backup">Configuration backup and selective restore</h2><p>Export station and packet identity, terminal listener and color settings, alert settings, and a nonsecret radio inventory. Credentials, routes, radio endpoints and private content are excluded. Only the four settings sections can be restored. Preview differences before applying any section.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.self::EXPORT.'">';
        wp_nonce_field(self::EXPORT);
        echo '<button class="button" type="submit">Download configuration backup</button></form>';
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.self::PREVIEW.'">';
        wp_nonce_field(self::PREVIEW);
        echo '<p><label>Backup JSON <input type="file" name="backup" accept=".json,application/json" required></label> <button class="button" type="submit">Preview backup</button></p></form>';
        if (!empty($_GET['restore_done'])) echo '<p role="status">Selected settings were applied. Review configuration consistency and worker status.</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token selects a read-only preview.
        $token=is_string($_GET['restore_preview'] ?? null) ? sanitize_key(wp_unslash($_GET['restore_preview'])) : '';
        $preview=preg_match('/^[a-f0-9]{32}$/D',$token) ? get_transient('cm_fido_restore_'.$token) : false;
        if ($token==='' || !is_array($preview)) return;
        echo '<h3>Backup comparison</h3><p>Source UTC: '.esc_html($preview['created_utc']).'. Select only the sections to apply. A changed current setting requires a new preview.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.self::APPLY.'"><input type="hidden" name="restore_token" value="'.esc_attr($token).'">';
        wp_nonce_field(self::APPLY);
        echo '<table class="widefat striped"><thead><tr><th>Restore</th><th>Section</th><th>Current values</th><th>Backup values</th></tr></thead><tbody>';
        $current=self::sections();
        foreach ($preview['sections'] as $group=>$values) {
            $before=wp_json_encode($current[$group] ?? [],JSON_PRETTY_PRINT);
            $after=wp_json_encode($values,JSON_PRETTY_PRINT);
            echo '<tr><td><input type="checkbox" name="restore_sections['.esc_attr($group).']" value="1" '.($before===$after?'':'checked').'></td><th scope="row">'.esc_html(str_replace('_',' ',ucwords($group,'_'))).'</th><td><pre>'.esc_html((string)$before).'</pre></td><td><pre>'.esc_html((string)$after).'</pre></td></tr>';
        }
        echo '</tbody></table><p><button class="button button-primary" type="submit">Apply selected sections</button></p></form>';
        $audit=(array)get_option(self::AUDIT,[]);
        if ($audit) echo '<p>Last restore: '.esc_html((string)(end($audit)['at_utc'] ?? '')).'. Recent restore records are retained in the station database.</p>';
    }
}
