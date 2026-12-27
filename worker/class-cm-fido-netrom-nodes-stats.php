<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Worker-lifetime counters. Never retain routing payloads in the status file. */
final class CM_FIDO_NETROM_Nodes_Stats
{
    private const HISTORY_BUDGET = 24;
    private const EMPTY_ROW = [
        'last_sent' => null, 'last_complete' => null, 'sent' => 0, 'total' => 0,
        'destinations' => 0, 'completed' => 0, 'interrupted' => 0, 'failed' => 0,
        'state' => 'waiting',
    ];
    private array $rows = [];
    private array $reported = [];
    private array $routes = [];

    /** Record observations at the existing status cadence, outside the pacer's send decisions. */
    public function history(array $snapshot,array $nodes,int $now): array
    {
        $events=[];
        foreach ($snapshot['peers'] as $peer=>$row) {
            $next=$row['next'] ?? 0;
            $delayed=($next>0 && $next+60<$now) || !empty($row['expiry_warning']);
            $state=['state'=>$row['state'],'next'=>$next,'delayed'=>$delayed];
            if ($state!==($this->reported[$peer] ?? null)) {
                $events[]=['event'=>'netrom_nodes_schedule','peer'=>(string)$peer,'remaining'=>$row['remaining']]+$state;
                $this->reported[$peer]=$state;
                if (count($events)>=self::HISTORY_BUDGET) return $events;
            }
        }
        foreach (array_diff_key($this->reported,$snapshot['peers']) as $peer=>$_) {
            $events[]=['event'=>'netrom_nodes_schedule','peer'=>(string)$peer,'state'=>'removed'];
            unset($this->reported[$peer]);
            if (count($events)>=self::HISTORY_BUDGET) return $events;
        }
        $current=[];
        foreach ($nodes as $node) {
            foreach ($node['neighbours'] as $route) $current[$node['callsign']][$route['call']]=$route['quality'];
        }
        foreach ($current+$this->routes as $destination=>$_) {
            $old=$this->routes[$destination] ?? [];
            $new=$current[$destination] ?? [];
            foreach ($new+$old as $peer=>$_) {
                $before=$old[$peer] ?? null;
                $after=$new[$peer] ?? null;
                if ($before===$after) continue;
                $events[]=['event'=>'netrom_route_changed','peer'=>(string)$peer,'destination'=>(string)$destination,
                    'change'=>$before===null?'learned':($after===null?'removed':'quality'),'before'=>$before,'after'=>$after];
                if ($after===null) unset($this->routes[$destination][$peer]);
                else $this->routes[$destination][$peer]=$after;
                if (count($events)>=self::HISTORY_BUDGET) return $events;
            }
            if (empty($this->routes[$destination])) unset($this->routes[$destination]);
        }
        return $events;
    }

    public function record(array $event, bool $success, int $now): void
    {
        $peer = $event['peer'];
        $part = $event['fragment'];
        $total = $event['fragments'];
        if ($peer === '' || $part < 1 || $part > $total) {
            return;
        }
        $this->rows[$peer] ??= self::EMPTY_ROW;
        $row = &$this->rows[$peer];
        if ($part === 1) {
            if ($row['sent'] > 0 && $row['sent'] < $row['total'] && $row['state'] !== 'interrupted') {
                ++$row['interrupted'];
            }
            $row['sent'] = $row['destinations'] = 0;
            $row['total'] = $total;
            $row['started'] = $now;
        }
        if (!$success) {
            ++$row['failed'];
            $row['state'] = 'retry';
            return;
        }
        $row['last_sent'] = $now;
        if (($row['state'] === 'interrupted' && $part !== 1) || $part !== $row['sent'] + 1 || $row['total'] !== $total) {
            return;
        }
        $row['sent'] = $part;
        $row['destinations'] += $event['route_entries'];
        $row['state'] = 'sending';
        if ($part === $total) {
            ++$row['completed'];
            $row['last_complete'] = $now;
            $row['state'] = 'complete';
        }
    }

    /** A queue reset abandons partial sequences. A pending retry alone does not. */
    public function interrupt(?array $keep = null): void
    {
        foreach ($this->rows as $peer => &$row) {
            if (!isset($keep[$peer]) && in_array($row['state'], ['sending', 'retry'], true)) {
                if ($row['sent'] > 0) {
                    ++$row['interrupted'];
                }
                $row['state'] = 'interrupted';
            }
        }
    }

    public function snapshot(array $maps, array $active, int $quality, ?CM_FIDO_NETROM_Nodes_Pacer $pacer,
        bool $cycleActive, float $cycleDue, float $nextFragment, ?string $queueHead): array
    {
        $rows = [];
        foreach ($maps as $peer => $map) {
            $row = $this->rows[$peer] ?? self::EMPTY_ROW;
            $next = null;
            if (!isset($active[$peer])) {
                $row['state'] = 'stopped';
            } elseif (empty($map['broadcast']) || $quality === 0) {
                $row['state'] = 'disabled';
            } elseif ($pacer !== null) {
                $next = $pacer->nextEligible((string) $peer);
            } elseif (!$cycleActive) {
                $next = $cycleDue;
            } elseif ($peer === $queueHead) {
                $next = $nextFragment;
            }
            $row['remaining'] = max(0, $row['total'] - $row['sent']);
            if (in_array($row['state'], ['sending', 'retry'], true) && $pacer !== null) {
                $row += $pacer->estimate((string) $peer);
            }
            if (isset($row['started'])) {
                $end = $row['state'] === 'complete' ? $row['last_complete'] : ($row['eta'] ?? time());
                $row['duration'] = max($row['duration'] ?? 0, $end - $row['started']);
            }
            // Warn at 80% of the Port 1 5 x 15 minute route lifetime.
            $row['expiry_warning'] = in_array($row['state'], ['sending', 'retry', 'complete'], true)
                && ($row['duration'] ?? 0) >= 3600;
            $row['next'] = $next === null ? null : (int) ceil($next);
            $rows[$peer] = $row;
        }
        return ['independent' => $pacer !== null, 'peers' => $rows];
    }
}
