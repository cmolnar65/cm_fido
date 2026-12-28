<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__.'/cm-fido-ax25-frame.php';

/** Opt-in NET/ROM Layer 3 switching and INP3 route exchange on configured links. */
final class CM_FIDO_NETROM_Transit
{
    private const HORIZON = 60000;
    private const MAX_HOPS = 30;
    private const MAX_DESTINATIONS = 256;
    private const MAX_QUEUE = 128;
    private array $queue = [];
    private array $inp3 = [];
    private array $capable = [];
    private array $advertised = [];
    private array $next_advertisement = [];
    private array $connecting = [];
    private array $cooldown = [];
    private array $selected = [];
    private string $local;
    private string $alias;
    private bool $prefer_inp3;
    private $log;

    public function __construct(string $local, string $alias, bool $prefer_inp3, callable $log)
    {
        $this->local = strtoupper($local);
        $this->alias = substr(strtoupper($alias), 0, 6);
        $this->prefer_inp3 = $prefer_inp3;
        $this->log = $log;
    }

    public function busy(): bool
    {
        return $this->queue !== [];
    }

    public function resetPeer(string $peer): void
    {
        unset($this->inp3[$peer], $this->capable[$peer], $this->advertised[$peer], $this->next_advertisement[$peer]);
    }

    public function deleteNode(string $call): bool
    {
        $removed = false;
        foreach ($this->inp3 as &$routes) {
            if (isset($routes[$call])) {
                unset($routes[$call]);
                $removed = true;
            }
        }
        unset($routes, $this->selected[$call]);
        return $removed;
    }

    /** Return whether this PID-CF payload belongs to transit/control rather than local application delivery. */
    public function receive(string $peer, string $packet, bool $busy): bool
    {
        if ($packet !== '' && ord($packet[0]) === 0xFF) {
            if ($this->prefer_inp3 && !$busy && $this->readRif($peer, $packet)) {
                $this->capable[$peer] = true;
            }
            return true;
        }
        if (strlen($packet) < 20 || strlen($packet) > 256) {
            return false;
        }
        $source = cm_fido_ax25_decode_address(substr($packet, 0, 7));
        $destination = cm_fido_ax25_decode_address(substr($packet, 7, 7));
        // Existing RTT control handling is local and uses its own address checks.
        if ($source === 'L3RTT' || $destination === 'L3RTT') {
            if ($this->prefer_inp3 && !$busy && strlen($packet) === 256
                && in_array($peer, [$source, $destination], true) && strpos(substr($packet, 20), '$N') !== false) {
                $this->capable[$peer] = true;
            }
            return false;
        }
        if ($source === null || $destination === null || $destination === $this->local) {
            return false;
        }
        $ttl = ord($packet[14]);
        if ($source === $this->local || $ttl <= 1 || $busy) {
            return true;
        }
        if (count($this->queue) >= self::MAX_QUEUE) {
            return true;
        }
        $at_peer = 0;
        foreach ($this->queue as $queued) {
            $at_peer += $queued['ingress'] === $peer ? 1 : 0;
        }
        if ($at_peer >= 16) {
            return true;
        }
        $packet[14] = chr($ttl - 1);
        $this->queue[] = ['ingress' => $peer, 'destination' => $destination, 'packet' => $packet, 'expires' => time() + 25];
        return true;
    }

