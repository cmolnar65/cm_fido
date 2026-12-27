<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Admission control shared by the direct link and NET/ROM forwarding queues.
 * Check complete writes before fragmentation. Leave transport control traffic independent.
 */
final class CM_FIDO_AXIP_Pressure
{
    private WeakMap $mailboxes;
    private array $paused = [];
    private int $perPeer;
    private int $total;
    private int $low;
    private int $refused = 0;

    public function __construct(private Closure $direct, private Closure $netrom)
    {
        $this->mailboxes = new WeakMap();
        $this->perPeer = max(4096,min(16777216,(int)(getenv('CM_FIDO_AXIP_PEER_BYTES') ?: 2097152)));
        $this->total = max($this->perPeer,min(67108864,(int)(getenv('CM_FIDO_AXIP_TOTAL_BYTES') ?: 16777216)));
        $this->low = max(10,min(95,(int)(getenv('CM_FIDO_AXIP_LOW_PERCENT') ?: 60)));
    }

    public function watch(CM_FIDO_AXIP_Inbound_FBB $mailbox): void
    {
        $this->mailboxes[$mailbox] = $mailbox->peer;
    }

    public function admit(string $peer, int $size): bool
    {
        $direct = ($this->direct)();
        $netrom = ($this->netrom)();
        $local = ($direct[$peer] ?? 0) + ($netrom[$peer] ?? 0);
        $used = array_sum($direct) + array_sum($netrom);
        foreach ($this->mailboxes as $mailbox=>$call) {
            $used += strlen($mailbox->output);
            if ($call === $peer) $local += strlen($mailbox->output);
        }
        if ($local * 100 <= $this->perPeer * $this->low) unset($this->paused[$peer]);
        if ($used * 100 <= $this->total * $this->low) unset($this->paused['*']);
        if ($size <= $this->perPeer && $size + $local > $this->perPeer) $this->paused[$peer] = true;
        elseif ($size <= $this->perPeer && $size + $used > $this->total) $this->paused['*'] = true;
        if ($size > $this->perPeer || isset($this->paused[$peer]) || isset($this->paused['*'])) {
            ++$this->refused;
            return false;
        }
        return true;
    }

    public function refused(): int { return $this->refused; }
}
