<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

/** Schedule expensive initial message searches without sharing DB connections.
 * The reader can requeue eligible interrupted attempts before selection. The sender
 * reserves the selected row and the parent owns link writes.
 */
final class CM_FIDO_AXIP_Selection
{
    private array $waiting = [];
    private array $running = [];
    private array $ready = [];
    private int $errors = 0;

    public function __construct(private string $root, private string $server, private ?Closure $log = null) {}

    public static function key(string $partner, string $peer, array $routes): string
    {
        return hash('sha256', json_encode([$partner,$peer,$routes], JSON_THROW_ON_ERROR));
    }

    /** False means pending or unavailable, null means a verified empty search. */
    public function select(string $partner, string $peer, array $routes): object|false|null
    {
        $key = self::key($partner,$peer,$routes);
        if (isset($this->ready[$key])) {
            $result = $this->ready[$key];
            unset($this->ready[$key]);
            if ($result['expires'] > hrtime(true) / 1e9) return $result['row'];
        }
        if (!isset($this->running[$key]) && count($this->waiting) < 256) {
            $this->waiting[$key] = [$partner,$peer];
        }
        return false;
    }

    public function tick(float $now): void
    {
        foreach ($this->ready as $key => $item) if ($item['expires'] <= $now) unset($this->ready[$key]);
        foreach ($this->running as $key => $reader) {
            $result = $reader->tick($now);
            if ($result === null) continue;
            unset($this->running[$key]);
            if (($result['key'] ?? '') !== $key || !array_key_exists('row',$result)) {
                ++$this->errors;
                continue;
            }
            if ($this->log !== null && is_array($result['events'] ?? null)) {
                foreach (array_slice($result['events'], 0, 33) as $event) {
                    if (is_array($event) && in_array($event['event'] ?? null, ['packet_fbb_outbound_retry_released',
                        'packet_fbb_outbound_receipt_recovered','packet_fbb_outbound_retry_unavailable'], true)) {
                        ($this->log)($event);
                    }
                }
            }
            $row = null;
            if ($result['row'] !== null) {
                if (!is_array($result['row']) || empty($result['row']['id'])) { ++$this->errors; continue; }
                $row = (object) $result['row'];
                foreach (['raw_message','raw_headers','subject'] as $field) {
                    if (!isset($row->$field)) continue;
                    if (!is_string($row->$field) || ($row->$field = base64_decode($row->$field,true)) === false) {
                        ++$this->errors;
                        continue 2;
                    }
                }
            }
            $this->ready[$key] = ['row'=>$row,'expires'=>$now+7];
        }
        while ($this->waiting && count($this->running) < 4 && count($this->ready) < 16) {
            $key = array_key_first($this->waiting);
            [$partner,$peer] = $this->waiting[$key];
            unset($this->waiting[$key]);
            $this->running[$key] = new CM_FIDO_AXIP_Refresh([PHP_BINARY, __DIR__ . '/cm-fido-axip-refresh.php',
                $this->root,$this->server,'select',$partner,$peer,$key], true);
        }
    }

    public function errors(): int { return $this->errors; }

    public function close(): void
    {
        foreach ($this->running as $reader) $reader->close();
        $this->running = $this->waiting = $this->ready = [];
    }
}