    public function tick(CM_FIDO_NETROM_Route_Engine $routes, CM_FIDO_AX25_Link_Engine $links, array $eligible, array $busy, array $scheduled, callable $send): void
    {
        $now = time();
        foreach ($this->connecting as $peer => $deadline) {
            if ($links->isConnected($peer)) {
                unset($this->connecting[$peer]);
            } elseif (!$links->isConnecting($peer) || $deadline <= $now) {
                unset($this->connecting[$peer]);
                $this->cooldown[$peer] = $now + 20;
            }
        }
        foreach (array_keys($this->capable) as $peer) {
            if (!$links->isConnected($peer)) {
                $this->resetPeer($peer);
            }
        }
        $used = [];
        foreach ($this->queue as $id => $item) {
            $destination = $item['destination'];
            $ingress = $item['ingress'];
            if ($item['expires'] <= $now) {
                unset($this->queue[$id]);
                ($this->log)(['event' => 'netrom_transit_dropped', 'ingress' => $ingress, 'destination' => $destination, 'reason' => 'no_route_or_queue_timeout']);
                continue;
            }
            if (isset($busy[$ingress])) {
                unset($this->queue[$id]);
                continue;
            }
            $candidates = $this->rank($destination, $routes, $links, $eligible, $ingress);
            foreach ($candidates as $peer) {
                if (isset($busy[$peer]) || ($this->cooldown[$peer] ?? 0) > $now) {
                    continue;
                }
                if (!$links->isConnected($peer)) {
                    // FBB-scheduled peers retain their existing connection lifecycle.
                    if (isset($scheduled[$peer])) {
                        continue;
                    }
                    if (!$links->isConnecting($peer) && $links->connectPeer($peer, $send, $this->log)) {
                        $this->connecting[$peer] = $now + 8;
                    }
                    if ($links->isConnecting($peer) && isset($this->connecting[$peer])) {
                        break;
                    }
                    continue;
                }
                // Wait for a busy window to preserve packet order on the preferred link.
                if (isset($used[$peer]) || !$links->transitWindowReady($peer)) {
                    break;
                }
                if (!$links->sendTransitNetrom($peer, $item['packet'], $send, $this->log)) {
                    // No AX.25 handoff occurred, so another next hop may be tried.
                    continue;
                }
                unset($this->queue[$id]);
                $used[$peer] = true;
                if (($this->selected[$destination] ?? '') !== $peer) {
                    $previous = $this->selected[$destination] ?? null;
                    if (count($this->selected) >= self::MAX_DESTINATIONS && $previous === null) {
                        array_shift($this->selected);
                    }
                    $this->selected[$destination] = $peer;
                    ($this->log)(['event' => 'netrom_transit_route_selected', 'ingress' => $ingress, 'destination' => $destination, 'via' => $peer, 'previous_via' => $previous]);
                }
                break;
            }
        }
        $this->queue = array_values($this->queue);
        if ($this->prefer_inp3) {
            $this->advertise($links, $eligible, $busy + $used, $send, $now);
        }
    }

    /** Route selection shares classic quality ordering and prefers measured INP3 candidates when enabled. */
    private function rank(string $destination, CM_FIDO_NETROM_Route_Engine $routes, CM_FIDO_AX25_Link_Engine $links, array $eligible, string $ingress): array
    {
        unset($eligible[$ingress]);
        $result = isset($eligible[$destination]) ? [$destination] : [];
        $costs = $this->costs($destination, $links, $eligible);
        $result = array_merge($result, array_keys($costs), $routes->rankedNeighbours($destination));
        return array_values(array_unique(array_filter($result, static fn(string $peer): bool => isset($eligible[$peer]))));
    }

    private function costs(string $destination, CM_FIDO_AX25_Link_Engine $links, array $eligible): array
    {
        $costs = [];
        $now = time();
        foreach ($this->inp3 as $peer => $destinations) {
            $route = $destinations[$destination] ?? null;
            if (!isset($eligible[$peer]) || $route === null || $route['expires'] <= $now) {
                continue;
            }
            $link_cost = $links->inp3NeighbourCost($peer);
            if ($link_cost !== null && $route['time'] + $link_cost < self::HORIZON) {
                $costs[$peer] = ['time' => $route['time'] + $link_cost, 'hops' => $route['hops'], 'options' => $route['options']];
            }
        }
        ksort($costs, SORT_STRING);
        uasort($costs, static fn(array $a, array $b): int => $a['time'] <=> $b['time'] ?: $a['hops'] <=> $b['hops']);
        return $costs;
    }

