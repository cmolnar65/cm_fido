<?php
declare(strict_types=1);

/**
 * Learn read-only NET/ROM NODES broadcasts received from configured AX/IP peers.
 *
 * This provides the route-table metrics only. It does not advertise routes,
 * initiate AX.25 links, or carry user messages.
 */
final class CM_FIDO_NETROM_Route_Engine
{
    private $localCall;
    private $portQuality;
    private $minimumQuality;
    private $nodesInterval;
    private $obsolescence;
    private $routes = [];
    private $peers = [];

    public function __construct(string $localCall, int $portQuality, int $minimumQuality = 85, int $nodesIntervalMinutes = 15, int $obsolescence = 5)
    {
        $this->localCall = self::normalizeCall($localCall);
        $this->portQuality = max(0, min(255, $portQuality));
        $this->minimumQuality = max(0, min(255, $minimumQuality));
        $this->nodesInterval = max(1, min(1440, $nodesIntervalMinutes)) * 60;
        $this->obsolescence = max(1, min(255, $obsolescence));
    }

    /** Return true when the frame contains a valid, addressed NET/ROM NODES broadcast. */
    public function handle(array $frame, string $peerCall): bool
    {
        $peerCall = self::normalizeCall($peerCall);
        $raw = (string) ($frame['frame'] ?? '');
        $addressCount = (int) ($frame['address_count'] ?? 0);
        $controlOffset = $addressCount * 7;
        if ($this->localCall === '' || $peerCall === '' || $peerCall === $this->localCall
            || strtoupper((string) ($frame['destination'] ?? '')) !== $this->localCall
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
        $this->peers[$peerCall]['route_quality'] = $this->portQuality > 0 ? $this->portQuality : null;
        $this->peers[$peerCall]['broadcasts_received'] = (int) ($this->peers[$peerCall]['broadcasts_received'] ?? 0) + 1;

        if ($this->portQuality > 0 && $this->portQuality >= $this->minimumQuality) {
            $this->routes[$peerCall][$peerCall] = [
                'alias' => self::decodeAlias(substr($payload, 1, 6)),
                'next_hop' => $peerCall,
                'advertised_quality' => $this->portQuality,
                'quality' => $this->portQuality,
                'last_heard' => $now,
            ];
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
            if ($nextHop === $this->localCall || $this->portQuality === 0) {
                continue;
            }

            if ($advertisedQuality === 255) {
                $advertisedQuality = 254;
            }
            $effectiveQuality = (int) floor((($this->portQuality * $advertisedQuality) + 128) / 256);
            if ($effectiveQuality < $this->minimumQuality || $effectiveQuality < 1) {
                continue;
            }

            $this->routes[$destination][$peerCall] = [
                'alias' => $alias,
                'next_hop' => $nextHop,
                'advertised_quality' => $advertisedQuality,
                'quality' => min(255, $effectiveQuality),
                'last_heard' => $now,
            ];
        }

        return true;
    }

    /** Remove candidates older than BPQ's OBSINIT × NODESINTERVAL window. */
    public function expire(int $now = 0): void
    {
        $now = $now > 0 ? $now : time();
        $maxAge = $this->nodesInterval * $this->obsolescence;
        foreach ($this->routes as $destination => &$candidates) {
            foreach ($candidates as $peer => $route) {
                if ($now - (int) ($route['last_heard'] ?? 0) >= $maxAge) {
                    unset($candidates[$peer]);
                }
            }
            if ($candidates === []) {
                unset($this->routes[$destination]);
            }
        }
        unset($candidates);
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
