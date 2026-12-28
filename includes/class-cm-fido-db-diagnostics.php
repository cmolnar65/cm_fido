<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Opt-in timing for named database reads. SQL, parameters and message data are never retained. */
final class CM_FIDO_DB_Diagnostics
{
    private const SETTINGS='cm_fido_db_diagnostics';
    private const HISTORY='cm_fido_db_diagnostic_samples';
    private const LABELS=[
        'delivery-count'=>'Delivery queue state counts', 'delivery-list'=>'Delivery record listing',
        'fbb-personal'=>'FBB personal candidate lookup', 'fbb-bulletins'=>'FBB bulletin candidate lookup',
        'retention-preview'=>'Stored mail retention candidate preview', 'mailbox-list'=>'Personal mail folder lookup',
    ];
    private static int $settingsUntil=0;
    private static ?int $seen=null;
    private static int $lastFlush=0;
    private static array $policy=[];
    private static array $pending=[];

    public static function settings(): array
    {
        return (array)get_option(self::SETTINGS,[]) + ['enabled'=>false,'minimum_ms'=>50,'sample_every'=>10];
    }

    /** Only a bounded fraction of operations read the monotonic clock. */
    public static function begin(): int
    {
        $now=time();
        if ($now>=self::$settingsUntil) {
            if (PHP_SAPI==='cli' && function_exists('wp_cache_delete')) {
                wp_cache_delete(self::SETTINGS,'options');
                wp_cache_delete('notoptions','options');
            }
            self::$policy=self::settings();
            self::$settingsUntil=$now+60;
        }
        if (empty(self::$policy['enabled'])) return 0;
        $stride=max(1,(int)self::$policy['sample_every']);
        self::$seen ??= wp_rand(0,$stride-1);
        return (++self::$seen % $stride)===0 ? hrtime(true) : 0;
    }

    public static function finish(string $operation,int $began,bool $failed=false): void
    {
        if (!$began || !isset(self::LABELS[$operation])) return;
        $ms=(hrtime(true)-$began)/1e6;
        if ($ms<(int)self::$policy['minimum_ms']) return;
        self::$pending[$operation][]=['at'=>time(),'ms'=>round($ms,2),'failed'=>$failed];
        if (count(self::$pending[$operation])>20) array_shift(self::$pending[$operation]);
    }

    public static function flush(bool $force=false): void
    {
        if (!self::$pending || (!$force && time()-self::$lastFlush<60)) return;
        self::$lastFlush=time();
        global $wpdb;
        $previousError=$wpdb->last_error;
        $lock='cm_fido_dbtiming_'.md5($wpdb->options);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the connection-owned advisory lock before reading or changing shared state.
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1') {
            $wpdb->last_error=$previousError;
            return;
        }
        try {
            wp_cache_delete(self::HISTORY,'options');
            wp_cache_delete('notoptions','options');
            $history=(array)get_option(self::HISTORY,[]);
            foreach (self::$pending as $operation=>$samples) {
                $history[$operation]=array_slice(array_merge((array)($history[$operation] ?? []),$samples),-20);
            }
            update_option(self::HISTORY,$history,false);
            self::$pending=[];
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection that acquired it.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
            $wpdb->last_error=$previousError;
        }
    }

    public static function init(): void
    {
        add_action('admin_menu',static function (): void {
            add_submenu_page(CM_FIDO_Settings::PAGE_SLUG,'Database diagnostics','Database diagnostics','manage_options',
                'cm-fido-database-diagnostics',[self::class,'render']);
        },20);
        add_action('admin_post_cm_fido_database_diagnostics',[self::class,'save']);
        add_action('shutdown',static function (): void { self::flush(true); });
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sysop access required.','',['response'=>403]);
        check_admin_referer('cm_fido_database_diagnostics');
        $number=static fn(string $name,int $default): int => is_scalar($_POST[$name] ?? null) ? (int)$_POST[$name] : $default;
        update_option(self::SETTINGS,['enabled'=>isset($_POST['enabled']),
            'minimum_ms'=>max(1,min(30000,$number('minimum_ms',50))),
            'sample_every'=>max(1,min(1000,$number('sample_every',10)))],false);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-database-diagnostics'));
        exit;
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sysop access required.','',['response'=>403]);
        $settings=self::settings();
        echo '<div class="wrap"><h1>Database diagnostics</h1><p>Time sampled reads in mail queues, forwarding, mailbox listings and retention previews. Results keep the last 20 slow samples per operation. Worker settings refresh within a minute.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="cm_fido_database_diagnostics">';
        wp_nonce_field('cm_fido_database_diagnostics');
        echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked($settings['enabled'],true,false).'> Record slow database operations</label></p>';
        echo '<p><label>Minimum duration (ms) <input type="number" min="1" max="30000" name="minimum_ms" value="'.(int)$settings['minimum_ms'].'"></label></p>';
        echo '<p><label>Time every Nth operation <input type="number" min="1" max="1000" name="sample_every" value="'.(int)$settings['sample_every'].'"></label></p>';
        echo '<p><button type="submit" class="button button-primary">Save diagnostics settings</button></p></form>';
        $history=(array)get_option(self::HISTORY,[]);
        echo '<table class="widefat striped"><thead><tr><th>Operation</th><th>Slow samples retained</th><th>Maximum (ms)</th><th>Last sample (UTC)</th><th>Failed reads</th></tr></thead><tbody>';
        foreach (self::LABELS as $key=>$label) {
            $rows=$history[$key] ?? [];
            echo '<tr><th scope="row">'.esc_html($label).'</th><td>'.count($rows).'</td><td>';
            echo $rows ? esc_html((string)max(array_column($rows,'ms'))).'</td><td>'.esc_html(gmdate('Y-m-d H:i:s',max(array_column($rows,'at')))) : '—</td><td>—';
            echo '</td><td>'.count(array_filter(array_column($rows,'failed'))).'</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
