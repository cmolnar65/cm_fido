<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-js8-groups.php';

/** Typed, short-lived control mailbox in the existing private JS8 worker directory. */
final class CM_FIDO_JS8_Radio_Control
{
    public const TTL = 20;
    public const SPEEDS = ['NORMAL'=>0, 'FAST'=>1, 'JS8 40'=>2, 'TURBO'=>2, 'SLOW'=>4, 'JS8 60'=>8, 'ULTRA'=>8];
    public const PRESETS = ['160m'=>1842000, '80m'=>3578000, '40m'=>7078000, '30m'=>10130000,
        '20m'=>14078000, '17m'=>18104000, '15m'=>21078000, '12m'=>24922000, '10m'=>28078000, '6m'=>50318000];

    public static function presets(array $card): array
    {
        return is_array($card['js8_band_presets'] ?? null) ? $card['js8_band_presets'] : self::PRESETS;
    }

    public static function parsePresets(string $text): ?array
    {
        $result = [];
        foreach (preg_split('/[\s,]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $row) {
            if (!preg_match('/\A([0-9]+m)=([0-9]{5,9})\z/iD', $row, $m)) {
                return null;
            }
            $band = strtolower($m[1]);
            $hz = (int) $m[2];
            if (!isset(CM_FIDO_JS8_Received::BANDS[$band]) || CM_FIDO_JS8_Received::band($hz) !== $band || isset($result[$band])) {
                return null;
            }
            $result[$band] = $hz;
        }
        return $result;
    }

    public static function presetText(array $card): string
    {
        $rows = [];
        foreach (self::presets($card) as $band => $hz) {
            $rows[] = $band . '=' . $hz;
        }
        return implode("\n", $rows);
    }

    /** Only these console verbs are reserved; callsigns and ordinary JS8 messages are unaffected. */
    public static function recognizes(string $line): bool
    {
        return (bool) preg_match('/\A(?:RIG|FREQ|BAND|OFFSET|SPEED|HALT|TUNE|FREE|FILTER|GROUPS|VERSION)(?:\s|\z)|\AHB\s+STATUS(?:\s|\z)/iD', trim($line));
    }

    public static function parse(string $line, array $card): ?array
    {
        $line = strtoupper(trim($line));
        if (strlen($line) > 256 || preg_match('/[^ -~]/', $line)) {
            return null;
        }
        $line = preg_replace('/ +/', ' ', $line);
        $simple = ['RIG STATUS'=>'status', 'FREQ'=>'freq', 'BAND'=>'freq', 'OFFSET'=>'freq',
            'SPEED'=>'speed', 'HALT'=>'halt', 'RIG RESUME'=>'resume', 'TUNE ON'=>'tune_on',
            'TUNE OFF'=>'tune_off', 'FREE'=>'free', 'FILTER'=>'filter', 'GROUPS'=>'groups', 'VERSION'=>'version',
            'HB STATUS'=>'heartbeat'];
        if (isset($simple[$line])) {
            return ['action'=>$simple[$line], 'args'=>[]];
        }
        if (preg_match('/\AFREQ ([0-9]{5,9})\z/D', $line, $m) && CM_FIDO_JS8_Received::band((int) $m[1]) !== 'unknown') {
            return ['action'=>'set_freq', 'args'=>['DIAL'=>(int) $m[1]]];
        }
        if (preg_match('/\ABAND ([0-9]+M)\z/D', $line, $m)) {
            $band = strtolower($m[1]);
            $hz = self::presets($card)[$band] ?? null;
            if (is_int($hz) && CM_FIDO_JS8_Received::band($hz) === $band) {
                return ['action'=>'set_freq', 'args'=>['DIAL'=>$hz]];
            }
        }
        if (preg_match('/\AOFFSET ([0-9]{1,4})\z/D', $line, $m) && (int) $m[1] >= 500 && (int) $m[1] <= 2500) {
            return ['action'=>'set_freq', 'args'=>['OFFSET'=>(int) $m[1]]];
        }
        if (str_starts_with($line, 'SPEED ')) {
            $speed = substr($line, 6);
            $value = self::SPEEDS[$speed] ?? (in_array($speed, ['0','1','2','4','8'], true) ? (int) $speed : null);
            return $value === null ? null : ['action'=>'set_speed', 'args'=>['SPEED'=>$value]];
        }
        if (in_array($line, ['FILTER ON','FILTER OFF'], true)) {
            return ['action'=>'filter_enabled', 'args'=>['ENABLED'=>$line === 'FILTER ON']];
        }
        if (preg_match('/\AFILTER ([0-9]{1,4}) ([0-9]{1,4})\z/D', $line, $m)
            && (int) $m[1] >= 500 && (int) $m[1] <= 2500 && (int) $m[2] >= 50 && (int) $m[2] <= 4000) {
            return ['action'=>'set_filter','args'=>['CENTER'=>(int) $m[1], 'WIDTH'=>(int) $m[2]]];
        }
        if (preg_match('/\AGROUPS ADD (\S+)\z/D', $line, $m)) {
            return CM_FIDO_JS8_Groups::subscribable($m[1]) ? ['action'=>'add_group','args'=>['GROUP'=>$m[1]]] : null;
        }
        if (($card['driver'] ?? '') === 'js8modem' && preg_match('/\AGROUPS (?:REMOVE|DELETE) (\S+)\z/D', $line, $m)) {
            return CM_FIDO_JS8_Groups::subscribable($m[1]) ? ['action'=>'remove_group','args'=>['GROUP'=>$m[1]]] : null;
        }
        if ($line === 'GROUPS CLEAR') {
            return ['action'=>'set_groups','args'=>['GROUPS'=>[]]];
        }
        if (str_starts_with($line, 'GROUPS ')) {
            $groups = preg_split('/[ ,]+/', substr($line, 7), -1, PREG_SPLIT_NO_EMPTY);
            if (count($groups) <= 16 && $groups !== [] && count(array_filter($groups,
                static fn(string $g): bool => CM_FIDO_JS8_Groups::validAddress($g))) === count($groups)) {
                return ['action'=>'set_groups','args'=>['GROUPS'=>array_values(array_unique($groups))]];
            }
        }
        return null;
    }

    public static function urgent(array $command): bool
    {
        return in_array($command['action'] ?? '', ['halt','tune_off'], true);
    }

    public static function matches(array $card, array $status): bool
    {
        return !empty($card['enabled']) && in_array($card['driver'] ?? '', ['js8', 'js8modem'], true)
            && ($status['driver'] ?? '') === ($card['driver'] ?? '')
            && ($card['host'] ?? null) === ($status['host'] ?? '')
            && ($card['tcpport'] ?? null) === ($status['tcpport'] ?? '')
            && ($card['channel'] ?? null) === ($status['channel'] ?? '');
    }

    public static function request(int $user, int $port, string $line): ?string
    {
        if ((class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,0)) || $user < 1 || !user_can($user, 'manage_options')) {
            return __('Sysop access required.', 'anything-goes-bbs');
        }
        $card = CM_FIDO_KISS_Port_Settings::ports()[$port] ?? [];
        $status = CM_FIDO_KISS_Port_Settings::liveStatus()[$port] ?? [];
        $command = self::parse($line, $card);
        if ($command === null) {
            return __('Invalid radio control command or argument. See radio control help.', 'anything-goes-bbs');
        }
        if (!self::matches($card, $status) || empty(((array) get_option(CM_FIDO_Settings::OPTION_NAME, []))['enable_packet_mail'])
            || (($status['connection_state'] ?? '') !== 'connected' && $command['action'] !== 'heartbeat')) {
            return __('Select a connected JS8 transmit-capable port (heartbeat status also works while reconnecting).', 'anything-goes-bbs');
        }
        if ($command['action'] === 'tune_on' && (!empty($card['listen_only']) || !empty($status['listen_only']))) {
            return __('TUNE is unavailable on a listen-only port.', 'anything-goes-bbs');
        }
        $job = ['user'=>$user, 'port'=>$port, 'line'=>strtoupper(trim($line)),
            'endpoint'=>CM_FIDO_RF_Beacon::endpoint($card), 'expires'=>time() + self::TTL];
        $result = self::mailbox($port, $job, self::urgent($command));
        return $result === true ? null : ($result === false
            ? __('Radio control mailbox unavailable. Check the private JS8 worker directory permissions.', 'anything-goes-bbs')
            : __('A radio control is already queued. Try again shortly.', 'anything-goes-bbs'));
    }

