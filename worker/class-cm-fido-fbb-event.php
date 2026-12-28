<?php
declare(strict_types=1);

/** Bounded IPC metadata only. The parent supplies peer, role and transport. */
final class CM_FIDO_FBB_Event
{
    /** Persist protocol facts only. Never retain banner text, payloads or connect commands. */
    public static function observe(array &$history, array $event, bool $persistent, int $now): bool
    {
        $name = $event['event'];
        if (!$persistent) unset($history['recycles']);
        if ($persistent && $name === 'packet_fbb_idle_link_closed_for_poll') {
            $recent = array_values(array_filter($history['recycles'] ?? [], static fn($at)=>$at > $now-3600));
            $recent[] = $now;
            $history['recycles'] = array_slice($recent,-3);
            if (count($recent)>=3 && $now-($history['warned_at'] ?? 0)>=3600) {
                $history['warned_at'] = $now;
                return true;
            }
        }
        if (in_array($name,['packet_fbb_outbound_mailbox_ready','packet_fbb_outbound_session_failed'],true)
            && preg_match('/-([a-z0-9]+)\$?$/iD', (string)($event['remote_sid'] ?? ''),$match)) {
            $flags = strtoupper($match[1]);
            $mode = str_contains($flags,'B12') ? 'B1 + B2' : (str_contains($flags,'B2') ? 'B2'
                : (str_contains($flags,'B1') ? 'B1' : 'Normal'));
            $history['capability'] = ['at'=>$now,'advertised'=>$mode,
                'selected'=>match ($event['proposal_format'] ?? '') { 'FA'=>'B1','FC'=>'B2',default=>'—' }];
        }
        $phase = (string)($event['phase'] ?? '');
        $stage = match ($name) {
            'packet_fbb_outbound_connect_rejected'=>'connection',
            'packet_fbb_outbound_session_failed'=>match ($phase) {
                'connecting'=>'connection',
                'waiting_prompt','waiting_idmsg','script_prompt','script_delay'=>'negotiation',
                default=>'transfer',
            },
            'packet_fbb_child_failed','packet_fbb_message_store_failed','packet_fbb_outbound_encode_failed',
            'packet_fbb_checkpoint_persist_failed','packet_fbb_response_queued_failed'=>'transfer',
            'axip_outbound_review_required'=>'recovery',
            default=>null,
        };
        if ($stage !== null) {
            $reason = $event['diagnostic'] ?? $event['sid_reason'] ?? $event['reason'] ?? $name;
            $history['failures'][] = ['at'=>$now,'stage'=>$stage,
                'phase'=>preg_match('/^[a-z_]{1,40}$/D',$phase) ? $phase : '',
                'reason'=>$name !== 'packet_fbb_outbound_encode_failed' && preg_match('/^[a-z0-9_]{1,64}$/D',$reason) ? $reason : $name];
            $history['failures'] = array_slice($history['failures'],-12);
        }
        return false;
    }

    public static function metadata(array $event): array
    {
        $safe = [];
        foreach (['bid'=>40, 'area'=>64, 'message_type'=>2] as $field=>$limit) {
            $value = $event[$field] ?? null;
            if (is_string($value) && strlen($value) <= $limit && preg_match('/^[!-~]+$/D', $value)) {
                $safe[$field] = $value;
            }
        }
        if (is_int($event['message_number'] ?? null) && $event['message_number'] > 0) {
            $safe['message_number'] = $event['message_number'];
        }
        return $safe;
    }

    public static function encode(array $event): string
    {
        $meta = self::metadata($event);
        return $meta ? json_encode(['event'=>$event['event']] + $meta, JSON_THROW_ON_ERROR) : $event['event'];
    }

    public static function receiverFailure(string $event): ?string
    {
        return match ($event) {
            'packet_fbb_reconciliation_required' => 'reconciliation_required',
            'packet_fbb_send_blocked_by_recovery' => 'send_blocked_by_recovery',
            default => null,
        };
    }

    public static function decode(string $payload): array
    {
        if (strlen($payload) > 512) throw new RuntimeException('Receiver event too long.');
        $event = str_starts_with($payload, '{') ? json_decode($payload, true, 3, JSON_THROW_ON_ERROR) : ['event'=>$payload];
        if (!is_string($event['event'] ?? null) || !preg_match('/^packet_[a-z0-9_]{1,73}$/D', $event['event'])) {
            throw new RuntimeException('Invalid receiver event.');
        }
        return ['event'=>$event['event']] + self::metadata($event);
    }
}
