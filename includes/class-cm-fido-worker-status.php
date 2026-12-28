<?php

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-rig-health.php';
require_once __DIR__ . '/class-cm-fido-js8-allcall.php';

/** Read-only status for the local Fido systemd units and host. */
final class CM_FIDO_Worker_Status
{
    private const WATCHERS = [
        'cm-fido-worker-update.path' => 'cm-fido-worker-update.service',
        'cm-fido-worker-manual.path' => 'cm-fido-worker-manual.service',
    ];

    private const PROPERTIES = [
        'Id', 'UnitFileState', 'ActiveState', 'SubState', 'Result', 'MainPID',
        'ExecMainStartTimestamp', 'NRestarts', 'Unit', 'InvocationID',
        'MemoryCurrent','CPUUsageNSec','TasksCurrent',
    ];

    private static function renderAllcall(array $cards, array $snapshot): void
    {
        $rows = [];
        foreach ($cards as $card) {
            if (!is_array($card) || !in_array($card['driver'] ?? '', ['js8','js8modem'], true)) continue;
            $live = CM_FIDO_KISS_Port_Status::current($card, $snapshot);
            $stats = $live['allcall'] ?? [];
            $row = [(string)$card['portnum'], CM_FIDO_JS8_Allcall::enabled($card) ? 'ON' : 'OFF',
                CM_FIDO_JS8_Allcall::enabled($card, 'js8_allcall') ? 'ON' : 'OFF',
                (string)CM_FIDO_JS8_Allcall::minutes($card, 'js8_allcall_cooldown')];
            foreach (['received','incomplete','queued','pending','submitted','suppressed'] as $key) {
                $row[] = isset($stats[$key]) ? (string)(int)$stats[$key] : '—';
            }
            $rows[] = $row;
        }
        if (!$rows) return;
        echo '<h2>' . esc_html__('JS8 @ALLCALL since worker start', 'anything-goes-bbs') . '</h2>';
        self::table(['Port','BBS AUTO','Participate','Cooldown (min)','Received','Incomplete','Queued','Pending','Submitted','Suppressed'], $rows);
    }

    private static function renderRigHealth(array $cards, array $snapshot, int $now): void
    {
        $rows = [];
        foreach ($cards as $card) {
            if (!is_array($card) || ($card['driver'] ?? '') !== 'js8modem' || empty($card['portnum'])) continue;
            $live = CM_FIDO_KISS_Port_Status::current($card, $snapshot);
            $state = CM_FIDO_KISS_Port_Status::stateLabel($card, $live);
            $rows[] = [(string) $card['portnum'], $state, empty($card['enabled']) ? '' :
                CM_FIDO_JS8_Rig_Health::fromPort($live, $now)];
        }
        if (!$rows) return;
        echo '<h2>' . esc_html__('JS8Modem rig health', 'anything-goes-bbs') . '</h2>';
        self::table([__('Port', 'anything-goes-bbs'), __('Modem API', 'anything-goes-bbs'),
            __('Rig diagnostics at page load', 'anything-goes-bbs')], $rows);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view worker status.', 'anything-goes-bbs'), '', ['response' => 403]);
        }

        echo '<div class="wrap"><h1>' . esc_html__('Worker Status', 'anything-goes-bbs') . '</h1>';
        CM_FIDO_Worker_Report::renderRestartHelper();
        self::render_host();
        $cards = CM_FIDO_KISS_Port_Settings::ports();
        $snapshot = CM_FIDO_KISS_Port_Settings::liveStatus();
        self::renderRigHealth($cards, $snapshot, time());
        self::renderAllcall($cards, $snapshot);
        $status = self::worker_rows();
        CM_FIDO_Worker_Resources::render($status[3] ?? null);
        if ($status === null) {
            echo '<p>' . esc_html__('Local systemd status is unavailable to WordPress.', 'anything-goes-bbs') . '</p></div>';
            return;
        }
        [$services, $timers, $timer_details, $units] = $status;

