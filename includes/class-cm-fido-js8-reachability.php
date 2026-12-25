<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Read-only observations. The output never enters any transmit or forwarding queue. */
final class CM_FIDO_JS8_Reachability
{
    private const AGE = 3600;
    private const CHANNEL_MARGIN = 3000;

    public static function whoHeard(int $now, array $reports, array $cache, string $local, string $band = 'all', bool $map = false): array
    {
        $cutoff = $now - ($map ? 86400 : self::AGE);
        if ($map && isset($cache['map_history'])) {
            $cache['spots'] = $cache['map_history'];
        }
        $heard = [];
        foreach ($reports as $key => $report) {
            $call = $report['call'] ?? $key;
            if (($band === 'all' || CM_FIDO_JS8_Received::band($report['dial']) === $band) && $call !== $local && $report['time'] >= $cutoff && in_array($local, $report['heard'], true)) {
                $heard[$call][] = ['time' => $report['time'], 'frequency' => $report['dial'], 'source' => !empty($report['partial']) ? 'HEARING (partial)' : 'HEARING'];
            }
        }
        foreach ($cache['spots'] ?? [] as $spot) {
            if ($spot['time'] >= $cutoff && ($band === 'all' || CM_FIDO_JS8_Received::band($spot['frequency']) === $band)) {
                $heard[$spot['call']][] = ['time' => $spot['time'], 'frequency' => $spot['frequency'], 'source' => 'PSK Reporter'];
            }
        }
        foreach ($heard as &$observations) {
            usort($observations, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
        }
        unset($observations);
        uasort($heard, static fn(array $a, array $b): int => $b[0]['time'] <=> $a[0]['time']);
        return $heard;
    }

    public static function candidates(string $target, array $reports, array $heard, int $now, string $local): array
    {
        $destination = $reports[$target] ?? null;
        if (!$destination || $destination['time'] < $now - self::AGE || $destination['dial'] === null) {
            return [];
        }
        $candidates = [];
        foreach ($destination['heard'] as $relay) {
            if ($relay === $local || $relay === $target) {
                continue;
            }
            foreach ($heard[$relay] ?? [] as $observation) {
                if ($observation['frequency'] === null
                    || abs($observation['frequency'] - $destination['dial']) > self::CHANNEL_MARGIN) {
                    continue;
                }
                $back = $reports[$relay] ?? null;
                $returnLeg = $back && $back['time'] >= $now - self::AGE && $back['dial'] !== null
                    && abs($back['dial'] - $destination['dial']) <= self::CHANNEL_MARGIN
                    && in_array($target, $back['heard'], true);
                $candidates[$relay] = ['time' => min($destination['time'], $observation['time']),
                    'frequency' => $destination['dial'], 'source' => $observation['source'], 'return_leg' => $returnLeg,
                    'partial_report' => !empty($destination['partial']), 'partial_return' => $returnLeg && !empty($back['partial'])];
                break;
            }
        }
        uasort($candidates, static fn(array $a, array $b): int => [$b['return_leg'], $b['time']] <=> [$a['return_leg'], $a['time']]);
        return $candidates;
    }

    private static function context(int $now, string $band = 'all', bool $map = false): array
    {
        $local = CM_FIDO_JS8_PSK_Reporter::station();
        $cache = CM_FIDO_JS8_PSK_Reporter::cache();
        $reports = CM_FIDO_JS8_Received::hearingReports($now, $band, true);
        return [$local, $cache, $reports, self::whoHeard($now, $reports, $cache, $local, $band, $map)];
    }

    private static function evidence(array $report): string
    {
        return gmdate('Y-m-d H:i:s', $report['time']) . ' UTC'
            . ($report['frequency'] === null ? '' : sprintf(' / %.6f MHz (%s)', $report['frequency'] / 1000000, CM_FIDO_JS8_Received::band($report['frequency'])));
    }

    private static function cacheStatus(array $cache): string
    {
        if (empty($cache['enabled'])) {
            return __('PSK Reporter cache is off. Local HEARING reports still appear.', 'anything-goes-bbs');
        }
        /* translators: %s: timestamp of the last successful PSK Reporter refresh, in UTC. */
        $status = isset($cache['fetched']) ? sprintf(__('PSK Reporter last updated %s UTC.', 'anything-goes-bbs'),
            gmdate('Y-m-d H:i:s', $cache['fetched'])) : __('PSK Reporter has no successful refresh yet.', 'anything-goes-bbs');
        if (($cache['error'] ?? '') === 'xml') {
            $status .= ' ' . __('The PHP SimpleXML extension is required for retrieval.', 'anything-goes-bbs');
        } elseif (!empty($cache['failures'])) {
            $status .= ' ' . __('The latest attempt did not complete. Cached results are retained.', 'anything-goes-bbs');
        }
        return $status;
    }

    public static function whoLines(int $now, string $argument = ''): array
    {
        $band = CM_FIDO_JS8_Received::bandArgument($argument);
        if ($band === null) {
            return [__('Use WHOHEARD [band] (for example WHOHEARD 20M), or WHOHEARD for all bands.', 'anything-goes-bbs')];
        }
        return array_column(self::whoRows($now, $band), 'text');
    }

    private static function whoRows(int $now, string $band = 'all', bool $map = false): array
    {
        [$local, $cache, , $heard] = self::context($now, $band, $map);
        /* translators: %s: local BBS callsign. */
        $title = $map ? sprintf(__('Who heard %s', 'anything-goes-bbs'), $local)
            /* translators: %s: local BBS callsign. */
            : sprintf(__('Who heard %s in the past hour', 'anything-goes-bbs'), $local);
        $rows = [['text' => $title . ($band === 'all' ? '' : ' / ' . $band)], ['text' => self::cacheStatus($cache)]];
        foreach ($heard as $call => $observations) {
            $sources = [];
            foreach ($observations as $observation) {
                $source = $observation['source'];
                $observedBand = CM_FIDO_JS8_Received::band($observation['frequency']);
                $key = $source . ':' . $observedBand;
                if (!isset($sources[$key])) {
                    $sources[$key] = true;
                    $rows[] = ['time' => $observation['time'], 'band' => $observedBand, 'text' => "$call / $source / $observedBand / " . self::evidence($observation)];
                }
            }
        }
        if ($heard === []) {
            $rows[] = ['text' => __('No recent reception reports.', 'anything-goes-bbs')];
        }
        return $rows;
    }

    public static function routeLines(string $target, int $now, int $port = 0, bool $rank = true): array
    {
        $parts = preg_split('/\s+/', strtoupper(trim($target)));
        $target = $parts[0] ?? '';
        $band = count($parts) <= 2 ? CM_FIDO_JS8_Received::bandArgument($parts[1] ?? '') : null;
        if ($band === null || !CM_FIDO_JS8_Received::hearingCall($target)) {
            return [__('Enter a destination callsign. Example: JS8 ROUTE XX9XXX 20M.', 'anything-goes-bbs')];
        }
        [$local, , $reports, $heard] = self::context($now, $band);
        if ($target === $local) {
            return [__('Choose a remote destination callsign.', 'anything-goes-bbs')];
        }
        /* translators: %s: destination station callsign. */
        $lines = [sprintf(__('Observed JS8 paths to %s in the past hour', 'anything-goes-bbs'), $target) . ($band === 'all' ? '' : ' / ' . $band)];
        if ($rank) {
            $ranked = CM_FIDO_JS8_Routing::preview($target, $local, $band, $now, $port);
            if ($ranked) {
                $lines[] = __('Ranked SEND text paths by port. The worker checks live frequency and traffic permissions.', 'anything-goes-bbs');
                array_push($lines, ...$ranked);
            } else {
                $lines[] = __('No ranked SEND text path. Check port permissions and recent two-way evidence.', 'anything-goes-bbs');
            }
            $lines[] = __('Advisory observations across ports follow.', 'anything-goes-bbs');
        }
        $outbound = $heard[$target][0] ?? null;
        $inbound = null;
        foreach (CM_FIDO_JS8_Received::ports() as $number => $port) {
            foreach (CM_FIDO_JS8_Received::read((int) $number) as $spot) {
                if ($spot['call'] === $target && ($band === 'all' || CM_FIDO_JS8_Received::band($spot['dial'] ?? $spot['frequency'] ?? null) === $band)
                    && $spot['time'] >= $now - self::AGE && $spot['time'] > ($inbound['time'] ?? 0)) {
                    $inbound = $spot;
                }
            }
        }
        $lines[] = $outbound ? $local . ' -> ' . $target . ' / ' . $outbound['source'] . ' / ' . self::evidence($outbound)
            : __('No recent direct outbound evidence.', 'anything-goes-bbs');
        $lines[] = $inbound ? $target . ' -> ' . $local . ' / Local decode / ' . self::evidence($inbound)
            : __('No recent direct inbound evidence.', 'anything-goes-bbs');

        $candidates = [];
        foreach (CM_FIDO_JS8_Received::BANDS as $observedBand => $definition) {
            if ($band !== 'all' && $band !== $observedBand) {
                continue;
            }
            $onBand = [];
            foreach ($reports as $report) {
                if (CM_FIDO_JS8_Received::band($report['dial']) === $observedBand) {
                    $onBand[$report['call']] = $report;
                }
            }
            foreach (self::candidates($target, $onBand, $heard, $now, $local) as $relay => $candidate) {
                $candidates[$relay . ':' . $observedBand] = $candidate + ['relay' => $relay];
            }
        }
        uasort($candidates, static fn(array $a, array $b): int => [$b['return_leg'], $b['time']] <=> [$a['return_leg'], $a['time']]);
        foreach (array_slice($candidates, 0, 10, true) as $candidate) {
            $relay = $candidate['relay'];
            $lines[] = $local . ' -> ' . $relay . ' -> ' . $target . ' / ' . self::evidence($candidate)
                . ' / ' . $candidate['source'] . (!empty($candidate['partial_report']) ? ' + HEARING (partial)' : ' + HEARING');
            $lines[] = $candidate['return_leg'] ? (!empty($candidate['partial_return']) ? __('Destination-to-candidate evidence also heard (partial report).', 'anything-goes-bbs') : __('Destination-to-candidate evidence also heard.', 'anything-goes-bbs'))
                : __('Destination-to-candidate leg unobserved.', 'anything-goes-bbs');
        }
        if ($candidates === []) {
            $lines[] = __('No recent one-relay candidate on the same channel.', 'anything-goes-bbs');
        }
        $lines[] = __('Observations do not establish relay permission or delivery. This lookup sends nothing.', 'anything-goes-bbs');
        return $lines;
    }

    public static function renderForm(string $target): void
    {
        echo '<form method="get" action="' . esc_url(CM_FIDO_BBS_URL::url('packet/js8map/')) . '"><p>';
        echo '<label>' . esc_html__('JS8 route destination (optional band, e.g. XX9XXX 20M)', 'anything-goes-bbs') . ' <input name="js8_route" maxlength="34" value="'
            . esc_attr($target) . '" required></label> <button type="submit">'
            . esc_html__('Look up route', 'anything-goes-bbs') . '</button></p></form>';
    }

    public static function renderReports(string $target, int $now): void
    {
        echo '<details class="cm-fido-js8-who-heard"><summary>' . esc_html__('Who heard us?', 'anything-goes-bbs') . '</summary><ul>';
        foreach (self::whoRows($now, 'all', true) as $row) {
            echo '<li class="cm-fido-js8-time"' . (isset($row['band']) ? ' data-heard="' . esc_attr((string) $row['time']) . '" data-band="' . esc_attr($row['band']) . '"' : '') . '>' . esc_html($row['text']) . '</li>';
        }
        echo '</ul></details>';
        if ($target !== '') {
            echo '<h2>' . esc_html__('Route observations', 'anything-goes-bbs') . '</h2><ul>';
            foreach (self::routeLines($target, $now, 0, false) as $line) {
                echo '<li class="cm-fido-js8-time">' . esc_html($line) . '</li>';
            }
            echo '</ul>';
        }
    }
}
