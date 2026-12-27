<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Read-only consistency checks for settings that cross service boundaries. */
final class CM_FIDO_Config_Checks
{
    public static function inspect(array $station, array $packet, array $ports, array $isp, array $winlink, array $related = []): array
    {
        $issues = [];
        $add = static function (string $code,string $message,string $target) use (&$issues): void {
            $issues[] = compact('code','message','target');
        };
        if (!empty($station['enable_packet_mail'])) {
            if (trim((string)($packet['nodecall'] ?? '')) === '') {
                $add('packet_identity','Packet Mail is on but NODECALL is blank. Set a station callsign before opening packet access.','cm-fido-packet-mail-settings');
            }
            $port2 = (array)($packet['port2'] ?? []);
            $listeners = [];
            foreach (['tcpport'=>'Telnet','fbbport'=>'FBB','sshprt'=>'SSH'] as $key=>$name) {
                $number = (int)($port2[$key] ?? 0);
                if ($key==='fbbport' && $number===0) continue;
                if ($number < 1 || $number > 65535) {
                    $add('port2_'.$key,$name.' listener port is missing or invalid.','cm-fido-packet-ports#bbs-port-2');
                } elseif (isset($listeners[$number])) {
                    $add('port2_collision',$name.' and '.$listeners[$number].' use TCP port '.$number.'. Assign distinct listeners.','cm-fido-packet-ports#bbs-port-2');
                } else $listeners[$number]=$name;
            }
            if (!empty($packet['convers_enabled']) && empty($packet['chat_enabled'])) {
                $add('convers_chat','Convers is enabled while Packet Chat is off. Enable Chat or disable Convers.','cm-fido-packet-mail-settings#bbs-chat');
            }
            if (!empty($packet['convers_enabled']) && trim((string)($packet['convers_host'] ?? '')) === '') {
                $add('convers_host','Convers is enabled without a host. Enter the local Convers host.','cm-fido-packet-mail-settings#bbs-chat');
            }
        }
        if (!empty($station['enable_packet_mail']) && !empty($packet['nodecall']) && !self::callsign((string)$packet['nodecall'])) {
            $add('packet_call_format','Enter a valid NODECALL with an optional SSID.','cm-fido-packet-mail-settings');
        }
        if (!empty($packet['convers_enabled']) && (!CM_FIDO_Packet_Mail_Settings::convers_peers((string)($packet['convers_peers'] ?? ''))
            || !CM_FIDO_Packet_Mail_Settings::convers_channels((string)($packet['convers_channels'] ?? '')))) {
            $add('convers_routes','Configure valid Convers peers and channel mappings.','cm-fido-packet-mail-settings#bbs-chat');
        }
        if (!empty($packet['chat_link_enabled']) && (empty($packet['chat_enabled'])
            || !CM_FIDO_Packet_Mail_Settings::chat_link_peers((string)($packet['chat_link_peers'] ?? '')))) {
            $add('chat_links','Enable Packet Chat and configure valid peer links before enabling Chat linking.','cm-fido-packet-mail-settings#bbs-chat');
        }
        if (empty($station['enable_packet_mail']) && array_filter($ports,static fn($port)=>!empty($port['enabled']))) {
            $add('packet_dependency','Enabled radio ports require Packet Mail. Enable Packet Mail or disable the saved radio cards.','cm-fido-settings#cm-fido-packet-mail');
        }
        $endpoints = [];
        foreach ($ports as $number=>$port) {
            if (!is_array($port) || empty($port['enabled'])) continue;
            $number = (int)$number;
            $target = 'cm-fido-packet-ports#bbs-port-'.$number;
            if ($number < 3 || (int)($port['portnum'] ?? 0) !== $number) {
                $add('radio_number_'.$number,'Enabled radio port '.$number.' has a reserved or mismatched logical number.',$target);
            }
            $host = trim((string)($port['host'] ?? ''));
            $tcp = (int)($port['tcpport'] ?? 0);
            $driver = $port['driver'] ?? 'kiss';
            $maximum = $driver==='vara'?65534:65535;
            if (!in_array($driver,['kiss','agw','vara','js8','js8net','js8modem'],true)
                || CM_FIDO_KISS_Port_Settings::endpoint($host)===null || $tcp<1 || $tcp>$maximum
                || ($driver==='js8modem' && !in_array($host,['127.0.0.1','::1'],true))) {
                $add('radio_endpoint_'.$number,'Enabled radio port '.$number.' has an incomplete host or TCP endpoint.',$target);
            } else {
                $endpoint = strtolower((string)($port['driver'] ?? '')).'|'.strtolower($host).'|'.$tcp.'|'.(string)($port['channel'] ?? '');
                if (isset($endpoints[$endpoint])) $add('radio_duplicate_'.$number,
                    'Radio ports '.$endpoints[$endpoint].' and '.$number.' use the same driver endpoint and channel.',$target);
                else $endpoints[$endpoint]=$number;
            }
            $digi = (int)($port['digiport'] ?? 0);
            if ($digi && ($digi===$number || empty($ports[$digi]['enabled']) || !empty($ports[$digi]['listen_only']))) {
                $add('radio_digi_'.$number,'Radio port '.$number.' references an unavailable digipeater transmit port.',$target);
            }
        }
        if (!empty($isp['enabled'])) {
            if (empty($station['enable_packet_mail'])) {
                $add('isp_packet','Internet mail requires Packet Mail and approved callsign mappings.','cm-fido-settings#cm-fido-packet-mail');
            }
            if (empty($isp['pop']['enabled']) && empty($isp['smtp']['enabled'])) {
                $add('isp_direction','Internet mail is enabled with neither POP nor SMTP enabled.','cm-fido-packet-mail-settings#cm-fido-isp-mail');
            }
            foreach (['pop'=>'POP','smtp'=>'SMTP'] as $direction=>$label) {
                if (!empty($isp[$direction]['enabled']) && CM_FIDO_KISS_Port_Settings::endpoint((string)($isp[$direction]['host'] ?? ''))===null) {
                    $add('isp_'.$direction,$label.' is enabled without a host.','cm-fido-packet-mail-settings#cm-fido-isp-mail');
                }
            }
        }
        foreach (['poll'=>'host','gateway'=>'gateway_host','sync'=>'sync_host'] as $feature=>$host) {
            if (!empty($winlink[$feature]) && trim((string)($winlink[$host] ?? ''))==='') {
                $add('winlink_'.$feature,'Winlink '.$feature.' is enabled without a host.','cm-fido-packet-mail-settings#bbs-winlink');
            }
        }
        self::routing($station,$packet,$ports,$related,$add);
        $nntp = (array)($related['nntp'] ?? []);
        if (!empty($nntp['tls_port']) && (empty($nntp['cert']) || empty($nntp['key']))) {
            $add('nntp_tls','Configure both certificate and key for the NNTP TLS listener.','cm-fido-packet-mail-settings#bbs-nntp');
        }
        $listeners = ['BinkP'=>(int)($station['binkp_port'] ?? 0)];
        if (!empty($station['enable_packet_mail'])) {
            foreach (['tcpport'=>'Telnet','fbbport'=>'FBB','sshprt'=>'SSH'] as $key=>$label) {
                $listeners[$label]=(int)($packet['port2'][$key] ?? 0);
            }
        }
        foreach (['port'=>'NNTP','tls_port'=>'NNTP TLS'] as $key=>$label) {
            $number = (int)($nntp[$key] ?? 0);
            if (!$number) continue;
            $matches = array_keys($listeners,$number,true);
            if ($matches) $add('listener_'.$key,$label.' shares TCP port '.$number.' with '.implode(', ',$matches).'. Check listener bind addresses before enabling it.','cm-fido-packet-mail-settings#bbs-nntp');
            $listeners[$label]=$number;
        }
        $aprs = (array)($related['aprs'] ?? []);
        if (!empty($aprs['enabled'])) {
            if (empty($station['enable_packet_mail'])) $add('aprs_packet','Enable Packet Mail before using APRS.','cm-fido-aprs');
            foreach (['receive_ports','message_ports','weather_ports','is_uplink','is_downlink'] as $field) {
                foreach ((array)($aprs[$field] ?? []) as $number) {
                    if ((int)$number===1 && !empty($packet['port1']['config_enabled'])) continue;
                    if (!in_array($ports[$number]['driver'] ?? '',['kiss','agw'],true) || empty($ports[$number]['enabled'])
                        || (in_array($field,['message_ports','weather_ports','is_downlink'],true) && !empty($ports[$number]['listen_only']))) {
                        $add('aprs_'.$field.'_'.$number,'APRS references a disabled or incompatible port. Check the selected receive and transmit ports.','cm-fido-aprs');
                    }
                }
            }
        }
        return $issues;
    }

