<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/**
 * Learn and advertise NET/ROM NODES broadcasts for configured AX/IP peers.
 *
 * This provides route metrics and direct-peer route exchange. It does not
 * transport user messages or share private BinkP netmail.
 */
final class CM_FIDO_NETROM_Route_Engine
{
    private $localCall;
    private $localAlias;
    private $portQuality;
    private $minimumQuality;
    private $nodesInterval;
    private $obsolescence;
    private $routes = [];
    private $peers = [];
    private $trafficFrames = [];
    private $routeRevision = 0;
    private array $qualityOverrides = [];
    private array $stopped = [];

    public function __construct(string $localCall, int $portQuality, int $minimumQuality = 85, int $nodesIntervalMinutes = 15, int $obsolescence = 5, string $localAlias = '', private int $port = 1, private int $routeLimit = 0)
    {
        $this->localCall = self::normalizeCall($localCall);
        $this->localAlias = substr(trim($localAlias), 0, 6);
        $this->portQuality = max(0, min(255, $portQuality));
        $this->minimumQuality = max(0, min(255, $minimumQuality));
        $this->nodesInterval = max(1, min(1440, $nodesIntervalMinutes)) * 60;
        $this->obsolescence = max(1, min(255, $obsolescence));
    }

    /** Return true when the frame contains a valid NET/ROM NODES broadcast. */
    public function handle(array $frame, string $peerCall): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        $raw = (string) ($frame['frame'] ?? '');
        $addressCount = (int) ($frame['address_count'] ?? 0);
        $controlOffset = $addressCount * 7;
        if ($this->localCall === '' || $peerCall === '' || $peerCall === $this->localCall || isset($this->stopped[$peerCall])
            || !in_array(strtoupper((string) ($frame['destination'] ?? '')), [$this->localCall, 'NODES'], true)
            || $addressCount < 2 || $addressCount > 10 || strlen($raw) < $controlOffset + 2
            || ((ord($raw[$controlOffset]) & 0xEF) !== 0x03)
            || ord($raw[$controlOffset + 1]) !== 0xCF) {
            return false;
        }

        $payload = substr($raw, $controlOffset + 2);
        if (strlen($payload) < 7 || ord($payload[0]) !== 0xFF || (strlen($payload) - 7) % 21 !== 0) {
            return false;
        }

        $now = time();
        $this->peers[$peerCall]['last_nodes_heard'] = $now;
        $this->peers[$peerCall]['remote_quality'] = $this->peers[$peerCall]['remote_quality'] ?? null;
        $portQuality = $this->qualityOverrides[$peerCall] ?? $this->portQuality;
        $this->peers[$peerCall]['route_quality'] = $portQuality > 0 ? $portQuality : null;
        $this->peers[$peerCall]['broadcasts_received'] = (int) ($this->peers[$peerCall]['broadcasts_received'] ?? 0) + 1;

        if ($portQuality > 0 && $portQuality >= $this->minimumQuality) {
            $this->storeRoute($peerCall, $peerCall, [
                'alias' => self::decodeAlias(substr($payload, 1, 6)),
                'next_hop' => $peerCall,
                'advertised_quality' => $portQuality,
                'quality' => $portQuality,
                'last_heard' => $now,
            ]);
        }

