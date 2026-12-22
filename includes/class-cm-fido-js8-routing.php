<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Rank reciprocal links on one receiver and channel. Never fetch reports or change the rig. */
final class CM_FIDO_JS8_Routing
{
    public static function cached(string $local): array
    {
        $cache = CM_FIDO_JS8_PSK_Reporter::cache();
        return !empty($cache['enabled']) && ($cache['station'] ?? '') === $local ? ($cache['spots'] ?? []) : [];
    }

    /** Each edge is sender -> receiver. A HEARING report also proves we decoded its sender. */
    public static function links(string $local, int $dial, int $cutoff, int $now, array $reports, array $signals, array $spots): array
    {
        $band = CM_FIDO_JS8_Received::band($dial);
        if ($band === 'unknown') {
            return [];
        }
        $edges = [];
        foreach ([$reports, $signals, $spots] as $source => $rows) {
            foreach ($rows as $row) {
                $freq = $row['dial'] ?? $row['frequency'] ?? null;
                $call = $row['call'] ?? '';
                $time = $row['time'] ?? 0;
                if (!is_int($freq) || abs($freq - $dial) > 3000 || CM_FIDO_JS8_Received::band($freq) !== $band
                    || !is_int($time) || $time < $cutoff || $time > $now || $call === $local
                    || !is_string($call) || !CM_FIDO_JS8_Received::hearingCall($call)) {
                    continue;
                }
                if ($source === 2) {
                    $edges[$local][$call] = max($edges[$local][$call] ?? 0, $time);
                    continue;
                }
                $edges[$call][$local] = max($edges[$call][$local] ?? 0, $time);
                if ($source === 0) {
                    foreach ($row['heard'] as $sender) {
                        if ($sender !== $call) {
                            $edges[$sender][$call] = max($edges[$sender][$call] ?? 0, $time);
                        }
                    }
                }
            }
        }
        $links = [];
        foreach ($edges as $from => $outgoing) {
            foreach ($outgoing as $to => $time) {
                if (isset($edges[$to][$from])) {
                    $links[$from][$to] = min($time, $edges[$to][$from]);
                }
            }
        }
        return $links;
    }

    public static function canStore(array $policy, array $route): bool
    {
        if (empty($policy['delayed']) || $route['kind'] !== 'deposit') {
            return false;
        }
        foreach ($route['reverse'] as $sender) {
            if (!in_array('store', $policy['peers'][$sender]['from']['types'] ?? [], true)) {
                return false;
            }
        }
        foreach (array_slice($route['path'], count($route['reverse']) + 1, -1) as $via) {
            if (!in_array('store', $policy['peers'][$via]['via']['types'] ?? [], true)) {
                return false;
            }
        }
        return true;
    }

    public static function age(array $card): int
    {
        return min(60 * ($card['js8_relay']['route_minutes'] ?? 60), 3600 * ($card['js8_history_hours'] ?? 24));
    }

    /** Breadth first, then higher minimum peer priority and newer weakest link. */
    public static function ranked(array $card, array $links, string $local, string $target, string $body, string $band, bool $stored = false): array
    {
        if (empty($card['js8_relay']['automatic'])) {
            return [];
        }
        $p = $card['js8_relay'] ?? [];
        $limit = empty($p['multi']) ? 1 : min(3, $p['hops']);
        $frontier = [[[$local], PHP_INT_MAX, 100]];
        $choices = [];
        for ($depth = 0; $depth <= $limit && $frontier; ++$depth) {
            $next = [];
            foreach ($frontier as [$path, $age, $priority]) {
                $tail = end($path);
                if (isset($links[$tail][$target])) {
                    $stations = array_merge(array_slice($path, 1), [$target]);
                    $peer = array_shift($stations);
                    $command = '>' . ($stations ? implode('>', $stations) . '>' : '') . $body;
                    $route = CM_FIDO_JS8_Relay::parse($local, $peer, $command, false);
                    if ($route && $route['path'] === array_merge($path, [$target])
                        && CM_FIDO_JS8_Relay::denied($card, $route, $depth ? 'via' : 'automatic', $band) === '') {
                        $choices[] = ['route'=>$route, 'command'=>$depth ? $command : $body,
                            'time'=>min($age, $links[$tail][$target]), 'priority'=>$priority, 'hops'=>$depth];
                    }
                }
                if ($depth === $limit || empty($p['via'])) {
                    continue;
                }
                foreach ($links[$tail] ?? [] as $via => $time) {
                    $rule = $p['peers'][$via]['via'] ?? [];
                    if ($via === $target || in_array($via, $path, true) || !in_array($rule['role'] ?? '', ['via','both'], true)
                        || !in_array($band, $rule['bands'], true) || ($stored && !in_array('store', $rule['types'], true))) {
                        continue;
                    }
                    $next[] = [array_merge($path, [$via]), min($age, $time), min($priority, (int) $rule['priority'])];
                }
            }
            usort($next, static fn($a, $b) => [$b[2], $b[1]] <=> [$a[2], $a[1]]);
            $frontier = array_slice($next, 0, 128);
        }
        usort($choices, static fn($a, $b) => [$a['hops'], $b['priority'], $b['time'], $a['route']['path']]
            <=> [$b['hops'], $a['priority'], $a['time'], $b['route']['path']]);
        return array_slice($choices, 0, 10);
    }

    /** List current direct and alternate text paths without queuing any work. */
    public static function preview(string $target, string $local, string $band, int $now, int $port): array
    {
        $lines = [];
        $spots = self::cached($local);
        foreach (CM_FIDO_JS8_Received::ports() as $number => $card) {
            if (($port && $port !== $number) || empty($card['js8_relay']['automatic']) || !empty($card['listen_only'])) {
                continue;
            }
            $reports = CM_FIDO_JS8_Received::readHearing($number);
            $signals = array_merge(CM_FIDO_JS8_Received::read($number), CM_FIDO_JS8_Received::readActivity($number));
            $channels = [];
            $cutoff = $now - self::age($card);
            foreach (array_merge($reports, $signals) as $row) {
                $dial = $row['dial'] ?? null;
                if ($row['call'] === $target && $row['time'] >= $cutoff && $row['time'] <= $now && is_int($dial)) {
                    $key = CM_FIDO_JS8_Received::band($dial);
                    if (($channels[$key]['time'] ?? 0) < $row['time']) {
                        $channels[$key] = $row;
                    }
                }
            }
            foreach ($channels as $name => $row) {
                $dial = $row['dial'];
                if ($band !== 'all' && $band !== $name) {
                    continue;
                }
                $links = self::links($local, $dial, $cutoff, $now, $reports, $signals, $spots);
                foreach (self::ranked($card, $links, $local, $target, 'TEST', $name) as $index => $entry) {
                    $lines[] = sprintf('Port %d %s %s %s / two-way / oldest link %d min', $number, $name,
                        $index ? 'alternate' : 'preferred', implode('>', $entry['route']['path']), intdiv($now - $entry['time'], 60));
                }
            }
        }
        return $lines;
    }
}
