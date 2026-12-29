<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

require_once __DIR__ . '/class-cm-fido-fbb-event.php';
require_once __DIR__ . '/class-cm-fido-ax25-fbb-receiver.php';
require_once __DIR__ . '/class-cm-fido-fbb-child-frame-handler.php';
require_once __DIR__ . '/class-cm-fido-fbb-retire-receiver.php';

/** Blocking database and pipe waits belong only in the per-peer process. */
final class CM_FIDO_FBB_Live_Child
{
    private CM_FIDO_FBB_IPC_Codec $codec;
    private array $actions = [];
    private int $bytes = 0;
    private int $sequence = 0;
    private array $claims = [];

    public function __construct(private string $peer, private string $session)
    {
        $this->codec = new CM_FIDO_FBB_IPC_Codec($peer, $session);
    }

    private function read(): ?array
    {
        while (($message = $this->codec->next()) === null) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use the supervised receiver descriptor for bounded frame delivery.
            $data = fread(STDIN, 8192);
            if ($data === false) throw new RuntimeException('FBB read failed.');
            if ($data === '' && feof(STDIN)) {
                $this->codec->finishInput();
                return null;
            }
            $this->codec->append($data);
        }
        return $message;
    }

    private function emit(string $type, string $payload): void
    {
        $wire = $this->codec->encode($type, $payload);
        while ($wire !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the supervised receiver descriptor for bounded frame delivery.
            $n = fwrite(STDOUT, $wire);
            if (!$n) throw new RuntimeException('FBB write failed.');
            $wire = substr($wire, $n);
        }
        if (!fflush(STDOUT)) throw new RuntimeException('FBB flush failed.');
    }

    private function confirm(string $type, string $payload): void
    {
        $reply = $this->read();
        if (($reply['type'] ?? '') !== $type || $reply['payload'] !== $payload
            || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($this->peer)) {
            throw new RuntimeException('FBB confirmation unavailable.');
        }
    }

    private function queue(string $type, string $payload): bool
    {
        $this->bytes += strlen($payload);
        if ($payload === '' || $this->bytes > 65536 || count($this->actions) >= 256) {
            throw new RuntimeException('FBB output limit.');
        }
        $this->actions[] = [$type, $payload];
        return true;
    }

    public function run(string $local, string $spool, string $role): void
    {
        if (!in_array($role, ['direct','reverse','mailbox','pickup'], true)) {
            throw new InvalidArgumentException('Invalid FBB receiver role.');
        }
        $peer = $this->peer;
        $log = function (array $event): void {
            $name = $event['event'] ?? '';
            if (is_string($name) && preg_match('/\A[a-z0-9_]{1,80}\z/D', $name)) {
                $this->emit('receiver_log', CM_FIDO_FBB_Event::encode($event));
            }
        };
        $receiver = new CM_FIDO_AX25_FBB_Receiver($local, $spool,
            fn(string $call, string $bytes): bool => $this->queue('send_application', $bytes),
            $log, '', $role === 'pickup' ? fn(): bool => $this->queue('pickup', 'request') : null,
            true, $this->session, false, true);

        // Fail the abandoned receive before opening a fresh exchange with the peer.
        try {
            $failed = CM_FIDO_FBB_Retire_Receiver::failAbandonedReceive($peer, $spool);
            if ($failed !== null) {
                $log(['event'=>'packet_fbb_abandoned_receive_failed']);
                foreach ($failed['released_bids'] as $bid) $log(['event'=>'packet_fbb_receive_retry_allowed', 'bid'=>$bid]);
                foreach ($failed['stored_bids'] as $bid) $log(['event'=>'packet_fbb_receive_storage_recovered', 'bid'=>$bid]);
                if ($failed['discard_frames']) {
                    $this->emit('discard_failed_frames', json_encode($failed['discard_frames'], JSON_THROW_ON_ERROR));
                }
            }
            CM_FIDO_FBB_Recovery_DB::requireCleanStart($peer);
        } catch (Throwable $error) {
            $log(['event'=>'packet_fbb_reconciliation_required']);
            throw $error;
        }
        $receiver->onLinkConnected($peer);
        if ($role !== 'direct') $receiver->beginFbbConversation($peer, $role !== 'reverse');
        if ($role === 'reverse') {
            if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB owner lost.');
            $this->emit('receiver_ready', 'reverse');
        }

        $id = '';
        $handler = new CM_FIDO_FBB_Child_Frame_Handler($peer, $this->session,
            function ($call, $bytes, $frame, $mode) use ($receiver, &$id): array {
                $id = $frame;
                $this->claims[$id] = true;
                return $receiver->handleInformation($call, $bytes, $frame, $mode);
            });
        while (($message = $this->read()) !== null) {
            if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB owner lost.');
            $handler->handle(['event'=>'message', 'peer'=>$peer, 'session'=>$this->session] + $message);
            // Never expose a parser action before its checkpoint commits. Only
            // a matching parent receipt proves local queue acceptance.
            foreach ($this->actions as [$type, $payload]) {
                ++$this->sequence;
                if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)
                    || !CM_FIDO_FBB_Recovery_DB::beginIntent($peer, $this->session, $this->sequence, array_keys($this->claims))) {
                    $log(['event'=>'packet_fbb_send_blocked_by_recovery']);
                    throw new RuntimeException('FBB intent unavailable.');
                }
                $this->emit($type, $payload);
                $this->confirm('accepted', $id);
                if (!CM_FIDO_FBB_Recovery_DB::finishIntent($peer, $this->session, $this->sequence, true)) {
                    throw new RuntimeException('FBB send outcome uncertain.');
                }
                if ($type === 'send_application' && str_starts_with($payload, 'FS ')) {
                    $log(['event'=>'packet_fbb_proposal_reply_queued']);
                }
            }
            $this->actions = [];
            $this->bytes = 0;
            while (($reply = $handler->nextReply()) !== null) {
                if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB owner lost.');
                foreach (json_decode($reply['payload'], true) as $safe) {
                    if (!$receiver->prepareCleanup($safe, $spool)) throw new RuntimeException('Cannot certify durable frame.');
                }
                $this->emit('frame_durable', $reply['payload']);
                foreach (json_decode($reply['payload'], true) as $safe) {
                    $this->confirm('cleaned', $safe);
                    if (!$receiver->completeFrameClaim($safe)) throw new RuntimeException('FBB claim completion failed.');
                    unset($this->claims[$safe]);
                }
                $handler->replyQueued();
            }
            $state = $receiver->conversationComplete($peer) ? 'complete' : ($receiver->hasActiveConversation($peer) ? 'active' : 'idle');
            $this->emit('frame_done', $id . ':' . $state);
        }
    }
}
