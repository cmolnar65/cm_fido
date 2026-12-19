<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Report systemd state and submit bounded requests to the root-installed watcher. */
final class CM_FIDO_Worker_Report
{
    private const ACTION = 'cm_fido_restart_workers';
    private const DIRECTORY = '/var/lib/cm-fido-worker-update';
    private const UPDATE = 'cm-fido-worker-update.service';
    private const MANUAL = 'cm-fido-worker-manual.path';
    private const UNITS = [
        'cm-fido-aprs-is.service', 'cm-fido-axip.service', 'cm-fido-binkp.service',
        'cm-fido-js8.service', 'cm-fido-kiss.service', 'cm-fido-mail.service',
        'cm-fido-nntp.service', 'cm-fido-telnet.service', 'cm-fido-vara.service',
    ];

    private static function build(string $directory): array
    {
        $path = rtrim($directory, '/') . '/build-info.json';
        $raw = is_readable($path) ? file_get_contents($path, false, null, 0, 1024) : false;
        $build = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($build) && is_string($build['id'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $build['id'])
            && is_string($build['revision'] ?? null) && preg_match('/^(?:unknown|[0-9a-f]{12}(?:-dirty)?)$/D', $build['revision'])
            ? $build : [];
    }

    public static function recordStartup(): void
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        $invocation = getenv('INVOCATION_ID');
        $argument = $_SERVER['argv'][0] ?? '';
        if (!is_string($invocation) || !preg_match('/^[0-9a-f]{32}$/D', $invocation) || !is_string($argument)
            || !str_ends_with($argument, '-worker.php')) {
            return;
        }
        $script = realpath($argument);
        if ($script === false || basename(dirname($script)) !== 'worker') {
            return;
        }
        $unit = substr(basename($script), 0, -strlen('-worker.php')) . '.service';
        if (!in_array($unit, self::UNITS, true)) {
            return;
        }
        $directory = dirname($script, 2);
        $build = self::build($directory);
        update_option('cm_fido_worker_build_' . $unit, [
            'invocation' => $invocation,
            'pid' => getmypid(),
            'version' => realpath($directory) === realpath(CM_FIDO_DIR) ? CM_FIDO_VERSION : '',
            'build' => $build,
        ], false);
    }