    /** Apply only complete RIFs. Optional fields retain their original bytes for propagation. */
    private function readRif(string $peer, string $packet): bool
    {
        $length = strlen($packet);
        if ($length < 12 || $length > 256) {
            return false;
        }
        $routes = $this->inp3[$peer] ?? [];
        $now = time();
        for ($offset = 1; $offset < $length;) {
            if ($length - $offset < 11) {
                return false;
            }
            $call = cm_fido_ax25_decode_address(substr($packet, $offset, 7));
            $hops = ord($packet[$offset + 7]);
            $time = (ord($packet[$offset + 8]) << 8) | ord($packet[$offset + 9]);
            $offset += 10;
            $options = '';
            while ($offset < $length && ($size = ord($packet[$offset])) !== 0) {
                if ($size < 2 || $size > $length - $offset) {
                    return false;
                }
                $options .= substr($packet, $offset, $size);
                $offset += $size;
            }
            if ($offset >= $length || $call === null || $hops < 1) {
                return false;
            }
            $offset++;
            if ($call === $this->local || $call === 'L3RTT') {
                continue;
            }
            if ($time >= self::HORIZON || $hops >= self::MAX_HOPS) {
                unset($routes[$call]);
            } elseif (isset($routes[$call]) || count($routes) < self::MAX_DESTINATIONS) {
                $routes[$call] = ['time' => $call === $peer && $hops === 1 ? 0 : max(1, $time), 'hops' => $hops, 'options' => $options, 'expires' => $now + 900];
            }
        }
        $this->inp3[$peer] = $routes;
        return true;
    }

    private function advertise(CM_FIDO_AX25_Link_Engine $links, array $eligible, array $busy, callable $send, int $now): void
    {
        $destinations = [];
        foreach ($this->inp3 as $peer => $routes) {
            foreach ($routes as $call => $route) {
                if ($route['expires'] <= $now) {
                    unset($this->inp3[$peer][$call]);
                } elseif (count($destinations) < self::MAX_DESTINATIONS) {
                    $destinations[$call] = true;
                }
            }
        }
        foreach ($this->capable as $peer => $capable) {
            if (!isset($eligible[$peer]) || isset($busy[$peer]) || $links->inp3NeighbourCost($peer) === null
                || ($this->next_advertisement[$peer] ?? 0) > $now) {
                continue;
            }
            $this->next_advertisement[$peer] = $now + 1;
            $previous = $this->advertised[$peer] ?? [];
            $self_options = $this->alias === '' ? '' : chr(strlen($this->alias) + 2) . "\x00" . $this->alias;
            $entries = [$this->local => [1, 1, $self_options]];
            foreach ($destinations as $call => $_) {
                if ($call === $peer) {
                    continue;
                }
                $candidates = $this->costs($call, $links, $eligible);
                $best = reset($candidates);
                if ($best && key($candidates) !== $peer && $best['hops'] + 1 < self::MAX_HOPS && $best['time'] + 1 < self::HORIZON) {
                    $entries[$call] = [$best['hops'] + 1, $best['time'] + 1, strlen($best['options']) <= 168 ? $best['options'] : ''];
                }
            }
            // Withdraw any route previously announced to this peer before sending improvements.
            $withdrawals = array_diff_key($previous, $entries);
            $pending = [];
            foreach ($withdrawals as $call => $_) {
                $pending[$call] = [self::MAX_HOPS, self::HORIZON, ''];
            }
            foreach ($entries as $call => $entry) {
                if (($previous[$call]['entry'] ?? null) !== $entry || ($previous[$call]['at'] ?? 0) + 300 <= $now) {
                    $pending[$call] = $entry;
                }
            }
            $packet = "\xFF";
            $sent_entries = [];
            foreach ($pending as $call => [$hops, $time, $options]) {
                $record = cm_fido_ax25_encode_address($call, false) . pack('Cn', $hops, $time) . $options . "\0";
                if (strlen($packet . $record) > 180) {
                    break;
                }
                $packet .= $record;
                $sent_entries[$call] = [$hops, $time, $options];
            }
            if ($sent_entries && $links->sendTransitNetrom($peer, $packet, $send, $this->log)) {
                foreach ($sent_entries as $call => $entry) {
                    if (isset($withdrawals[$call])) {
                        unset($previous[$call]);
                    } else {
                        $previous[$call] = ['entry' => $entry, 'at' => $now];
                    }
                }
                $this->advertised[$peer] = $previous;
            }
        }
    }
}
