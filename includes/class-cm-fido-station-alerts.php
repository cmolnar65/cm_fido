<?php
declare(strict_types=1);
defined('ABSPATH') || exit;
require_once __DIR__.'/class-cm-fido-queue-alerts.php';

/** Opt-in operational digest with bounded sampling and repeat suppression. */
final class CM_FIDO_Station_Alerts
{
    public const OPTION = 'cm_fido_station_alerts';
    private const LAST = 'cm_fido_station_alert_last';
    private const ACTION = 'cm_fido_save_station_alerts';
    public const CRON = 'cm_fido_station_alert_digest';

    public static function init(): void
    {
        add_action('admin_post_'.self::ACTION, [self::class, 'save']);
        add_action(self::CRON, [self::class, 'digest']);
        add_action('init', [self::class, 'schedule']);
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['cm_fido_alert_sample'] = ['interval'=>900,'display'=>'BBS operational alerts (15 minutes)'];
            return $schedules;
        });
    }

    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);
        return (is_array($saved) ? $saved : []) + [
            'enabled'=>false, 'queue_depth'=>100, 'failed_deliveries'=>5, 'repeat_minutes'=>60, 'failure_window_minutes'=>60,
            'monitor_spool'=>true, 'growth_items'=>10, 'age_minutes'=>120,
        ];
    }

    public static function validate(array $input): array
    {
        return [
            'enabled'=>!empty($input['enabled']),
            'queue_depth'=>max(1,min(100000,(int)($input['queue_depth'] ?? 100))),
            'failed_deliveries'=>max(1,min(10000,(int)($input['failed_deliveries'] ?? 5))),
            'repeat_minutes'=>max(15,min(1440,(int)($input['repeat_minutes'] ?? 60))),
            'failure_window_minutes'=>max(15,min(1440,(int)($input['failure_window_minutes'] ?? 60))),
            'monitor_spool'=>!empty($input['monitor_spool']),
            'growth_items'=>max(1,min(10000,(int)($input['growth_items'] ?? 10))),
            'age_minutes'=>max(15,min(10080,(int)($input['age_minutes'] ?? 120))),
        ];
    }

    public static function detect(?array $services, array $ports, array $live, array $queues, array $forwarding, array $settings, int $now): array
    {
        $alerts = [];
        if ($services === null) $alerts[] = 'Local worker status unavailable';
        else foreach ($services as $name=>$state) {
            if (str_contains((string)$name, 'worker-update') || str_contains((string)$name, 'worker-manual')) continue;
            if (($state[0] ?? '') === 'failed') $alerts[] = 'Worker failed: '.$name;
            elseif (($state[0] ?? '') === 'inactive' && ($state[1] ?? '') !== 'exited') $alerts[] = 'Worker inactive: '.$name;
        }
        foreach ($ports as $number=>$port) {
            if (!is_array($port) || empty($port['enabled'])) continue;
            $current = CM_FIDO_KISS_Port_Status::current($port,$live);
            if ($current === []) $alerts[] = 'Radio port '.$number.' worker unavailable';
            elseif (($current['connection_state'] ?? '') !== 'connected') $alerts[] = 'Modem disconnected: port '.$number;
        }
        if (!empty($queues['unknown'])) $alerts[] = 'Delivery queue status unavailable';
        if ((int)($queues['pending'] ?? 0) >= (int)$settings['queue_depth']) $alerts[] = 'Delivery queue depth: '.(int)$queues['pending'];
        foreach ((array)($queues['recent_failures'] ?? []) as $mode=>$count) {
            if ($count >= (int)$settings['failed_deliveries']) {
                $alerts[] = $mode.' failed deliveries in the configured window: '.(int)$count;
            }
        }
        $at = (int)($forwarding['published_at'] ?? 0);
        if (($at > 0 || !empty($forwarding['expected'])) && ($at<=0 || $now-$at>45 || $at>$now)) {
            $alerts[] = 'AX/IP transport heartbeat stale or missing';
        }
        foreach ((array)($forwarding['transport_alerts'] ?? []) as $alert) $alerts[] = $alert;
        return array_slice($alerts,0,50);
    }

    public static function schedule(): void
    {
        $settings=self::settings();
        if ($settings['enabled'] || $settings['monitor_spool']) {
            $scheduled = wp_get_scheduled_event(self::CRON);
            if ($scheduled && $scheduled->schedule !== 'cm_fido_alert_sample') {
                wp_clear_scheduled_hook(self::CRON);
                $scheduled = false;
            }
            if (!$scheduled) wp_schedule_event(time()+60,'cm_fido_alert_sample',self::CRON);
        } elseif (wp_next_scheduled(self::CRON)) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    public static function due(array $last, int $minutes, int $now): bool
    {
        return $now-(int)($last['sent_at'] ?? 0) >= $minutes*60;
    }

    public static function digest(): void
    {
        $settings = self::settings();
        $now = time();
        $last = (array)get_option(self::LAST,[]);
        $emailDue = $settings['enabled'] && self::due($last,(int)$settings['repeat_minutes'],$now);
        if (!$settings['monitor_spool'] && !$emailDue) return;
        require_once __DIR__.'/class-cm-fido-delivery-overview.php';
        $snapshot = CM_FIDO_Delivery_Overview::snapshot();
        $forwarding = (array)get_option('cm_fido_packet_forwarding_status',[]);
        $live = CM_FIDO_KISS_Port_Settings::liveStatus();
        $recentFailures=CM_FIDO_Delivery_Overview::recentFailures($snapshot,$now-(int)$settings['failure_window_minutes']*60);
        $trend=[];
        if ($settings['monitor_spool']) {
            $observations=CM_FIDO_Queue_Alerts::observations($snapshot,$forwarding,$live,$now);
            foreach ($recentFailures as $mode=>$count) {
                if (isset($observations['out-'.$mode])) $observations['out-'.$mode]['failures']=$count;
            }
            $trend=CM_FIDO_Queue_Alerts::sample($observations,$settings,$now);
        }
        if (!$emailDue) return;
        require_once __DIR__.'/class-cm-fido-worker-status.php';
        require_once __DIR__.'/class-cm-fido-station-health.php';
        $units = CM_FIDO_Worker_Status::units();
        $services = $units === null ? null : [];
        foreach ($units ?? [] as $name=>$unit) {
            if (!str_ends_with($name,'.service') || in_array($name,
                ['cm-fido-isp.service','cm-fido-worker-update.service','cm-fido-worker-manual.service'],true)) continue;
            if (!in_array($unit['UnitFileState'] ?? '', ['enabled','enabled-runtime','static'],true)) continue;
            $services[$name] = [$unit['ActiveState'] ?? '', $unit['SubState'] ?? ''];
        }
        $queues = CM_FIDO_Delivery_Overview::totals($snapshot);
        $queues['recent_failures']=$recentFailures;
        $forwarding['expected'] = isset($services['cm-fido-axip.service']);
        $conditions = CM_FIDO_Station_Health::transportFailures($forwarding,
            (array)get_option('cm_fido_isp_worker_status',[]),$now);
        $forwarding['transport_alerts'] = array_merge($conditions['axip'],$conditions['isp']);
        $alerts = self::detect($services, CM_FIDO_KISS_Port_Settings::ports(),
            $live, $queues, $forwarding, $settings, $now);
        foreach ($trend as $alert) $alerts[]=$alert['label'].': '.$alert['detail'].' · '.CM_FIDO_Queue_Alerts::url($alert['target']);
        if (!$alerts) return;
        sort($alerts,SORT_STRING);
        $email = get_option('admin_email');
        if (!is_email($email)) return;
        global $wpdb;
        $lock = 'cm_fido_alert_'.md5($wpdb->options);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') return;
        try {
            wp_cache_delete(self::LAST,'options');
            $last = (array)get_option(self::LAST,[]);
            if (!self::due($last,(int)$settings['repeat_minutes'],time())) return;
            // Rate-limit the attempt as well as successful sends when the relay is misconfigured.
            update_option(self::LAST,['sent_at'=>time()],false);
            wp_mail($email,'Anything Goes BBS operational alerts',implode("\n",$alerts)
                ."\n\nReview the BBS Dashboard and Worker Status before taking action.");
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above and validate() allowlists keys and bounds the alert settings.
        $input = is_array($_POST['alerts'] ?? null) ? wp_unslash($_POST['alerts']) : [];
        update_option(self::OPTION, self::validate($input), false);
        self::schedule();
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-admin-dashboard&alerts_saved=1'));
        exit;
    }

    public static function render(): void
    {
        $settings = self::settings();
        echo '<details><summary>Operational alerts</summary><p>Optional email digest to the WordPress administrator. The digest samples every 15 minutes through WordPress cron. The minimum interval applies to all emails.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        echo '<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'">';
        wp_nonce_field(self::ACTION);
        echo '<p><label><input type="checkbox" name="alerts[enabled]" value="1" '.checked($settings['enabled'],true,false).'> Email operational alerts</label></p>';
        echo '<p><label><input type="checkbox" name="alerts[monitor_spool]" value="1" '.checked($settings['monitor_spool'],true,false).'> Monitor spool and queue trends</label></p>';
        foreach (['queue_depth'=>'Pending queue threshold','failed_deliveries'=>'Failed deliveries per transport','failure_window_minutes'=>'Failure window (minutes)','repeat_minutes'=>'Minimum repeat interval (minutes)',
            'growth_items'=>'Minimum queue growth across three samples','age_minutes'=>'Spool and recovery age limit (minutes)'] as $key=>$label) {
            echo '<p><label>'.esc_html($label).' <input type="number" min="1" name="alerts['.esc_attr($key).']" value="'.(int)$settings[$key].'"></label></p>';
        }
        echo '<p><button type="submit" class="button">Save alert settings</button></p></form></details>';
    }
}