        $entryOffset = 7;
        $payloadLength = strlen($payload);
        while ($entryOffset < $payloadLength) {
            $destination = self::decodeCall(substr($payload, $entryOffset, 7));
            $alias = self::decodeAlias(substr($payload, $entryOffset + 7, 6));
            $nextHop = self::decodeCall(substr($payload, $entryOffset + 13, 7));
            $advertisedQuality = ord($payload[$entryOffset + 20]);
            $entryOffset += 21;

            if ($destination === null || $nextHop === null) {
                continue;
            }

            // LinBPQ reports this value when a peer advertises its route back
            // to our node via itself.
            if ($destination === $this->localCall && $nextHop === $peerCall) {
                $this->peers[$peerCall]['remote_quality'] = $advertisedQuality;
                continue;
            }
            if ($destination === $this->localCall) {
                continue;
            }

            // A next hop of our own callsign would route the learned path back
            // into us. Keep the advertisement out of our candidate table.
            if ($nextHop === $this->localCall || $portQuality === 0) {
                continue;
            }

            if ($advertisedQuality === 255) {
                $advertisedQuality = 254;
            }
            $effectiveQuality = (int) floor((($portQuality * $advertisedQuality) + 128) / 256);
            if ($effectiveQuality < $this->minimumQuality || $effectiveQuality < 1) {
                continue;
            }

            $this->storeRoute($destination, $peerCall, [
                'alias' => $alias,
                'next_hop' => $nextHop,
                'advertised_quality' => $advertisedQuality,
                'quality' => min(255, $effectiveQuality),
                'last_heard' => $now,
            ]);
        }

