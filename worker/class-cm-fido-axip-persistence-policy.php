<?php
declare(strict_types=1);

/** Compute per-peer persistence and auto-connect exclusions for Port 1. */
final class CM_FIDO_AXIP_Persistence_Policy
{
    /**
     * @return array{0: array, 1: array} Persistent peers and auto-connect exclusions.
     */
    public static function select(bool $automatic, array $activeMaps, array $unavailable, array $scheduled,
        array $fbbReservations, array $terminalReservations): array
    {
        $persistent = $automatic
            ? array_diff_key(array_filter($activeMaps, static fn(array $map): bool => !empty($map['persistent_link'])), $unavailable)
            : [];
        $excluded = array_diff_key($scheduled, $persistent) + $unavailable + $fbbReservations
            + array_intersect_key($terminalReservations, $persistent);
        return [$persistent, $excluded];
    }
}
