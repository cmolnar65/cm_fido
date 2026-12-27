<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Shared allowlist for the private operator export and CLI report. */
final class CM_FIDO_AXIP_Partners
{
    public static function collect(array $targets): array
    {
        if (!$targets || count($targets)>100) throw new InvalidArgumentException('Choose 1 to 100 callsigns.');
        $bases = [];
        foreach ($targets as $call) {
            if (!preg_match('/^[a-z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/iD', $call)) throw new InvalidArgumentException('Invalid callsign.');
            $bases[] = strtoupper(explode('-', $call)[0]);
        }
        global $wpdb;
        $settings = get_option('cm_fido_packet_mail_config', []);
        $port = $settings['port1'] ?? [];
        $matches = static fn($call) => in_array(strtoupper(explode('-', trim($call))[0]), $bases, true);
        $pick = static fn($row, $keys) => array_intersect_key($row, array_flip(explode(' ', $keys)));
        $report = ['utc'=>gmdate('c'), 'requested'=>$targets, 'udp_ports'=>array_column($port['udp_ports'] ?? [], 'port'),
            'maps'=>[], 'partners'=>[], 'recovery'=>[]];
        foreach ($port['maps'] ?? [] as $map) {
            if (!$matches($map['callsign'] ?? '')) continue;
            $safe = $pick($map, 'enabled callsign address protocol port source_port no_update keepalive broadcast netrom_crosslink persistent_link');
            if (!preg_match('/^[a-z0-9.:%_-]+$/iD', $safe['address'] ?? '')) $safe['address'] = '[omitted]';
            $report['maps'][] = $safe;
        }
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $route) {
            $commands = [];
            $include = $matches($route['callsign']);
            foreach (preg_split('/[\r\n|]+/', $route['connect_script'] ?? '') as $line) {
                $line = strtoupper(trim($line));
                if ($line === '' || in_array($line[0], [';', '#'], true)) continue;
                if (preg_match('/^(?:C|CONNECT) +(?:\d{1,3} +)?([A-Z0-9]{1,6}(?:-\d{1,2})?)$/D', $line, $m)) {
                    $include = $include || $matches($m[1]);
                    $commands[] = $line;
                } elseif (preg_match('/^(?:BBS|SKIPPROMPT|TEXTFORWARDING|DELAY +\d{1,2}|MSGTYPE +[BPTR]{1,4})$/D', $line)) {
                    $commands[] = $line;
                } else {
                    $commands[] = str_starts_with($line, 'EXPECT ') ? 'EXPECT [omitted]' : '[omitted]';
                }
            }
            if ($include) $report['partners'][] = $pick($route, 'callsign enabled interval reverse_interval request_reverse send_new_without_poll fbb_blocked allow_binary use_b1 use_b2 netrom_mailbox times incoming_timeout prompt_timeout reverse_timeout retry_cooldown personal_only bulletins_by_distribution forward_received_bulletins') + ['script'=>$commands];
        }
        $table = $wpdb->prefix.'cm_fido_fbb_recovery';
        $previous = $wpdb->suppress_errors(true);
        $sql = "SELECT peer,record_type,state,resolution,COUNT(*) AS records,MIN(created_at) AS oldest_utc,MAX(updated_at) AS latest_utc
            FROM %i WHERE SUBSTRING_INDEX(peer,'-',1) IN (".implode(',',array_fill(0,count($bases),'%s')).")
            GROUP BY peer,record_type,state,resolution ORDER BY latest_utc DESC";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Report current recovery for validated callsigns. Only the number of %s placeholders varies and wpdb prepares every value.
        $report['recovery'] = $wpdb->get_results($wpdb->prepare($sql, $table, ...$bases), ARRAY_A);
        if ($wpdb->last_error) {
            $report['recovery'] = 'Recovery table unavailable';
        } else {
            $sql = "SELECT peer,record_type,state,CASE WHEN record_type='outbound' THEN frame_id ELSE '' END AS outbound_bid,
                created_at,updated_at FROM %i WHERE state<>'resolved' AND SUBSTRING_INDEX(peer,'-',1) IN ("
                .implode(',',array_fill(0,count($bases),'%s')).") ORDER BY updated_at DESC LIMIT 50";
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Report current recovery for validated callsigns. Only the number of %s placeholders varies and wpdb prepares every value.
            $report['unresolved_latest_50'] = $wpdb->get_results($wpdb->prepare($sql, $table, ...$bases), ARRAY_A);
        }
        $wpdb->suppress_errors($previous);
        $status = (array)get_option('cm_fido_packet_forwarding_status', []);
        $report['published_at'] = (int)($status['published_at'] ?? 0);
        foreach ($report['partners'] as &$partner) {
            $live = $status['partners'][$partner['callsign']] ?? [];
            $partner['live'] = $pick($live,'peer state window_open next_poll');
            $history = $status['history'][$live['peer'] ?? ''] ?? [];
            $partner['capability'] = $pick($history['capability'] ?? [],'advertised selected at');
            $partner['failures'] = array_map(static fn($failure)=>$pick($failure,'stage reason phase at'),
                array_slice($history['failures'] ?? [],-12));
        }
        unset($partner);
        return $report;
    }

