<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once dirname(__DIR__) . '/worker/class-cm-fido-packet-terminal-activity.php';

/** Date-scoped MHEARD views over the packet workers' existing status and logs. */
final class CM_FIDO_Packet_Heard
{
    private static function port1Log(): string
    {
        return getenv('CM_FIDO_PORT1_LOG')
            ?: (defined('CM_FIDO_PORT1_LOG') ? (string) CM_FIDO_PORT1_LOG : '/var/lib/cm-fido-packet/axip.jsonl');
    }

    private static function portLabels(): array
    {
        $labels = [1 => __('AX/IP', 'anything-goes-bbs'), 2 => __('Terminal', 'anything-goes-bbs')];
        foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
            $labels[$number] = $port['id'] ?: __('TCP KISS', 'anything-goes-bbs');
        }
        $base = CM_FIDO_KISS_Port_Settings::stateDirectory();
        foreach (glob($base . '/mheard-port-*.jsonl*') ?: [] as $file) {
            if (preg_match('/^mheard-port-([1-9][0-9]{0,2})\.jsonl(?:[.-].*)?$/D', basename($file), $match)) {
                $number = (int) $match[1];
                if ($number >= 3 && $number <= 255 && !isset($labels[$number])) {
                    $labels[$number] = __('KISS history', 'anything-goes-bbs');
                }
            }
        }
        foreach (glob(CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/mheard-port-*.jsonl*') ?: [] as $file) {
            if (preg_match('/^mheard-port-([1-9][0-9]{0,2})\.jsonl(?:[.-].*)?$/D', basename($file), $match)) {
                $number = (int) $match[1];
                if ($number >= 3 && $number <= 255 && !isset($labels[$number])) {
                    $labels[$number] = __('JS8 history', 'anything-goes-bbs');
                }
            }
        }
        ksort($labels, SORT_NUMERIC);
        return $labels;
    }

    private static function logs(string $base): array
    {
        if ($base === '' || $base[0] !== '/') {
            return [];
        }
        $pattern = '/^' . preg_quote($base, '/') . '(?:[.-](?:[0-9]{1,8}|[0-9]{4}-[0-9]{2}-[0-9]{2})(?:\.gz)?)?$/D';
        return array_values(array_filter(array_merge([$base], glob($base . '[.-]*', GLOB_NOSORT) ?: []),
            static fn(string $file): bool => preg_match($pattern, $file) === 1 && is_file($file) && is_readable($file)));
    }

    /**
     * Find a nearby starting byte in a chronological, uncompressed JSONL log.
     * Compressed rotations use a streaming scan instead.
     */
    private static function seekNear($stream, int $since, string $timeKey): void
    {
        $info = fstat($stream);
        $left = 0;
        $right = (int) ($info['size'] ?? 0);
        while ($right - $left > 32768) {
            $middle = $left + intdiv($right - $left, 2);
            if (fseek($stream, $middle - 1) !== 0 || fgets($stream) === false) {
                break;
            }
            $raw = fgets($stream);
            $after = ftell($stream);
            if ($raw === false || $after === false) {
                break;
            }
            $row = json_decode($raw, true);
            $stamp = is_string($row[$timeKey] ?? null) ? strtotime($row[$timeKey]) : false;
            if ($stamp === false || $after > $right) {
                break;
            }
            if ($stamp < $since) {
                $left = $after;
            } else {
                $right = $middle;
            }
        }
        fseek($stream, $left);
    }

