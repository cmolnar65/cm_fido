<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Read-only observations. The output never enters any transmit or forwarding queue. */
final class CM_FIDO_JS8_Reachability
{
    private const AGE = 3600;
    private const CHANNEL_MARGIN = 3000;

    public static function whoHeard(int $now, array $reports, array $cache, string $local): array
    {
        $heard = [];
        foreach ($reports as $call => $report) {
            if ($call !== $local && $report['time'] >= $now - self::AGE && in_array($local, $report['heard'], true)) {
                $heard[$call][] = ['time' => $report['time'], 'frequency' => $report['dial'], 'source' => 'HEARING'];
            }
        }
        foreach ($cache['spots'] ?? [] as $spot) {
            if ($spot['time'] >= $now - self::AGE) {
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
                    'frequency' => $destination['dial'], 'source' => $observation['source'], 'return_leg' => $returnLeg];
                break;
            }
        }
        uasort($candidates, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
        return $candidates;
    }

    private static function context(int $now): array
    {
        $local = CM_FIDO_JS8_PSK_Reporter::station();
        $cache = CM_FIDO_JS8_PSK_Reporter::cache();
        $reports = CM_FIDO_JS8_Received::hearingReports($now);
        return [$local, $cache, $reports, self::whoHeard($now, $reports, $cache, $local)];
    }

    private static function evidence(array $report): string
    {
        return gmdate('Y-m-d H:i:s', $report['time']) . ' UTC'
            . ($report['frequency'] === null ? '' : sprintf(' / %.6f MHz', $report['frequency'] / 1000000));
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

    public static function whoLines(int $now): array
    {
        [$local, $cache, , $heard] = self::context($now);
        /* translators: %s: local BBS callsign. */
        $lines = [sprintf(__('Who heard %s in the past hour', 'anything-goes-bbs'), $local), self::cacheStatus($cache)];
        foreach (array_slice($heard, 0, 20, true) as $call => $observations) {
            $sources = [];
            foreach ($observations as $observation) {
                $source = $observation['source'];
                if (!isset($sources[$source])) {
                    $sources[$source] = true;
                    $lines[] = "$call / $source / " . self::evidence($observation);
                }
            }
        }
        if ($heard === []) {
            $lines[] = __('No recent reception reports.', 'anything-goes-bbs');
        }
        return $lines;
    }

    public static function routeLines(string $target, int $now): array
    {
        $target = strtoupper(trim($target));
        if (!CM_FIDO_JS8_Received::hearingCall($target)) {
            return [__('Enter a destination callsign. Example: JS8 ROUTE XX9XXX.', 'anything-goes-bbs')];
        }
        [$local, , $reports, $heard] = self::context($now);
        if ($target === $local) {
            return [__('Choose a remote destination callsign.', 'anything-goes-bbs')];
        }
        /* translators: %s: destination station callsign. */
        $lines = [sprintf(__('Observed JS8 paths to %s in the past hour', 'anything-goes-bbs'), $target)];
        $outbound = $heard[$target][0] ?? null;
        $inbound = null;
        foreach (CM_FIDO_JS8_Received::ports() as $number => $port) {
            $spot = CM_FIDO_JS8_Received::read((int) $number)[$target] ?? null;
            if (is_array($spot) && ($spot['time'] ?? 0) >= $now - self::AGE
                && ($spot['time'] ?? 0) > ($inbound['time'] ?? 0)) {
                $inbound = $spot;
            }
        }
        $lines[] = $outbound ? $local . ' -> ' . $target . ' / ' . $outbound['source'] . ' / ' . self::evidence($outbound)
            : __('No recent direct outbound evidence.', 'anything-goes-bbs');
        $lines[] = $inbound ? $target . ' -> ' . $local . ' / Local decode / ' . self::evidence($inbound)
            : __('No recent direct inbound evidence.', 'anything-goes-bbs');

        $candidates = self::candidates($target, $reports, $heard, $now, $local);
        foreach (array_slice($candidates, 0, 10, true) as $relay => $candidate) {
            $lines[] = $local . ' -> ' . $relay . ' -> ' . $target . ' / ' . self::evidence($candidate)
                . ' / ' . $candidate['source'] . ' + HEARING';
            $lines[] = $candidate['return_leg'] ? __('Destination-to-candidate evidence also heard.', 'anything-goes-bbs')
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
        echo '<label>' . esc_html__('JS8 route destination', 'anything-goes-bbs') . ' <input name="js8_route" maxlength="26" value="'
            . esc_attr($target) . '" required></label> <button type="submit">'
            . esc_html__('Look up route', 'anything-goes-bbs') . '</button></p></form>';
    }

    public static function renderReports(string $target, int $now): void
    {
        echo '<details class="cm-fido-js8-who-heard"><summary>' . esc_html__('Who heard us?', 'anything-goes-bbs') . '</summary><ul>';
        foreach (self::whoLines($now) as $line) {
            echo '<li class="cm-fido-js8-time">' . esc_html($line) . '</li>';
        }
        echo '</ul></details>';
        if ($target !== '') {
            echo '<h2>' . esc_html__('Route observations', 'anything-goes-bbs') . '</h2><ul>';
            foreach (self::routeLines($target, $now) as $line) {
                echo '<li class="cm-fido-js8-time">' . esc_html($line) . '</li>';
            }
            echo '</ul>';
        }
    }
}
