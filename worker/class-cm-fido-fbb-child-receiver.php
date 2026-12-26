<?php
declare(strict_types=1);

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

require_once __DIR__ . '/cm-fido-ax25-fbb-receiver.php';

/** Per-peer bridge to the existing receiver. This does not own an AX.25 link. */
final class CM_FIDO_FBB_Child_Receiver
{
    public const MAX_ACTIONS = 256;
    public const MAX_ACTION_BYTES = 65536;
    private string $peer;
    private CM_FIDO_AX25_FBB_Receiver $receiver;
    private array $actions = [];
    private int $actionBytes = 0;

    public function __construct(string $peer, string $localCall, string $spool, callable $log, bool $databaseCheckpoint = false, string $recoverySession = '')
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)) {
            throw new InvalidArgumentException('Invalid FBB child receiver peer.');
        }
        $this->peer = $peer;
        $this->receiver = new CM_FIDO_AX25_FBB_Receiver($localCall, $spool,
            function (string $peerCall, string $bytes): bool {
                if ($peerCall !== $this->peer || $bytes === '' || strlen($bytes) > self::MAX_ACTION_BYTES
                    || count($this->actions) >= self::MAX_ACTIONS
                    || $this->actionBytes + strlen($bytes) > self::MAX_ACTION_BYTES) {
                    throw new RuntimeException('Cannot queue FBB receiver action.');
                }
                $this->actions[] = $bytes;
                $this->actionBytes += strlen($bytes);
                return true;
            }, $log, '', null, $databaseCheckpoint, $recoverySession);
    }

    /** Callback for the child frame handler; exclusive ownership is required. */
    public function receive(string $peer, string $bytes, string $id, ?string $mode): array
    {
        if ($peer !== $this->peer || $this->actions !== []) {
            throw new RuntimeException('FBB receiver is unavailable.');
        }
        return $this->receiver->handleInformation($peer, $bytes, $id, $mode);
    }

    public function nextTransmission(): ?string { return $this->actions[0] ?? null; }
    /** Call only when the runtime has accepted this action into its output buffer. */
    public function transmissionQueued(): void
    {
        if ($this->actions === []) throw new LogicException('No FBB receiver action is pending.');
        $bytes = array_shift($this->actions);
        $this->actionBytes -= strlen($bytes);
    }
}
