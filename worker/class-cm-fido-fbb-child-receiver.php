<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/cm-fido-ax25-fbb-receiver.php';
require_once __DIR__ . '/class-cm-fido-fbb-recovery-db.php';

/** Per-peer parser bridge. AX.25 link and transmit ownership stay in the parent. */
final class CM_FIDO_FBB_Child_Receiver
{
    public const MAX_ACTIONS = 256;
    public const MAX_ACTION_BYTES = 65536;
    private string $peer;
    private string $localCall;
    private string $spool;
    private $log;
    private string $recoverySession;
    private array $actions = [];
    private int $actionBytes = 0;

    public function __construct(string $peer, string $localCall, string $spool, callable $log, string $recoverySession)
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $recoverySession)) {
            throw new InvalidArgumentException('Invalid FBB child receiver identity.');
        }
        $this->peer = $peer;
        $this->localCall = $localCall;
        $this->spool = rtrim($spool, '/');
        $this->log = $log;
        $this->recoverySession = $recoverySession;
    }

    /** Process a frame against the database checkpoint, then checkpoint before acknowledging it. */
    public function receive(string $peer, string $bytes, string $id, ?string $mode): array
    {
        if ($peer !== $this->peer || $this->actions !== []) {
            throw new RuntimeException('FBB receiver is unavailable.');
        }
        if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($this->peer)
            || !CM_FIDO_FBB_Recovery_DB::claim($this->peer, $this->recoverySession, $id, true)) {
            throw new RuntimeException('FBB frame ownership is unavailable.');
        }

        $sessionPath = $this->sessionPath();
        $this->restoreCheckpoint($sessionPath);
        $receiver = new CM_FIDO_AX25_FBB_Receiver($this->localCall, $this->spool,
            function (string $peerCall, string $outgoing): bool {
                if ($peerCall !== $this->peer || $outgoing === '' || strlen($outgoing) > self::MAX_ACTION_BYTES
                    || count($this->actions) >= self::MAX_ACTIONS
                    || $this->actionBytes + strlen($outgoing) > self::MAX_ACTION_BYTES) {
                    throw new RuntimeException('Cannot queue FBB receiver action.');
                }
                $this->actions[] = $outgoing;
                $this->actionBytes += strlen($outgoing);
                return true;
            }, $this->log);

        $safe = $receiver->handleInformation($this->peer, $bytes, $id, $mode);
        if (!is_array($safe)) {
            throw new RuntimeException('Invalid FBB receiver result.');
        }
        $checkpoint = $this->readCheckpoint($sessionPath);
        if ($checkpoint === null) {
            $checkpoint = $this->emptyCheckpoint();
        }
        if (!CM_FIDO_FBB_Recovery_DB::saveCheckpoint($this->peer, $checkpoint, true)) {
            ($this->log)(['event' => 'packet_fbb_checkpoint_persist_failed', 'peer' => $this->peer]);
            return [];
        }
        return $safe;
    }

    private function restoreCheckpoint(string $path): void
    {
        $checkpoint = CM_FIDO_FBB_Recovery_DB::loadCheckpoint($this->peer, true);
        if ($checkpoint === null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Restore or remove the local session checkpoint under peer ownership with atomic replacement and restricted permissions.
            if (is_file($path) && !@unlink($path)) {
                throw new RuntimeException('Cannot reset stale FBB session file.');
            }
            return;
        }
        if (($checkpoint['peer'] ?? null) !== $this->peer) {
            throw new RuntimeException('FBB checkpoint peer mismatch.');
        }
        $json = json_encode($checkpoint, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $directory = dirname($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Restore or remove the local session checkpoint under peer ownership with atomic replacement and restricted permissions.
        if (!is_string($json) || (!is_dir($directory) && !@mkdir($directory, 0750, true))) {
            throw new RuntimeException('Cannot prepare FBB session checkpoint.');
        }
        $temporary = $path . '.tmp.' . getmypid();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore or remove the local session checkpoint under peer ownership with atomic replacement and restricted permissions.
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !@rename($temporary, $path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Restore or remove the local session checkpoint under peer ownership with atomic replacement and restricted permissions.
            @unlink($temporary);
            throw new RuntimeException('Cannot restore FBB session checkpoint.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore or remove the local session checkpoint under peer ownership with atomic replacement and restricted permissions.
        @chmod($path, 0640);
    }

    private function readCheckpoint(string $path): ?array
    {
        $json = @file_get_contents($path);
        if (!is_string($json)) return null;
        $checkpoint = json_decode($json, true);
        if (!is_array($checkpoint) || ($checkpoint['peer'] ?? null) !== $this->peer) {
            throw new RuntimeException('Invalid FBB session checkpoint.');
        }
        return $checkpoint;
    }

    private function emptyCheckpoint(): array
    {
        return [
            'peer' => $this->peer, 'active' => false, 'greeted' => false, 'phase' => 'idle',
            'line_buffer' => '', 'proposals' => [], 'proposal_checksum' => 0, 'accepted_indexes' => [],
            'receive_index' => 0, 'receiving' => false, 'current_message_base64' => '',
            'record_buffer_base64' => '', 'binary_payload_base64' => '', 'binary_checksum' => 0,
            'binary_title' => '', 'binary_header_received' => false, 'current_proposal' => [],
            'remote_capabilities' => [], 'pending_queue_ids' => [], 'updated_at' => gmdate('c'),
        ];
    }

    private function sessionPath(): string
    {
        return $this->spool . '/.fbb-sessions/' . hash('sha256', $this->peer) . '.json';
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
