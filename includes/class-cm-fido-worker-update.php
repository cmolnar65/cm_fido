<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Notify the host after WordPress has finished replacing the active plugin. */
final class CM_FIDO_Worker_Update
{
    private const OPTION = 'cm_fido_worker_update_pending';
    private const REQUEST = '/var/lib/cm-fido-worker-update/request';
    private static ?array $installed = null;

    public static function capture($result, array $extra)
    {
        if (!is_array($result)) {
            return $result;
        }
        $plugin = plugin_basename(CM_FIDO_FILE);
        $ours = ($extra['plugin'] ?? '') === $plugin
            || (($extra['type'] ?? '') === 'plugin' && ($extra['action'] ?? '') === 'install'
                && ($result['destination_name'] ?? '') === dirname($plugin));
        if ($ours && !empty($result['clear_destination'])
            && is_file(self::REQUEST)) {
            $fingerprint = self::fingerprint();
            if ($fingerprint !== null) {
                self::$installed = ['fingerprint' => $fingerprint, 'id' => wp_generate_uuid4()];
                add_action('shutdown', [self::class, 'record'], PHP_INT_MAX);
            }
        }
        return $result;
    }

    private static function fingerprint(): ?string
    {
        clearstatcache(true, CM_FIDO_FILE);
        $stat = @stat(CM_FIDO_FILE);
        $hash = $stat ? @hash_file('sha256', CM_FIDO_FILE) : false;
        return $hash === false ? null : implode(':', [$stat['dev'], $stat['ino'], $stat['ctime'], $hash]);
    }

    public static function record(): void
    {
        $installed = self::$installed;
        self::$installed = null;
        // Core can restore the previous directory later in the upgrade request.
        $error = error_get_last();
        if ($installed && !in_array($error['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)
            && $installed['fingerprint'] === self::fingerprint()) {
            update_option(self::OPTION, $installed, false);
        }
    }

    public static function notify(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check local PHP process access to the root-installed systemd marker; FTP credentials are not valid here.
        if (wp_installing() || wp_is_maintenance_mode() || !is_file(self::REQUEST) || !is_writable(self::REQUEST)) {
            return;
        }
        $pending = get_option(self::OPTION);
        if (!is_array($pending)) {
            return;
        }
        if (($pending['fingerprint'] ?? null) !== self::fingerprint()) {
            return;
        }
        // Only the request that removes the pending option may notify systemd.
        if (delete_option(self::OPTION)
            && file_put_contents(self::REQUEST, $pending['id'] . "\n", LOCK_EX) === false) {
            add_option(self::OPTION, $pending, '', false);
        }
    }
}