    private static function routing(array $station,array $packet,array $ports,array $related,callable $add): void
    {
        $port1 = (array)($packet['port1'] ?? []);
        $maps = [];
        foreach ((array)($port1['maps'] ?? []) as $index=>$map) {
            if (empty($map['enabled']) || (empty($map['callsign']) && empty($map['address']))) continue;
            $call = strtoupper((string)($map['callsign'] ?? ''));
            if (!self::callsign($call) || CM_FIDO_KISS_Port_Settings::endpoint((string)($map['address'] ?? ''))===null
                || !in_array($map['protocol'] ?? '',['','UDP','TCP-Master','TCP-Slave'],true)) {
                $add('map_'.$index,'Review AX/IP MAP row '.((int)$index+1).' for its callsign, host and transport.','cm-fido-packet-ports#bbs-port-1');
                continue;
            }
            $call = preg_replace('/-0$/D','',$call);
            if (isset($maps[$call])) $add('map_duplicate_'.$index,'More than one enabled AX/IP MAP uses '.$call.'. Keep a single route for that peer.','cm-fido-packet-ports#bbs-port-1');
            $maps[$call]=true;
        }
        if (!empty($related['partners'])) require_once dirname(__DIR__).'/worker/cm-fido-ax25-fbb-forwarder.php';
        foreach ((array)($related['partners'] ?? []) as $key=>$partner) {
            if (empty($partner['enabled'])) continue;
            $target = 'cm-fido-packet-forwarding';
            $call = strtoupper((string)($partner['callsign'] ?? $partner['to_call'] ?? ''));
            $label = self::callsign($call)?$call:'a configured partner';
            if (empty($station['enable_packet_mail']) || !self::callsign($call)) {
                $add('fbb_dependency_'.$key,'Enable Packet Mail and verify the approved callsign for '.$label.'.',$target);
                continue;
            }
            $script = (string)($partner['connect_script'] ?? '');
            preg_match_all('/^\s*TIMES +([0-9]{4})/mi',$script,$bands);
            $samples = array_values(array_unique(array_map('intval',$bands[1])));
            foreach ($samples ?: [null] as $sample) {
                $steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps($script,$sample);
                if ($steps===null) {
                    $add('fbb_script_'.$key,'Review the connect script and time bands for '.$label.'.',$target);
                    break;
                }
                // A blank connect script also supports inbound-only partners.
                if (trim($script)==='') continue;
                $port = (int)$steps['port'];
                $peer = preg_replace('/-0$/D','',$steps['peer'] ?: $call);
                if ($port<=1 && (empty($port1['config_enabled']) || !isset($maps[$peer]))) {
                    $add('fbb_axip_'.$key,'Set an enabled Port 1 MAP for the outbound route to '.$label.'.',$target);
                    break;
                }
                if ($port>1 && (empty($ports[$port]['enabled']) || !empty($ports[$port]['listen_only'])
                    || !in_array($ports[$port]['driver'] ?? '',['kiss','agw','vara'],true) || !empty($partner['netrom_mailbox']))) {
                    $add('fbb_radio_'.$key,'Select an enabled transmit-capable KISS, AGW or VARA port for '.$label.' and disable NET/ROM mailbox mode for RF.',$target);
                    break;
                }
            }
            foreach (preg_split('/\r\n|\r|\n/',(string)($partner['times'] ?? '')) ?: [] as $window) {
                if ($window!=='' && !preg_match('/^([01][0-9]|2[0-3])[0-5][0-9]-([01][0-9]|2[0-3])[0-5][0-9]$/D',trim($window))) {
                    $add('fbb_window_'.$key,'Fix the forwarding time window for '.$label.'.',$target);
                    break;
                }
            }
        }
        $nodes = (array)($related['nodes'] ?? []);
        $seen = [];
        foreach ((array)($related['routes'] ?? []) as $index=>$route) {
            if (isset($route['enabled']) && !$route['enabled']) continue;
            $type = (string)($route['match_type'] ?? '');
            $match = strtolower((string)($route['match_value'] ?? ''));
            $signature = $type.':'.$match;
            $next = (string)($route['next_hop'] ?? '');
            $validMatch = match ($type) {
                'exact'=>self::ftnAddress($match),
                'net'=>preg_match('/^[0-9]{1,5}:[0-9]{1,5}$/D',$match)===1,
                'zone'=>preg_match('/^[0-9]{1,5}$/D',$match)===1,
                'default'=>$match==='',
                default=>false,
            };
            try {
                $endpoint = !empty($nodes[$next]['enabled']) ? CM_FIDO_BinkP_Client::resolve_endpoint($nodes[$next],$next) : [];
            } catch (RuntimeException $error) {
                $endpoint = [];
            }
            if (!$validMatch || isset($seen[$signature]) || empty($endpoint['host'])) {
                $add('ftn_route_'.$index,'Review the Netmail route for its match, uniqueness and enabled BinkP next hop with a usable endpoint.','cm-fido-settings#cm-fido-outbound-routes');
            }
            $seen[$signature]=true;
        }
    }

