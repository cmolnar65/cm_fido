<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** The sysop's authorization and cadence for unattended queue maintenance. */
final class CM_FIDO_Queue_Schedule
{
    public const HOOK = 'cm_fido_queue_schedule';
    private const QUEUES = ['spool', 'fbb'];

    public static function init(): void
    {
        add_filter('cron_schedules', [self::class, 'intervals']);
        add_action('init', [self::class, 'ensureEvents']);
        add_action(self::HOOK, [self::class, 'run']);
        add_action('admin_post_' . self::HOOK, [self::class, 'save']);
    }

    public static function deactivate(): void
    {
        foreach (self::QUEUES as $queue) wp_clear_scheduled_hook(self::HOOK, [$queue]);
    }

    private static function option(string $queue): string
    {
        return self::HOOK . '_' . $queue;
    }

    public static function intervals(array $schedules): array
    {
        foreach (self::QUEUES as $queue) {
            $settings = get_option(self::option($queue), []);
            if (empty($settings['id'])) continue;
            $schedules[self::option($queue)] = [
                'interval' => (int) $settings['minutes'] * MINUTE_IN_SECONDS,
                'display' => __('Anything Goes BBS queue maintenance', 'anything-goes-bbs'),
            ];
        }
        return $schedules;
    }

    public static function ensureEvents(): void
    {
        foreach (self::QUEUES as $queue) self::ensureEvent($queue);
    }

