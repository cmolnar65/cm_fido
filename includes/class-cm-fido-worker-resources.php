<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Systemd accounting plus bounded process socket counts, sampled outside the worker loops. */
final class CM_FIDO_Worker_Resources
{
    private const ENABLED='cm_fido_worker_resource_monitoring';
    private const HISTORY='cm_fido_worker_resources';
    public const HOOK='cm_fido_worker_resources_sample';

    public static function init(): void
    {
        add_action(self::HOOK,static function (): void {
            if (!get_option(self::ENABLED,false)) return;
            require_once __DIR__.'/class-cm-fido-worker-status.php';
            self::sample(CM_FIDO_Worker_Status::units());
        });
        add_action('init',[self::class,'schedule']);
        add_action('admin_post_cm_fido_worker_resources',[self::class,'save']);
    }

    public static function schedule(): void
    {
        if (get_option(self::ENABLED,false) && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time()+60,'cm_fido_alert_sample',self::HOOK);
        }
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sysop access required.','',['response'=>403]);
        check_admin_referer('cm_fido_worker_resources');
        $enabled=isset($_POST['enabled']);
        update_option(self::ENABLED,$enabled,false);
        if ($enabled) self::schedule();
        else wp_clear_scheduled_hook(self::HOOK);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-worker-status#bbs-worker-resources'));
        exit;
    }

    private static function metric($value): ?int
    {
        if (!is_scalar($value) || !preg_match('/^\d{1,18}$/D',(string)$value)) return null;
        return (int)$value;
    }

    private static function sockets(int $pid): ?int
    {
        $path='/proc/'.$pid.'/fd';
        $handle=@opendir($path);
        if (!$handle) return null;
        $count=$visited=$descriptors=$readable=0;
        try {
            while (($fd=readdir($handle))!==false) {
                if (++$visited>4096) return null;
                if (!ctype_digit($fd)) continue;
                ++$descriptors;
                $target=@readlink($path.'/'.$fd);
                if (!is_string($target)) continue;
                ++$readable;
                if (str_starts_with($target,'socket:')) ++$count;
            }
        } finally {
            closedir($handle);
        }
        return $descriptors && !$readable ? null : $count;
    }

    public static function rows(array $units,callable $connections): array
    {
        $rows=[];
        foreach ($units as $name=>$unit) {
            if (!preg_match('/^cm-fido-[a-z0-9-]+\.service$/D',$name) || ($unit['ActiveState'] ?? '')!=='active') continue;
            $pid=self::metric($unit['MainPID'] ?? null);
            if (!$pid) continue;
            $rows[$name]=['generation'=>(string)(($unit['InvocationID'] ?? '') ?: ($unit['ExecMainStartTimestamp'] ?? '')).'/'.$pid,
                'pid'=>$pid, 'memory'=>self::metric($unit['MemoryCurrent'] ?? null),
                'cpu'=>self::metric($unit['CPUUsageNSec'] ?? null),'tasks'=>self::metric($unit['TasksCurrent'] ?? null),
                'sockets'=>$connections($pid)];
        }
        return $rows;
    }

    /** Signals require two increases from recent samples in the same worker invocation. */
    public static function assess(array $samples,string $name): array
    {
        $count=count($samples);
        $latest=$samples[$count-1] ?? [];
        $previous=$samples[$count-2] ?? [];
        $earlier=$samples[$count-3] ?? [];
        $a=$latest['rows'][$name] ?? [];
        $b=$previous['rows'][$name] ?? [];
        $c=$earlier['rows'][$name] ?? [];
        $interval=(int)($latest['at'] ?? 0)-(int)($previous['at'] ?? 0);
        $same=$a && $b && $a['generation']===$b['generation'];
        $cpu=$same && $interval>0 && isset($a['cpu'],$b['cpu']) && $a['cpu']>=$b['cpu']
            ? round(($a['cpu']-$b['cpu'])/($interval*1e7),1) : null;
        $growth=[];
        if ($same && $c && $a['generation']===$c['generation'] && $latest['at']-$earlier['at']<=3600) {
            foreach (['memory'=>16*1024*1024,'tasks'=>4,'sockets'=>8] as $metric=>$threshold) {
                if (isset($a[$metric],$b[$metric],$c[$metric]) && $a[$metric]>$b[$metric] && $b[$metric]>$c[$metric]
                    && $a[$metric]-$c[$metric]>=$threshold) $growth[]=$metric;
            }
        }
        return ['cpu_percent'=>$cpu,'growth'=>$growth];
    }

    public static function sample(?array $units): array
    {
        global $wpdb;
        $now=time();
        $history=(array)get_option(self::HISTORY,[]);
        $latest=end($history);
        if ($units===null || ($latest && $now-$latest['at']<120)) return $history;
        $lock='cm_fido_resources_'.md5($wpdb->options);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') return $history;
        try {
            wp_cache_delete(self::HISTORY,'options');
            $history=(array)get_option(self::HISTORY,[]);
            $latest=end($history);
            if (!$latest || $now-$latest['at']>=120) {
                $history[]=['at'=>$now,'rows'=>self::rows($units,[self::class,'sockets'])];
                $history=array_slice($history,-96);
                update_option(self::HISTORY,$history,false);
            }
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
        return $history;
    }

    public static function render(?array $units): void
    {
        $history=self::sample($units);
        $latest=end($history);
        echo '<h2 id="bbs-worker-resources">Worker resources</h2><p>CPU is the average since the previous sample. Memory and tasks cover the service; sockets count open socket descriptors in its main process. Dash means the host did not supply a counter.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cm_fido_worker_resources">';
        wp_nonce_field('cm_fido_worker_resources');
        echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked((bool)get_option(self::ENABLED,false),true,false).'> Record resource samples every 15 minutes</label> <button class="button">Save</button></p></form>';
        if (!$latest || !$latest['rows']) { echo '<p>No service resource samples available.</p>'; return; }
        echo '<p>Last sample '.esc_html(gmdate('Y-m-d H:i:s',$latest['at'])).' UTC. Growth indicates two increases in the current invocation.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Worker</th><th>PID</th><th>Memory (MiB)</th><th>CPU (%)</th><th>Tasks</th><th>Sockets</th><th>Growth</th></tr></thead><tbody>';
        foreach ($latest['rows'] as $name=>$row) {
            $status=self::assess($history,$name);
            echo '<tr>';
            foreach ([$name,$row['pid'],isset($row['memory'])?round($row['memory']/1048576,1):'—',$status['cpu_percent'] ?? '—',
                $row['tasks'] ?? '—',$row['sockets'] ?? '—',implode(', ',$status['growth']) ?: '—'] as $cell) echo '<td>'.esc_html((string)$cell).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}