    public static function callsign(string $value): bool
    {
        return preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/iD',$value)===1;
    }

    public static function ftnAddress(string $value): bool
    {
        return preg_match('/^[0-9]{1,5}:[0-9]{1,5}\/[0-9]{1,5}(?:\.[0-9]{1,5})?(?:@[a-z0-9.-]+)?$/iD',$value)===1;
    }

    public static function current(): array
    {
        $packet = (array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        return self::inspect((array)get_option(CM_FIDO_Settings::OPTION_NAME,[]),
            $packet + CM_FIDO_Packet_Mail_Settings::defaults(),
            CM_FIDO_KISS_Port_Settings::ports(),(array)get_option('cm_fido_isp_settings',[]),
            (array)get_option('cm_fido_winlink',[]), [
                'partners'=>CM_FIDO_Packet_Mail_Settings::forwarding_partners(),
                'nodes'=>(array)get_option(CM_FIDO_Settings::NODES_OPTION_NAME,[]),
                'routes'=>(array)get_option(CM_FIDO_Settings::ROUTES_OPTION_NAME,[]),
                'nntp'=>(array)get_option(CM_FIDO_NNTP_Settings::OPTION,[]),
                'aprs'=>(array)get_option(CM_FIDO_APRS::OPTION_NAME,[]),
            ]);
    }

    public static function render(): void
    {
        echo '<h2 id="bbs-config-checks">Configuration consistency</h2><p>Read-only checks of saved settings. Review each finding before enabling a service.</p>';
        $issues = self::current();
        if (!$issues) { echo '<p>No checked conflicts found. This does not verify live connections.</p>'; return; }
        echo '<ul>';
        foreach ($issues as $issue) {
            $parts = explode('#',$issue['target'],2);
            $url = admin_url('admin.php?page='.$parts[0]).(isset($parts[1])?'#'.$parts[1]:'');
            echo '<li>'.esc_html($issue['message']).' <a href="'.esc_url($url).'">Review setting</a></li>';
        }
        echo '</ul>';
    }
}