    private static function ensureEvent(string $queue): bool
    {
        $settings = get_option(self::option($queue), []);
        if (empty($settings['id'])) return true;
        $seconds = (int) $settings['minutes'] * MINUTE_IN_SECONDS;
        $event = wp_get_scheduled_event(self::HOOK, [$queue]);
        if ($event && (int) $event->interval === $seconds) return true;
        if ($event && wp_clear_scheduled_hook(self::HOOK, [$queue]) === false) return false;
        return wp_schedule_event(time() + $seconds, self::option($queue), self::HOOK, [$queue]);
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Administrator access required.', 'anything-goes-bbs'));
        check_admin_referer(self::HOOK);
        $queue = sanitize_key(wp_unslash($_POST['queue'] ?? ''));
        if (!in_array($queue, self::QUEUES, true)) wp_die(esc_html__('Unknown recovery queue.', 'anything-goes-bbs'));
        $result = 'saved';
        $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
        $minutes = filter_var(wp_unslash($_POST['minutes'] ?? ''), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>525600]]);
        $age = filter_var(wp_unslash($_POST['age'] ?? ''), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>3650]]);
        $peer = strtoupper(sanitize_text_field(wp_unslash($_POST['peer'] ?? '')));
        $option = self::option($queue);
        if ($operation === 'off') {
            update_option($option, [], false);
            if (get_option($option, []) !== [] || wp_clear_scheduled_hook(self::HOOK, [$queue]) === false) $result = 'failed';
        } elseif (!array_key_exists($operation, self::actions($queue)) || $minutes === false || $age === false
            || ($peer !== '' && !preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]|-1[0-5])?\z/', $peer))
            || ($operation === 'delete' && sanitize_key(wp_unslash($_POST['confirm_delete'] ?? '')) !== 'yes')) {
            $result = 'invalid';
        } else {
            $settings = ['id'=>bin2hex(random_bytes(16)), 'actor'=>get_current_user_id()] + compact('operation','minutes','age','peer');
            if (!update_option($option, $settings, false) || wp_clear_scheduled_hook(self::HOOK, [$queue]) === false
                || !self::ensureEvent($queue)) $result = 'failed';
        }
        $url = $queue === 'spool' ? CM_FIDO_Packet_Bulletins::spool_url() : add_query_arg(
            ['page'=>'cm-fido-fbb-recovery','bbs_section'=>'maintenance'], admin_url('admin.php'));
        wp_safe_redirect(add_query_arg('queue_schedule', $result, strtok($url, '#')) . '#cm-fido-queue-schedule');
        exit;
    }

    private static function actions(string $queue): array
    {
        if ($queue === 'spool') return [
            'archive'=>__('Archive eligible spool files', 'anything-goes-bbs'),
            'recover'=>__('Reprocess verified complete messages', 'anything-goes-bbs'),
            'delete'=>__('Permanently delete eligible archived files', 'anything-goes-bbs'),
        ];
        return [
            'archive'=>__('Archive and clear receiver holds', 'anything-goes-bbs'),
            'reprocess'=>__('Release empty receiving BID reservations for retry', 'anything-goes-bbs'),
        ];
    }

    private static function readCurrent(string $queue): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Long-lived workers must see current authorization before a scheduled operation.
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, self::option($queue)));
        return $wpdb->last_error === '' ? (array) maybe_unserialize($raw) : [];
    }

    public static function spoolAuthorized(array $job): bool
    {
        $settings = self::readCurrent('spool');
        return !empty($settings['id']) && $settings['id'] === $job['schedule_id']
            && $settings['operation'] === $job['operation'] && $settings['actor'] === $job['actor'];
    }

    public static function run(string $queue): void
    {
        if (!in_array($queue, self::QUEUES, true)) return;
        global $wpdb;
        $lock = 'cm_fido_queue_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix . ':' . $queue), 0, 32);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prevent overlapping scheduled runs on this WordPress site.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') return;
        $result = ['at'=>time(), 'message'=>''];
        try {
            $settings = self::readCurrent($queue);
            if (empty($settings['id'])) return;
            $actor = (int) $settings['actor'];
            clean_user_cache($actor);
            if (!user_can($actor, 'manage_options')) throw new RuntimeException(__('The schedule owner no longer has administrator access.', 'anything-goes-bbs'));
            $operation = $settings['operation'];
            $root = CM_FIDO_AXIP_Inventory::ROOT;
            if ($queue === 'spool') {
                $maintenance = new CM_FIDO_AXIP_Maintenance($root);
                $job = $maintenance->start($actor, $operation, ['peer'=>$settings['peer'], 'min'=>(string) $settings['age']],
                    'idle', '', $settings['id']);
                CM_FIDO_AXIP_Maintenance_Admin::wake(1);
                $result['job'] = $job['id'];
                $result['message'] = __('Scheduled spool job queued. See Recent jobs and rollback for progress and results.', 'anything-goes-bbs');
            } else {
                $cutoff = gmdate('Y-m-d H:i:s', time() - $settings['age'] * HOUR_IN_SECONDS);
                $plan = CM_FIDO_FBB_Bulk_Recovery_Admin::previewQueue($operation, $actor, $root, $settings['peer'], '', $cutoff);
                if ((self::readCurrent($queue)['id'] ?? null) !== $settings['id']) return;
                $completed = 0;
                $results = CM_FIDO_FBB_Bulk_Recovery_Admin::apply($plan['jobs'], __('Scheduled FBB recovery authorized by the sysop.', 'anything-goes-bbs'),
                    $actor, $root, $completed, static fn(): bool => (self::readCurrent($queue)['id'] ?? null) === $settings['id']);
                /* translators: 1: completed count, 2: planned count. */
                $result['message'] = sprintf(__('%1$d of %2$d planned recovery actions completed.', 'anything-goes-bbs'), $completed, count($plan['jobs']));
                $result['details'] = array_slice(array_merge($plan['excluded'], $results, $plan['messages']), 0, 50);
            }
        } catch (Throwable $error) {
            $result['message'] = $error->getMessage();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this run's database lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        update_option(self::option($queue) . '_last', $result, false);
    }

    public static function controls(string $queue): void
    {
        $settings = get_option(self::option($queue), []);
        $last = get_option(self::option($queue) . '_last', []);
        $next = wp_next_scheduled(self::HOOK, [$queue]);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result notice from the nonce-checked form.
        $notice = sanitize_key(wp_unslash($_GET['queue_schedule'] ?? ''));
        ?>
        <details id="cm-fido-queue-schedule" <?php echo $notice === '' ? '' : 'open'; ?>>
            <summary><?php esc_html_e('Scheduled queue maintenance', 'anything-goes-bbs'); ?></summary>
            <?php if ($notice !== '') { ?>
                <p><?php echo esc_html(match ($notice) {
                    'saved' => __('Schedule saved.', 'anything-goes-bbs'),
                    'invalid' => __('Check the schedule values and confirm permanent deletion if selected.', 'anything-goes-bbs'),
                    default => __('Could not update the cron event. Check the next run shown below.', 'anything-goes-bbs'),
                }); ?></p>
            <?php } ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::HOOK); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::HOOK); ?>">
                <input type="hidden" name="queue" value="<?php echo esc_attr($queue); ?>">
                <p><label><?php esc_html_e('Action', 'anything-goes-bbs'); ?> <select name="operation">
                    <option value="off"><?php esc_html_e('Off', 'anything-goes-bbs'); ?></option>
                    <?php foreach (self::actions($queue) as $action => $label) { ?>
                        <option value="<?php echo esc_attr($action); ?>" <?php selected($settings['operation'] ?? 'off', $action); ?>><?php echo esc_html($label); ?></option>
                    <?php } ?>
                </select></label></p>
                <p><label><?php esc_html_e('Run every (minutes)', 'anything-goes-bbs'); ?> <input type="number" min="1" max="525600" name="minutes" value="<?php echo esc_attr((string) ($settings['minutes'] ?? 1440)); ?>"></label></p>
                <p><label><?php echo esc_html($queue === 'spool' ? __('Minimum file age (days)', 'anything-goes-bbs') : __('Minimum hold age (hours)', 'anything-goes-bbs')); ?>
                    <input type="number" min="1" max="3650" name="age" value="<?php echo esc_attr((string) ($settings['age'] ?? ($queue === 'spool' ? 1 : 24))); ?>"></label></p>
                <p><label><?php esc_html_e('Peer (blank for every peer)', 'anything-goes-bbs'); ?> <input name="peer" maxlength="9" value="<?php echo esc_attr($settings['peer'] ?? ''); ?>"></label></p>
                <?php if ($queue === 'spool') { ?>
                    <p><label><input type="checkbox" name="confirm_delete" value="yes"> <?php esc_html_e('Allow permanent deletion when Delete is selected', 'anything-goes-bbs'); ?></label></p>
                    <p><?php esc_html_e('Reprocess waits for the AX/IP worker to be stopped. Archive and delete can run while it is idle. Delete covers eligible archived files across all pages.', 'anything-goes-bbs'); ?></p>
                <?php } ?>
                <button class="button" type="submit"><?php esc_html_e('Save schedule', 'anything-goes-bbs'); ?></button>
            </form>
            <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) { ?>
                <p><?php esc_html_e('This site disables visitor-triggered WordPress Cron. Its server cron must run due events for this schedule.', 'anything-goes-bbs'); ?></p>
            <?php } ?>
            <?php if ($next) { ?>
                <p><?php
                /* translators: %s: next WordPress Cron run in UTC. */
                echo esc_html(sprintf(__('Next run %s UTC', 'anything-goes-bbs'), gmdate('Y-m-d H:i:s', $next)));
                ?></p>
            <?php } ?>
            <?php if (!empty($last['at'])) { ?>
                <p><?php
                /* translators: 1: previous run date and time in UTC, 2: outcome. */
                echo esc_html(sprintf(__('Last run %1$s UTC. %2$s', 'anything-goes-bbs'), gmdate('Y-m-d H:i:s', $last['at']), $last['message']));
                ?></p>
                <?php if (!empty($last['details'])) { ?>
                    <details><summary><?php esc_html_e('Last run details', 'anything-goes-bbs'); ?></summary>
                    <ul><?php foreach ($last['details'] as $detail) { ?><li><?php echo esc_html($detail); ?></li><?php } ?></ul></details>
                <?php } ?>
            <?php } ?>
        </details>
        <?php
    }
}
