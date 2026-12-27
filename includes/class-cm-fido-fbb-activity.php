<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Read the retained AX/IP JSONL only when an administrator requests a window. */
final class CM_FIDO_FBB_Activity
{
    public const WINDOWS = [15=>'15 minutes', 30=>'30 minutes', 90=>'90 minutes', 360=>'6 hours', 1440=>'24 hours', 10080=>'7 days'];
    private const METRICS = [
        'packet_fbb_outbound_session_started'=>'Starts',
        'packet_fbb_outbound_mailbox_ready'=>'Ready',
        'packet_fbb_outbound_session_failed'=>'Failures',
        'packet_fbb_inbound_message_committed'=>'RX committed',
        'packet_fbb_bulletin_tossed'=>'RX bulletins',
        'packet_fbb_outbound_message_accepted'=>'TX accepted',
        'packet_fbb_outbound_message_finished'=>'TX confirmed',
        'packet_fbb_duplicate_rejected'=>'RX duplicates',
        'packet_fbb_outbound_duplicate_skipped'=>'TX duplicates',
        'packet_fbb_reverse_fq_received'=>'Reverse done',
        'packet_fbb_reverse_completed'=>'Reverse done',
        'axip_outbound_review_required'=>'Review',
        'packet_fbb_direct_mailbox'=>'Direct SID',
        'packet_fbb_configuration_warning'=>'Warnings',
        'packet_fbb_outbound_disabled'=>'Warnings',
        'packet_fbb_offer_released'=>'Offers released',
        'ax25_link_connected'=>'AX.25 connected',
        'ax25_link_initiation_exhausted'=>'AX.25 exhausted',
        'ax25_link_initiation_send_failed'=>'AX.25 send errors',
        'ax25_link_initiation_retry'=>'AX.25 retries',
        'ax25_link_disconnected'=>'AX.25 disconnected',
        'axip_tcp_connected'=>'TCP connected',
        'axip_tcp_connect_failed'=>'TCP failed',
        'axip_tcp_disconnected'=>'TCP disconnected',
        'packet_fbb_connection_retry_backoff'=>'Connection cooldowns',
        'packet_fbb_queued_retry_backoff'=>'Delivery cooldowns',
    ];

    public static function read(string $path, int $minutes, int $now, string $partner = ''): array
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read a bounded section of the live journal through a seekable local descriptor.
        $stream = @fopen($path, 'rb');
        if (!$stream) throw new RuntimeException('AX/IP log unavailable. Check the worker log path and permissions.');
        $size = fstat($stream)['size'];
        $offset = max(0, $size - 64 * 1024 * 1024);
        if ($offset) {
            fseek($stream, $offset);
            fgets($stream, 65536);
        }
        $rows = $recent = $seen = $network = [];
        $first = null;
        $limited = false;
        while (ftell($stream) < $size && ($line = fgets($stream, 65536)) !== false) {
            $e = json_decode($line, true, 12);
            if (!is_string($e['time'] ?? null) || !is_string($e['event'] ?? null)) continue;
            $at = strtotime($e['time']);
            if (!$at || $at > $now) continue;
            $first ??= $at;
            $metric = self::METRICS[$e['event']] ?? '';
            $peer = $e['peer'] ?? '';
            if (($partner !== '' && $partner !== $peer) || $at < $now - 60 * $minutes || !is_string($peer)
                || !preg_match('/^[A-Z0-9-]{1,16}$/D', $peer)) continue;
            $nodes = self::nodesEvent($e,$at);
            if ($nodes !== null) {
                $network[] = $nodes;
                if (count($network)>200) array_shift($network);
            }
            if (!$metric) continue;
            if ($metric === 'TX confirmed' && ($e['result'] ?? '') !== 'forwarded') continue;
            if (!isset($rows[$peer]) && count($rows) >= 512) {
                $limited = true;
                continue;
            }
            $row = &$rows[$peer];
            $row[$metric] = ($row[$metric] ?? 0) + 1;
            $row['Last event'] = max($at,$row['Last event'] ?? 0);
            if (in_array($metric,['AX.25 connected','TCP connected','Ready','TX confirmed','RX committed'],true)) {
                if (($row['Last failure'] ?? 0)>($row['Last success'] ?? 0)) $row['Last recovery']=$at;
                $row['Last success'] = max($at,$row['Last success'] ?? 0);
            }
            if (in_array($metric,['Failures','AX.25 exhausted','TCP failed','AX.25 send errors','Review'],true)) {
                $row['Last failure'] = max($at,$row['Last failure'] ?? 0);
            }
            if ($metric === 'Starts' && !empty($e['coalesced'])) {
                $row['Merged'] = ($row['Merged'] ?? 0) + 1;
            }
            if ($metric === 'TX confirmed' && ($e['message_type'] ?? '') === 'B') {
                $metric = 'TX bulletins';
                $row[$metric] = ($row[$metric] ?? 0) + 1;
            }
            $bid = (string)($e['bid'] ?? '');
            if ($metric === 'TX duplicates' && $bid !== '') {
                // Different forwarding partners can legitimately receive the same offer.
                $key = (($e['partner'] ?? '') ?: $peer) . '/' . strtoupper($bid);
                if (isset($seen[$key])) {
                    $metric = 'Repeat skips';
                    $row[$metric] = ($row[$metric] ?? 0) + 1;
                } elseif (count($seen) < 16384) $seen[$key] = true;
                else $limited = true;
            }
            unset($row);
            if (in_array($metric, ['Starts','Ready','RX committed','TX accepted'], true)) continue;
            $recent[] = [gmdate('Y-m-d H:i:s', $at), $peer, $metric, $bid, $e['area'] ?? '',
                $e['transport'] ?? '', $e['phase'] ?? '', $e['diagnostic'] ?? $e['sid_reason'] ?? $e['reason'] ?? $e['advertised_mode'] ?? ''];
            if (count($recent) > 100) array_shift($recent);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read a bounded section of the live journal through a seekable local descriptor.
        fclose($stream);
        ksort($rows);
        return compact('rows','recent','first','limited','network');
    }

