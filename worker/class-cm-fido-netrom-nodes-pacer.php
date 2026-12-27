<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Pace whole per-neighbour NODES snapshots under one Port 1 send budget. */
final class CM_FIDO_NETROM_Nodes_Pacer
{
    private const SEND_GAP = 10.0;
    private const RETRY_GAP = 60.0;
    private const REFRESH_INTERVAL = 900.0;

    private array $peers = [];
    private float $nextSend = 0.0;

    /** Coalesce refresh requests while a peer finishes its current snapshot. */
    public function request(float $due): void
    {
        foreach ($this->peers as &$state) {
            $state['due'] = min($state['due'], $due);
        }
        unset($state);
    }

    /** Earliest opportunity for a new broadcast or its next fragment, before peer rotation. */
    public function nextEligible(string $peer): ?float
    {
        $state = $this->peers[$peer] ?? null;
        if ($state === null) {
            return null;
        }
        return max($this->nextSend, $state['retry'], $state['payloads'] === [] ? $state['due'] : 0.0);
    }

    public function tick(float $now, array $eligible, callable $payloads, callable $send): void
    {
        $this->peers = array_intersect_key($this->peers, $eligible);
        foreach ($eligible as $peer => $_) {
            $this->peers[$peer] ??= ['due' => $now + 1.0, 'retry' => 0.0, 'payloads' => [], 'index' => 0];
        }
        if ($now < $this->nextSend) {
            return;
        }

        foreach ($this->peers as $peer => $state) {
            if ($now < $state['retry']) {
                continue;
            }
            if ($state['payloads'] === [] || ($state['index'] === 0 && $now >= $state['due'])) {
                if ($now < $state['due']) {
                    continue;
                }
                $state['payloads'] = $payloads((string) $peer);
                $state['index'] = 0;
                $state['due'] = INF;
                if ($state['payloads'] === []) {
                    $state['due'] = $now + self::REFRESH_INTERVAL;
                    $this->peers[$peer] = $state;
                    continue;
                }
            }

            $index = $state['index'];
            $count = count($state['payloads']);
            $sent = $send([
                'peer' => (string) $peer,
                'payload' => $state['payloads'][$index],
                'fragment' => $index + 1,
                'fragments' => $count,
            ]);
            $this->nextSend = $now + self::SEND_GAP;
            if ($sent) {
                $state['retry'] = 0.0;
                if (++$state['index'] === $count) {
                    $state['payloads'] = [];
                    $state['due'] = min($state['due'], $now + self::REFRESH_INTERVAL);
                }
            } else {
                $state['retry'] = $now + self::RETRY_GAP;
            }

            // Rotate even a failed peer so a healthy neighbour gets the next opportunity.
            unset($this->peers[$peer]);
            $this->peers[$peer] = $state;
            return;
        }
    }
}
