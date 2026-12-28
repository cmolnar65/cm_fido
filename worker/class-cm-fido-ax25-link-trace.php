<?php
declare(strict_types=1);

/** Interpret modulo-8 link evidence from a bounded monitor snapshot. */
final class CM_FIDO_AX25_Link_Trace
{
    private array $outstanding = [[], []];
    private string $phase = '';

    public function __construct(public string $peer, private array $localCalls, public bool $payload) {}

    public function reset(): void
    {
        $this->outstanding = [[], []];
        $this->phase = '';
    }

    public function line(array $event, int $port, bool $showPayload): ?string
    {
        $from = (string) ($event['from'] ?? '');
        $to = (string) ($event['to'] ?? '');
        if (!isset($event['control']) || !empty($event['ui'])
            || !(($from === $this->peer && in_array($to, $this->localCalls, true))
                || ($to === $this->peer && in_array($from, $this->localCalls, true)))) {
            return null;
        }
        $control = (int) $event['control'];
        $direction = (int) ($to === $this->peer);
        $kind = $control & 0xEF;
        if (($control & 3) !== 3) {
            $nr = $control >> 5;
            $seen = &$this->outstanding[1 - $direction];
            if ($seen) {
                $distance = ($nr - $seen[0] + 8) % 8;
                if ($distance <= count($seen)) {
                    $seen = array_slice($seen, $distance);
                }
            }
            unset($seen);
            if (($control & 1) === 0) {
                if ($this->phase === '') {
                    $this->phase = 'connected';
                }
                $ns = ($control >> 1) & 7;
                $retry = in_array($ns, $this->outstanding[$direction], true);
                if (!$retry) {
                    $this->outstanding[$direction][] = $ns;
                }
                $label = sprintf('I N(S)=%d N(R)=%d%s', $ns, $nr, $retry ? ' repeated sequence' : '');
            } else {
                $label = ([0x01 => 'RR', 0x05 => 'RNR busy', 0x09 => 'REJ retry requested', 0x0D => 'SREJ retry requested'][$control & 0x0F] ?? 'S')
                    . ' N(R)=' . $nr;
            }
        } elseif ($kind === 0x2F) {
            $label = 'SABM ' . match ($this->phase) {
                'connected' => 'link reset', 'opening' => 'connection request repeated', default => 'connection request',
            };
            $this->outstanding = [[], []];
            $this->phase = 'opening';
        } elseif ($kind === 0x63) {
            $label = 'UA ' . match ($this->phase) {
                'opening' => 'connected', 'closing' => 'disconnect acknowledged', default => 'response',
            };
            $this->phase = $this->phase === 'opening' ? 'connected' : '';
        } elseif ($kind === 0x43) {
            $label = 'DISC disconnect requested';
            $this->phase = 'closing';
        } elseif ($kind === 0x0F || $kind === 0x87) {
            $label = $kind === 0x0F ? 'DM disconnected' : 'FRMR frame rejected';
            $this->reset();
        } else {
            $label = sprintf('Control %02X', $control);
        }
        $text = sprintf('%s %s %d %s>%s %s len=%d', gmdate('H:i:s', (int) $event['time']), $direction ? 'T' : 'R',
            $port, $from, $to, $label, (int) ($event['length'] ?? 0));
        if ($this->payload && $showPayload && (int) ($event['payload_until'] ?? 0) >= time()
            && is_string($event['payload_hex'] ?? null) && preg_match('/^(?:[0-9a-f]{2}){1,32}$/D', $event['payload_hex'])) {
            $text .= "\nPayload prefix: " . implode(' ', str_split($event['payload_hex'], 2));
        }
        return $text;
    }
}
