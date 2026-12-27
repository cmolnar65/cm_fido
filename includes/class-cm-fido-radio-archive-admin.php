<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Radio_Archive_Admin
{
    public const PAGE = 'cm-fido-radio-archive';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 30);
        add_action('admin_post_cm_fido_radio_archive_csv', [self::class, 'export']);
    }

    public static function menu(): void
    {
        $archive_hook = add_submenu_page(CM_FIDO_Settings::PAGE_SLUG, __('Radio Activity Log', 'anything-goes-bbs'),
            __('Radio Activity Log', 'anything-goes-bbs'), 'manage_options', self::PAGE, [self::class, 'render']);
        add_action('admin_enqueue_scripts', static function ($hook) use ($archive_hook): void {
            if ($hook === $archive_hook) {
                wp_enqueue_style('cm-fido-radio-archive-print', CM_FIDO_URL . 'assets/cm-fido-radio-archive-print.css', [], CM_FIDO_VERSION);
            }
        });
    }

    public static function filterUrl(int $port, string $call = ''): string
    {
        return add_query_arg([
            'page'=>self::PAGE, 'radio_archive_filter'=>1,
            'radio_archive_nonce'=>wp_create_nonce('cm_fido_radio_archive'),
            'port'=>$port, 'call'=>$call,
        ], admin_url('admin.php'));
    }

    public static function portFields(array $card): void
    {
        $policy = CM_FIDO_Radio_Archive::policy($card);
        $fields = [
            'radio_log_enabled' => __('Enable persistent radio activity logging', 'anything-goes-bbs'),
            'radio_log_rx' => __('Log inbound communications', 'anything-goes-bbs'),
            'radio_log_tx' => __('Log outbound requests and observed transmit events', 'anything-goes-bbs'),
            'radio_log_overheard' => __('Include overheard traffic and unidentified receive frames', 'anything-goes-bbs'),
            'radio_log_content' => __('Retain decoded message content', 'anything-goes-bbs'),
            'radio_log_events' => __('Log radio connection, frequency and station events', 'anything-goes-bbs'),
        ];
        ?>
        <fieldset>
            <legend><strong><?php esc_html_e('Radio Activity Logging', 'anything-goes-bbs'); ?></strong></legend>
            <?php foreach ($fields as $key => $label): ?>
                <p><label><input type="checkbox" name="kiss_port[<?php echo esc_attr($key); ?>]" value="1"
                    <?php checked($card[$key] ?? in_array($key, ['radio_log_rx', 'radio_log_tx', 'radio_log_events'], true)); ?>>
                    <?php echo esc_html($label); ?></label></p>
            <?php endforeach; ?>
            <p><label><?php esc_html_e('Archive retention (days; 0 = indefinitely)', 'anything-goes-bbs'); ?>
                <input type="number" min="0" max="3650" name="kiss_port[radio_log_days]" value="<?php echo esc_attr((string) $policy['radio_log_days']); ?>"></label></p>
            <p class="description"><?php esc_html_e('Off by default. Independent of map and monitor history. Only data received through the modem API is available; a transmit request is not proof of transmission. Overheard traffic and text are separately opt-in; verify local privacy and station log requirements before enabling them. Disabling or removing a port preserves existing archive files.', 'anything-goes-bbs'); ?></p>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=' . self::PAGE)); ?>"><?php esc_html_e('Open Radio Activity Log', 'anything-goes-bbs'); ?></a></p>
        </fieldset>
        <?php
    }

    /** Strict validation shared by view and export. Dates select UTC archive days. */
    public static function filters(array $input, int $now): array
    {
        $today = gmdate('Y-m-d', $now);
        $date = static function ($value) use ($today): string {
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                return $today;
            }
            [$y, $m, $d] = array_map('intval', explode('-', $value));
            return $y >= 1970 && checkdate($m, $d, $y) ? $value : $today;
        };
        $from = $date($input['from'] ?? '');
        $to = $date($input['to'] ?? '');
        if ($from > $to || strtotime($to . ' UTC') - strtotime($from . ' UTC') > 30 * 86400) {
            throw new InvalidArgumentException('Select up to 31 UTC days in order.');
        }
        $port = filter_var($input['port'] ?? 0, FILTER_VALIDATE_INT);
        $port = is_int($port) && $port >= 3 && $port <= 255 ? $port : 0;
        $direction = in_array($input['direction'] ?? '', ['RX', 'TX', 'EVENT'], true) ? $input['direction'] : '';
        $band = is_string($input['band'] ?? null) ? $input['band'] : '';
        $band = in_array($band, array_merge(array_keys(CM_FIDO_JS8_Received::BANDS), ['unknown']), true) ? $band : '';
        $call = is_string($input['call'] ?? null) ? strtoupper(trim($input['call'])) : '';
        $call = preg_match('/^[A-Z0-9@\/-]{1,24}$/D', $call) ? $call : '';
        $search = is_string($input['search'] ?? null) ? substr(sanitize_text_field($input['search']), 0, 100) : '';
        $zone = in_array($input['zone'] ?? '', ['UTC', 'local', 'Asia/Kolkata'], true) ? $input['zone'] : 'UTC';
        $page = filter_var($input['log_page'] ?? 1, FILTER_VALIDATE_INT);
        $page = is_int($page) ? max(1, min(100000, $page)) : 1;
        return compact('from', 'to', 'port', 'direction', 'band', 'call', 'search', 'zone', 'page');
    }

    private static function authorized(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not authorized to view the radio archive.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
    }

    private static function request(bool $export): array
    {
        self::authorized();
        if ($export || isset($_GET['radio_archive_filter'])) {
            check_admin_referer('cm_fido_radio_archive', 'radio_archive_nonce');
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- All request fields are validated individually by filters().
            $input = wp_unslash($_GET);
        } else {
            $input = [];
        }
        try {
            return self::filters($input, time());
        } catch (InvalidArgumentException $e) {
            wp_die(esc_html__('Choose an ordered date range of no more than 31 UTC days.', 'anything-goes-bbs'));
        }
    }

    public static function columns(): array
    {
        return ['time', 'display_time', 'port', 'driver', 'direction', 'kind', 'status', 'local', 'from', 'to', 'grid',
            'dial', 'dial_source', 'frequency', 'band', 'offset', 'snr', 'speed', 'mode', 'power', 'origin', 'operator', 'request_id', 'overheard', 'text'];
    }

    private static function values(array $row, array $filter): array
    {
        $zone = $filter['zone'] === 'local' ? wp_timezone() : new DateTimeZone($filter['zone']);
        $time = new DateTimeImmutable('@' . $row['time']);
        $row['time'] = $time->format('Y-m-d H:i:s') . ' UTC';
        $row['display_time'] = $time->setTimezone($zone)->format('Y-m-d H:i:s T (P)');
        $row['band'] = CM_FIDO_Radio_Archive::band($row);
        $row['overheard'] = isset($row['overheard']) ? ($row['overheard'] ? 'yes' : 'no') : '';
        return array_map(static fn(string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '', self::columns());
    }

    /** Compact, printable presentation; all individual columns remain in CSV. */
    private static function logbookRow(array $row, array $filter): array
    {
        $v = array_combine(self::columns(), self::values($row, $filter));
        $radio = [];
        foreach (['dial' => 'Dial Hz', 'frequency' => 'RF Hz', 'offset' => 'Offset Hz', 'snr' => 'SNR dB', 'speed' => 'Speed', 'power' => 'Power'] as $key => $label) {
            if ($v[$key] !== '') { $radio[] = $label . ': ' . $v[$key]; }
        }
        if ($v['dial_source'] !== '') { $radio[] = $v['dial_source']; }
        $call = $v['local'] . ($v['from'] !== '' || $v['to'] !== '' ? "\n" . $v['from'] . ' → ' . $v['to'] : '');
        $meta = array_filter([$v['grid'], $v['origin'], $v['operator'], $v['request_id'] !== '' ? 'ID ' . $v['request_id'] : '', $v['overheard'] === 'yes' ? __('Overheard / unidentified', 'anything-goes-bbs') : ''], static fn($s) => $s !== '');
        return [$v['time'] . ($filter['zone'] !== 'UTC' ? "\n" . $v['display_time'] : ''), $v['port'] . ' / ' . $v['driver'],
            $v['direction'] . "\n" . $v['kind'] . "\n" . $v['status'], $call, $v['band'] . "\n" . implode("\n", $radio),
            implode("\n", $meta), $v['text']];
    }

    private static function filterFields(array $filter): void
    {
        $labels = ['from' => __('From (UTC day)', 'anything-goes-bbs'), 'to' => __('To (UTC day)', 'anything-goes-bbs'),
            'port' => __('Port (0 = all)', 'anything-goes-bbs'), 'call' => __('Callsign', 'anything-goes-bbs'),
            'search' => __('Message contains', 'anything-goes-bbs')];
        foreach ($labels as $key => $label) {
            echo '<label>' . esc_html($label) . ' <input name="' . esc_attr($key) . '" type="' . esc_attr(in_array($key, ['from', 'to'], true) ? 'date' : ($key === 'port' ? 'number' : 'text')) . '" value="' . esc_attr((string) $filter[$key]) . '"></label> ';
        }
        $options = [
            'direction' => ['' => __('All directions', 'anything-goes-bbs'), 'RX' => 'RX', 'TX' => 'TX', 'EVENT' => __('Events', 'anything-goes-bbs')],
            'band' => ['' => __('All bands', 'anything-goes-bbs'), 'unknown' => __('Unknown', 'anything-goes-bbs')] + array_combine(array_keys(CM_FIDO_JS8_Received::BANDS), array_keys(CM_FIDO_JS8_Received::BANDS)),
            'zone' => ['UTC' => 'UTC', 'local' => __('WordPress local time', 'anything-goes-bbs'), 'Asia/Kolkata' => __('Indian Standard Time', 'anything-goes-bbs')],
        ];
        $names = ['direction' => __('Direction', 'anything-goes-bbs'), 'band' => __('Band', 'anything-goes-bbs'), 'zone' => __('Reporting time zone', 'anything-goes-bbs')];
        foreach ($options as $key => $choices) {
            echo '<label>' . esc_html($names[$key]) . ' <select name="' . esc_attr($key) . '">';
            foreach ($choices as $value => $label) {
                echo '<option value="' . esc_attr($value) . '" ' . selected($filter[$key], $value, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select></label> ';
        }
    }

    public static function render(): void
    {
        $filter = self::request(false);
        $directory = CM_FIDO_Radio_Archive::directory();
        $args = $filter;
        unset($args['page']);
        $args += ['page' => self::PAGE, 'radio_archive_filter' => 1, 'radio_archive_nonce' => wp_create_nonce('cm_fido_radio_archive')];
        ?>
        <div class="wrap" id="cm-fido-radio-log">
            <h1><?php esc_html_e('Radio Activity Log', 'anything-goes-bbs'); ?></h1>
            <p><?php esc_html_e('Private RF archive. UTC day selection; reporting time can also be local or Indian Standard Time. Rows are grouped by descending day, then port and recording order. Unknown data is left blank. TX requests and API-observed activity are separate; neither proves successful over-the-air reception.', 'anything-goes-bbs'); ?></p>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="radio-log-controls">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <input type="hidden" name="radio_archive_filter" value="1">
                <?php wp_nonce_field('cm_fido_radio_archive', 'radio_archive_nonce', false); self::filterFields($filter); ?>
                <button class="button button-primary"><?php esc_html_e('Filter', 'anything-goes-bbs'); ?></button>
            </form>
            <p class="radio-log-controls">
                <a class="button" href="<?php echo esc_url(add_query_arg(array_merge($args, ['action' => 'cm_fido_radio_archive_csv']), admin_url('admin-post.php'))); ?>"><?php esc_html_e('Export filtered CSV', 'anything-goes-bbs'); ?></a>
                <?php esc_html_e('Use the browser Print command for the current log page. CSV exports all matching records in the selected range. An archive integrity error marks an unreadable or damaged record; checksums cannot prove the log was not modified or deleted.', 'anything-goes-bbs'); ?>
            </p>
            <p><?php esc_html_e('Archive storage by port:', 'anything-goes-bbs'); ?>
                <?php foreach (CM_FIDO_Radio_Archive::storage($directory) as $port => $bytes): ?>
                    <?php echo esc_html('Port ' . $port . ': ' . size_format($bytes) . ' '); ?>
                <?php endforeach; ?>
            </p>
            <?php foreach (CM_FIDO_KISS_Port_Settings::liveStatus() as $port => $status):
                if (!is_array($status['radio_archive'] ?? null)) { continue; }
                $health = $status['radio_archive']; ?>
                <p><?php echo esc_html('Port ' . $port . ': ' . (!empty($health['enabled']) ? __('logging enabled', 'anything-goes-bbs') : __('logging disabled', 'anything-goes-bbs')) . '; ' . __('write failures since worker startup:', 'anything-goes-bbs') . ' ' . (int) ($health['failures'] ?? 0)); ?>
                    <?php if (!empty($health['last_write'])) { echo esc_html(' — ' . gmdate('Y-m-d H:i:s', (int) $health['last_write']) . ' UTC'); } ?></p>
            <?php endforeach; ?>
            <p><?php echo esc_html($filter['from'] . ' — ' . $filter['to'] . ' UTC; ' . __('Port', 'anything-goes-bbs') . ': ' . ($filter['port'] ?: __('All', 'anything-goes-bbs')) . '; ' . $filter['direction'] . ' ' . $filter['band'] . ' ' . $filter['call'] . ' ' . $filter['search']); ?></p>
            <div style="overflow-x:auto"><table class="widefat striped"><thead><tr>
                <?php foreach ([__('Time', 'anything-goes-bbs'), __('Port / modem', 'anything-goes-bbs'), __('Activity / status', 'anything-goes-bbs'), __('Local / from / to', 'anything-goes-bbs'), __('Radio', 'anything-goes-bbs'), __('Details', 'anything-goes-bbs'), __('Message', 'anything-goes-bbs')] as $column): ?><th><?php echo esc_html($column); ?></th><?php endforeach; ?>
            </tr></thead><tbody>
            <?php
            $seen = 0;
            $shown = 0;
            $more = false;
            foreach (CM_FIDO_Radio_Archive::rows($directory, $filter) as $row) {
                if ($seen++ < ($filter['page'] - 1) * 100) { continue; }
                if ($shown >= 100) { $more = true; break; }
                $shown++;
                echo '<tr>';
                foreach (self::logbookRow($row, $filter) as $value) {
                    echo '<td style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html($value) . '</td>';
                }
                echo '</tr>';
            }
            if (!$shown) {
                echo '<tr><td colspan="' . esc_attr('7') . '">' . esc_html__('No matching archive records.', 'anything-goes-bbs') . '</td></tr>';
            }
            ?>
            </tbody></table></div>
            <p><?php echo esc_html(__('Page', 'anything-goes-bbs') . ' ' . $filter['page']); ?>
                <?php if ($filter['page'] > 1): ?><a href="<?php echo esc_url(add_query_arg($args + ['log_page' => $filter['page'] - 1], admin_url('admin.php'))); ?>"><?php esc_html_e('Previous', 'anything-goes-bbs'); ?></a><?php endif; ?>
                <?php if ($more): ?><a href="<?php echo esc_url(add_query_arg($args + ['log_page' => $filter['page'] + 1], admin_url('admin.php'))); ?>"><?php esc_html_e('Next', 'anything-goes-bbs'); ?></a><?php endif; ?>
            </p>
        </div>
        <?php
    }

    public static function writeCsv($fp, string $directory, array $filter): void
    {
        fputcsv($fp, self::columns(), ',', '"', '');
        foreach (CM_FIDO_Radio_Archive::rows($directory, $filter) as $row) {
            if (fputcsv($fp, array_map([CM_FIDO_Radio_Archive::class, 'csvValue'], self::values($row, $filter)), ',', '"', '') === false) {
                break;
            }
        }
    }

    public static function export(): void
    {
        $filter = self::request(true);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="radio-activity-' . $filter['from'] . '-' . $filter['to'] . '.csv"');
        // phpcs:disable WordPress.WP.AlternativeFunctions -- Stream CSV directly to authorized response, no public or temporary file.
        $fp = fopen('php://output', 'w');
        self::writeCsv($fp, CM_FIDO_Radio_Archive::directory(), $filter);
        fclose($fp);
        // phpcs:enable WordPress.WP.AlternativeFunctions
        exit;
    }
}
