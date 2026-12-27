<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** One read-only view of transport queue states; native screens own changes. */
final class CM_FIDO_Delivery_Overview
{
    public const GROUPS = ['pending'=>'Pending','active'=>'Active','deferred'=>'Deferred','failed'=>'Failed','completed'=>'Completed','other'=>'Other'];

    public static function group(string $state): string
    {
        $state = strtolower(trim($state));
        if (in_array($state,['sending','active','in_progress','submitting','submitted','connecting'],true)) return 'active';
        if (in_array($state,['failed','error','rejected','expired'],true)) return 'failed';
        if (in_array($state,['sent','delivered','complete','completed','acknowledged','confirmed','relay_ack','cancelled'],true)) return 'completed';
        if (in_array($state,['pending','queued','ready','ready_route','route_selected','waiting_radio','waiting_route'],true)) return 'pending';
        if (str_starts_with($state,'awaiting_') || str_starts_with($state,'waiting_') || in_array($state,['deferred','retry','retry_backoff','held','unconfirmed','waiting'],true)) return 'deferred';
        return 'other';
    }

    public static function aggregate(array $states): array
    {
        $totals = array_fill_keys(array_keys(self::GROUPS),0);
        foreach ($states as $state=>$count) $totals[self::group((string)$state)] += max(0,(int)$count);
        return $totals;
    }

    public static function sources(): array
    {
        global $wpdb;
        $sources = [
            'Packet (RF/AX/IP)'=>[CM_FIDO_Packet_Bulletins::outgoing_table(),'state','cm-fido-packet-report#bbs-delivery-report',''],
            'FTN netmail'=>[$wpdb->prefix.'cm_fido_outbox','status','cm-fido-fidonet-report',''],
            'Echomail'=>[$wpdb->prefix.'cm_fido_echo_deliveries','status','cm-fido-fidonet-report',''],
            'APRS'=>[CM_FIDO_APRS_Messages::table(),'state','cm-fido-aprs',"kind='outbound'"],
        ];
        if (get_option('cm_fido_isp_version')==='2') $sources['Internet']=[CM_FIDO_ISP_Mail::table(),'state','cm-fido-packet-mail-settings#cm-fido-isp-mail',''];
        if (get_option('cm_fido_winlink_schema')==='3') $sources['Winlink']=[$wpdb->prefix.'cm_fido_winlink_outbox','state','cm-fido-packet-mail-settings#bbs-winlink',''];
        return $sources;
    }

