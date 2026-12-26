<?php
declare(strict_types=1);
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

/** One Port 1 attempt. A connection lock excludes review during the live exchange.
 * The outbox token survives lock loss and prevents both stale writes and automatic retry.
 */
final class CM_FIDO_AXIP_Outbound
{
    private bool $locked = false;

    private function __construct(private string $id, private array $target, private int $version = 1) {}

    private function lock(): bool
    {
        global $wpdb;
        $name = 'axo_' . substr($this->id, 0, 60);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $name)) !== 1) return false;
        return $this->locked = (int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $name)) === 1;
    }

    private function owns(): bool
    {
        global $wpdb;
        return $this->locked && (int)$wpdb->get_var($wpdb->prepare(
            'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', 'axo_' . substr($this->id,0,60))) === 1;
    }

    public function release(): void
    {
        global $wpdb;
        if ($this->locked) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', 'axo_' . substr($this->id,0,60)));
        $this->locked = false;
    }

    public function __destruct() { $this->release(); }

    public static function reserve(string $peer, object $row): ?self
    {
        global $wpdb;
        $target = ['peer'=>$peer,'digest'=>hash('sha256',(string)$row->raw_message),'id'=>(int)$row->id, 'bid'=>(string)$row->bid_key, 'delivery'=>isset($row->delivery_peer),
            'partner'=>(string)($row->delivery_peer ?? $row->route_peer), 'route'=>(string)$row->route_target,
            'forward_bid'=>$row->message_type !== 'B' || (int)$row->from_user_id !== 0];
        if (!$target['bid'] || strlen($target['bid']) > 40 || !CM_FIDO_FBB_Recovery_DB::install()) return null;
        $attempt = new self(bin2hex(random_bytes(32)), $target);
        if (!$attempt->lock() || $wpdb->query('START TRANSACTION') === false) return null;
        $ok = false;
        try {
            $now = gmdate('Y-m-d H:i:s');
            if (!$attempt->matchesMessage(true)) return null;
            if (!$attempt->change('ready_route', 'in_transfer', $attempt->token())) return null;
            if ($wpdb->insert(CM_FIDO_FBB_Recovery_DB::table(), [
                'record_id'=>$attempt->id,'record_type'=>'outbound','peer'=>$peer,'frame_id'=>$target['bid'],
                'state'=>'offered','payload'=>json_encode($target, JSON_THROW_ON_ERROR),'resolution_note'=>'',
                'created_at'=>$now,'updated_at'=>$now
            ]) !== 1 || !$attempt->owns() || $wpdb->query('COMMIT') === false) return null;
            $ok = true;
            return $attempt;
        } finally {
            if (!$ok) $wpdb->query('ROLLBACK');
        }
    }

    /** Do not transmit a stale asynchronous selection or a replaced reservation. */
    private function matchesMessage(bool $initial): bool
    {
        global $wpdb;
        $t = $this->target;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT bid_key,route_peer,route_target,state,state_detail,SHA2(raw_message,256) AS digest FROM %i WHERE id=%d FOR UPDATE',
            CM_FIDO_Packet_Bulletins::outgoing_table(),$t['id']));
        if (!$row || $row->bid_key !== $t['bid'] || $row->route_target !== $t['route'] || $row->digest !== $t['digest']) return false;
        if ($t['delivery']) {
            if ($row->state !== 'ready_route') return false;
            if ($initial) return true;
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT route_peer,state,state_detail FROM %i WHERE outgoing_id=%d AND route_peer=%s FOR UPDATE',
                CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(),$t['id'],$t['partner']));
        }
        return $row && $row->route_peer === $t['partner'] && ($initial ? $row->state === 'ready_route'
            : ($row->state === 'in_transfer' && $row->state_detail === $this->token()));
    }

    private function token(): string { return 'axip_' . substr($this->id,0,32); }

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
            $parent = $wpdb->get_row($wpdb->prepare('SELECT bid_key,state FROM %i WHERE id=%d FOR UPDATE',$table,$t['id']));
            if (!$parent || $parent->bid_key !== $t['bid'] || $parent->state !== 'ready_route') return false;
            $table = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
            $where['outgoing_id'] = $t['id'];
            $changes['claim_token'] = $to === 'in_transfer' ? substr($this->id,0,32) : '';
            if ($from === 'in_transfer') $where['claim_token'] = substr($this->id,0,32);
        } else {
            $where += ['id'=>$t['id'],'bid_key'=>$t['bid'],'route_target'=>$t['route']];
        }
        return $wpdb->update($table,$changes,$where) === 1;
    }

    /** Only the payload transition authorizes writing bytes to the transport. */
    public function advance(string $from, string $to): bool
    {
        global $wpdb;
        if ((['offered'=>'payload','payload'=>'queued','queued'=>'link_ack'][$from] ?? null) !== $to || !$this->owns()) return false;
        if ($to === 'payload' && !$this->matchesMessage(false)) return false;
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
            if ($wpdb->update(CM_FIDO_FBB_Recovery_DB::table(), [
                'state'=>'remote_ack','payload'=>json_encode($this->target,JSON_THROW_ON_ERROR),
                'version'=>$this->version+1,'updated_at'=>gmdate('Y-m-d H:i:s')
            ], ['record_id'=>$this->id,'version'=>$this->version]) !== 1) return false;
            ++$this->version;
        }
        if ($wpdb->query('START TRANSACTION') === false) return false;
        $ok = false;
        try {
            if (!$this->matchesMessage(false) || !$this->change('in_transfer',$state,$detail)) return false;
            $now = gmdate('Y-m-d H:i:s');
            if ($state === 'sent' && $detail !== 'remote_duplicate' && $this->target['forward_bid']
                && $wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(),['state'=>'forwarded','updated_at'=>$now],
                    ['bid_key'=>$this->target['bid']]) === false) return false;
            if ($wpdb->update(CM_FIDO_FBB_Recovery_DB::table(), [
                'state'=>'resolved','resolution'=>$detail,'resolution_note'=>$note,'resolved_by'=>$actor,
                'version'=>$this->version+1,'updated_at'=>$now
            ], ['record_id'=>$this->id,'version'=>$this->version]) !== 1 || !$this->owns()) return false;
            return $ok = $wpdb->query('COMMIT') !== false;
        } finally {
            if (!$ok) $wpdb->query('ROLLBACK');
            $this->release();
        }
    }

    public static function recover(): int
    {
        global $wpdb;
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
