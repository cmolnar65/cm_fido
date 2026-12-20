<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Modulo-8 connected-mode data and timers for one KISS circuit. */
final class CM_FIDO_AX25_KISS_Window
{
    private int $sendSequence = 0;
    private int $receiveSequence = 0;
    private int $ackSequence = 0;
    private array $pending = [];
    private array $queued = [];
    private array $resend = [];
    private ?float $ackAt = null;
    private ?float $retryAt = null;
    private int $retries = 0;
    private bool $remoteBusy = false;
    private bool $rejectSent = false;
    private bool $finalPending = false;
    private bool $hadInformation = false;
    private int $receiveResponse = 0x01;

    private int $window;
    private int $paclen;
    private float $t1;
    private float $t2;
    private int $retryLimit;

    public function __construct(int $window, int $paclen, float $t1, float $t2, int $retryLimit)
    {
        $this->window = $window;
        $this->paclen = $paclen;
        $this->t1 = $t1;
        $this->t2 = $t2;
        $this->retryLimit = $retryLimit;
    }

    public function queue(string $bytes): bool
    {
        $chunks = str_split($bytes, $this->paclen);
        if (count($chunks) + count($this->queued) > 64) {
            return false;
        }
        foreach ($chunks as $chunk) {
            $this->queued[] = "\xF0" . $chunk;
        }
        return true;
    }

    public function ready(): bool
    {
        return count($this->queued) < 48;
    }

    public function drained(): bool
    {
        return $this->queued === [] && $this->pending === [];
    }

    public function hadInformation(): bool
    {
        return $this->hadInformation;
    }

    public function pending(): int
    {
        return count($this->pending);
    }

    public function queued(): int
    {
        return count($this->queued);
    }

    public function receive(string $frame, float $now, callable $deliver): bool
    {
        $control = ord($frame[14]);
        $information = ($control & 1) === 0;
        $function = $control & 0x0F;
        if (!$information && !in_array($function, [0x01, 0x05, 0x09, 0x0D], true)) {
            return true;
        }
        if ($information && strlen($frame) < 16) {
            return true;
        }
        $poll = ($control & 0x10) !== 0 && (ord($frame[6]) & 0x80) !== 0 && (ord($frame[13]) & 0x80) === 0;
        $nr = ($control >> 5) & 7;
        $advance = ($nr - $this->ackSequence + 8) & 7;
        if ($advance > count($this->pending)) {
            return false;
        }
        if ($advance > 0) {
            for ($i = 0; $i < $advance; $i++) {
                unset($this->pending[$this->ackSequence], $this->resend[$this->ackSequence]);
                $this->ackSequence = ($this->ackSequence + 1) & 7;
            }
            $this->retries = 0;
            $this->retryAt = $this->pending === [] ? null : $now + $this->t1;
        }

        if ($information) {
            $ns = ($control >> 1) & 7;
            if ($ns === $this->receiveSequence) {
                $this->hadInformation = true;
                $this->receiveSequence = ($this->receiveSequence + 1) & 7;
                $this->rejectSent = false;
                $this->receiveResponse = 0x01;
                $this->ackAt ??= $now + $this->t2;
                if (ord($frame[15]) === 0xF0) {
                    $deliver(substr($frame, 16));
                }
            } elseif (!$this->rejectSent && $ns !== (($this->receiveSequence + 7) & 7)) {
                $this->receiveResponse = 0x09;
                $this->rejectSent = true;
                $this->ackAt = $now;
            } elseif (!$this->rejectSent) {
                $this->receiveResponse = 0x01;
                $this->ackAt = $now;
            }
        } else {
            $wasBusy = $this->remoteBusy;
            $this->remoteBusy = $function === 0x05;
            if ($this->remoteBusy && $this->retryAt === null) {
                $this->retryAt = $now + $this->t1;
            } elseif (!$this->remoteBusy && ($function === 0x09 || $wasBusy)) {
                $this->resend = array_fill_keys(array_keys($this->pending), true);
                // Back off from duplicate REJs until the first requested retransmission can be queued.
                if ($this->resend !== [] && $this->retryAt === null) {
                    $this->retryAt = $now + $this->t1;
                }
            } elseif (!$this->remoteBusy && $function === 0x0D && isset($this->pending[$nr])) {
                $this->resend[$nr] = true;
            }
        }
        if ($poll) {
            $this->finalPending = true;
            $this->ackAt = $now;
        }
        return true;
    }

    public function tick(float $now, callable $send): bool
    {
        if ($this->ackAt !== null && $now >= $this->ackAt) {
            $control = ($this->receiveSequence << 5) | $this->receiveResponse | ($this->finalPending ? 0x10 : 0);
            if ($send($control, '', false)) {
                $this->ackAt = null;
                $this->finalPending = false;
            }
        }
        if ($this->retryAt !== null && $now >= $this->retryAt) {
            if ($this->remoteBusy && ($this->queued !== [] || $this->pending !== [])) {
                if ($this->retries >= $this->retryLimit) {
                    return false;
                }
                if ($send(($this->receiveSequence << 5) | 0x11, '', true)) {
                    $this->retries++;
                    $this->retryAt = $now + $this->t1;
                    if (!$this->rejectSent && !$this->finalPending) {
                        $this->ackAt = null;
                    }
                }
            } elseif ($this->pending !== [] && $this->resend === []) {
                if ($this->retries >= $this->retryLimit) {
                    return false;
                }
                $this->resend = array_fill_keys(array_keys($this->pending), true);
            } elseif ($this->pending === [] && !$this->remoteBusy) {
                $this->retryAt = null;
                $this->retries = 0;
            }
        }
        if ($this->remoteBusy) {
            return true;
        }

        foreach (array_keys($this->resend) as $sequence) {
            if ($this->retries >= $this->retryLimit) {
                return false;
            }
            $last = count($this->resend) === 1;
            if (!$this->sendInformation($sequence, $this->pending[$sequence], $last, $send)) {
                return true;
            }
            unset($this->resend[$sequence]);
            if ($last) {
                $this->retries++;
                $this->retryAt = $now + $this->t1;
            }
        }
        while ($this->queued !== [] && count($this->pending) < $this->window) {
            $sequence = $this->sendSequence;
            $payload = $this->queued[0];
            if (!$this->sendInformation($sequence, $payload, false, $send)) {
                break;
            }
            array_shift($this->queued);
            $this->pending[$sequence] = $payload;
            $this->sendSequence = ($sequence + 1) & 7;
            $this->retryAt ??= $now + $this->t1;
        }
        return true;
    }

    private function sendInformation(int $sequence, string $payload, bool $poll, callable $send): bool
    {
        $control = ($this->receiveSequence << 5) | ($sequence << 1) | ($poll ? 0x10 : 0);
        if (!$send($control, $payload, true)) {
            return false;
        }
        $this->hadInformation = true;
        if (!$this->rejectSent && !$this->finalPending) {
            $this->ackAt = null;
        }
        return true;
    }
}
