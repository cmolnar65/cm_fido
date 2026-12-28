<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Station options with portable values, grouped by the settings screens that own them. */
final class CM_FIDO_Config_Backup_Fields
{
    private const BOOL = 'boolean';
    private const TEXT = 'text';
    private const HOST = 'host';
    private const PORT = [1,65535];

    public static function registry(): array
    {
        $bool = self::BOOL;
        $text = self::TEXT;
        $host = self::HOST;
        $port = self::PORT;
        $switches = static fn(string $names): array => array_fill_keys(explode(' ',$names),$bool);
        $texts = static fn(string $names): array => array_fill_keys(explode(' ',$names),$text);
        $station = $switches('enable_packet_mail js8_psk_reporter ip_gateway_enabled housekeeping_enabled')
            + $texts('binkp_hostname binkp_phn ndl_capabilities ip_gateway_address ip_gateway_neighbors')
            + ['binkp_port'=>$port,'binkp_session_files'=>[1,100],'js8_psk_interval'=>[1,1440]];
        foreach (['ftn_retention_messages','ftn_retention_days','log_retention_days','spool_retention_days'] as $name) {
            $station[$name]=[0,10000000];
        }
        $packet = array_diff_key(CM_FIDO_Packet_Mail_Settings::defaults(),
            array_flip(['nodecall','nodealias','mapcomment','ctext','idmsg','infomsg','sysop_call','port1','port2']));
        foreach ($packet as $name=>$default) {
            $packet[$name] = is_int($default) ? ($default<=1?$bool:[0,10000000]) : $text;
        }
        // Fields whose default happens to be 0 or 1 can still accept other numbers.
        foreach (['bbs_appl_no','chat_appl_no','packet_retention_messages','packet_retention_days','bid_retention_days',
            'nts_closed_retention_days','nts_unresolved_retention_days','packet_non_delivery_wait_days','delivery_retention_days'] as $name) {
            $packet[$name]=[0,10000000];
        }
        $map = $switches('enabled no_update broadcast netrom_crosslink persistent_link allow_transit diagnostics')
            + ['callsign'=>'call','address'=>$host,'protocol'=>['choices'=>['','UDP','TCP-Master','TCP-Slave']],
                'port'=>'optional_port','source_port'=>'optional_port','keepalive'=>'optional_interval'];
        $axip = $switches('config_enabled mheard auto_add_map auto_add_quiet dont_check_source_call allow_inp3 enable_inp3 netrom_transit prefer_inp3_routes auto_connect')
            + $texts('port_id type quality maxframe frack paclen resptime retries unproto bcall')
            + ['reconnect_delay'=>[10,86400],'nodes_gap'=>[1,60],'nodes_min_quality'=>[85,255],
                'nodes_min_lifetime'=>[0,4499],'minqual'=>['list'=>$text],'broadcasts'=>['list'=>$text],
                'maps'=>['list'=>['object'=>$map]],'udp_ports'=>['list'=>['object'=>['port'=>'optional_port','ipv6'=>$bool]]]];
        $radio = $switches('enabled listen_only apply_kiss_settings fulldup enable_unproto enable_digipeating beacon_mail beacon_id radio_log_enabled radio_log_rx radio_log_tx radio_log_overheard radio_log_content radio_log_events js8_rx_protection js8_console_local_time js8_auto_enabled js8_allcall js8_allcall_call js8_allcall_msgs js8_auto_reply js8_auto_query_reply js8_weather_reply js8_mail js8_auto_pickup js8_mail_ack js8_microblog_receive js8_microblog_announce js8_microblog_direct_reply js8_microblog_group_reply js8_microblog_share_other vara_inbound')
            + ['id'=>$text,'host'=>$host,'driver'=>['choices'=>['kiss','agw','vara','js8','js8net','js8modem']],
                'unproto'=>'unproto','digiflag'=>[-1,1],'radio_log_days'=>[0,3650],'id_interval'=>['optional'=>[0,1440]],
                'js8_recovery_minutes'=>[1,1440],'js8_ack_window_minutes'=>[1,60],
                'js8_heartbeat_interval'=>[0,1440],'js8_history_hours'=>[1,168],'js8_rx_protection_slots'=>[1,12],
                'js8_tune_seconds'=>[5,30],'js8_guest_days'=>[1,30],'js8_guest_limit'=>[1,100],
                'js8_allcall_cooldown'=>[1,1440],'js8_allcall_age'=>[1,1440],
                'js8_microblog_group'=>$text,'js8_modem_groups'=>['list'=>$text],
                'js8_band_presets'=>['map'=>[100000,1000000000],'key'=>'band'],
                'js8_station_info'=>$text,'js8_station_status'=>$text,'js8_weather_location'=>$text,
                'vara_call'=>'call','vara_bandwidth'=>['choices'=>[500,2300,2750]],'vara_interlock'=>[1,255]];
        foreach (CM_FIDO_KISS_Port_Settings::numberFields() as $name=>[, $min,$max,,$step]) {
            $radio[$name]=[$min,$max,$step];
        }
        $node = $switches('enabled auto_add_echo_areas zmh_only') + ['address'=>'ftn','endpoint_host'=>$host,
            'endpoint_port'=>$port,'poll_minutes'=>[0,525600],'areafix_name'=>$text];
        $route = ['id'=>$text,'match_type'=>['choices'=>['exact','net','zone','default']], 'match_value'=>$text,
            'next_hop'=>'ftn','message_address'=>'ftn','enabled'=>$bool];
        $partner = $switches('enabled request_reverse send_new_without_poll netrom_mailbox fbb_blocked personal_only bulletins_by_distribution forward_received_bulletins forward_nts nts_pickup_only allow_binary use_b1 use_b2 ctrl_z wp_send')
            + $texts('to_calls at_callsign times bulletin_areas hierarchical_routes hr_routes bbs_ha wp_destination wp_callsigns')
            + ['callsign'=>'call','to_call'=>'call','connect_script'=>'fbb_script','interval'=>[60,604800],'reverse_interval'=>[60,604800],
                'max_block'=>[1,65535],'prompt_timeout'=>[0,3600],'reverse_timeout'=>[0,3600],
                'retry_cooldown'=>[30,86400],'incoming_timeout'=>[1,3600],'delivery_retention_days'=>['optional'=>[0,36500]]];
        $isp = ['enabled'=>$bool,'send_calls'=>['list'=>'call']];
        $isp['smtp'] = ['object'=>$switches('enabled') + ['host'=>$host,'port'=>'optional_port',
            'from'=>'email','tls'=>['choices'=>['','starttls','implicit']]]];
        $isp['pop'] = ['object'=>$switches('enabled shared delete') + ['host'=>$host,'port'=>'optional_port',
            'recipient'=>'call','delivery_header'=>['choices'=>['','delivered-to','x-original-to','envelope-to']],
            'routes'=>['map'=>'call','key'=>'email']]];
        $winlink = $switches('poll outbound redirect tls gateway gateway_tls relay_fallback sync sync_tls')
            + ['rms_call'=>'call','host'=>$host,'port'=>$port,'gateway_host'=>$host,'gateway_port'=>$port,
                'gateway_call'=>'call','relay_host'=>$host,'relay_port'=>$port,'sync_host'=>$host,'sync_port'=>$port];
        $nntp = ['port'=>[0,65535],'tls_port'=>[0,65535],'bind'=>'ip','tls_bind'=>'ip','echo_enabled'=>$bool];
        foreach (['packet_excluded','fidonet_excluded','packet_read_only','fidonet_read_only'] as $name) {
            $nntp[$name]=['list'=>[1,PHP_INT_MAX]];
        }
        $aprs = $switches('enabled weather_enabled beacon_enabled is_enabled is_ipv4_only is_associated_position is_beacon_enabled is_weather_enabled')
            + $texts('weather_latitude weather_longitude beacon_latitude beacon_longitude beacon_symbol beacon_comment is_filter')
            + ['callsign'=>'call','is_host'=>$host,'is_port'=>$port,'history_days'=>[1,365],
                'mail_notice_port'=>[0,255],'is_downlink_paths'=>['map'=>'unproto','key'=>'port'],
                'beacon_ports'=>['map'=>['object'=>['interval'=>[5,1440],'path'=>'unproto']],'key'=>'port']];
        foreach (['weather_interval','is_beacon_interval','is_weather_interval'] as $name) $aprs[$name]=[5,1440];
        foreach (['receive_ports','weather_ports','message_ports','is_uplink','is_downlink'] as $name) $aprs[$name]=['list'=>[1,255]];
        return [
            'station_services'=>[CM_FIDO_Settings::OPTION_NAME,'',['object'=>$station]],
            'packet_services'=>[CM_FIDO_Packet_Mail_Settings::OPTION_NAME,'',['object'=>$packet]],
            'axip_ports_and_maps'=>[CM_FIDO_Packet_Mail_Settings::OPTION_NAME,'port1',['object'=>$axip]],
            'terminal_services'=>[CM_FIDO_Packet_Mail_Settings::OPTION_NAME,'port2',
                ['object'=>$switches('logging mheard close_on_disconnect web_terminal cms')+['port_id'=>$text,'cmscall'=>'call','maxsessions'=>[1,255]]]],
            'radio_ports'=>[CM_FIDO_KISS_Port_Settings::OPTION_NAME,'',['map'=>['object'=>$radio],'key'=>'radio']],
            'binkp_nodes'=>[CM_FIDO_Settings::NODES_OPTION_NAME,'',['map'=>['object'=>$node],'key'=>'ftn']],
            'netmail_routes'=>[CM_FIDO_Settings::ROUTES_OPTION_NAME,'',['list'=>['object'=>$route]]],
            'forwarding_partners'=>[CM_FIDO_Packet_Mail_Settings::FORWARDING_OPTION,'',['map'=>['object'=>$partner],'key'=>'partner']],
            'internet_mail'=>['cm_fido_isp_settings','',['object'=>$isp]],
            'winlink'=>['cm_fido_winlink','',['object'=>$winlink]],
            'nntp'=>[CM_FIDO_NNTP_Settings::OPTION,'',['object'=>$nntp]],
            'aprs'=>[CM_FIDO_APRS::OPTION_NAME,'',['object'=>$aprs]],
            'terminal_guide'=>[CM_FIDO_Terminal_Guide::OPTION,'',['object'=>[
                'enabled'=>$bool,'theme'=>['choices'=>['classic','amber','green']],
            ]]],
            'file_service'=>['cm_fido_files_settings','',['object'=>[
                'enabled'=>$bool,'max_mib'=>[1,1024],'wildcard_replaces'=>$bool,
            ]]],
        ];
    }

