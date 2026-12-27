<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Bounded, read-only station overview. Unknown samples never count as healthy. */
final class CM_FIDO_Station_Health
{
    public static function assess(?array $services, array $ports, array $live, array $forwarding, array $queues, int $now): array
    {
        $items = [];
        if ($services === null || $services === []) {
            $items[] = ['Workers', 'unknown', 'Local service status unavailable', 'worker-status'];
        } else {
            $failed = [];
            $inactive = [];
            foreach ($services as $name => $state) {
                if (str_contains((string)$name, 'worker-update') || str_contains((string)$name, 'worker-manual')) continue;
                if (($state[0] ?? '') === 'failed' || ($state[1] ?? '') === 'failed') $failed[] = $name;
                elseif (($state[0] ?? '') !== 'active') $inactive[] = $name;
            }
            $items[] = ['Workers', $failed ? 'degraded' : ($inactive ? 'unknown' : 'ok'),
                $failed ? count($failed).' failed service(s)' : ($inactive ? count($inactive).' inactive service(s); inspect unit type' : count($services).' service(s) reported'), 'worker-status'];
        }
        $unavailable = 0;
        $enabled = 0;
        foreach ($ports as $port) {
            if (!is_array($port) || empty($port['enabled'])) continue;
            ++$enabled;
            $sample = CM_FIDO_KISS_Port_Status::current($port, $live);
            if ($sample === [] || !in_array($sample['connection_state'] ?? '', ['connected', 'waiting', 'resolving', 'connecting'], true)) ++$unavailable;
        }
        $items[] = ['Radio and modems', $unavailable ? 'degraded' : ($enabled ? 'ok' : 'unknown'),
            $unavailable ? "$unavailable of $enabled enabled port(s) unavailable" : ($enabled ? "$enabled enabled port(s) reporting" : 'No enabled radio ports'), 'ports'];
        $age = $now - (int)($forwarding['published_at'] ?? 0);
        $items[] = ['AX/IP transport', $age >= 0 && $age <= 45 ? 'ok' : 'unknown',
            $age >= 0 && $age <= 45 ? 'Recent worker snapshot' : 'No recent worker snapshot', 'fbb-recovery'];
        $items[] = ['Delivery queues', !empty($queues['failed']) ? 'degraded' : (!empty($queues['unknown']) ? 'unknown' : 'ok'),
            (int)($queues['pending'] ?? 0).' pending; '.(int)($queues['failed'] ?? 0).' failed'.(!empty($queues['unknown']) ? '; some counts unavailable' : ''), 'mail'];
        $overall = 'ok';
        foreach ($items as $item) {
            if ($item[1] === 'degraded') { $overall = 'degraded'; break; }
            if ($item[1] === 'unknown') $overall = 'unknown';
        }
        return ['overall'=>$overall, 'items'=>$items];
    }

    public static function queueTotals(): array
    {
        require_once __DIR__.'/class-cm-fido-delivery-overview.php';
        return CM_FIDO_Delivery_Overview::totals(CM_FIDO_Delivery_Overview::snapshot());
    }
}