    private static function keep(array &$heard, string $call, int $stamp, int $from, int $until, string $via = '', bool $js8 = false): void
    {
        if ($stamp < $from || $stamp >= $until || ($js8 ? !CM_FIDO_JS8_Received::hearingCall($call)
            : !preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/D', $call))) {
            return;
        }
        if (($heard[$call]['stamp'] ?? 0) < $stamp) {
            $heard[$call] = ['call' => $call, 'stamp' => $stamp, 'via' => $via];
        }
    }

    private static function collectLog(array &$heard, string $file, int $port, int $from, int $until, bool $js8 = false): void
    {
        $compressed = substr($file, -3) === '.gz';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream plain and gzip worker logs incrementally.
        $stream = @fopen($compressed ? 'compress.zlib://' . $file : $file, 'rb');
        if ($stream === false) {
            return;
        }
        $timeKey = $port === 1 ? 'time' : 'received_at';
        // Include a little overlap at the seek boundary to accommodate clock corrections.
        if (!$compressed) {
            self::seekNear($stream, $from - 120, $timeKey);
        }
        while (($line = fgets($stream)) !== false) {
            $row = json_decode($line, true);
            $stamp = is_string($row[$timeKey] ?? null) ? strtotime($row[$timeKey]) : false;
            if ($stamp === false || $stamp < $from) {
                continue;
            }
            if ($stamp >= $until + 120) {
                break;
            }
            if ($port === 1) {
                if (!in_array($row['event'] ?? '', ['frame_validated_queued', 'terminal_frame_validated', 'axip_temporary_map_learned'], true)) {
                    continue;
                }
                $call = $row['source_callsign'] ?? $row['peer'] ?? '';
                $via = (string) ($row['transport'] ?? '');
            } else {
                if (($row['port'] ?? null) !== $port) {
                    continue;
                }
                $call = $row['source'] ?? '';
                $via = $js8 && in_array($row['transport'] ?? '', ['js8','js8net','js8modem'], true)
                    ? strtoupper($row['transport']) : 'KISS';
            }
            if (is_string($call)) {
                self::keep($heard, $call, $stamp, $from, $until, $via, $js8);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream plain and gzip worker logs incrementally.
        fclose($stream);
    }

    private static function collectLatest(array &$heard, int $port, int $from, int $until): void
    {
        if ($port === 2) {
            $rows = CM_FIDO_Packet_Terminal_Activity::heardRows();
        } else {
            $path = getenv('CM_FIDO_PORT1_STATUS') ?: '/var/lib/cm-fido-packet/ax25-link-status.json';
            $raw = @file_get_contents($path, false, null, 0, 2097152);
            $snapshot = is_string($raw) ? json_decode($raw, true) : null;
            $peers = array_filter((array) ($snapshot['peers'] ?? []),
                static fn($row): bool => is_array($row) && !empty($row['accepted_frames_received']));
            $rows = array_merge(array_values($peers), (array) ($snapshot['heard'] ?? []));
        }
        foreach ($rows as $row) {
            if (!is_string($row['callsign'] ?? null) || !is_string($row['last_heard'] ?? null)) {
                continue;
            }
            $stamp = strtotime($row['last_heard']);
            if ($stamp !== false) {
                self::keep($heard, $row['callsign'], $stamp, $from, $until, (string) ($row['transport'] ?? ''));
            }
        }
    }

    private static function get(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The query parameter only selects a read-only view. Callers validate port and date filters before use.
        return isset($_GET[$key]) && is_string($_GET[$key]) ? wp_unslash($_GET[$key]) : '';
    }

    public static function render(): void
    {
        $ports = self::portLabels();
        $requested = self::get('mh_port');
        $port = preg_match('/^[1-9][0-9]{0,2}$/D', $requested) && isset($ports[(int) $requested]) ? (int) $requested : 1;
        $local = self::get('mh_zone') === 'local';
        $timezone = $local ? wp_timezone() : new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $date = self::get('mh_date') ?: $today->format('Y-m-d');
        $day = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone) : false;
        $validDate = $day !== false && $day->format('Y-m-d') === $date;
        $canRead = CM_FIDO_Packet_Users::terminal_profile(get_current_user_id()) !== null;
        $heard = [];
        $files = [];
        $cards = CM_FIDO_KISS_Port_Settings::ports();
        $js8Path = CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/mheard-port-' . $port . '.jsonl';
        $js8 = in_array($cards[$port]['driver'] ?? '', ['js8','js8net','js8modem'], true)
            || (!isset($cards[$port]) && self::logs($js8Path) !== []);
        if ($canRead && $validDate) {
            $from = $day->getTimestamp();
            $until = $day->modify('+1 day')->getTimestamp();
            if ($port === 1 || $port === 2) {
                self::collectLatest($heard, $port, $from, $until);
            }
            if ($port !== 2) {
                $base = $port === 1 ? self::port1Log() : ($js8 ? $js8Path : CM_FIDO_KISS_Port_Settings::stateDirectory() . '/mheard-port-' . $port . '.jsonl');
                $files = self::logs($base);
                foreach ($files as $file) {
                    self::collectLog($heard, $file, $port, $from, $until, $js8);
                }
            }
            uasort($heard, static fn(array $a, array $b): int => ($b['stamp'] <=> $a['stamp']) ?: strcmp($a['call'], $b['call']));
        }
        ?>
        <main class="cm-fido-packet-home cm-fido-packet-routes">
            <header class="cm-fido-packet-route-heading">
                <a class="cm-fido-packet-back" href="<?php echo esc_url(CM_FIDO_BBS_URL::url('packet/')); ?>"><span aria-hidden="true">←</span> <?php esc_html_e('Back to Packet Station', 'anything-goes-bbs'); ?></a>
                <h1><?php esc_html_e('Display MHeard', 'anything-goes-bbs'); ?></h1>
            </header>
            <?php if (!$canRead): ?>
                <p><?php esc_html_e('An approved linked packet profile is required to view heard stations.', 'anything-goes-bbs'); ?></p>
            <?php else: ?>
                <form method="get" action="<?php echo esc_url(CM_FIDO_BBS_URL::url('packet/mheard/')); ?>">
                    <p>
                        <label for="cm-fido-mh-port"><?php esc_html_e('Port', 'anything-goes-bbs'); ?></label>
                        <select id="cm-fido-mh-port" name="mh_port">
                            <?php foreach ($ports as $number => $label): ?>
                                <option value="<?php echo esc_attr((string) $number); ?>" <?php selected($port, $number); ?>>
                                    <?php echo esc_html($number . ' ' . $label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <label for="cm-fido-mh-date"><?php esc_html_e('Date', 'anything-goes-bbs'); ?></label>
                        <input id="cm-fido-mh-date" type="date" name="mh_date" value="<?php echo esc_attr($validDate ? $date : $today->format('Y-m-d')); ?>" required>
                        <label for="cm-fido-mh-zone"><?php esc_html_e('Time zone', 'anything-goes-bbs'); ?></label>
                        <select id="cm-fido-mh-zone" name="mh_zone">
                            <option value="utc" <?php selected(!$local); ?>>UTC</option>
                            <option value="local" <?php selected($local); ?>><?php echo esc_html(sprintf(/* translators: WordPress time zone. */ __('Local time (%s)', 'anything-goes-bbs'), wp_timezone_string())); ?></option>
                        </select>
                        <button type="submit"><?php esc_html_e('Display', 'anything-goes-bbs'); ?></button>
                    </p>
                </form>
                <?php if (!$validDate): ?>
                    <p><?php esc_html_e('Choose a valid date.', 'anything-goes-bbs'); ?></p>
                <?php else: ?>
                    <h2><?php echo esc_html(sprintf(/* translators: 1: packet port number. 2: date of receptions. */ __('Port %1$d heard on %2$s', 'anything-goes-bbs'), $port, $date)); ?></h2>
                    <?php if ($port === 2): ?>
                        <p><?php esc_html_e('Port 2 stores the latest activity per station. Earlier activity can be replaced by a later session.', 'anything-goes-bbs'); ?></p>
                    <?php elseif ($port === 1): ?>
                        <p><?php esc_html_e('Port 1 history comes from retained AX/IP receive records and the latest heard snapshot.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                    <?php if ($js8): ?>
                        <p><?php esc_html_e('JS8 entries are decoded source observations and do not authenticate a station. History follows the log retention setting.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                    <?php if ($port !== 2 && $files === []): ?>
                        <p><?php esc_html_e('No readable historical log is available for this port.', 'anything-goes-bbs'); ?></p>
                    <?php endif; ?>
                    <?php if ($heard === []): ?>
                        <p><?php esc_html_e('No stations found for the selected date in the available records.', 'anything-goes-bbs'); ?></p>
                    <?php else: ?>
                        <div class="cm-fido-packet-route-table-wrap"><table class="cm-fido-packet-route-table">
                            <thead><tr>
                                <th scope="col"><?php esc_html_e('Callsign', 'anything-goes-bbs'); ?></th>
                                <th scope="col"><?php esc_html_e('Last heard on this date', 'anything-goes-bbs'); ?></th>
                                <th scope="col"><?php esc_html_e('Transport', 'anything-goes-bbs'); ?></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($heard as $row): ?>
                                <tr>
                                    <th scope="row"><?php echo esc_html($row['call']); ?></th>
                                    <td><?php echo esc_html(wp_date('Y-m-d H:i:s T', $row['stamp'], $timezone)); ?></td>
                                    <td><?php echo esc_html($row['via']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </main>
        <?php
    }
}
