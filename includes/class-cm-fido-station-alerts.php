<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Opt-in operational digest with bounded sampling and repeat suppression. */
final class CM_FIDO_Station_Alerts
{
    public const OPTION = 'cm_fido_station_alerts';
    private const LAST = 'cm_fido_station_alert_last';
    private const ACTION = 'cm_fido_save_station_alerts';
    private const CRON = 'cm_fido_station_alert_digest';

    public static function init(): void
    {
        add_action('admin_post_'.self::ACTION, [self::class, 'save']);
        add_action(self::CRON, [self::class, 'digest']);
        add_action('init', [self::class, 'schedule']);
    }

    public static function settings(): array
    {
        $saved = get_option(self::OPTION, []);
        return (is_array($saved) ? $saved : []) + [
            'enabled'=>false, 'queue_depth'=>100, 'failed_deliveries'=>5, 'repeat_minutes'=>60,
        ];
    }

    public static function validate(array $input): array
    {
        return [
            'enabled'=>!empty($input['enabled']),
            'queue_depth'=>max(1,min(100000,(int)($input['queue_depth'] ?? 100))),
            'failed_deliveries'=>max(1,min(10000,(int)($input['failed_deliveries'] ?? 5))),
            'repeat_minutes'=>max(15,min(1440,(int)($input['repeat_minutes'] ?? 60))),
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
            elseif (in_array($port['driver'] ?? '', ['js8','js8net','js8modem','agw','vara'],true)
                && ($current['connection_state'] ?? '') !== 'connected') $alerts[] = 'Modem disconnected: port '.$number;
        }
        if (!empty($queues['unknown'])) $alerts[] = 'Delivery queue status unavailable';
        if ((int)($queues['pending'] ?? 0) >= (int)$settings['queue_depth']) $alerts[] = 'Delivery queue depth: '.(int)$queues['pending'];
        if ((int)($queues['failed'] ?? 0) >= (int)$settings['failed_deliveries']) $alerts[] = 'Failed deliveries: '.(int)$queues['failed'];
        $at = (int)($forwarding['published_at'] ?? 0);
        if ($at > 0 && $now-$at > 45) $alerts[] = 'AX/IP transport heartbeat stale';
        return array_slice($alerts,0,50);
    }

    public static function schedule(): void
    {
        if (self::settings()['enabled']) {
            if (!wp_next_scheduled(self::CRON)) wp_schedule_event(time()+60, 'hourly', self::CRON);
        } elseif (wp_next_scheduled(self::CRON)) {
            wp_clear_scheduled_hook(self::CRON);
        }
    }

    public static function due(string $fingerprint, array $last, int $minutes, int $now): bool
    {
        return ($last['fingerprint'] ?? '') !== $fingerprint
            || $now-(int)($last['sent_at'] ?? 0) >= $minutes*60;
    }

    public static function digest(): void
    {
        $settings = self::settings();
        if (!$settings['enabled']) return;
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
        $alerts = self::detect($services, CM_FIDO_KISS_Port_Settings::ports(),
            CM_FIDO_KISS_Port_Settings::liveStatus(), CM_FIDO_Station_Health::queueTotals(),
            (array)get_option('cm_fido_packet_forwarding_status',[]), $settings, time());
        if (!$alerts) return;
        sort($alerts,SORT_STRING);
        $fingerprint = hash('sha256',implode("\n",$alerts));
        $last = (array)get_option(self::LAST,[]);
        if (!self::due($fingerprint,$last,(int)$settings['repeat_minutes'],time())) return;
        $email = get_option('admin_email');
        if (!is_email($email)) return;
        if (wp_mail($email, 'Anything Goes BBS operational alerts', implode("\n",$alerts)
            ."\n\nReview the BBS Dashboard and Worker Status before taking action.")) {
            update_option(self::LAST, ['fingerprint'=>$fingerprint,'sent_at'=>time()], false);
        }
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
        $input = is_array($_POST['alerts'] ?? null) ? wp_unslash($_POST['alerts']) : [];
        update_option(self::OPTION, self::validate($input), false);
        self::schedule();
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-admin-dashboard&alerts_saved=1'));
        exit;
    }

    public static function render(): void
    {
        $settings = self::settings();
        echo '<details><summary>Operational alerts</summary><p>Optional email digest to the WordPress administrator. Repeated identical alerts are limited by the interval below. WordPress cron needs site traffic or a host scheduler.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        echo '<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'">';
        wp_nonce_field(self::ACTION);
        echo '<p><label><input type="checkbox" name="alerts[enabled]" value="1" '.checked($settings['enabled'],true,false).'> Email operational alerts</label></p>';
        foreach (['queue_depth'=>'Pending queue threshold','failed_deliveries'=>'Failed delivery threshold','repeat_minutes'=>'Minimum repeat interval (minutes)'] as $key=>$label) {
            echo '<p><label>'.esc_html($label).' <input type="number" min="1" name="alerts['.esc_attr($key).']" value="'.(int)$settings[$key].'"></label></p>';
        }
        echo '<p><button type="submit" class="button">Save alert settings</button></p></form></details>';
    }
}