    /** Project allowlisted fields on export and reject unknown fields on import. */
    public static function field(mixed $value,mixed $rule,bool $import): mixed
    {
        if (is_array($rule) && isset($rule['object'])) {
            if (!is_array($value)) throw new RuntimeException('Expected a settings object.');
            $allowed = $rule['object'];
            if ($import && array_diff_key($value,$allowed)) throw new RuntimeException('Backup contains an unsupported field.');
            $result = [];
            foreach (array_intersect_key($value,$allowed) as $key=>$entry) {
                if (!$import && $allowed[$key]==='fbb_script' && !self::portableScript($entry)) continue;
                $result[$key]=self::field($entry,$allowed[$key],$import);
            }
            return $result;
        }
        if (is_array($rule) && (isset($rule['list']) || isset($rule['map']))) {
            if (!is_array($value) || count($value)>1000 || (isset($rule['list']) && !self::isList($value))) {
                throw new RuntimeException('Invalid settings list.');
            }
            $result = [];
            foreach ($value as $key=>$entry) {
                if (isset($rule['map']) && !self::validKey((string)$key,$rule['key'])) {
                    throw new RuntimeException('Invalid settings record identifier.');
                }
                $result[$key]=self::field($entry,$rule['map'] ?? $rule['list'],$import);
            }
            return $result;
        }
        if (!$import) return is_scalar($value) || $value===null?$value:'';
        if (is_array($rule)) {
            if (isset($rule['choices']) && in_array($value,$rule['choices'],true)) return $value;
            if (isset($rule['optional'])) {
                return $value===null || $value===''?$value:self::field($value,$rule['optional'],true);
            }
            if (isset($rule[0]) && (is_int($value) || (is_string($value) && preg_match('/^-?[0-9]{1,12}$/D',$value)))
                && $value>=$rule[0] && $value<=$rule[1] && (int)$value%($rule[2] ?? 1)===0) return $value;
            throw new RuntimeException('Backup includes an invalid value or number out of range.');
        }
        if ($rule===self::BOOL && in_array($value,[0,1,true,false,'0','1'],true)) return $value;
        if (is_string($value) && strlen($value)<=32768 && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value)) {
            $valid = match ($rule) {
                self::TEXT=>!preg_match('/<\/?[a-z][^>]*>/i',$value),
                self::HOST=>$value==='' || CM_FIDO_KISS_Port_Settings::endpoint($value)!==null,
                'ip'=>filter_var($value,FILTER_VALIDATE_IP)!==false,
                'call'=>$value==='' || CM_FIDO_Config_Checks::callsign($value),
                'ftn'=>$value==='' || CM_FIDO_Config_Checks::ftnAddress($value),
                'email'=>$value==='' || is_email($value),
                'unproto'=>CM_FIDO_KISS_Port_Settings::parseUnproto($value)!==null,
                'fbb_script'=>self::portableScript($value),
                'optional_port'=>$value==='' || self::field($value,self::PORT,true)!==null,
                'optional_interval'=>$value==='' || self::field($value,[1,86400],true)!==null,
                default=>false,
            };
            if ($valid) return $value;
        }
        if (in_array($rule,['optional_port','optional_interval'],true) && is_int($value)) {
            self::field((string)$value,$rule,true);
            return $value;
        }
        throw new RuntimeException('Backup includes a value with an invalid format.');
    }

    /** Only protocol navigation statements can travel in a backup. Free-form commands may carry passwords. */
    private static function portableScript(mixed $value): bool
    {
        if (!is_string($value) || strlen($value)>2048) return false;
        foreach (preg_split('/[\r\n|]+/',$value) ?: [] as $line) {
            $line = trim($line);
            if ($line==='' || preg_match('/^(?:BBS|TEXTFORWARDING|SKIPPROMPT|MSGTYPE +[BPTR]{1,4}|DELAY +[0-9]{1,2}|TIMES +[0-9]{4}[- ][0-9]{4})$/iD',$line)) continue;
            if (preg_match('/^C(?:ONNECT)? +(?:[0-9]{1,3} +)?(\S+)$/iD',$line,$match)
                && CM_FIDO_Config_Checks::callsign($match[1])) continue;
            return false;
        }
        return true;
    }

    private static function validKey(string $key,string $rule): bool
    {
        return match ($rule) {
            'radio'=>ctype_digit($key) && (int)$key>=3 && (int)$key<=255,
            'port'=>ctype_digit($key) && (int)$key>=1 && (int)$key<=255,
            'ftn'=>CM_FIDO_Config_Checks::ftnAddress($key),
            'partner'=>ctype_digit($key) || (str_starts_with($key,'bpq:') && CM_FIDO_Config_Checks::callsign(substr($key,4))),
            'email'=>(bool)is_email($key),
            'band'=>preg_match('/^[a-z0-9][a-z0-9._-]{0,15}$/D',$key)===1,
            default=>false,
        };
    }

    /** PHP 8.0 and WordPress 6.2 do not provide array_is_list(). */
    private static function isList(array $values): bool
    {
        $next = 0;
        foreach ($values as $key => $_) {
            if ($key !== $next++) return false;
        }
        return true;
    }

    /** Lists replace their portable values. Records retain credentials and local bindings by key. */
    public static function merge(array $current,array $backup,array $rule): array
    {
        if (isset($rule['list'])) return $backup;
        foreach ($backup as $key=>$value) {
            $child = $rule['object'][$key] ?? $rule['map'] ?? null;
            $current[$key] = is_array($value) && is_array($child)
                ? self::merge((array)($current[$key] ?? []),$value,$child) : $value;
        }
        return $current;
    }
}
