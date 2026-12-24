<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Bounded, port-local guard. RX fragments are evidence, not authenticated messages. */
final class CM_FIDO_JS8_RX_Protection
{
    private const CALL = '(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}';
    private array $peers = [];
    private bool $enabled = true;
    private int $slots = 6;
    private ?array $outgoing = null;

    public function configure(array $card): void
    {
        $this->enabled = (bool) ($card['js8_rx_protection'] ?? true);
        $this->slots = max(1, min(12, (int) ($card['js8_rx_protection_slots'] ?? 6)));
        if (!$this->enabled) {
            $this->clear();
        }
    }

    public function clear(): void
    {
        $this->peers = [];
        $this->outgoing = null;
    }

    public static function seconds(mixed $speed): int
    {
        // JS8Call commons.h: Normal, Fast, JS8 40, Slow, JS8 60.
        return match ($speed) { 0 => 15, 1 => 10, 2 => 6, 4 => 30, 8 => 4, default => 30 };
    }

    public function prune(int $now): void
    {
        $this->peers = array_filter($this->peers, static fn(array $peer): bool => $peer['until'] > $now);
        if (($this->outgoing['expires'] ?? 0) <= $now) {
            $this->outgoing = null;
        }
    }

    public function status(int $now): string
    {
        $this->prune($now);
        return !$this->enabled ? 'OFF' : ($this->peers === [] ? 'idle (' . $this->slots . ' slots)'
            : implode(', ', array_keys($this->peers)) . ' (' . max(0, max(array_column($this->peers, 'until')) - $now) . 's remaining)');
    }

    public function active(int $now): bool
    {
        $this->prune($now);
        return $this->peers !== [];
    }

    public function replyPeer(int $now): string
    {
        $this->prune($now);
        if (count($this->peers) !== 1) {
            return '';
        }
        $peer = array_key_first($this->peers);
        return $this->peers[$peer]['complete'] && !str_starts_with($peer, '@') ? $peer : '';
    }

    private function protect(string $peer, mixed $speed, int $now, bool $complete, ?array $channel = null): void
    {
        $this->prune($now);
        if (!isset($this->peers[$peer]) && count($this->peers) >= 32) {
            // Fail closed under unusually dense activity; never silently discard a live hold.
            $peer = '@MULTI';
            $complete = false;
        }
        $previous = $this->peers[$peer] ?? [];
        $this->peers[$peer] = ['until' => max($previous['until'] ?? 0, $now + $this->slots * self::seconds($speed)),
            'complete' => $complete, 'channel' => $channel];
    }

    public function outgoing(string $peer, mixed $speed, int $now): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->outgoing = ['peer' => $peer, 'speed' => $speed, 'started' => false, 'expires' => $now + 600];
        $this->protect($peer, $speed, $now, false);
    }

    public function txEvent(string $type, array $params, int $now): void
    {
        $this->prune($now);
        if ($this->outgoing === null || !in_array($type, ['TX.START', 'TX.FRAME', 'TX.END'], true)) {
            return;
        }
        if ($type === 'TX.START') {
            $this->outgoing['started'] = true;
        }
        if (!$this->outgoing['started']) {
            return;
        }
        $this->protect($this->outgoing['peer'], $params['SPEED'] ?? $this->outgoing['speed'], $now, false);
        if ($type === 'TX.END') {
            $this->outgoing = null;
        }
    }

    public function receive(array $message, string $local, int $now): void
    {
        if (!$this->enabled || !preg_match('~\A' . self::CALL . '\z~D', $local)) {
            return;
        }
        $type = $message['type'] ?? '';
        if (!in_array($type, ['RX.ACTIVITY', 'RX.DIRECTED', 'JS8MODEM.COMMAND'], true)) {
            return;
        }
        $this->prune($now);
        $p = is_array($message['params'] ?? null) ? $message['params'] : [];
        $from = is_string($p['FROM'] ?? null) ? strtoupper($p['FROM']) : '';
        $to = is_string($p['TO'] ?? null) ? strtoupper($p['TO']) : '';
        $bits = is_int($p['BITS'] ?? null) ? $p['BITS'] : 0;
        $speed = $p['SPEED'] ?? null;
        $channel = is_int($p['DIAL'] ?? null) && is_int($p['OFFSET'] ?? null) && is_int($speed)
            ? [$p['DIAL'], $p['OFFSET'], $speed] : null;
        $text = is_string($message['value'] ?? null) ? $message['value'] : '';
        // RX.ACTIVITY first frames often have no FROM/TO fields. Require a full
        // leading sender and destination, not a callsign mentioned in the body.
        if ($type === 'RX.ACTIVITY' && ($from === '' || $to === '')
            && preg_match('~\A\s*(' . self::CALL . '): +([A-Z0-9/@]+)(?: +|$)~iD', $text, $m)) {
            $from = strtoupper($m[1]);
            $to = strtoupper($m[2]);
        }
        if ($from !== $local && $to === $local && preg_match('~\A' . self::CALL . '\z~D', $from)) {
            // A burst of replies to our HB must not reserve the channel or
            // replace an existing receive window, even if a reply offers mail.
            $cmd = is_string($p['CMD'] ?? null) ? trim($p['CMD']) : '';
            if (preg_match('/\AHEARTBEAT\s+SNR\z/iD', $cmd)) {
                return;
            }
            // Early activity often carries only "FROM: TO HEARTBEAT SNR ...".
            // Match at the command boundary so ordinary MSG bodies stay protected.
            if ($cmd === '' || strcasecmp($cmd, 'HEARTBEAT') === 0) {
                $header = '~\A\s*(?:' . preg_quote($from, '~') . ':\s*)?(?:' . preg_quote($local, '~')
                    . '\s+)?HEARTBEAT\s+SNR(?:\s|\z)~iD';
                if (preg_match($header, $text) || (is_string($p['TEXT'] ?? null) && preg_match($header, $p['TEXT']))) {
                    return;
                }
            }
            // Complete directed messages and validated decoded commands permit their specific replies.
            $this->protect($from, $speed, $now, in_array($type, ['RX.DIRECTED','JS8MODEM.COMMAND'], true), $channel);
            return;
        }
        if ($type !== 'RX.ACTIVITY' || $channel === null || ($bits & 1) !== 0 || $from !== '' || $to !== '') {
            return;
        }
        $matches = [];
        foreach ($this->peers as $peer => $state) {
            $c = $state['channel'];
            if (!$state['complete'] && $c !== null && $c[0] === $channel[0] && $c[2] === $channel[2]
                && abs($c[1] - $channel[1]) <= 2) {
                $matches[] = $peer;
            }
        }
        if (count($matches) === 1) {
            $this->protect($matches[0], $speed, $now, false, $channel);
        }
    }
}
