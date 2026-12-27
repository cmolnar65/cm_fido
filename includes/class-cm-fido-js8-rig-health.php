<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Read-only JS8Modem diagnostics. Never use a cached sample for TX or hold release. */
final class CM_FIDO_JS8_Rig_Health
{
    private const STATES = ['disabled','connecting','connected','offline','retry_wait',
        'prolonged_outage','release_pending','stopped'];
    private const COUNTERS = ['connection_attempts','successful_connections','consecutive_failures',
        'cleanup_errors','transient_reads'];
    private const TIMES = ['last_attempt_age_ms','connection_age_ms','last_successful_poll_age_ms',
        'next_retry_ms','last_error_age_ms','last_error_duration_ms'];

    /** Only known operations are safe to copy into snapshots and radio replies. */
    private const ERRORS = ['open','open rig','read rig','read frequency','read mode','read PTT',
        'set frequency','set mode','set PTT','close','PTT remains on','Invalid rig frequency',
        'rig_init failed','get PTT cache timeout','disable PTT cache','restore PTT cache',
        'Rig command queue overflow','Audio capture lost while keyed','spawn rig helper',
        'rig socketpair','Rig helper send failed','Rig helper disconnected or packet oversized'];

    public static function sample(array $data, int $at, string $mode): array
    {
        $state = $data['connection_state'] ?? null;
        if (!in_array($state, self::STATES, true)) return [];
        $result = ['connection_state'=>$state, 'sampled_at'=>$at, 'mode'=>$mode];
        foreach (['online','ptt_confirmed','release_pending'] as $key) {
            if (!is_bool($data[$key] ?? null)) return [];
            $result[$key] = $data[$key];
        }
        foreach (self::COUNTERS as $key) {
            if (!is_int($data[$key] ?? null) || $data[$key] < 0) return [];
            $result[$key] = $data[$key];
        }
        foreach (self::TIMES as $key) {
            $value = $data[$key] ?? null;
            if ($value !== null && (!is_int($value) || $value < 0 || $value > 100000000000000)) return [];
            $result[$key] = $value;
        }
        $error = $data['last_error'] ?? null;
        $result['last_error'] = $error === null ? null : (in_array($error, self::ERRORS, true) ? $error : 'other');
        $result['last_error_code'] = is_int($data['last_error_code'] ?? null) ? $data['last_error_code'] : null;
        $result['release_pending'] = $result['release_pending'] || $state === 'release_pending';
        $result['ptt_confirmed'] = $mode === 'hamlib' && $result['online'] && $state === 'connected'
            && !$result['release_pending'] && $result['ptt_confirmed'] && is_bool($data['ptt'] ?? null);
        $result['ptt'] = $result['ptt_confirmed'] ? $data['ptt'] : null;
        return $result;
    }

    public static function fromPort(array $live, int $now): string
    {
        if (($live['connection_state'] ?? '') !== 'connected') return 'No current modem connection, PTT unknown';
        if (($live['rig_health_supported'] ?? false) === true) {
            return self::describe(is_array($live['rig_health'] ?? null) ? $live['rig_health'] : [], $now);
        }
        $label = isset($live['rig_health_supported']) ? 'RIG.GET_HEALTH not advertised' : 'Rig health unavailable';
        $time = $live['rig_time'] ?? 0;
        $fresh = is_int($time) && $time <= $now && $time >= $now - 45;
        return $label . ' | ' . ($fresh && is_string($live['rig_status'] ?? null) && $live['rig_status'] !== ''
            ? $live['rig_status'] : 'PTT unknown');
    }

    /** Recompute ages at display time, including time spent in the worker snapshot. */
    public static function describe(array $sample, int $now): string
    {
        $at = $sample['sampled_at'] ?? null;
        $mode = $sample['mode'] ?? null;
        $h = is_int($at) && is_string($mode) ? self::sample($sample, $at, $mode) : [];
        if (!$h) return 'Rig health unavailable, PTT unknown';
        $age = $now - $at;
        $warning = $h['release_pending'] ? 'WARNING: PTT release unconfirmed. Check radio. ' : '';
        if ($age < 0 || $age > 30) return $warning . 'Rig health stale, PTT unknown';
        $elapsed = $age * 1000;
        $seconds = static fn(?int $ms): string => $ms === null ? '?' : intdiv($ms + $elapsed, 1000) . 's';
        $poll = $h['last_successful_poll_age_ms'];
        $stale = $h['online'] && ($poll === null || $poll + $elapsed > 75000);
        $ptt = $stale ? null : $h['ptt'];
        $parts = [
            $warning . ($mode === 'vox' ? 'External VOX, CAT unavailable' : 'Rig ' . str_replace('_', ' ', $h['connection_state'])),
            'PTT ' . match ($ptt) { true=>'on', false=>'off', default=>'unknown' },
            'sample ' . $age . 's ago',
            ($stale ? 'STALE ' : '') . 'last poll ' . $seconds($poll),
        ];
        if ($h['next_retry_ms'] !== null) {
            $remaining = $h['next_retry_ms'] - $elapsed;
            $parts[] = $remaining > 0 ? 'retry in ' . (int) ceil($remaining / 1000) . 's' : 'retry due';
        }
        $parts[] = 'connections ' . $h['successful_connections'] . '/' . $h['connection_attempts'];
        if ($h['connection_age_ms'] !== null) $parts[] = 'connected for ' . $seconds($h['connection_age_ms']);
        if ($h['last_attempt_age_ms'] !== null) $parts[] = 'last attempt ' . $seconds($h['last_attempt_age_ms']) . ' ago';
        $parts[] = 'failure streak ' . $h['consecutive_failures'];
        $parts[] = 'cleanup errors ' . $h['cleanup_errors'];
        $parts[] = 'transient reads ' . $h['transient_reads'];
        if ($h['last_error'] !== null) {
            $parts[] = 'last error ' . $h['last_error'] . ' (code ' . ($h['last_error_code'] ?? '?')
                . ', ' . ($h['last_error_duration_ms'] ?? '?') . 'ms, ' . $seconds($h['last_error_age_ms']) . ' ago)';
        }
        return implode(', ', $parts);
    }
}
