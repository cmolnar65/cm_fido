<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Shared sysop controls. The worker alone owns radio state and RF submissions. */
final class CM_FIDO_JS8_Tx_Queue
{
    private const HOLD = 'cm_fido_js8_tx_hold_';

    public static function held(int $port): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Long-running workers must see changes immediately.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options, self::HOLD . $port));
        return $value === '1' || !empty($wpdb->last_error);
    }

    public static function control(int $user, int $port, string $action): string
    {
        if (!user_can($user, 'manage_options') || !isset(CM_FIDO_JS8_Received::ports()[$port])) {
            return 'Sysop access and an enabled JS8Call port required.';
        }
        if (preg_match('/\ACANCEL ([0-9]{7})\z/D', $action, $m)) {
            return CM_FIDO_JS8_Relay_Outbox::cancelPending($user, $port, $m[1])
                ? '#' . $m[1] . ' CANCELLED' : 'Cannot cancel. Check port, ID and submission state.';
        }
        if (!in_array($action, ['HOLD','RESUME'], true)) {
            return 'Invalid queue command.';
        }
        $key = self::HOLD . $port;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        update_option($key, $action === 'HOLD' ? '1' : '0', false);
        global $wpdb;
        if (self::held($port) !== ($action === 'HOLD') || !empty($wpdb->last_error)) {
            return 'Could not verify queue hold state.';
        }
        return $action === 'HOLD' ? 'Queue held. Expiry continues. Submitted TX is unaffected.'
            : 'Queue resumed. Radio holds and readiness checks still apply.';
    }

    /** Reduce private relay records to display fields before returning them. */
    public static function inbound(): array
    {
        $file = CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/relay.json';
        if (!is_file($file) || is_link($file)) {
            return [];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded local worker snapshot.
        $rows = json_decode((string) @file_get_contents($file, false, null, 0, 8388609), true, 8);
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (($row['role'] ?? '') === 'from' && is_array($row['path'] ?? null)) {
                $items[] = ['type'=>'Inbound ' . implode(' > ', $row['path']) . ' ' . $row['stage'],
                    'pending'=>isset($row['pending'])] + array_intersect_key($row, array_flip(['port','time','due','expires','attempts']));
            }
        }
        return $items;
    }

    public static function view(int $port, array $live, array $outbox, array $inbound, string $filter = ''): array
    {
        $now = time();
        $q = $live['tx_queue'] ?? [];
        $held = self::held($port);
        $wait = $q['wait'] ?? 'worker status unavailable';
        $summary = 'Port ' . $port . ' | queue ' . ($held ? 'HELD' : 'running') . ' | ' . $wait;
        if ($q && $held !== $q['held']) {
            $summary .= ' | awaiting worker update';
        }
        $items = [];
        foreach ($outbox as $number => $row) {
            if ($row['port'] !== $port || (!$row['cancel'] && $row['state'] !== 'SUBMITTING')) {
                continue;
            }
            if (($q['staged'] ?? '') === (string)$number && !empty($q['deadline'])) {
                $row['expires'] = $q['deadline'];
            }
            $items[] = ['type'=>'#' . $number . ' ' . $row['operator'] . ' ' . implode('>', $row['path'])
                . ' ' . (isset($row['attempts']) ? 'automatic ' : '') . $row['kind'] . ' ' . $row['state']] + $row;
        }
        foreach ($inbound as $row) {
            if ($row['port'] === $port && $row['pending'] && $row['expires'] > $now) {
                $items[] = $row;
            }
        }
        foreach (CM_FIDO_JS8_Mail::queuedAcks($port, CM_FIDO_JS8_Queries::station(), $now) as $ack) {
            $items[] = $ack + ['reason'=>$q && !$q['ack'] ? 'ACK disabled or native-owned' : '', 'due'=>$q['ack_retry'] ?? 0];
        }
        $lines = [];
        foreach (array_merge($items, $q['rows'] ?? []) as $item) {
            if ($filter !== '' && (string)($item['number'] ?? '') !== $filter) {
                continue;
            }
            $reason = ($item['state'] ?? '') === 'SUBMITTING' ? 'submission in progress'
                : ($held ? 'queue held' : $wait);
            $line = $item['type'] . ' | age ' . max(0, $now - $item['time']) . 's | expires '
                . gmdate('m-d H:i:s', $item['expires']) . ' UTC | ' . $reason;
            if (!empty($item['reason'])) {
                $line .= ' | ' . $item['reason'];
            }
            if (($item['due'] ?? 0) > $now) {
                $line .= ' | retry in ' . ($item['due'] - $now) . 's';
            }
            if (isset($item['attempts'])) {
                $line .= ' | attempts ' . $item['attempts'];
            }
            if (!empty($q['active']) && $q['active'] === (string)($item['number'] ?? '')) {
                $line .= ' | selected';
            }
            $lines[] = [$line, !empty($item['cancel']) ? (string)$item['number'] : ''];
        }
        return [$summary, $held, $lines];
    }

    public static function console(int $user, int $port, string $line): array
    {
        if (!user_can($user, 'manage_options')) {
            return ['Sysop access required.'];
        }
        $live = CM_FIDO_KISS_Port_Settings::liveStatus()[$port] ?? [];
        if ($line === 'RX STATUS' || $line === 'RX BUFFERS') {
            $q = $live['tx_queue'] ?? [];
            if (!$q) {
                return ['Worker status unavailable.'];
            }
            if ($line === 'RX STATUS') {
                $rig = ($live['rig_time'] ?? 0) >= time() - 45 ? ($live['rig_status'] ?? '') : '';
                if ($rig === '') $rig = ($live['driver'] ?? '') === 'js8modem' ? 'Rig status stale, PTT unknown' : 'PTT ' . ($q['ptt'] ? 'ON' : 'OFF');
                return ['Port ' . $port . ' ' . $live['connection_state'] . ' | ' . $rig
                    . ' | last decode ' . ($live['last_decode'] ?? 'none'),
                    'RX protection ' . $q['rx'] . ' | reply peer ' . ($q['peer'] ?: 'none') . ' | buffers ' . count($q['buffers'])];
            }
            $lines = [];
            foreach ($q['buffers'] as $buffer) {
                [$channel, $call, $start, $last, $amount] = $buffer;
                $unit = $buffer[5] ?? 'bytes';
                $lines[] = $call . ' dial:speed:offset ' . $channel . ' | ' . $amount . ' ' . $unit . ' | age '
                    . max(0, time() - $start) . 's | idle ' . max(0, time() - $last) . 's';
            }
            return $lines ?: [($live['driver'] ?? '') === 'js8modem' ? 'No recent modem RX progress observed.' : 'No active RX buffers.'];
        }
        if (preg_match('/\ATXQUEUE (HOLD|RESUME|CANCEL [0-9]{7})\z/D', $line, $m)) {
            return [self::control($user, $port, $m[1])];
        }
        if (!preg_match('/\ATXQUEUE(?: ([0-9]{7}))?\z/D', $line, $m)) {
            return ['TXQUEUE [ID] | TXQUEUE CANCEL ID | TXQUEUE HOLD | TXQUEUE RESUME | RX STATUS | RX BUFFERS'];
        }
        [$summary, , $rows] = self::view($port, $live, CM_FIDO_JS8_Relay_Outbox::summary(0, '', true, $user), self::inbound(), $m[1] ?? '');
        $lines = [$summary];
        foreach ($rows as [$text, $id]) {
            $lines[] = $text . ($id === '' ? '' : ' | cancellable');
        }
        if (!$rows) {
            $lines[] = 'No matching pending work in available data.';
        }
        return $lines;
    }
}
