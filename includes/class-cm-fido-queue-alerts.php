<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Read-only trend samples. Links lead to existing authenticated maintenance views. */
final class CM_FIDO_Queue_Alerts
{
    private const OPTION='cm_fido_queue_alert_samples';
    private const LIMIT=12;

    public static function observations(array $deliveries,array $forwarding,array $ports,int $now): array
    {
        global $wpdb;
        $rows=[];
        foreach ($deliveries as $label=>$row) {
            if (!empty($row['unavailable']) || in_array($label,['FBB recovery','FBB journal'],true)) continue;
            $groups=$row['groups'];
            $depth=($groups['pending'] ?? 0)+($groups['active'] ?? 0)+($groups['deferred'] ?? 0);
            $rows['out-'.$label]=['label'=>$label.' outbound queue','count'=>$depth,'target'=>$row['target']];
        }
        $at=(int)($forwarding['published_at'] ?? 0);
        if ($at>0 && $at<=$now && $now-$at<=45) {
            $health=$forwarding['axip'] ?? [];
            $spool=$health['spool'] ?? [];
            if (isset($spool['files'])) {
                $rows['axip-inbound']=['label'=>'AX/IP inbound spool','count'=>(int)($spool['pending_files'] ?? $spool['files']),
                    'oldest'=>(int)($spool['oldest'] ?? 0),'errors'=>(int)($health['storage_errors'] ?? 0),
                    'generation'=>$at-(int)($health['uptime'] ?? 0),'target'=>'cm-fido-packet-quarantine#axip-spool'];
            }
        }
        foreach ($ports as $port=>$row) {
            $spool=$row['fbb']['spool'] ?? [];
            if (!isset($spool['pending'])) continue;
            $rows['rf-inbound-'.$port]=['label'=>'RF receive spool, port '.(int)$port,'count'=>(int)$spool['pending'],
                'oldest'=>(int)($spool['oldest'] ?? 0),'target'=>'cm-fido-packet-ports#bbs-radio'];
        }
        $station=(array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $incoming=self::binkpStaging((string)($station['receive_directory'] ?? '/var/lib/cm-fido/inbound'));
        if ($incoming!==null) $rows['binkp-inbound']=['label'=>'BinkP inbound staging','target'=>'cm-fido-fidonet-report']+$incoming;
        if (!($deliveries['FBB journal']['unavailable'] ?? true)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sample current FBB recovery records and the age of the oldest pending record.
            $recovery=$wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS pending, MIN(updated_at) AS oldest
                FROM %i WHERE state IN ('claimed','uncertain','offered','payload','link_ack','remote_ack','corrupt','unclaimed')",
                $wpdb->prefix.'cm_fido_fbb_recovery'),ARRAY_A);
            if (is_array($recovery)) $rows['fbb-recovery']=['label'=>'FBB recovery','count'=>(int)$recovery['pending'],
                'oldest'=>$recovery['oldest'] ? (int)strtotime($recovery['oldest'].' UTC') : 0,'target'=>'cm-fido-fbb-recovery','recovery'=>true];
        }
        return $rows;
    }

    /** Sample only recognized temporary packet files. Logs and retained completed packets are excluded. */
    private static function binkpStaging(string $path): ?array
    {
        if (!str_starts_with($path,'/') || is_link($path) || !is_dir($path) || !is_readable($path)) return null;
        $count=$oldest=$visited=0;
        try {
            foreach (new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $file) {
                if (++$visited>10000) return null;
                if (!preg_match('/^\.cm-fido-\d{14}-[a-f0-9]{16}\.part$/D',$file->getFilename()) || $file->isLink() || !$file->isFile()) continue;
                ++$count;
                $at=$file->getMTime();
                if (!$oldest || $at<$oldest) $oldest=$at;
            }
        } catch (RuntimeException $error) {
            return null;
        }
        return compact('count','oldest');
    }

    public static function findings(array $samples,array $settings,int $now): array
    {
        $latest=end($samples);
        if (!is_array($latest) || $latest['at']>$now || $latest['at']<$now-1800) return [];
        $prior=$samples[count($samples)-2] ?? [];
        $earlier=$samples[count($samples)-3] ?? [];
        $recent=(int)($earlier['at'] ?? 0)>=$now-2700;
        $alerts=[];
        foreach ($latest['rows'] as $key=>$row) {
            $flags=[];
            $before=$prior['rows'][$key] ?? [];
            $base=$earlier['rows'][$key] ?? [];
            $count=$row['count'];
            if ($recent && isset($before['count'],$base['count']) && $count>$before['count'] && $before['count']>$base['count']
                && $count-$base['count']>=(int)$settings['growth_items']) $flags[]='growing over three samples';
            if ($count>0 && $count>=(int)$settings['queue_depth']) $flags[]='above the queue threshold';
            if (($row['failures'] ?? 0)>=(int)$settings['failed_deliveries']) $flags[]=(int)$row['failures'].' failures in the configured window';
            $oldest=(int)($row['oldest'] ?? 0);
            if ($count>0 && $oldest>0 && $now-$oldest>=(int)$settings['age_minutes']*60) {
                $flags[]=(!empty($row['recovery'])?'recovery has not advanced for ':'oldest item is ').intdiv($now-$oldest,60).' minutes'.(empty($row['recovery'])?' old':'');
            }
            if ($recent && isset($row['generation'],$base['generation'],$row['errors'],$base['errors'])
                && abs($row['generation']-$base['generation'])<=2
                && $row['errors']-$base['errors']>=(int)$settings['failed_deliveries']) $flags[]='repeated storage failures';
            if ($flags) $alerts[]=['label'=>$row['label'],'detail'=>implode(', ',$flags).' ('.$count.' pending)','target'=>$row['target']];
        }
        return $alerts;
    }

    public static function sample(array $observations,array $settings,int $now): array
    {
        global $wpdb;
        $lock='cm_fido_queue_sample_'.md5($wpdb->options);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') return [];
        try {
            wp_cache_delete(self::OPTION,'options');
            $samples=(array)get_option(self::OPTION,[]);
            $latest=end($samples);
            if (!$latest || $now-$latest['at']>=600) {
                $samples[]= ['at'=>$now,'rows'=>$observations];
                $samples=array_slice($samples,-self::LIMIT);
                update_option(self::OPTION,$samples,false);
            }
            return self::findings($samples,$settings,$now);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    public static function url(string $target): string
    {
        return admin_url('admin.php?page='.$target);
    }

    public static function render(array $settings): void
    {
        echo '<h2 id="bbs-spool-alerts">Spool and queue alerts</h2>';
        if (!$settings['monitor_spool']) { echo '<p>Queue trend monitoring is off.</p>'; return; }
        $samples=(array)get_option(self::OPTION,[]);
        $latest=end($samples);
        if (!$latest || $latest['at']<time()-1800) {
            echo '<p>No recent queue sample. Check WordPress cron and worker status.</p>';
            return;
        }
        echo '<p>Last sample '.esc_html(gmdate('Y-m-d H:i:s',$latest['at'])).' UTC · '.count($latest['rows']).' available sources.</p>';
        $alerts=self::findings($samples,$settings,time());
        if (!$alerts) { echo '<p>No abnormalities in the available samples.</p>'; return; }
        echo '<ul>';
        foreach ($alerts as $alert) echo '<li><a href="'.esc_url(self::url($alert['target'])).'">'.esc_html($alert['label']).'</a> · '.esc_html($alert['detail']).'</li>';
        echo '</ul>';
    }
}