    private static function units(): array
    {
        if (!function_exists('proc_open') || !is_executable('/usr/bin/systemctl') || !is_executable('/usr/bin/timeout')) {
            return [];
        }
        // Read fixed properties from fixed units. No shell or caller-supplied command arguments.
        $process = @proc_open(array_merge(['/usr/bin/timeout', '3s', '/usr/bin/systemctl', 'show', '--no-pager',
            '--property=Id,LoadState,ActiveState,SubState,MainPID,InvocationID,ExecMainStartTimestamp,ExecMainExitTimestamp,Result'],
            self::UNITS, [self::UPDATE, self::MANUAL]), [0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return [];
        }
        $output = stream_get_contents($pipes[1], 32768);
        fclose($pipes[1]);
        proc_close($process);
        $units = [];
        foreach (preg_split('/\r?\n\r?\n/', trim((string) $output)) ?: [] as $block) {
            $properties = [];
            foreach (explode("\n", $block) as $line) {
                $parts = explode('=', $line, 2);
                if (count($parts) === 2) {
                    $properties[$parts[0]] = $parts[1];
                }
            }
            if (!empty($properties['Id'])) {
                $units[$properties['Id']] = $properties;
            }
        }
        return $units;
    }

    private static function timestamp(string $value): string
    {
        $time = strtotime($value);
        return $time === false ? '—' : wp_date('M j, Y H:i:s T', $time);
    }

    private static function result(): array
    {
        $path = self::DIRECTORY . '/manual-result';
        $raw = is_readable($path) ? file_get_contents($path, false, null, 0, 128) : false;
        return is_string($raw) && preg_match('/^([0-9a-f]{32}) ([0-9]{1,12}) (success|failed)\n?$/D', $raw, $match)
            ? ['id' => $match[1], 'time' => (int) $match[2], 'result' => $match[3]] : [];
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $units = self::units();
        $unknown = __('Unknown', 'anything-goes-bbs');
        $installed = self::build(CM_FIDO_DIR);
        $path = self::DIRECTORY . '/manual-request';
        $manual = ($units[self::MANUAL]['ActiveState'] ?? '') === 'active' && is_file($path) && is_writable($path);
        $watcher = $units[self::UPDATE] ?? [];
        $result = self::result();
        $noticeKey = self::ACTION . '_' . get_current_user_id();
        $notice = get_transient($noticeKey);
        if (is_string($notice)) {
            delete_transient($noticeKey);
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }

        echo '<h2 id="cm-fido-worker-status">' . esc_html__('Last Worker Restart and Version', 'anything-goes-bbs') . '</h2>';
        /* translators: 1: plugin version, 2: build revision, 3: package identifier. */
        $label = __('%1$s · %2$s · %3$s', 'anything-goes-bbs');
        $formatBuild = static fn(string $version, array $build): string => $build === []
            ? ($version === '' ? $unknown : $version . ' · ' . $unknown)
            : sprintf($label, $version === '' ? $unknown : $version, $build['revision'], substr($build['id'], 0, 12));
        echo '<p>' . esc_html__('Installed build', 'anything-goes-bbs') . ' · '
            . esc_html($formatBuild(CM_FIDO_VERSION, $installed)) . '</p>';
        echo '<p>' . esc_html__('Last update watcher run', 'anything-goes-bbs') . ' · '
            . esc_html(self::timestamp($watcher['ExecMainStartTimestamp'] ?? '')) . ' · '
            . esc_html(($watcher['ActiveState'] ?? '') === 'activating' ? __('In progress', 'anything-goes-bbs')
                : (empty($watcher['ExecMainStartTimestamp']) || $watcher['ExecMainStartTimestamp'] === 'n/a' ? $unknown : ($watcher['Result'] ?? $unknown))) . '</p>';
        if ($manual) {
            $pending = file_get_contents($path, false, null, 0, 1024);
            if (is_string($pending) && preg_match('/^([0-9a-f]{32}) /D', $pending, $match)
                && $match[1] !== ($result['id'] ?? '')) {
                echo '<p>' . esc_html(filemtime($path) >= time() - 120
                    ? __('A selected-worker restart is pending.', 'anything-goes-bbs')
                    : __('The last restart request did not report completion.', 'anything-goes-bbs')) . '</p>';
            }
        }
        if ($result !== []) {
            echo '<p>' . esc_html__('Last selected-worker restart batch', 'anything-goes-bbs') . ' · '
                . esc_html(wp_date('M j, Y H:i:s T', $result['time'])) . ' · '
                . esc_html($result['result'] === 'success' ? __('Completed', 'anything-goes-bbs') : __('Failed', 'anything-goes-bbs')) . '</p>';
        }
        if (!$manual) {
            echo '<p>' . esc_html__('Selected-worker restarts require the active manual watcher and a writable request marker.', 'anything-goes-bbs') . '</p>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Restart', 'anything-goes-bbs'), __('Worker', 'anything-goes-bbs'), __('State', 'anything-goes-bbs'),
            __('Last started', 'anything-goes-bbs'), __('Running build', 'anything-goes-bbs'), __('Matches installed build', 'anything-goes-bbs')] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $canSelect = false;
        foreach (self::UNITS as $unit) {
            $status = $units[$unit] ?? [];
            $active = ($status['ActiveState'] ?? '') === 'active';
            $enabled = $manual && $active;
            $canSelect = $canSelect || $enabled;
            $recorded = (array) get_option('cm_fido_worker_build_' . $unit, []);
            if (!$active || empty($status['InvocationID']) || ($recorded['invocation'] ?? '') !== $status['InvocationID']
                || (string) ($recorded['pid'] ?? '') !== ($status['MainPID'] ?? '')) {
                $recorded = [];
            }
            $build = $recorded['build'] ?? [];
            $match = $installed === [] || $build === [] ? $unknown
                : ($installed['id'] === $build['id'] ? __('Yes', 'anything-goes-bbs') : __('No', 'anything-goes-bbs'));
            /* translators: %s is the systemd worker unit. */
            $check = sprintf(__('Restart %s', 'anything-goes-bbs'), $unit);
            echo '<tr><td><input type="checkbox" name="workers[]" value="' . esc_attr($unit) . '" aria-label="'
                . esc_attr($check) . '"' . disabled(!$enabled, true, false) . '></td><th scope="row">' . esc_html($unit) . '</th><td>'
                . esc_html(isset($status['ActiveState']) ? $status['ActiveState'] . ' / ' . ($status['SubState'] ?? '') : $unknown)
                . '</td><td>' . esc_html(self::timestamp($status['ExecMainStartTimestamp'] ?? '')) . '</td><td>'
                . esc_html($formatBuild($recorded['version'] ?? '', $build)) . '</td><td>' . esc_html($match) . '</td></tr>';
        }
        echo '</tbody></table><p><button type="submit" class="button button-secondary"' . disabled(!$canSelect, true, false) . '>'
            . esc_html__('Restart Selected Workers', 'anything-goes-bbs') . '</button> '
            . esc_html__('Restarting a worker may disconnect its active sessions.', 'anything-goes-bbs') . '</p></form>';
    }