    private static function nodesEvent(array $event,int $at): ?array
    {
        $type=$event['event'];
        $part=(int)($event['fragment'] ?? 0);
        $total=(int)($event['fragments'] ?? 0);
        $state = match ($type) {
            'netrom_nodes_received'=>'NODES received',
            'netrom_nodes_broadcast_failed'=>'Fragment submission failed',
            'netrom_nodes_broadcast_sent'=>$part>0 && $part===$total ? 'Table submitted' : 'Fragment submitted',
            'netrom_nodes_schedule'=>'Schedule changed',
            'netrom_route_changed'=>'Route changed',
            default=>'',
        };
        if ($state==='') return null;
        $detail='';
        if ($type==='netrom_route_changed') {
            $detail=($event['destination'] ?? '').' · '.($event['change'] ?? '').' · '.($event['before'] ?? '—').' → '.($event['after'] ?? '—');
        } elseif ($type==='netrom_nodes_schedule') {
            $next=(int)($event['next'] ?? 0);
            $detail=($event['state'] ?? '').($next ? ' · next '.gmdate('H:i:s',$next).' UTC' : '');
            if (!empty($event['remaining'])) $detail.=' · '.(int)$event['remaining'].' outstanding';
            if (!empty($event['delayed'])) $detail.=' · delayed';
        } elseif ($total>0) {
            $detail=$part.'/'.$total;
        }
        return [gmdate('Y-m-d H:i:s',$at),$event['peer'],$state,$detail];
    }

    public static function render(): void
    {
        echo '<h2 id="bbs-fbb">AX/IP partner and FBB history</h2><p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
        $partner = is_string($_GET['fbb_peer'] ?? null) ? strtoupper(sanitize_text_field(wp_unslash($_GET['fbb_peer']))) : '';
        if (!preg_match('/^[A-Z0-9-]{1,16}$/D',$partner)) $partner = '';
        if ($partner !== '') {
            echo 'Peer '.esc_html($partner).' · <a href="'.esc_url(admin_url('admin.php?page=cm-fido-packet-report#bbs-fbb')).'">Clear filter</a> ';
        }
        foreach (self::WINDOWS as $value=>$label) {
            echo '<a class="button" href="'.esc_url(add_query_arg('fbb_peer',$partner,admin_url('admin.php?page=cm-fido-packet-report&fbb_minutes='.$value)).'#bbs-fbb').'">'.esc_html($label).'</a> ';
        }
        echo '</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation, filters or result notices only. State changes use separate nonce-checked handlers.
        $minutes = (int)sanitize_text_field(wp_unslash($_GET['fbb_minutes'] ?? '0'));
        if (!isset(self::WINDOWS[$minutes])) return;
        $now = time();
        $path = getenv('CM_FIDO_PORT1_LOG') ?: (defined('CM_FIDO_PORT1_LOG') ? CM_FIDO_PORT1_LOG : '/var/lib/cm-fido-packet/axip.jsonl');
        try {
            $data = self::read($path, $minutes, $now, $partner);
        } catch (RuntimeException $error) {
            echo '<p>'.esc_html($error->getMessage()).'</p>';
            return;
        }
        echo '<h3>Last '.esc_html(self::WINDOWS[$minutes]).'</h3>';
        if (($data['first'] ?? $now) > $now - $minutes * 60 || $data['limited']) {
            echo '<p><strong>Partial coverage.</strong> The current log or report limits may omit earlier activity.</p>';
        }
        echo '<p>Current AX/IP log, up to 64 MiB. Counts overlap. TX bulletins require a confirmed delivery with type B. Older workers may omit confirmations. Direct SID shows the advertised mode before BBS. Repeat skips count additional duplicate responses for the same partner and BID.</p>';
        $columns = ['Last event','Last success','Last failure','Last recovery',...array_unique(array_merge(array_values(self::METRICS), ['TX bulletins','Repeat skips','Merged']))];
        $table = static function(array $headers, array $rows): void {
            echo '<div style="overflow:auto"><table class="widefat striped"><thead><tr>';
            foreach ($headers as $label) echo '<th>'.esc_html($label).'</th>';
            echo '</tr></thead><tbody>';
            foreach ($rows as $cells) {
                echo '<tr>';
                foreach ($cells as $cell) echo '<td>'.esc_html((string)$cell).'</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        };
        $summary = [];
        foreach ($data['rows'] as $peer=>$row) {
            $summary[] = array_merge([$peer],array_map(static function (string $key) use ($row): int|string {
                if (str_starts_with($key,'Last ')) return isset($row[$key]) ? gmdate('Y-m-d H:i:s',$row[$key]) : '—';
                return $row[$key] ?? 0;
            },$columns));
        }
        if (!$summary) echo '<p>No matching events in the retained window.</p>';
        else $table(array_merge(['Peer'], $columns), $summary);
        if ($data['recent']) {
            echo '<h3>Latest transfers and diagnostics (up to 100)</h3>';
            $table(['UTC','Peer','Event','BID','Area','Transport','Phase','Reason or mode'], array_reverse($data['recent']));
        }
        echo '<h3 id="bbs-netrom-history">NET/ROM route and NODES history</h3><p>Table submission records all fragments sent to the local AX/IP transport. Check current partner status in Packet Routes.</p>';
        if ($data['network']) $table(['UTC','Peer','Event','Detail'],array_reverse($data['network']));
        else echo '<p>No matching NET/ROM observations in the retained window.</p>';
    }
}