    public static function download(): void
    {
        if (!current_user_can('manage_options')) wp_die('Administrator access required.', '', ['response'=>403]);
        check_admin_referer('cm_fido_axip_partners');
        $input = sanitize_textarea_field(wp_unslash($_POST['calls'] ?? ''));
        $calls = is_string($input) ? preg_split('/[\s,]+/',trim($input),-1,PREG_SPLIT_NO_EMPTY) : [];
        try {
            $data = self::collect($calls);
        } catch (InvalidArgumentException $error) {
            wp_die(esc_html($error->getMessage()), '', ['response'=>400]);
        }
        nocache_headers();
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="axip-partners.json"');
        echo wp_json_encode($data,JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) return;
        require_once dirname(__DIR__).'/worker/cm-fido-ax25-fbb-forwarder.php';
        $status = (array)get_option('cm_fido_packet_forwarding_status',[]);
        $fresh = abs(time()-(int)($status['published_at'] ?? 0)) <= 45;
        $port = get_option('cm_fido_packet_mail_config',[])['port1'] ?? [];
        $maps = array_column($port['maps'] ?? [],null,'callsign');
        $date = static fn($at)=>$at ? wp_date('Y-m-d H:i:s T',(int)$at) : '—';
        $targets = [];
        echo '<h2>AX/IP forwarding partners</h2><p>Windows use WordPress local time. Next poll includes the automatic cooldown. Queued mail can go sooner within the window. Link availability still applies.</p>';
        if (!$fresh) echo '<p>Worker status is stale or unavailable. Last observations are dated below.</p>';
        echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr>';
        foreach (['Partner / MAP','Forwarding window','Schedule eligibility','Next permitted poll','Configured','Last advertised / selected','Relay received bulletins','Recent failures and reviews'] as $title) {
            echo '<th>'.esc_html($title).'</th>';
        }
        echo '</tr></thead><tbody>';
        foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $route) {
            $call = $route['callsign'];
            $steps = CM_FIDO_AX25_FBB_Forwarder::connectSteps($route['connect_script'] ?? '');
            if (($steps['port'] ?? 0)>1 || empty($route['enabled'])) continue;
            $live = $status['partners'][$call] ?? [];
            $peer = $live['peer'] ?? ($steps['peer'] ?? '');
            $targets[] = $peer ?: $call;
            $history = $status['history'][$peer] ?? [];
            $cap = $history['capability'] ?? [];
            $windows = trim($route['times'] ?? '');
            $current = $fresh && isset($live['window_open']) && trim($live['windows'] ?? '')===$windows;
            $due = $current ? (int)($live['next_poll'] ?? 0) : 0;
            $eligibility = !$current ? 'Awaiting status' : (!$live['window_open'] ? 'Outside window'
                : (!$due ? 'Unavailable' : ($due<=time() ? 'Due now' : 'Window open')));
            $modes = [];
            if (!empty($steps['mbl'])) $modes[]='Text';
            elseif (!empty($route['allow_binary'])) {
                if (!empty($route['use_b1'])) $modes[]='B1';
                if (!empty($route['use_b2'])) $modes[]='B2';
            }
            $relay = !empty($route['forward_received_bulletins']) && empty($route['personal_only'])
                && !empty($route['fbb_blocked']) && str_contains($steps['types'] ?? '', 'B')
                && (!empty($route['bulletins_by_distribution']) || !empty($route['bulletin_routes']));
            echo '<tr>';
            foreach ([$call.' / '.($peer ?: '—'), $windows ?: 'All day',
                $eligibility.($current ? ' · '.$live['state'] : ''), $date($due),
                implode(' + ', $modes) ?: 'None', $cap ? $cap['advertised'].' / '.$cap['selected'].' · '.$date($cap['at']) : 'Unknown',
                $relay ? 'Allowed by route rules' : (empty($route['forward_received_bulletins']) ? 'Off' : 'Restricted by route')] as $value) {
                echo '<td>'.esc_html($value).'</td>';
            }
            echo '<td>';
            if (!empty($maps[$peer]['persistent_link']) && ($history['warned_at'] ?? 0)>time()-3600) {
                echo '<strong>Repeated poll reconnects. Review persistent link.</strong> ';
            }
            $failures = array_reverse($history['failures'] ?? []);
            if (!$failures) echo 'None recorded';
            else {
                echo '<details><summary>'.count($failures).' recent</summary>';
                foreach ($failures as $failure) {
                    echo '<p>'.esc_html(implode(' · ',array_filter([$date($failure['at']),$failure['stage'],$failure['phase'],$failure['reason']]))).'</p>';
                }
                echo '</details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<form action="'.esc_url(admin_url('admin-post.php')).'" method="post">';
        wp_nonce_field('cm_fido_axip_partners');
        echo '<input type="hidden" name="action" value="cm_fido_axip_partners">';
        echo '<p><label>Calls to export (includes sibling SSIDs) <input required class="regular-text" name="calls" value="'.esc_attr(implode(', ',array_unique($targets))).'"></label> ';
        echo '<button class="button">Download partner diagnostics (JSON)</button></p>';
        echo '<p>Private report includes MAP addresses, polling settings, filtered scripts, recovery counts and outstanding outbound BIDs. Review before sharing.</p></form>';
    }
}
