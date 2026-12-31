<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** One Port 1 attempt. A connection lock excludes review during the live exchange.
 * The outbox token survives lock loss and protects stale writes and retries.
 */
final class CM_FIDO_AXIP_Outbound
{
    private bool $locked = false;

    private function __construct(private string $id, private array $target, private int $version = 1) {}

    private function lock(): bool
    {
        global $wpdb;
        $name = 'axo_' . substr($this->id, 0, 60);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $name)) !== 1) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        return $this->locked = (int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $name)) === 1;
    }

    private function owns(): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        return $this->locked && (int)$wpdb->get_var($wpdb->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', 'axo_' . substr($this->id,0,60))) === 1;
    }

    public function release(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock ownership is connection-specific and must be checked on the live connection.
        if ($this->locked) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', 'axo_' . substr($this->id,0,60)));
        $this->locked = false;
    }

    public function __destruct() { $this->release(); }

    public static function reserve(string $peer, object $row, string $transport = 'ax25'): ?self
    {
        global $wpdb;
        $target = ['peer'=>$peer,'transport'=>$transport,'digest'=>hash('sha256',(string)$row->raw_message),'id'=>(int)$row->id, 'bid'=>(string)$row->bid_key, 'delivery'=>isset($row->delivery_peer),
            'partner'=>(string)($row->delivery_peer ?? $row->route_peer), 'route'=>(string)$row->route_target,
            'forward_bid'=>$row->message_type !== 'B' || (int)$row->from_user_id !== 0 || !empty($row->from_packet_id)];
        if (!$target['bid'] || strlen($target['bid']) > 40 || !CM_FIDO_FBB_Recovery_DB::install()) return null;
        $attempt = new self(bin2hex(random_bytes(32)), $target);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
        if (!$attempt->lock() || $wpdb->query('START TRANSACTION') === false) return null;
        $ok = false;
        try {
            $now = gmdate('Y-m-d H:i:s');
            if (!$attempt->matchesMessage(true)) return null;
            if (!$attempt->change('ready_route', 'in_transfer', $attempt->token())) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
            if ($wpdb->insert(CM_FIDO_FBB_Recovery_DB::table(), [
                'record_id'=>$attempt->id,'record_type'=>'outbound','peer'=>$peer,'frame_id'=>$target['bid'],
                'state'=>'offered','payload'=>json_encode($target, JSON_THROW_ON_ERROR),'resolution_note'=>'',
                'created_at'=>$now,'updated_at'=>$now
            ]) !== 1 || !$attempt->owns() || $wpdb->query('COMMIT') === false) return null;
            $ok = true;
            return $attempt;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            if (!$ok) $wpdb->query('ROLLBACK');
        }
    }

    /** Do not transmit a stale asynchronous selection or a replaced reservation. */
    private function matchesMessage(bool $initial): bool
    {
        global $wpdb;
        $t = $this->target;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT bid_key,route_peer,route_target,state,state_detail,SHA2(raw_message,256) AS digest FROM %i WHERE id=%d FOR UPDATE',
            CM_FIDO_Packet_Bulletins::outgoing_table(),$t['id']));
        if (!$row || $row->bid_key !== $t['bid'] || $row->route_target !== $t['route'] || $row->digest !== $t['digest']) return false;
        if ($t['delivery']) {
            if ($row->state !== 'ready_route') return false;
            if ($initial) return true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT route_peer,state,state_detail FROM %i WHERE outgoing_id=%d AND route_peer=%s FOR UPDATE',
                CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(),$t['id'],$t['partner']));
        }
        return $row && $row->route_peer === $t['partner'] && ($initial ? $row->state === 'ready_route'
            : ($row->state === 'in_transfer' && $row->state_detail === $this->token()));
    }

    private function token(): string { return 'axip_' . substr($this->id,0,32); }

    /** The owning process can close an offer that never entered the payload state. */
    public function releaseUnsentOffer(): bool
    {
        // The reservation starts at version 1. Payload and remote receipt
        // transitions increment it before issuing any corresponding output.
        return $this->version === 1 && $this->finish('ready_route', 'offer_interrupted');
    }

    private function change(string $from, string $to, string $detail): bool
    {
        global $wpdb;
        $t = $this->target;
        $table = CM_FIDO_Packet_Bulletins::outgoing_table();
        $where = ['state'=>$from,'route_peer'=>$t['partner']];
        if ($from === 'in_transfer') $where['state_detail'] = $this->token();
        $changes = ['state'=>$to,'state_detail'=>$detail,'updated_at'=>gmdate('Y-m-d H:i:s')];
        if ($to === 'sent') $changes['sent_at'] = $changes['updated_at'];
        if ($t['delivery']) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
            $parent = $wpdb->get_row($wpdb->prepare('SELECT bid_key,state FROM %i WHERE id=%d FOR UPDATE',$table,$t['id']));
            if (!$parent || $parent->bid_key !== $t['bid'] || $parent->state !== 'ready_route') return false;
            $table = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
            $where['outgoing_id'] = $t['id'];
            $changes['claim_token'] = $to === 'in_transfer' ? substr($this->id,0,32) : '';
            if ($from === 'in_transfer') $where['claim_token'] = substr($this->id,0,32);
        } else {
            $where += ['id'=>$t['id'],'bid_key'=>$t['bid'],'route_target'=>$t['route']];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        return $wpdb->update($table,$changes,$where) === 1;
    }

    /** Only the payload transition authorizes writing bytes to the transport. */
    public function advance(string $from, string $to): bool
    {
        global $wpdb;
        if ((['offered'=>'payload','payload'=>'queued','queued'=>'link_ack'][$from] ?? null) !== $to || !$this->owns()) return false;
        if ($to === 'payload' && !$this->matchesMessage(false)) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        if ($wpdb->update(CM_FIDO_FBB_Recovery_DB::table(),
            ['state'=>$to,'version'=>$this->version+1,'updated_at'=>gmdate('Y-m-d H:i:s')],
            ['record_id'=>$this->id,'state'=>$from,'version'=>$this->version]) !== 1) return false;
        ++$this->version;
        return $this->owns();
    }

    public function finish(string $state, string $detail, string $note = '', int $actor = 0): bool
    {
        global $wpdb;
        if (!$this->owns()) return false;
        // A process death after the remote answer can now be reconciled without another offer.
        if (!$actor && $state === 'sent' && empty($this->target['receipt'])) {
            $this->target['receipt'] = $detail;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
            if ($wpdb->update(CM_FIDO_FBB_Recovery_DB::table(), [
                'state'=>'remote_ack','payload'=>json_encode($this->target,JSON_THROW_ON_ERROR),
                'version'=>$this->version+1,'updated_at'=>gmdate('Y-m-d H:i:s')
            ], ['record_id'=>$this->id,'version'=>$this->version]) !== 1) return false;
            ++$this->version;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
        if ($wpdb->query('START TRANSACTION') === false) return false;
        $ok = false;
        try {
            if ($detail === 'abandoned_offer') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
                $fresh = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM %i WHERE record_id=%s FOR UPDATE", CM_FIDO_FBB_Recovery_DB::table(), $this->id
                ), ARRAY_A);
                if (!$fresh || $fresh['record_type'] !== 'outbound' || $fresh['state'] !== 'offered'
                    || (int)$fresh['version'] !== 1 || $fresh['resolution'] !== '' || $fresh['resolved_by'] !== null
                    || self::target($fresh) !== $this->target || !CM_FIDO_FBB_Recovery_DB::canStartReceiver($fresh['peer'])) return false;
            }
            if (!$this->matchesMessage(false) || !$this->change('in_transfer',$state,$detail)) return false;
            $now = gmdate('Y-m-d H:i:s');
            if ($state === 'sent' && $detail !== 'remote_duplicate' && $this->target['forward_bid']
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
                && $wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(),['state'=>'forwarded','updated_at'=>$now],
                    ['bid_key'=>$this->target['bid']]) === false) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
            if ($wpdb->update(CM_FIDO_FBB_Recovery_DB::table(), [
                'state'=>'resolved','resolution'=>$detail,'resolution_note'=>$note,'resolved_by'=>$actor,
                'version'=>$this->version+1,'updated_at'=>$now
            ], ['record_id'=>$this->id,'version'=>$this->version]) !== 1 || !$this->owns()) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            return $ok = $wpdb->query('COMMIT') !== false;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Control the transaction on the same database connection as the guarded writes.
            if (!$ok) $wpdb->query('ROLLBACK');
            $this->release();
        }
    }

    /** No payload may be sent without first advancing the original offered row.
     * Releasing a proven abandoned reservation only restores normal route eligibility.
     */
    public static function recoverOffers(array $legacyRoutes = [], int $limit = 64): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE record_type='outbound' AND state='offered' AND version=1
             AND resolution='' AND resolved_by IS NULL AND updated_at <= %s ORDER BY updated_at,record_id LIMIT 256",
            CM_FIDO_FBB_Recovery_DB::table(), gmdate('Y-m-d H:i:s',time()-300)), ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Offer inventory unavailable.');
        $events = [];
        foreach ($rows as $row) {
            if (count($events) >= $limit) break;
            $t = self::target($row);
            if (!$t || array_key_exists('receipt',$t) || !preg_match('/^[a-f0-9]{64}$/D',$row['record_id'])
                || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D',$row['peer'])) continue;
            // Older shared RF/AXIP rows lack transport. Require an explicit matching Port 1 route.
            if (array_key_exists('transport',$t) ? $t['transport'] !== 'ax25'
                : ($legacyRoutes[$t['partner']] ?? null) !== $t['peer']) continue;
            $attempt = new self($row['record_id'],$t,1);
            if (!$attempt->lock()) continue;
            try {
                if (!CM_FIDO_FBB_Recovery_DB::acquireMaintenance($t['peer'])) continue;
                try {
                    if ($attempt->finish('ready_route','abandoned_offer','Owner absent, no payload transition')) {
                        $events[] = ['event'=>'packet_fbb_offer_released','peer'=>$t['peer'],'bid'=>$t['bid']];
                    }
                } finally {
                    CM_FIDO_FBB_Recovery_DB::releaseOwner($t['peer']);
                }
            } finally {
                $attempt->release();
            }
        }
        return $events;
    }

    public static function recover(): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Coordinate versioned outbound reservations across workers without stale offer or delivery state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE record_type='outbound' AND state='remote_ack'",CM_FIDO_FBB_Recovery_DB::table()),ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Outbound inventory unavailable.');
        $completed = 0;
        foreach ($rows as $row) {
            $t = self::target($row);
            if (!$t || !in_array($t['receipt'] ?? '',['forwarded','remote_duplicate'],true)) continue;
            $attempt = new self($row['record_id'],$t,(int)$row['version']);
            if ($attempt->lock() && $attempt->finish('sent',$t['receipt'])) ++$completed;
        }
        return $completed;
    }

    /** Restore eligible attempts before looking for mail for this exact Port 1 poll. */
    public static function prepareScheduledPoll(string $partner, string $peer, callable $log): void
    {
        global $wpdb;
        $after = '';
        $recovered = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Look only at interruptions on the selected MAP.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE peer=%s AND record_type='outbound'
                AND state IN ('offered','payload','queued','link_ack','remote_ack')
                AND resolution='' AND resolved_by IS NULL AND record_id>%s ORDER BY record_id LIMIT 64",
                CM_FIDO_FBB_Recovery_DB::table(), $peer, $after), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) throw new RuntimeException('Interrupted outbound inventory unavailable.');
            foreach ($rows as $row) {
                $after = $row['record_id'];
                $target = self::target($row);
                if (!$target || $target['partner'] !== $partner || ($target['transport'] ?? 'ax25') !== 'ax25'
                    || !preg_match('/\A[a-f0-9]{64}\z/D', $after)) continue;
                // A saved receipt is finalized, never offered again. Old records without a transport
                // must still match this currently configured Port 1 partner and exact MAP.
                $receipt = $target['receipt'] ?? null;
                if ($row['state'] === 'remote_ack') {
                    if (!in_array($receipt, ['forwarded','remote_duplicate'], true)) continue;
                } elseif (array_key_exists('receipt', $target)) {
                    continue;
                }
                $attempt = new self($after, $target, (int) $row['version']);
                if (!$attempt->lock()) continue;
                try {
                    $finished = $receipt !== null
                        ? $attempt->finish('sent', $receipt)
                        : $attempt->finish('ready_route', 'scheduled_retry', 'Retry the same BID on its next eligible forwarding poll.');
                    if (!$finished) continue;
                    $log(['event'=>$receipt !== null ? 'packet_fbb_outbound_receipt_recovered' : 'packet_fbb_outbound_retry_released',
                        'peer'=>$peer, 'bid'=>$target['bid'], 'previous_state'=>$row['state']]);
                    if (++$recovered >= 32) return;
                } finally {
                    $attempt->release();
                }
            }
        } while (count($rows) === 64);
    }

    /** Opt-in startup policy after durable remote receipts have been recovered. */
    public static function recoverInterrupted(array $mapPeers, array $legacyRoutes, callable $log): int
    {
        global $wpdb;
        $maps = array_fill_keys($mapPeers, true);
        $after = '';
        $released = 0;
        if ($maps === []) return 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scan live interrupted attempts after startup receipt reconciliation.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE record_type='outbound' AND state IN ('offered','payload','queued','link_ack')
                 AND resolution='' AND resolved_by IS NULL AND record_id>%s ORDER BY record_id LIMIT 256",
                CM_FIDO_FBB_Recovery_DB::table(), $after), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) throw new RuntimeException('Interrupted outbound inventory unavailable.');
            foreach ($rows as $row) {
                $after = $row['record_id'];
                $target = self::target($row);
                $peer = $row['peer'];
                if (!$target || array_key_exists('receipt', $target) || !isset($maps[$peer]) || !preg_match('/^[a-f0-9]{64}$/D', $after)
                    || (array_key_exists('transport', $target) ? $target['transport'] !== 'ax25' : ($legacyRoutes[$target['partner']] ?? '') !== $peer)
                    || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) continue;
                $attempt = new self($after, $target, (int) $row['version']);
                try {
                    if ($attempt->lock() && $attempt->finish('ready_route', 'startup_retry', 'Retry interrupted outbound BIDs on restart is enabled.')) {
                        ++$released;
                        $log(['event'=>'packet_fbb_outbound_retry_released','peer'=>$peer,'bid'=>$target['bid'],'previous_state'=>$row['state']]);
                    }
                } finally {
                    $attempt->release();
                    CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
                }
            }
        } while (count($rows) === 256);
        return $released;
    }

    private static function target(array $row): ?array
    {
        $t = json_decode($row['payload'],true);
        if (!is_array($t) || ($t['bid'] ?? null) !== $row['frame_id'] || ($t['peer'] ?? null) !== $row['peer']
            || !is_int($t['id'] ?? null) || !is_string($t['partner'] ?? null) || !is_string($t['route'] ?? null)
            || !is_string($t['digest'] ?? null) || !is_bool($t['delivery'] ?? null) || !is_bool($t['forward_bid'] ?? null)) return null;
        return $t;
    }

    public static function review(array $row, string $decision, string $note, int $actor): bool
    {
        if ($actor < 1 || trim($note) === '' || !in_array($decision,['confirmed_delivered','retry_authorized'],true)
            || !in_array($row['state'],['offered','payload','queued','link_ack'],true)) return false;
        $t = self::target($row);
        if (!$t) return false;
        $attempt = new self($row['record_id'],$t,(int)$row['version']);
        return $attempt->lock() && $attempt->finish($decision === 'confirmed_delivered' ? 'sent' : 'ready_route',$decision,$note,$actor);
    }
}
