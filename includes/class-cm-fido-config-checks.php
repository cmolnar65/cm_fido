<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Read-only consistency checks for settings that cross service boundaries. */
final class CM_FIDO_Config_Checks
{
    public static function inspect(array $station, array $packet, array $ports, array $isp, array $winlink): array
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
            if ($host==='' || $tcp<1 || $tcp>65535) {
                $add('radio_endpoint_'.$number,'Enabled radio port '.$number.' has an incomplete host or TCP endpoint.',$target);
            } else {
                $endpoint = strtolower((string)($port['driver'] ?? '')).'|'.strtolower($host).'|'.$tcp.'|'.(string)($port['channel'] ?? '');
                if (isset($endpoints[$endpoint])) $add('radio_duplicate_'.$number,
                    'Radio ports '.$endpoints[$endpoint].' and '.$number.' use the same driver endpoint and channel.',$target);
                else $endpoints[$endpoint]=$number;
            }
            $digi = (int)($port['digiport'] ?? 0);
            if ($digi && ($digi===$number || empty($ports[$digi]['enabled']))) {
                $add('radio_digi_'.$number,'Radio port '.$number.' references an unavailable digipeater transmit port.',$target);
            }
        }
        if (!empty($isp['enabled'])) {
            if (empty($isp['pop']['enabled']) && empty($isp['smtp']['enabled'])) {
                $add('isp_direction','Internet mail is enabled with neither POP nor SMTP enabled.','cm-fido-packet-mail-settings#cm-fido-isp-mail');
            }
            foreach (['pop'=>'POP','smtp'=>'SMTP'] as $direction=>$label) {
                if (!empty($isp[$direction]['enabled']) && trim((string)($isp[$direction]['host'] ?? ''))==='') {
                    $add('isp_'.$direction,$label.' is enabled without a host.','cm-fido-packet-mail-settings#cm-fido-isp-mail');
                }
            }
        }
        foreach (['poll'=>'host','gateway'=>'gateway_host','sync'=>'sync_host'] as $feature=>$host) {
            if (!empty($winlink[$feature]) && trim((string)($winlink[$host] ?? ''))==='') {
                $add('winlink_'.$feature,'Winlink '.$feature.' is enabled without a host.','cm-fido-packet-mail-settings#bbs-winlink');
            }
        }
        return $issues;
    }

    public static function current(): array
    {
        $packet = (array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        return self::inspect((array)get_option(CM_FIDO_Settings::OPTION_NAME,[]),
            $packet + CM_FIDO_Packet_Mail_Settings::defaults(),
            CM_FIDO_KISS_Port_Settings::ports(),(array)get_option('cm_fido_isp_settings',[]),
            (array)get_option('cm_fido_winlink',[]));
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