        $state_headers = [__('Unit file state', 'anything-goes-bbs'), __('State', 'anything-goes-bbs'), __('Substate', 'anything-goes-bbs')];
        echo '<h2 id="cm-fido-worker-services">' . esc_html__('Services', 'anything-goes-bbs') . '</h2><p>'
            . esc_html__('The restart count covers automatic restarts managed by systemd. A oneshot service can be inactive between timer runs.', 'anything-goes-bbs')
            . '</p>';
        CM_FIDO_Worker_Report::renderSummary($units);
        $manual = CM_FIDO_Worker_Report::manualAvailable($units);
        $canSelect = false;
        foreach ($services as &$row) {
            $unit = $row[0];
            $properties = $units[$unit];
            $row = array_merge($row, CM_FIDO_Worker_Report::buildColumns($unit, $properties));
            $canSelect = $canSelect || ($manual && CM_FIDO_Worker_Report::restartable($unit, $properties));
        }
        unset($row);
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(CM_FIDO_Worker_Report::ACTION) . '">';
        wp_nonce_field(CM_FIDO_Worker_Report::ACTION);
        self::table(array_merge([__('Service', 'anything-goes-bbs')], $state_headers, [
            __('Result', 'anything-goes-bbs'), __('PID', 'anything-goes-bbs'), __('Last process start', 'anything-goes-bbs'),
            __('Automatic restarts', 'anything-goes-bbs'), __('Running build', 'anything-goes-bbs'),
            __('Matches installed build', 'anything-goes-bbs'), __('Restart', 'anything-goes-bbs'),
        ]), $services, static function (string $unit) use ($manual, $units): void {
            $eligible = CM_FIDO_Worker_Report::restartable($unit, $units[$unit]);
            echo '<td>';
            if ($eligible) {
                /* translators: %s is a worker's systemd unit. */
                $restartLabel = sprintf(__('Restart %s', 'anything-goes-bbs'), $unit);
                echo '<input type="checkbox" name="workers[]" value="' . esc_attr($unit) . '" aria-label="'
                    . esc_attr($restartLabel) . '"' . disabled(!$manual, true, false) . '>';
            } else {
                echo '—';
            }
            echo '</td>';
        });
        echo '<p><button type="submit" class="button button-secondary"' . disabled(!$canSelect, true, false) . '>'
            . esc_html__('Restart Selected Workers', 'anything-goes-bbs') . '</button> '
            . esc_html__('Restarting a worker may disconnect its active sessions.', 'anything-goes-bbs') . '</p></form>';
        $watchers = [];
        foreach (self::WATCHERS as $name => $service) {
            $unit = $units[$name] ?? [];
            if (!$unit || !isset($units[$service])) {
                /* translators: systemd unit name. */
                $warning = sprintf(__('Missing restart unit %s.', 'anything-goes-bbs'), !$unit ? $name : $service);
            } elseif (($unit['ActiveState'] ?? '') !== 'active') {
                /* translators: systemd path unit name. */
                $warning = sprintf(__('Restart watcher %s is inactive.', 'anything-goes-bbs'), $name);
            } else {
                $warning = '';
            }
            if ($warning !== '') {
                echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>';
            }
            $watchers[] = [
                $name, $unit['UnitFileState'] ?? __('Not installed', 'anything-goes-bbs'),
                $unit['ActiveState'] ?? '', $unit['SubState'] ?? '', $unit['Unit'] ?? $service,
            ];
        }
        echo '<h2>' . esc_html__('Path Watchers', 'anything-goes-bbs') . '</h2>';
        self::table(array_merge([__('Path unit', 'anything-goes-bbs')], $state_headers, [
            __('Activates', 'anything-goes-bbs'),
        ]), $watchers);
        echo '<h2>' . esc_html__('Timers', 'anything-goes-bbs') . '</h2>';
        if ($timers && $timer_details === null) {
            echo '<p>' . esc_html__('Timer trigger times are unavailable.', 'anything-goes-bbs') . '</p>';
        }
        self::table(array_merge([__('Timer', 'anything-goes-bbs')], $state_headers, [
            __('Activates', 'anything-goes-bbs'), __('Last trigger', 'anything-goes-bbs'), __('Next trigger', 'anything-goes-bbs'),
        ]), $timers);
        echo '</div>';
    }

    public static function terminal_status(): string
    {
        $lines = ['Worker status', CM_FIDO_Worker_Report::restartHelperMessage(), 'System uptime: ' . self::uptime(), 'Disk space:'];
        foreach (self::disk_rows() as [$path, $capacity, $available, $used]) {
            $lines[] = $path . ($capacity === '' ? ': unavailable' : ': ' . $available . ' free of ' . $capacity . ' (' . $used . ' used)');
        }
        $status = self::worker_rows();
        if ($status === null) {
            $lines[] = 'Local systemd status is unavailable.';
            return implode("\n", $lines);
        }
        [$services, $timers, $timer_details] = $status;
        $lines[] = 'Services:';
        if (!$services) {
            $lines[] = 'No Fido services found.';
        }
        foreach ($services as [$id, $enabled, $state, $substate, $result, $pid, $started, $restarts]) {
            $lines[] = "$id: $enabled, $state/$substate";
            $lines[] = '  Result ' . ($result ?: '-') . ', PID ' . ($pid !== '' ? $pid : '-')
                . ', automatic restarts ' . ($restarts !== '' ? $restarts : '-');
            $lines[] = '  Last start: ' . ($started ?: '-');
        }
        $lines[] = 'Timers:';
        if (!$timers) {
            $lines[] = 'No Fido timers found.';
        } elseif ($timer_details === null) {
            $lines[] = 'Timer trigger times are unavailable.';
        }
        foreach ($timers as [$id, $enabled, $state, $substate, $activates, $last, $next]) {
            $lines[] = "$id: $enabled, $state/$substate";
            $lines[] = '  Activates: ' . ($activates ?: '-');
            $lines[] = '  Last trigger: ' . ($last ?: '-');
            $lines[] = '  Next trigger: ' . ($next ?: '-');
        }
        return implode("\n", $lines);
    }

    private static function worker_rows(): ?array
    {
        $units = self::units();
        if ($units === null) {
            return null;
        }
        $services = $timers = [];
        $timer_details = self::timer_details();
        foreach ($units as $unit) {
            if (str_ends_with($unit['Id'], '.path')) {
                continue;
            }
            $state = [$unit['UnitFileState'] ?? '', $unit['ActiveState'] ?? '', $unit['SubState'] ?? ''];
            if (str_ends_with($unit['Id'], '.timer')) {
                $schedule = $timer_details[$unit['Id']] ?? [];
                $timers[] = array_merge([$unit['Id']], $state, [
                    $schedule['activates'] ?? $unit['Unit'] ?? '',
                    self::timer_date($schedule['last'] ?? null),
                    self::timer_date($schedule['next'] ?? null),
                ]);
            } else {
                $services[] = array_merge([$unit['Id']], $state, [
                    $unit['Result'] ?? '', $unit['MainPID'] ?? '', self::date($unit['ExecMainStartTimestamp'] ?? ''),
                    $unit['NRestarts'] ?? '',
                ]);
            }
        }

        return [$services, $timers, $timer_details, $units];
    }

    private static function render_host(): void
    {
        echo '<h2>' . esc_html__('Host', 'anything-goes-bbs') . '</h2>';
        /* translators: Host uptime. */
        echo '<p>' . esc_html(sprintf(__('System uptime: %s', 'anything-goes-bbs'), self::uptime())) . '</p>';
        self::table([__('Filesystem path', 'anything-goes-bbs'), __('Capacity', 'anything-goes-bbs'),
            __('Available', 'anything-goes-bbs'), __('Used', 'anything-goes-bbs')], self::disk_rows());
    }

    private static function uptime(): string
    {
        $raw = @file_get_contents('/proc/uptime', false, null, 0, 128);
        if (is_string($raw) && preg_match('/^([0-9]+)(?:\.[0-9]+)?\s/', $raw, $matches)) {
            $seconds = (int) $matches[1];
            /* translators: 1: whole days, 2: whole hours, 3: whole minutes. */
            $uptime = sprintf(__('%1$d days, %2$d hours, %3$d minutes', 'anything-goes-bbs'),
                intdiv($seconds, DAY_IN_SECONDS), intdiv($seconds % DAY_IN_SECONDS, HOUR_IN_SECONDS),
                intdiv($seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS));
        } else {
            $uptime = __('Unavailable', 'anything-goes-bbs');
        }
        return $uptime;
    }

    private static function disk_rows(): array
    {
        $rows = [];
        foreach (['/', ABSPATH, '/var/lib/cm-fido', '/var/lib/cm-fido-packet', CM_FIDO_KISS_Port_Settings::stateDirectory()] as $path) {
            $path = untrailingslashit($path) ?: '/';
            if (isset($rows[$path]) || !is_dir($path)) {
                continue;
            }
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
            $rows[$path] = $total === false || $free === false || $total <= 0
                ? [$path, '', '', '']
                : [$path, size_format($total), size_format($free),
                    sprintf('%d%%', max(0, min(100, (int) round(100 * ($total - $free) / $total))))];
        }
        return $rows;
    }

    /** @return array<string, array{string, string}>|null Installed service states, or null if systemd is unavailable. */
    public static function service_states(): ?array
    {
        $units = self::units();
        if ($units === null) {
            return null;
        }
        $states = [];
        foreach ($units as $name => $unit) {
            if (str_ends_with($name, '.service')) {
                $states[$name] = [$unit['ActiveState'] ?? '', $unit['SubState'] ?? ''];
            }
        }
        return $states;
    }

    public static function units(): ?array
    {
        $listing = self::systemctl(['list-unit-files', 'cm-fido-*.service', 'cm-fido-*.timer', 'cm-fido-worker-*.path', '--no-legend']);
        if ($listing === null) {
            return null;
        }
        preg_match_all('/^\s*(cm-fido-[a-z0-9-]+\.(?:service|timer)|cm-fido-worker-(?:update|manual)\.path)(?=\s|$)/m', $listing, $matches);
        $names = array_values(array_unique($matches[1]));
        if (!$names) {
            return [];
        }
        $details = self::systemctl(array_merge(['show', '--all', '--property=' . implode(',', self::PROPERTIES), '--'], $names));
        if ($details === null) {
            return null;
        }

        $units = [];
        foreach (preg_split('/\r?\n[ \t]*\r?\n/', trim($details)) as $block) {
            $unit = [];
            foreach (preg_split('/\r?\n/', $block) as $line) {
                $pair = explode('=', $line, 2);
                if (count($pair) === 2 && in_array($pair[0], self::PROPERTIES, true)) {
                    $unit[$pair[0]] = $pair[1];
                }
            }
            if (in_array($unit['Id'] ?? '', $names, true)) {
                $units[$unit['Id']] = $unit;
            }
        }
        ksort($units);
        return count($units) === count($names) ? $units : null;
    }

    private static function systemctl(array $args): ?string
    {
        if (!function_exists('proc_open') || !is_executable('/usr/bin/timeout') || !is_executable('/usr/bin/systemctl')) {
            return null;
        }
        // Only fixed read-only subcommands and validated Fido unit names are passed, without a shell.
        $command = array_merge(['/usr/bin/timeout', '--kill-after=1s', '3s', '/usr/bin/systemctl',
            '--system', '--no-pager', '--no-ask-password'], $args);
        $process = @proc_open($command, [ // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Run the fixed, read-only systemctl query with an argument array and no shell.
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, null, ['LC_ALL' => 'C', 'TZ' => 'UTC', 'SYSTEMD_COLORS' => '0']);
        if (!is_resource($process)) {
            return null;
        }
        $output = stream_get_contents($pipes[1], 262144);
        fclose($pipes[1]); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the systemctl subprocess pipe.
        return proc_close($process) === 0 && is_string($output) && strlen($output) < 262144 ? $output : null;
    }

    private static function date(string $value): string
    {
        $timestamp = $value === '' || $value === 'n/a' ? false : strtotime($value);
        return $timestamp === false ? '' : wp_date('Y-m-d H:i:s T', $timestamp);
    }

    private static function timer_details(): ?array
    {
        $output = self::systemctl(['list-timers', '--all', '--output=json', 'cm-fido-*.timer']);
        $rows = $output === null ? null : json_decode($output, true);
        return is_array($rows) ? array_column($rows, null, 'unit') : null;
    }

    private static function timer_date($microseconds): string
    {
        // systemctl JSON uses Unix microseconds for the next and last fields.
        return is_int($microseconds) && $microseconds > 0
            ? wp_date('Y-m-d H:i:s T', intdiv($microseconds, 1000000))
            : '';
    }

    private static function table(array $headers, array $rows, ?callable $action = null): void
    {
        if (!$rows) {
            echo '<p>' . esc_html__('No entries found.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($headers as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $index => $cell) {
                $value = esc_html($cell === '' ? '—' : (string) $cell);
                if ($index === 0) {
                    echo '<th scope="row">' . $value . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
                } else {
                    echo '<td>' . $value . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
                }
            }
            if ($action !== null) {
                $action($row[0]);
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}
