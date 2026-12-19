<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Report systemd state and submit bounded requests to the root-installed watcher. */
final class CM_FIDO_Worker_Report
{
    public const ACTION = 'cm_fido_restart_workers';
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
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- CLI argv is not slashed HTTP input; the resolved worker path and unit are validated below.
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

    public static function manualAvailable(array $units): bool
    {
        $path = self::DIRECTORY . '/manual-request';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check local PHP process access to the fixed systemd marker.
        return ($units[self::MANUAL]['ActiveState'] ?? '') === 'active' && is_file($path) && is_writable($path);
    }

    public static function restartable(string $unit, array $status): bool
    {
        return in_array($unit, self::UNITS, true) && ($status['ActiveState'] ?? '') === 'active';
    }

    private static function installedBuild(): array
    {
        static $installed = null;
        return $installed ??= self::build(CM_FIDO_DIR);
    }

    private static function formatBuild(string $version, array $build): string
    {
        $unknown = __('Unknown', 'anything-goes-bbs');
        if ($build === []) {
            return $version === '' ? $unknown : $version . ' · ' . $unknown;
        }
        /* translators: 1: plugin version, 2: build revision, 3: package identifier. */
        return sprintf(__('%1$s · %2$s · %3$s', 'anything-goes-bbs'),
            $version === '' ? $unknown : $version, $build['revision'], substr($build['id'], 0, 12));
    }

    public static function buildColumns(string $unit, array $status): array
    {
        if (!in_array($unit, self::UNITS, true) || ($status['ActiveState'] ?? '') !== 'active') {
            return ['', ''];
        }
        $recorded = (array) get_option('cm_fido_worker_build_' . $unit, []);
        if (empty($status['InvocationID']) || ($recorded['invocation'] ?? '') !== $status['InvocationID']
            || (string) ($recorded['pid'] ?? '') !== ($status['MainPID'] ?? '')) {
            $recorded = [];
        }
        $build = $recorded['build'] ?? [];
        $installed = self::installedBuild();
        $match = $installed === [] || $build === [] ? __('Unknown', 'anything-goes-bbs')
            : ($installed['id'] === $build['id'] ? __('Yes', 'anything-goes-bbs') : __('No', 'anything-goes-bbs'));
        return [self::formatBuild($recorded['version'] ?? '', $build), $match];
    }

    public static function renderSummary(array $units): void
    {
        $unknown = __('Unknown', 'anything-goes-bbs');
        $installed = self::installedBuild();
        $path = self::DIRECTORY . '/manual-request';
        $manual = self::manualAvailable($units);
        $watcher = $units[self::UPDATE] ?? [];
        $result = self::result();
        $noticeKey = self::ACTION . '_' . get_current_user_id();
        $notice = get_transient($noticeKey);
        if (is_string($notice)) {
            delete_transient($noticeKey);
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }

        echo '<p>' . esc_html__('Installed build', 'anything-goes-bbs') . ' · '
            . esc_html(self::formatBuild(CM_FIDO_VERSION, $installed)) . '</p>';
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
    }

    public static function restart(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sysop access required.', 'anything-goes-bbs'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value must exactly match a fixed unit.
        $requested = isset($_POST['workers']) && is_array($_POST['workers']) ? wp_unslash($_POST['workers']) : [];
        require_once __DIR__ . '/class-cm-fido-worker-status.php';
        $units = CM_FIDO_Worker_Status::units() ?? [];
        $selected = [];
        foreach ($requested as $unit) {
            if (!is_string($unit) || !self::restartable($unit, $units[$unit] ?? [])) {
                self::redirect(__('Select only running workers from the table.', 'anything-goes-bbs'));
            }
            $selected[$unit] = $unit;
        }
        if ($selected === []) {
            self::redirect(__('Select at least one worker to restart.', 'anything-goes-bbs'));
        }
        $path = self::DIRECTORY . '/manual-request';
        if (!self::manualAvailable($units)) {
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
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the locked local descriptor; preserve the root-installed marker inode and serialize requests.
                    if (rewind($stream) && ftruncate($stream, 0) && fwrite($stream, $request) === strlen($request) && fflush($stream)) {
                        $notice = __('Restart requested. Refresh the report to verify the new worker start times.', 'anything-goes-bbs');
                    }
                }
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the locked local descriptor opened above.
            fclose($stream);
        }
        self::redirect($notice);
    }

    private static function redirect(string $notice): never
    {
        set_transient(self::ACTION . '_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=cm-fido-worker-status#cm-fido-worker-services'), 303);
        exit;
    }
}