        return true;
    }

    /** Count connected-mode NET/ROM I-frames by their L3 destination call. */
    public function handleTraffic(array $frame): bool
    {
        $raw = (string) ($frame['frame'] ?? '');
        if ($this->localCall === '' || ($frame['destination'] ?? '') !== $this->localCall
            || (int) ($frame['address_count'] ?? 0) !== 2 || strlen($raw) < 31
            || (ord($raw[14]) & 0x01) !== 0 || ord($raw[15]) !== 0xCF) {
            return false;
        }

        $destination = self::decodeCall(substr($raw, 16, 7));
        if ($destination === null || $destination === $this->localCall || $destination === 'L3RTT') {
            return false;
        }
        $this->trafficFrames[$destination]['count'] = (int) ($this->trafficFrames[$destination]['count'] ?? 0) + 1;
        $this->trafficFrames[$destination]['last_heard'] = time();
        return true;
    }

    /** Remove candidates older than BPQ's OBSINIT × NODESINTERVAL window. */
    public function expire(int $now = 0): void
    {
        $now = $now > 0 ? $now : time();
        $maxAge = $this->nodesInterval * $this->obsolescence;
        foreach ($this->routes as $destination => &$candidates) {
            foreach ($candidates as $peer => $route) {
                if (empty($route['manual']) && $now - (int) ($route['last_heard'] ?? 0) >= $maxAge) {
                    unset($candidates[$peer]);
                    $this->routeRevision++;
                }
            }
            if ($candidates === []) {
                unset($this->routes[$destination]);
            }
        }
        unset($candidates);
        foreach ($this->trafficFrames as $destination => $traffic) {
            if (!isset($this->routes[$destination]) && $now - (int) ($traffic['last_heard'] ?? 0) >= $maxAge) {
                unset($this->trafficFrames[$destination]);
            }
        }
        foreach ($this->peers as $peer => $metrics) {
            if (isset($metrics['last_nodes_heard']) && $now - (int) $metrics['last_nodes_heard'] >= $maxAge) {
                unset($this->peers[$peer]);
            }
        }
    }

    /** Return concise status fields keyed by mapped direct peer. */
    public function peerMetrics(array $mappedPeers): array
    {
        $countByPeer = [];
        foreach ($this->routes as $candidates) {
            uasort($candidates, static function (array $left, array $right): int {
                return ((int) $right['quality']) <=> ((int) $left['quality']);
            });
            $best = array_slice($candidates, 0, 3, true);
            foreach (array_keys($best) as $peer) {
                $countByPeer[$peer] = (int) ($countByPeer[$peer] ?? 0) + 1;
            }
        }

        $metrics = [];
        foreach ($mappedPeers as $peer => $_) {
            $learned = $this->peers[$peer] ?? [];
            $metrics[$peer] = [
                'route_quality' => array_key_exists('route_quality', $learned) ? $learned['route_quality'] : null,
                'routed_nodes' => isset($learned['last_nodes_heard']) ? (int) ($countByPeer[$peer] ?? 0) : null,
                'remote_quality' => $learned['remote_quality'] ?? null,
                'last_nodes_heard' => isset($learned['last_nodes_heard']) ? gmdate('c', (int) $learned['last_nodes_heard']) : '',
                'nodes_broadcasts_received' => (int) ($learned['broadcasts_received'] ?? 0),
            ];
        }
        return $metrics;
    }

    /** Return a monotonic revision that changes only when learned routes change. */
    /** Return classic routes in descending quality order for next-hop selection. */
    public function rankedNeighbours(string $destination): array
    {
        $candidates = $this->routes[$destination] ?? [];
        uksort($candidates, static function (string $left, string $right) use ($candidates): int {
            return $candidates[$right]['quality'] <=> $candidates[$left]['quality'] ?: strcmp($left, $right);
        });
        return array_keys($candidates);
    }

    public function revision(): int
    {
        return $this->routeRevision;
    }

    /** Return learned NET/ROM nodes and their observed direct-neighbour routes. */
    public function nodeEntries(): array
    {
        $nodes = [];
        foreach ($this->routes as $destination => $candidates) {
            $neighbours = [];
            $best = null;
            foreach ($candidates as $peer => $route) {
                $candidate = [
                    'quality' => (int) ($route['quality'] ?? 0),
                    'observations' => (int) ($route['observations'] ?? 0),
                    'port' => $this->port,
                    'call' => (string) $peer,
                ];
                $neighbours[] = $candidate;
                if ($best === null || $candidate['quality'] > $best['quality']) {
                    $best = [
                        'quality' => $candidate['quality'],
                        'alias' => (string) ($route['alias'] ?? ''),
                    ];
                }
            }
            usort($neighbours, static function (array $left, array $right): int {
                return $right['quality'] <=> $left['quality'] ?: strcmp($left['call'], $right['call']);
            });
            $nodes[$destination] = [
                'callsign' => (string) $destination,
                'alias' => (string) ($best['alias'] ?? ''),
                'quality' => $best['quality'] ?? null,
                'frames' => (int) ($this->trafficFrames[$destination]['count'] ?? 0),
                'rtt_10ms' => null,
                'bpq' => null,
                'hops' => null,
                'neighbours' => $neighbours,
            ];
        }

        foreach ($this->trafficFrames as $destination => $traffic) {
            if (isset($nodes[$destination])) {
                continue;
            }
            $nodes[$destination] = [
                'callsign' => (string) $destination,
                'alias' => '',
                'quality' => null,
                'frames' => (int) ($traffic['count'] ?? 0),
                'rtt_10ms' => null,
                'bpq' => null,
                'hops' => null,
                'neighbours' => [],
            ];
        }

        return array_values($nodes);
    }

    /**
     * Build BPQ-format NODES payload fragments, omitting routes learned through
     * the peer that will receive the broadcast to avoid immediately reflecting
     * an advertisement back to its source.
     *
     * Each fragment contains the 0xFF NODES flag, six-byte local alias, and up
     * to eleven 21-byte route records, matching BPQ's default 256-byte frame.
     *
     * @return array<int, string>
     */
    public function nodesBroadcastPayloads(string $excludePeer = '', int $maxEntries = 11,
        int $minQuality = 0, int $minLifetime = 0, ?int $now = null, ?array $configured = null, ?int $routeLimit = null): array
    {
        $now ??= time();
        $maxAge = $this->nodesInterval * $this->obsolescence;
        $floor = max(1, $this->minimumQuality, $minQuality);
        $excludePeer = self::normalizeCall($excludePeer);
        $maxEntries = max(1, min(11, $maxEntries));
        $alias = substr($this->localAlias, 0, 6);
        $alias = str_pad($alias, 6, ' ');
        $entries = [];

        foreach ($this->routes as $destination => $candidates) {
            if ($destination === $this->localCall || $destination === $excludePeer
                || !self::advertisableCall((string) $destination)) {
                continue;
            }
            $bestPeer = '';
            $best = null;
            foreach ($candidates as $peer => $route) {
                // Filter before choosing the best route so an eligible alternate can win.
                $remaining = $maxAge - ($now - (int) ($route['last_heard'] ?? 0));
                if ($peer === $excludePeer || isset($this->stopped[$peer])
                    || ($configured !== null && !isset($configured[$peer]))
                    || !self::advertisableCall((string) $peer)
                    || ($route['next_hop'] ?? '') === $this->localCall
                    || ($excludePeer !== '' && ($route['next_hop'] ?? '') === $excludePeer)
                    || strcasecmp(trim((string) ($route['alias'] ?? '')), '##TEMP') === 0
                    || (empty($route['manual']) && ($remaining <= 0 || $remaining < $minLifetime))
                    || (int) ($route['quality'] ?? 0) < $floor) {
                    continue;
                }
                if ($best === null || (int) $route['quality'] > (int) $best['quality']) {
                    $bestPeer = (string) $peer;
                    $best = $route;
                }
            }
            if ($best === null) {
                continue;
            }
            $entries[] = [
                'destination' => (string) $destination,
                'alias' => (string) ($best['alias'] ?? ''),
                'next_hop' => $bestPeer,
                'quality' => max(1, min(255, (int) $best['quality'])),
            ];
        }

        usort($entries, static function (array $left, array $right): int {
            $quality = $right['quality'] <=> $left['quality'];
            return $quality !== 0 ? $quality : strcmp($left['destination'], $right['destination']);
        });
        if ($routeLimit !== null) $entries=array_slice($entries,0,max(0,$routeLimit));

        $fragments = [];
        $chunks = array_chunk($entries, $maxEntries);
        if ($chunks === []) {
            $chunks = [[]];
        }
        foreach ($chunks as $chunk) {
            $payload = "\xFF" . $alias;
            foreach ($chunk as $entry) {
                $destination = self::encodeRouteCall($entry['destination']);
                $nextHop = self::encodeRouteCall($entry['next_hop']);
                if ($destination === null || $nextHop === null) {
                    continue;
                }
                $routeAlias = substr(preg_replace('/[^\x20-\x7E]/', ' ', $entry['alias']) ?? '', 0, 6);
                $payload .= $destination . str_pad($routeAlias, 6, ' ')
                    . $nextHop . chr((int) $entry['quality']);
            }
            $fragments[] = $payload;
        }
        return $fragments;
    }

    public function addManualNode(string $destination, string $alias, string $peer, int $quality): bool
    {
        if (isset($this->stopped[$peer]) || $destination === $this->localCall || self::normalizeCall($destination) !== $destination
            || self::normalizeCall($peer) !== $peer || $quality < 1 || $quality > 255) {
            return false;
        }
        $this->storeRoute($destination, $peer, [
            'alias' => $alias, 'next_hop' => $peer, 'advertised_quality' => $quality,
            'quality' => $quality, 'last_heard' => time(), 'manual' => true,
        ]);
        return true;
    }

    public function deleteNode(string $call): bool
    {
        if (!isset($this->routes[$call]) && !isset($this->trafficFrames[$call])) {
            return false;
        }
        unset($this->routes[$call], $this->trafficFrames[$call]);
        ++$this->routeRevision;
        return true;
    }

    public function setNeighbourStopped(string $peer, bool $stopped): void
    {
        if ($stopped) {
            $this->stopped[$peer] = true;
            foreach ($this->routes as $destination => $candidates) {
                unset($this->routes[$destination][$peer]);
                if ($this->routes[$destination] === []) {
                    unset($this->routes[$destination]);
                }
            }
        } else {
            unset($this->stopped[$peer]);
        }
        ++$this->routeRevision;
    }

    public function setPortQuality(int $quality): void
    {
        $this->portQuality = $quality;
        foreach (array_diff_key($this->peers, $this->qualityOverrides) as $peer => $_) {
            $this->applyNeighbourQuality((string) $peer, $quality);
        }
        ++$this->routeRevision;
    }

    public function setNeighbourQuality(string $peer, int $quality): void
    {
        $this->qualityOverrides[$peer] = $quality;
        $this->applyNeighbourQuality($peer, $quality);
        ++$this->routeRevision;
    }

    private function applyNeighbourQuality(string $peer, int $quality): void
    {
        $this->peers[$peer]['route_quality'] = $quality;
        foreach ($this->routes as $destination => $candidates) {
            $route = $candidates[$peer] ?? null;
            if ($route === null || !empty($route['manual'])) {
                continue;
            }
            $effective = $destination === $peer ? $quality
                : intdiv($quality * (int) $route['advertised_quality'] + 128, 256);
            if ($effective < max(1, $this->minimumQuality)) {
                unset($this->routes[$destination][$peer]);
                if ($this->routes[$destination] === []) {
                    unset($this->routes[$destination]);
                }
            } else {
                $this->routes[$destination][$peer]['quality'] = $effective;
            }
        }
    }

    private function storeRoute(string $destination, string $peer, array $route): void
    {
        if ($this->routeLimit && !isset($this->routes[$destination]) && count($this->routes)>=$this->routeLimit) return;
        $previous = $this->routes[$destination][$peer] ?? null;
        if (!empty($previous['manual']) && empty($route['manual'])) {
            return;
        }
        $route['observations'] = (int) ($previous['observations'] ?? 0) + 1;
        $changed = !is_array($previous);
        foreach (['alias', 'next_hop', 'advertised_quality', 'quality'] as $key) {
            if (is_array($previous) && ($previous[$key] ?? null) !== ($route[$key] ?? null)) {
                $changed = true;
            }
        }
        if ($changed) {
            $this->routeRevision++;
        }
        $this->routes[$destination][$peer] = $route;
    }

    private static function advertisableCall(string $call): bool
    {
        return self::normalizeCall($call) !== '' && !preg_match('/^NOCALL(?:-|$)/', $call)
            && (int) (explode('-', $call, 2)[1] ?? 0) <= 15;
    }

    private static function encodeRouteCall(string $callsign): ?string
    {
        $callsign = self::normalizeCall($callsign);
        if ($callsign === '') {
            return null;
        }
        $parts = explode('-', $callsign, 2);
        $base = str_pad(substr($parts[0], 0, 6), 6, ' ');
        $encoded = '';
        foreach (str_split($base) as $character) {
            $encoded .= chr(ord($character) << 1);
        }
        $ssid = isset($parts[1]) ? (int) $parts[1] : 0;
        return $encoded . chr(($ssid & 0x0F) << 1);
    }

    private static function decodeCall(string $field): ?string
    {
        if (strlen($field) !== 7) {
            return null;
        }
        $call = '';
        for ($index = 0; $index < 6; $index++) {
            $character = chr(ord($field[$index]) >> 1);
            if (!preg_match('/^[A-Z0-9 ]$/', $character)) {
                return null;
            }
            $call .= $character;
        }
        $call = rtrim($call);
        if ($call === '' || !preg_match('/^[A-Z0-9]{1,6}$/', $call)) {
            return null;
        }
        $ssid = (ord($field[6]) >> 1) & 0x0F;
        return $call . ($ssid > 0 ? '-' . $ssid : '');
    }

    private static function decodeAlias(string $alias): string
    {
        $alias = preg_replace('/[^\x20-\x7E]/', ' ', $alias);
        return trim(is_string($alias) ? $alias : '');
    }

    private static function normalizeCall(string $call): string
    {
        $call = strtoupper(trim($call));
        return preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $call) ? $call : '';
    }
}