    public static function restart(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value must exactly match a fixed unit.
        $requested = isset($_POST['workers']) && is_array($_POST['workers']) ? wp_unslash($_POST['workers']) : [];
        $units = self::units();
        $selected = [];
        foreach ($requested as $unit) {
            if (!is_string($unit) || !in_array($unit, self::UNITS, true) || ($units[$unit]['ActiveState'] ?? '') !== 'active') {
                self::redirect(__('Select only running workers from the table.', 'anything-goes-bbs'));
            }
            $selected[$unit] = $unit;
        }
        if ($selected === []) {
            self::redirect(__('Select at least one worker to restart.', 'anything-goes-bbs'));
        }
        $path = self::DIRECTORY . '/manual-request';
        if (($units[self::MANUAL]['ActiveState'] ?? '') !== 'active' || !is_file($path) || !is_writable($path)) {
            self::redirect(__('The manual restart watcher is unavailable.', 'anything-goes-bbs'));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The root-installed marker must be opened without truncation.
        $stream = @fopen($path, 'r+b');
        if ($stream === false) {
            self::redirect(__('Could not open the restart request marker.', 'anything-goes-bbs'));
        }
        $notice = __('Could not queue the restart request.', 'anything-goes-bbs');
        try {
            if (flock($stream, LOCK_EX | LOCK_NB)) {
                $previous = stream_get_contents($stream, 1024);
                $modified = fstat($stream)['mtime'] ?? 0;
                if (is_string($previous) && preg_match('/^([0-9a-f]{32}) /D', $previous, $match)
                    && $match[1] !== (self::result()['id'] ?? '') && time() - $modified < 120) {
                    $notice = __('A worker restart request is already pending.', 'anything-goes-bbs');
                } else {
                    $request = bin2hex(random_bytes(16)) . ' ' . implode(' ', $selected) . "\n";
                    if (rewind($stream) && ftruncate($stream, 0) && fwrite($stream, $request) === strlen($request) && fflush($stream)) {
                        $notice = __('Restart requested. Refresh the report to verify the new worker start times.', 'anything-goes-bbs');
                    }
                }
            }
        } finally {
            fclose($stream);
        }
        self::redirect($notice);
    }

    private static function redirect(string $notice): never
    {
        set_transient(self::ACTION . '_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-packet-report#cm-fido-worker-status'), 303);
        exit;
    }
}
