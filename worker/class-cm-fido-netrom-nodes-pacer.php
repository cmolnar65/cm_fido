<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Independent AX/IP timers. Only the parent supplies the actual send callback. */
final class CM_FIDO_NETROM_Nodes_Pacer
{
    private const RETRY_GAP = 60.0;
    private const REFRESH_INTERVAL = 900.0;
    private const MAX_PER_SECOND = 8;
    private array $peers = [];
    private array $attempts = [];
    private int $gap;

    public function __construct(int $gap = 5, private int $refreshSeconds = self::REFRESH_INTERVAL)
    {
        $this->gap = $gap >= 1 && $gap <= 60 ? $gap : 5;
    }

    /** Coalesce explicit SENDNODES requests. A poll only needs its own peer. */
    public function request(float $due, ?string $only = null): void
    {
        foreach ($this->peers as $peer => &$state) {
            if ($only !== null) {
                if ((string) $peer !== $only || $state['pollAfter'] > $due) {
                    continue;
                }
                $state['pollAfter'] = $due + 60;
                if ($state['index'] > 0) {
                    continue; // Already sending this neighbour a table.
                }
            }
            $state['due'] = min($state['due'], $due);
        }
    }

    public function nextEligible(string $peer): ?float
    {
        $state = $this->peers[$peer] ?? null;
        if ($state === null) {
            return null;
        }
        $budget = count($this->attempts) >= self::MAX_PER_SECOND ? $this->attempts[0] + 1 : 0.0;
        return max($budget, $state['next'], $state['index'] === 0 ? $state['due'] : 0.0);
    }

    /** Earliest estimated finish, allowing for sustained contention on a large port. */
    public function estimate(string $peer): array
    {
        $state = $this->peers[$peer] ?? null;
        if (!$state || !$state['payloads']) {
            return [];
        }
        $remaining = count($state['payloads']) - $state['index'];
        $interval = max($this->gap, count($this->peers) / self::MAX_PER_SECOND);
        $end = $this->nextEligible($peer) + ($remaining - 1) * $interval;
        return ['eta' => (int) ceil($end), 'duration' => (int) ceil($end - $state['start'])];
    }

    public function tick(float $now, array $eligible, callable $payloads, callable $send, bool $busy = false, int $limit = self::MAX_PER_SECOND): void
    {
        $this->peers = array_intersect_key($this->peers, $eligible);
        foreach ($eligible as $peer => $_) {
            $this->peers[$peer] ??= ['due' => $now + 1, 'next' => 0.0, 'pollAfter' => 0.0,
                'payloads' => [], 'index' => 0, 'start' => 0.0];
        }
        while ($this->attempts && $this->attempts[0] <= $now - 1) {
            array_shift($this->attempts);
        }
        $budget = min($limit,$busy ? 1 : self::MAX_PER_SECOND, self::MAX_PER_SECOND - count($this->attempts));
        if ($budget <= 0) {
            return;
        }
        // Visit each peer at most once. Rotate attempts, including failures, behind waiting peers.
        foreach (array_keys($this->peers) as $peer) {
            if ($now < $this->nextEligible((string) $peer)) {
                continue;
            }
            $state = $this->peers[$peer];
            if ($state['index'] === 0) {
                // No prefix sent yet. A first-fragment retry can take the newest table.
                $state['payloads'] = $payloads((string) $peer);
                if (!$state['payloads']) {
                    $this->peers[$peer]['due'] = $now + $this->refreshSeconds;
                    continue;
                }
                $state['start'] = $now;
                $state['due'] = $now + $this->refreshSeconds;
            }
            $index = $state['index'];
            $count = count($state['payloads']);
            $sent = $send(['peer' => (string) $peer, 'payload' => $state['payloads'][$index],
                'fragment' => $index + 1, 'fragments' => $count]);
            $this->attempts[] = $now;
            $state['next'] = $now + ($sent ? $this->gap : self::RETRY_GAP);
            if ($sent) {
                $state['index']++;
                if ($state['index'] === $count) {
                    $state['payloads'] = [];
                    $state['index'] = 0;
                }
            } elseif ($index === 0) {
                $state['due'] = $state['next'];
            }
            unset($this->peers[$peer]);
            $this->peers[$peer] = $state;
            if (--$budget <= 0) {
                break;
            }
        }
    }
}
