<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

require_once __DIR__.'/class-cm-fido-config-checks.php';
require_once __DIR__.'/class-cm-fido-config-backup-fields.php';
require_once __DIR__.'/class-cm-fido-ftn-networks.php';

/** Explicit-field configuration backup with preview, concurrency guard and audit. */
final class CM_FIDO_Config_Backup
{
    private const FORMAT = 'anything-goes-bbs-settings-v2';
    private const MAX_BYTES = 2097152;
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
        $sections = [
            'station_identity'=>self::pick($station,['bbs_name','sysop_name','primary_aka','additional_akas','isolated_ftn_akas','location_city','location_state','location_country']),
            'packet_identity'=>self::pick($packet,['nodecall','nodealias','mapcomment','ctext','idmsg','infomsg','sysop_call']),
            'terminal_appearance'=>$appearance,
            'operational_alerts'=>self::pick($alerts,['enabled','queue_depth','failed_deliveries','repeat_minutes','failure_window_minutes']),
        ];
        foreach (CM_FIDO_Config_Backup_Fields::registry() as $group=>[$option,$branch,$rule]) {
            $value = (array)get_option($option,[]);
            if ($branch!=='') $value=(array)($value[$branch] ?? []);
            $sections[$group]=CM_FIDO_Config_Backup_Fields::field($value,$rule,false);
        }
        return $sections;
    }

    public static function document(): array
    {
        return [
            'format'=>self::FORMAT,
            'created_utc'=>gmdate('c'),
            'source_build'=>CM_FIDO_Build::display(),
            'sections'=>self::sections(),
            'restore_note'=>'Credentials, local authorization, host file paths and free-form forwarding commands stay on this station. This snapshot contains private operational settings. Store it securely.',
        ];
    }

    public static function validate(array $document): array
    {
        if (!in_array($document['format'] ?? '',[self::FORMAT,'anything-goes-bbs-settings-v1'],true) || !is_array($document['sections'] ?? null)) {
            throw new RuntimeException('Unsupported configuration backup format.');
        }
        if (!is_string($document['created_utc'] ?? null) || strlen($document['created_utc'])>40) {
            throw new RuntimeException('Invalid backup timestamp.');
        }
        $allowed = [
            'station_identity'=>['bbs_name','sysop_name','primary_aka','additional_akas','isolated_ftn_akas','location_city','location_state','location_country'],
            'packet_identity'=>['nodecall','nodealias','mapcomment','ctext','idmsg','infomsg','sysop_call'],
            'terminal_appearance'=>['tcpport','fbbport','sshprt','terminal_colors'],
            'operational_alerts'=>['enabled','queue_depth','failed_deliveries','repeat_minutes','failure_window_minutes'],
        ];
        $sections = [];
        $registry = CM_FIDO_Config_Backup_Fields::registry();
        foreach ($document['sections'] as $group=>$values) {
            if (isset($registry[$group])) {
                $sections[$group]=CM_FIDO_Config_Backup_Fields::field($values,$registry[$group][2],true);
                continue;
            }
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
                    $clean = in_array($key,['ctext','idmsg','infomsg','additional_akas','isolated_ftn_akas'],true)
                        ? sanitize_textarea_field($value) : sanitize_text_field($value);
                    if ($clean!==$value || strlen($value)>$limit) throw new RuntimeException('Unsafe or oversized text setting.');
                    if ($key==='primary_aka' && $value!=='' && !preg_match('/^[0-9]+:[0-9]+\/[0-9]+(?:\.[0-9]+)?(?:@[A-Za-z0-9.-]+)?$/D',$value)) {
                        throw new RuntimeException('Invalid primary FTN address.');
                    }
                    if ($key==='sysop_call' && $value!==strtoupper($value)) throw new RuntimeException('Invalid sysop callsign.');
                    if (in_array($key,['additional_akas','isolated_ftn_akas'],true)) {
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
            if (!is_int($ports[$key]) || $ports[$key]<($key==='fbbport'?0:1) || $ports[$key]>65535 || ($ports[$key]>0 && in_array($ports[$key],$numbers,true))) {
                throw new RuntimeException('Invalid or duplicate terminal listener port.');
            }
            $numbers[]=$ports[$key];
        }
        if (isset($sections['operational_alerts'])) {
            $alerts = $sections['operational_alerts'];
            if (isset($alerts['enabled']) && !is_bool($alerts['enabled'])) throw new RuntimeException('Invalid alert switch.');
            foreach (['queue_depth'=>[1,100000],'failed_deliveries'=>[1,10000],'repeat_minutes'=>[15,1440],'failure_window_minutes'=>[15,1440]] as $key=>[$min,$max]) {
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

    public static function apply(array $sections,array $selected,array &$changed=[],?string $expected=null): array
    {
        global $wpdb;
        $registry = CM_FIDO_Config_Backup_Fields::registry() + [
            'station_identity'=>[CM_FIDO_Settings::OPTION_NAME,'',null],
            'packet_identity'=>[CM_FIDO_Packet_Mail_Settings::OPTION_NAME,'',null],
            'terminal_appearance'=>[CM_FIDO_Packet_Mail_Settings::OPTION_NAME,'port2',null],
            'operational_alerts'=>[CM_FIDO_Station_Alerts::OPTION,'',null],
        ];
        $sections = self::validate(['format'=>self::FORMAT,'created_utc'=>gmdate('c'),'sections'=>$sections]);
        $options = [];
        $beforeFingerprint = self::fingerprint();
        if ($expected!==null && !hash_equals($expected,$beforeFingerprint)) {
            throw new RuntimeException('Current settings changed. Preview the backup again.');
        }
        $previous = [];
        $raw = [];
        $groups = [];
        foreach ($selected as $group) {
            if (!isset($sections[$group]) || ($sections[$group]===[] && $group!=='netmail_routes')) continue;
            [$option,$branch,$rule] = $registry[$group];
            if (!array_key_exists($option,$raw)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the serialized row for the guarded comparison during restore.
                $raw[$option] = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,$option));
                if ($wpdb->last_error!=='') throw new RuntimeException('Cannot read current settings for restore.');
                $previous[$option] = (array)maybe_unserialize($raw[$option]);
                $options[$option] = $previous[$option];
            }
            $current = $branch===''?$options[$option]:(array)($options[$option][$branch] ?? []);
            $next = $rule===null ? self::merge($current,$sections[$group])
                : CM_FIDO_Config_Backup_Fields::merge($current,$sections[$group],$rule);
            if ($current===$next) continue;
            if ($branch==='') $options[$option]=$next;
            else $options[$option][$branch]=$next;
            $groups[]=$group;
        }
        if (!$groups) return $changed;
        self::validateCombined($previous,$options);
        if (!hash_equals($beforeFingerprint,self::fingerprint())) {
            throw new RuntimeException('Settings changed during restore. Preview again.');
        }
        // The settings screens use form-specific sanitizers. These already validated merges
        // must keep unrelated keys and commit as a unit, including when a normal save races.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect the current storage engine before attempting a transactional restore.
        $engine = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name=%s',$wpdb->options),ARRAY_A);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Begin the database transaction on this connection.
        if (strcasecmp((string)($engine['Engine'] ?? ''),'InnoDB')!==0 || $wpdb->query('START TRANSACTION')===false) {
            throw new RuntimeException('Restore requires a transactional WordPress options table.');
        }
        try {
            foreach ($options as $option=>$data) {
                if ($data===$previous[$option]) continue;
                $encoded = maybe_serialize($data);
                $result = $raw[$option]===null
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert only when this validated settings option had no row.
                    ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')",$wpdb->options,$option,$encoded))
                    : $wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s',
                        $wpdb->options,$encoded,$option,$raw[$option]));
                if ($result!==1) throw new RuntimeException('Settings changed during restore or the database rejected the update. Preview again.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Commit the settings restore as a single operation.
            if ($wpdb->query('COMMIT')===false) throw new RuntimeException('Unable to commit the configuration restore.');
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Roll back the entire restore if any selected option cannot be written.
            $wpdb->query('ROLLBACK');
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception carries plain text; the restore handler HTML-escapes it.
            throw new RuntimeException($error->getMessage(),0,$error);
        }
        foreach (array_keys($options) as $option) wp_cache_delete($option,'options');
        wp_cache_delete('alloptions','options');
        wp_cache_delete('notoptions','options');
        $changed = $groups;
        if (in_array('operational_alerts',$changed,true)) CM_FIDO_Station_Alerts::schedule();
        return $changed;
    }

    private static function validateCombined(array $previous,array &$options): void
    {
        $identity = $options[CM_FIDO_Settings::OPTION_NAME] ?? null;
        if ($identity !== null && CM_FIDO_FTN_Networks::validate($identity) === null) {
            throw new RuntimeException('The restored FTN identities must include one additional local AKA per isolated zone.');
        }
        $packetOption = CM_FIDO_Packet_Mail_Settings::OPTION_NAME;
        if (isset($options[$packetOption])) {
            $packet = &$options[$packetOption];
            $before = $previous[$packetOption];
            if (($packet['nodecall'] ?? '')!==($before['nodecall'] ?? '')) {
                $packet['js8_station_revision']=(int)($before['js8_station_revision'] ?? 0)+1;
            }
            if (($packet['port2'] ?? [])!==($before['port2'] ?? [])) {
                $port2 = (array)($packet['port2'] ?? []) + CM_FIDO_Packet_Mail_Settings::defaults()['port2'];
                $ports = [(int)$port2['tcpport'],(int)$port2['sshprt'],(int)$port2['fbbport']];
                $active = array_filter($ports);
                if ($ports[0]<1 || $ports[1]<1 || max($ports)>65535 || count($active)!==count(array_unique($active))) {
                    throw new RuntimeException('Restored Port 2 listeners conflict with current settings.');
                }
            }
        }
        $radioOption = CM_FIDO_KISS_Port_Settings::OPTION_NAME;
        foreach ($options[$radioOption] ?? [] as $number=>$port) {
            $old = $previous[$radioOption][$number] ?? [];
            if ($port===$old) continue;
            if ((int)($port['portnum'] ?? 0)!==(int)$number || empty($port['host']) || empty($port['tcpport'])
                || !isset($port['driver'],$port['channel'])
                || ($port['driver']==='vara' && ((int)$port['tcpport']===65535 || empty($port['vara_call'])
                    || !isset($port['vara_bandwidth'],$port['vara_interlock'])))
                || ($port['driver']==='js8modem' && !in_array($port['host'],['127.0.0.1','::1'],true))) {
                throw new RuntimeException('Restored radio port has an invalid driver, endpoint or port number.');
            }
            foreach (['driver','host','tcpport','channel'] as $field) {
                if (($port[$field] ?? null)===($old[$field] ?? null)) continue;
                unset($port['js8_response_confirmation']);
                if (($port['driver'] ?? '')==='js8') $port['js8_response_owner']='conservative';
                break;
            }
            $options[$radioOption][$number]=$port;
        }
        $nodesOption = CM_FIDO_Settings::NODES_OPTION_NAME;
        foreach ($options[$nodesOption] ?? [] as $address=>$node) {
            $old = $previous[$nodesOption][$address] ?? [];
            if ($old===$node) continue;
            if (($node['address'] ?? '')!==$address) throw new RuntimeException('BinkP node address does not match its record.');
            foreach (['endpoint_host','endpoint_port'] as $field) {
                if (($old[$field] ?? null)===($node[$field] ?? null)) continue;
                if (!empty($old['binkp_password']) || !empty($old['packet_password']) || !empty($old['areafix_password'])) {
                    throw new RuntimeException('Review endpoint changes for credentialed BinkP peers in Remote nodes.');
                }
            }
        }
        foreach (['pop','smtp'] as $direction) {
            $old = $previous['cm_fido_isp_settings'][$direction] ?? [];
            $next = $options['cm_fido_isp_settings'][$direction] ?? [];
            if (!empty($old['secret']) && (($old['host'] ?? '')!==($next['host'] ?? '') || ($old['port'] ?? '')!==($next['port'] ?? '')
                || ($old['tls'] ?? '')!==($next['tls'] ?? ''))) {
                throw new RuntimeException('Review endpoint or TLS changes for credentialed Internet mail in its settings screen.');
            }
        }
        if (isset($options[CM_FIDO_Settings::NODES_OPTION_NAME])) {
            foreach ($options[CM_FIDO_Settings::NODES_OPTION_NAME] as $node) {
                if (empty($node['enabled'])) continue;
                CM_FIDO_BinkP_Client::resolve_endpoint($node,$node['address'] ?? null);
            }
        }
        if (isset($options['cm_fido_winlink'])) {
            $old = $previous['cm_fido_winlink'];
            $next = $options['cm_fido_winlink'];
            foreach (['host','port','tls','gateway_host','gateway_port','gateway_tls','relay_host','relay_port','sync_host','sync_port','sync_tls'] as $field) {
                if (($old[$field] ?? null)===($next[$field] ?? null)) continue;
                // Winlink credentials are stored both in options and in separate per-caller accounts.
                if (!empty($old['gateway_secret']) || self::hasWinlinkCredentials()) {
                    throw new RuntimeException('Review Winlink endpoint changes in its settings screen where account credentials are managed.');
                }
            }
        }
        $nntp = $options[CM_FIDO_NNTP_Settings::OPTION] ?? null;
        if ($nntp && !empty($nntp['tls_port']) && (empty($nntp['cert']) || empty($nntp['key']))) {
            throw new RuntimeException('Configure a local certificate and key before restoring an NNTP TLS listener.');
        }
        $before = array_column(self::configurationFindings($previous),'code');
        foreach (self::configurationFindings($options) as $issue) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This plain-text error is escaped by the web handler at output.
            if (!in_array($issue['code'],$before,true)) throw new RuntimeException($issue['message']);
        }
    }

    private static function hasWinlinkCredentials(): bool
    {
        if (get_option('cm_fido_winlink_schema')!=='3') return false;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current Winlink credential presence before allowing endpoint changes.
        $found = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE secret<>'' LIMIT 1",$wpdb->prefix.'cm_fido_winlink_accounts'));
        return $found!==null || $wpdb->last_error!=='';
    }

    private static function configurationFindings(array $options): array
    {
        $read = static fn(string $option): array => $options[$option] ?? (array)get_option($option,[]);
        $packet = array_replace(CM_FIDO_Packet_Mail_Settings::defaults(),$read(CM_FIDO_Packet_Mail_Settings::OPTION_NAME));
        $packet['port1'] += CM_FIDO_Packet_Mail_Settings::defaults()['port1'];
        $packet['port2'] += CM_FIDO_Packet_Mail_Settings::defaults()['port2'];
        return CM_FIDO_Config_Checks::inspect($read(CM_FIDO_Settings::OPTION_NAME),$packet,
            $read(CM_FIDO_KISS_Port_Settings::OPTION_NAME),$read('cm_fido_isp_settings'),$read('cm_fido_winlink'),[
                'partners'=>$read(CM_FIDO_Packet_Mail_Settings::FORWARDING_OPTION),
                'nodes'=>$read(CM_FIDO_Settings::NODES_OPTION_NAME),
                'routes'=>$read(CM_FIDO_Settings::ROUTES_OPTION_NAME),
                'nntp'=>$read(CM_FIDO_NNTP_Settings::OPTION),
                'aprs'=>$read(CM_FIDO_APRS::OPTION_NAME),
            ]);
    }

    public static function download(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::EXPORT);
        $json=wp_json_encode(self::document(),JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json)>self::MAX_BYTES) wp_die('Configuration backup could not be encoded within the 2 MB import limit.');
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="anything-goes-bbs-settings-'.gmdate('Ymd-His').'.json"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized JSON attachment encoded by wp_json_encode.
        echo $json."\n";
        exit;
    }

    public static function upload(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::PREVIEW);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload metadata is checked below against the actual uploaded file.
        $file = $_FILES['backup'] ?? [];
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK
            || (int)($file['size'] ?? 0)>self::MAX_BYTES || !is_uploaded_file($file['tmp_name'] ?? '')) {
            wp_die('Choose a valid backup JSON file up to 2 MB.');
        }
        $raw=file_get_contents($file['tmp_name'],false,null,0,self::MAX_BYTES+1);
        $doc=is_string($raw) ? json_decode($raw,true,24) : null;
        try { $sections=self::validate(is_array($doc)?$doc:[]); }
        catch (RuntimeException $e) { wp_die(esc_html($e->getMessage())); }
        $token=bin2hex(random_bytes(16));
        if (!set_transient('cm_fido_restore_'.$token,['sections'=>$sections,'before'=>self::fingerprint(),
            'administrator'=>get_current_user_id(),'created_utc'=>$doc['created_utc']],15*MINUTE_IN_SECONDS)) {
            wp_die('Unable to save the restore preview.');
        }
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
        if (!is_array($preview) || ($preview['administrator'] ?? 0)!==get_current_user_id() || !hash_equals((string)$preview['before'],self::fingerprint())) {
            wp_die('Restore preview expired or current settings changed. Upload the backup again.', '', ['response'=>409]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only keys in the validated, administrator-owned preview are accepted below.
        $requested=is_array($_POST['restore_sections'] ?? null) ? array_keys(wp_unslash($_POST['restore_sections'])) : [];
        $selected=array_values(array_intersect(array_keys($preview['sections']),$requested));
        if (!$selected) wp_die('Select at least one section to restore.');
        $changed=[];
        try { self::apply($preview['sections'],$selected,$changed,(string)$preview['before']); }
        catch (RuntimeException $e) {
            self::audit($preview,$selected,$changed,'failed');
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
        echo '<h2 id="bbs-config-backup">Configuration backup and selective restore</h2><p>Export station, port, routing and service settings. Keep the JSON private because it contains endpoints and routes. Credentials, access grants, local files and free-form forwarding commands stay on this station. Download a current copy before applying selected sections.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr(self::EXPORT).'">';
        wp_nonce_field(self::EXPORT);
        echo '<button class="button" type="submit">Download configuration backup</button></form>';
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr(self::PREVIEW).'">';
        wp_nonce_field(self::PREVIEW);
        echo '<p><label>Backup JSON <input type="file" name="backup" accept=".json,application/json" required></label> <button class="button" type="submit">Preview backup</button></p></form>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This flag only shows a status message on the already-authorized page.
        if (!empty($_GET['restore_done'])) echo '<p role="status">Selected settings were applied. Review configuration consistency and worker status.</p>';
        $audit = array_slice((array)get_option(self::AUDIT,[]),-5);
        if ($audit) {
            echo '<h3>Recent restore activity</h3><ul>';
            foreach (array_reverse($audit) as $entry) {
                echo '<li>'.esc_html($entry['at_utc'].' · Administrator #'.$entry['administrator']
                    .' · '.($entry['status'] ?? 'complete').' · '.implode(', ',$entry['selected'])).'</li>';
            }
            echo '</ul>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token selects a read-only preview.
        $token=is_string($_GET['restore_preview'] ?? null) ? sanitize_key(wp_unslash($_GET['restore_preview'])) : '';
        $preview=preg_match('/^[a-f0-9]{32}$/D',$token) ? get_transient('cm_fido_restore_'.$token) : false;
        if ($token==='' || !is_array($preview) || ($preview['administrator'] ?? 0)!==get_current_user_id()) return;
        echo '<h3>Backup comparison</h3><p>Source UTC: '.esc_html($preview['created_utc']).'. Select only the sections to apply. A changed current setting requires a new preview.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="'.esc_attr(self::APPLY).'"><input type="hidden" name="restore_token" value="'.esc_attr($token).'">';
        wp_nonce_field(self::APPLY);
        echo '<table class="widefat striped"><thead><tr><th>Restore</th><th>Section</th><th>Current values</th><th>Backup values</th></tr></thead><tbody>';
        $current=self::sections();
        foreach ($preview['sections'] as $group=>$values) {
            $before=wp_json_encode($current[$group] ?? [],JSON_PRETTY_PRINT);
            $registry = CM_FIDO_Config_Backup_Fields::registry();
            $projected = isset($registry[$group])
                ? CM_FIDO_Config_Backup_Fields::merge($current[$group] ?? [],$values,$registry[$group][2])
                : self::merge($current[$group] ?? [],$values);
            $after=wp_json_encode($projected,JSON_PRETTY_PRINT);
            if ($before===$after) continue;
            echo '<tr><td><input type="checkbox" aria-label="Restore '.esc_attr(str_replace('_',' ',$group)).'" name="restore_sections['.esc_attr($group).']" value="1"></td><th scope="row">'.esc_html(str_replace('_',' ',ucwords($group,'_'))).'</th><td><pre>'.esc_html((string)$before).'</pre></td><td><pre>'.esc_html((string)$after).'</pre></td></tr>';
        }
        echo '</tbody></table><p><button class="button button-primary" type="submit">Apply selected sections</button></p></form>';
    }
}