    public static function snapshot(): array
    {
        global $wpdb;
        $result = [];
        foreach (self::sources() as $label=>[$table,$column,$target,$where]) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Skip optional transports that have no installed table.
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)));
            if ($exists !== $table) {
                $result[$label] = ['groups'=>[], 'states'=>[], 'unavailable'=>true, 'target'=>$target];
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded state projection without message content.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT %i AS queue_state, COUNT(*) AS total FROM %i '.($where?'WHERE '.$where.' ':'').'GROUP BY %i',$column,$table,$column));
            if ($wpdb->last_error) {
                $result[$label] = ['groups'=>[], 'states'=>[], 'unavailable'=>true, 'target'=>$target];
                continue;
            }
            $states = [];
            foreach ($rows as $row) $states[(string)$row->queue_state] = (int)$row->total;
            $result[$label] = ['groups'=>self::aggregate($states), 'states'=>$states, 'unavailable'=>false, 'target'=>$target];
        }
        $result['FBB recovery'] = self::fbbRow((array)get_option('cm_fido_packet_forwarding_status',[]),time());
        $raw = get_option('cm_fido_js8_relay_outbox','[]');
        $records = is_string($raw) && strlen($raw)<=262144 ? json_decode($raw,true) : null;
        if (is_array($records) && count($records)<=5000) {
            $states = [];
            foreach ($records as $record) {
                if (!is_array($record)) continue;
                $state = (string)($record['state'] ?? '');
                $states[$state] = ($states[$state] ?? 0)+1;
            }
            $result['JS8 relay'] = ['groups'=>self::aggregate($states), 'states'=>$states, 'unavailable'=>false, 'target'=>'cm-fido-packet-ports#bbs-radio'];
        } else {
            $result['JS8 relay'] = ['groups'=>[], 'states'=>[], 'unavailable'=>true, 'target'=>'cm-fido-packet-ports#bbs-radio'];
        }
        return $result;
    }

    public static function fbbRow(array $status, int $now): array
    {
        $at = (int)($status['published_at'] ?? 0);
        $fresh = $at > 0 && $now-$at >= 0 && $now-$at <= 45;
        $pending = (array)($status['axip']['pending'] ?? []);
        $states = $fresh ? ['awaiting_review'=>max(0,(int)($pending['claim'] ?? 0))
            +max(0,(int)($pending['intent'] ?? 0))] : [];
        return ['groups'=>self::aggregate($states),'states'=>$states,'unavailable'=>!$fresh,
            'target'=>'cm-fido-fbb-recovery'];
    }

    public static function totals(array $snapshot): array
    {
        $totals = ['pending'=>0,'failed'=>0,'unknown'=>false];
        foreach ($snapshot as $row) {
            if ($row['unavailable']) { $totals['unknown']=true; continue; }
            $totals['pending'] += ($row['groups']['pending'] ?? 0)+($row['groups']['active'] ?? 0)+($row['groups']['deferred'] ?? 0);
            $totals['failed'] += $row['groups']['failed'] ?? 0;
        }
        return $totals;
    }

    public static function render(): void
    {
        $snapshot = self::snapshot();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
        $transport = is_string($_GET['queue_transport'] ?? null) ? sanitize_text_field(wp_unslash($_GET['queue_transport'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
        $group = is_string($_GET['queue_group'] ?? null) ? sanitize_key(wp_unslash($_GET['queue_group'])) : '';
        if (!isset($snapshot[$transport])) $transport = '';
        if (!isset(self::GROUPS[$group])) $group = '';
        echo '<h2 id="bbs-delivery-queues">Delivery and forwarding queues</h2><p>Counts reflect stored transport states at page load. Open the transport controls to review or act on a record; this overview never retries or changes delivery state.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="cm-fido-admin-mail"><label>Transport <select name="queue_transport"><option value="">All</option>';
        foreach ($snapshot as $name=>$row) echo '<option value="'.esc_attr($name).'" '.selected($transport,$name,false).'>'.esc_html($name).'</option>';
        echo '</select></label> <label>State <select name="queue_group"><option value="">All</option>';
        foreach (self::GROUPS as $key=>$title) echo '<option value="'.esc_attr($key).'" '.selected($group,$key,false).'>'.esc_html($title).'</option>';
        echo '</select></label> <button class="button">Filter</button></form>';
        echo '<table class="widefat striped"><thead><tr><th>Transport</th><th>State</th><th>Records</th><th>Controls</th></tr></thead><tbody>';
        foreach ($snapshot as $name=>$row) {
            if ($transport!=='' && $transport!==$name) continue;
            $target = explode('#',$row['target'],2);
            $url = admin_url('admin.php?page='.$target[0]).(isset($target[1])?'#'.$target[1]:'');
            if ($row['unavailable']) {
                echo '<tr><th scope="row">'.esc_html($name).'</th><td>Unavailable</td><td>—</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
                continue;
            }
            $shown = false;
            foreach ($row['groups'] as $key=>$count) {
                if (!$count || ($group!=='' && $group!==$key)) continue;
                $shown = true;
                echo '<tr><th scope="row">'.esc_html($name).'</th><td>'.esc_html(self::GROUPS[$key]).'</td><td>'.(int)$count.'</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
            }
            if (!$shown) echo '<tr><th scope="row">'.esc_html($name).'</th><td>No matching records</td><td>0</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
        }
        echo '</tbody></table>';
    }
}
