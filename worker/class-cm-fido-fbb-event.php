<?php
declare(strict_types=1);

/** Bounded IPC metadata only. The parent supplies peer, role and transport. */
final class CM_FIDO_FBB_Event
{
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