    public static function take(int $port): ?array
    {
        $job = self::mailbox($port);
        return is_array($job) ? $job : null;
    }

    public static function authorize(array $job, int $port, array $card, int $now): ?array
    {
        if (($job['port'] ?? null) !== $port || !is_int($job['user'] ?? null) || $job['user'] < 1
            || !is_int($job['expires'] ?? null) || $job['expires'] < $now || $job['expires'] > $now + self::TTL
            || !is_string($job['line'] ?? null) || empty($card['enabled']) || !in_array($card['driver'] ?? '', ['js8','js8modem'], true)
            || ($job['endpoint'] ?? '') !== CM_FIDO_RF_Beacon::endpoint($card)) {
            return null;
        }
        // Do not rely on a long-lived CLI process's cached user permissions.
        clean_user_cache($job['user']);
        if ((class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$job['user'],0)) || !user_can($job['user'], 'manage_options')) {
            return null;
        }
        return self::parse($job['line'], $card);
    }

    /** A per-port, flock-protected mailbox; no database polling or persistent queue of RF controls. */
    private static function mailbox(int $port, ?array $job = null, bool $override = false)
    {
        if ($port < 3 || $port > 255) {
            return false;
        }
        $dir = CM_FIDO_KISS_Port_Settings::js8StateDirectory();
        $path = $dir . '/radio-control-' . $port . '.json';
        if (!is_dir($dir) || is_link($dir) || is_link($path) || ($job === null && !is_file($path))) {
            return false;
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local private IPC requires a single locked file handle across processes.
        $oldMask = umask(0007);
        $file = @fopen($path, 'c+b');
        umask($oldMask);
        if ($file === false) {
            return false;
        }
        try {
            $stat = fstat($file);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || !flock($file, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $raw = fread($file, 4096);
            $old = is_string($raw) ? json_decode($raw, true) : null;
            if ($job !== null && is_array($old) && ($old['expires'] ?? 0) >= time()
                && (!$override || (strtoupper($old['line'] ?? '') === 'HALT' && strtoupper($job['line']) !== 'HALT'))) {
                return null;
            }
            if (!ftruncate($file, 0) || !rewind($file)) {
                return false;
            }
            if ($job === null) {
                return $old;
            }
            $bytes = wp_json_encode($job);
            return is_string($bytes) && fwrite($file, $bytes) === strlen($bytes) && fflush($file);
        } finally {
            fclose($file);
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }
}
