<?php
declare(strict_types=1);

if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/class-cm-fido-fbb-ipc-codec.php';

/**
 * PHP 8.0-compatible durable FBB recovery records backed by WordPress's DB.
 *
 * The database is authoritative for claims, checkpoints, and send intents.
 * This class deliberately does not remove spool records or infer delivery.
 */
final class CM_FIDO_FBB_Recovery_DB
{
    private const VERSION = '1';
    private const OPTION = 'cm_fido_fbb_recovery_schema';
    private static bool $installed = false;
    private static array $ownedPeers = [];

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_fbb_recovery';
    }

    public static function install(): bool
    {
        global $wpdb;
        if (self::$installed) return true;
        if (!isset($wpdb) || !is_object($wpdb)) return false;
        if ((string) get_option(self::OPTION, '') === self::VERSION && self::tableExists() && self::hasRequiredColumns()) {
            self::$installed = true;
            return true;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            record_id char(64) NOT NULL,
            record_type varchar(16) NOT NULL,
            peer varchar(16) NOT NULL,
            owner_session char(32) NOT NULL DEFAULT '',
            sequence_no bigint(20) unsigned NOT NULL DEFAULT 0,
            frame_id varchar(40) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL,
            payload longtext NOT NULL,
            version bigint(20) unsigned NOT NULL DEFAULT 1,
            resolution varchar(32) NOT NULL DEFAULT '',
            resolution_note text NOT NULL,
            resolved_by bigint(20) unsigned NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (record_id),
            KEY peer_state (peer,state),
            KEY peer_type (peer,record_type),
            KEY frame_id (frame_id)
        ) ENGINE=InnoDB {$collate};";
        $old = $wpdb->suppress_errors(true);
        try {
            dbDelta($sql);
            $ok = self::tableExists() && self::hasRequiredColumns();
        } finally {
            $wpdb->suppress_errors($old);
        }
        if (!$ok) return false;
        update_option(self::OPTION, self::VERSION, false);
        self::$installed = (string) get_option(self::OPTION, '') === self::VERSION;
        return self::$installed;
    }

    private static function tableExists(): bool
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema verification.
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    private static function hasRequiredColumns(): bool
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema verification.
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table), 0);
        if (!is_array($columns)) return false;
        return count(array_diff(['record_id','record_type','peer','owner_session','sequence_no','frame_id','state','payload','version','resolution','resolution_note','resolved_by','created_at','updated_at'], $columns)) === 0;
    }

    private static function ready(): void
    {
        if (!self::install()) throw new RuntimeException('FBB recovery database is unavailable.');
    }

    public static function ownerLockName(string $peer): string
    {
        self::validatePeer($peer);
        global $wpdb;
        return 'cmfbb_' . substr(hash('sha256', $wpdb->prefix . ':' . strtoupper($peer)), 0, 58);
    }

    /** Acquire this connection's process-lifetime owner lock; caller holds it until exit. */
    public static function acquireOwner(string $peer): bool
    {
        self::ready();
        global $wpdb;
        $peer = self::normalizePeer($peer);
        if (isset(self::$ownedPeers[$peer])) {
            if (self::ownerIsHeld($peer)) return true;
            unset(self::$ownedPeers[$peer]);
        }
        $name = self::ownerLockName($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped cross-process ownership lock.
        $acquired = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) === 1;
        if ($acquired) self::$ownedPeers[$peer] = true;
        return $acquired;
    }

    public static function ownerIsHeld(string $peer): bool
    {
        self::ready();
        global $wpdb;
        $name = self::ownerLockName($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current connection's owner lock.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $name)) === 1;
    }

    /** An operator may mutate recovery state only while no receiver owns the peer. */
    public static function acquireMaintenance(string $peer): bool
    {
        if (isset(self::$ownedPeers[self::normalizePeer($peer)]) && self::ownerIsHeld($peer)) return false;
        return self::acquireOwner($peer);
    }

    public static function releaseOwner(string $peer): void
    {
        global $wpdb;
        $peer = self::normalizePeer($peer);
        if (!isset(self::$ownedPeers[$peer])) return;
        $name = self::ownerLockName($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this connection-scoped lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        unset(self::$ownedPeers[$peer]);
    }

    /** A new transport session must not replace unreconciled work from a dead owner. */
    public static function canStartReceiver(string $peer): bool
    {
        global $wpdb;
        $peer = self::normalizePeer($peer);
        if (!self::ownerIsHeld($peer)) return false;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read current recovery barriers under the peer lock.
        $pending = $wpdb->get_var($wpdb->prepare(
            "SELECT record_id FROM %i WHERE peer=%s AND ((record_type='claim' AND state='claimed')
             OR (record_type='intent' AND (state='uncertain' OR resolution='do_not_retry'))) LIMIT 1",
            $table, $peer
        ));
        return $wpdb->last_error === '' && $pending === null && self::ownerIsHeld($peer);
    }

    public static function requireCleanStart(string $peer): void
    {
        $previous = self::loadCheckpoint($peer, true);
        if ($previous !== null && (($previous['peer'] ?? null) !== $peer || !is_string($previous['phase'] ?? null)
            || !is_array($previous['pending_queue_ids'] ?? null))) {
            throw new RuntimeException('Invalid FBB checkpoint retained for review.');
        }
        if (!self::canStartReceiver($peer) || !empty($previous['pending_queue_ids'])
            || !empty($previous['receiving']) || !empty($previous['proposals']) || !empty($previous['line_buffer'])) {
            throw new RuntimeException('FBB recovery required.');
        }
    }

    /** Bind the cleanup decision to the original spool and immutable record. */
    public static function markDurable(string $peer, string $session, string $id, string $spool): bool
    {
        global $wpdb;
        self::validateFrameId($id);
        if (!self::ownerIsHeld($peer)) return false;
        $digest = self::spoolDigest($spool, $id);
        if ($digest === null) return false;
        return $wpdb->query($wpdb->prepare(
            "UPDATE %i SET resolution='cleanup_ready',payload=%s,version=version+1,updated_at=UTC_TIMESTAMP()
             WHERE record_id=%s AND owner_session=%s AND peer=%s AND state='claimed' AND resolution=''
             AND IS_USED_LOCK(%s)=CONNECTION_ID()",
            self::table(), wp_json_encode(['spool'=>hash('sha256',$spool),'digest'=>$digest]),
            hash('sha256','claim:' . $id), $session, $peer, self::ownerLockName($peer)
        )) === 1;
    }

    private static function spoolDigest(string $spool, string $id): ?string
    {
        $path = "$spool/$id.json";
        if (is_link($path) || !is_file($path)) return null;
        $record = json_decode((string) @file_get_contents($path, false, null, 0, 65536), true);
        if (!is_array($record) || empty($record['frame_base64']) || !is_string($record['frame_base64'])
            || base64_decode($record['frame_base64'],true) === false) return null;
        unset($record['processed_at'], $record['processing_result']);
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
    }

    public static function frameInventory(): array
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT frame_id FROM %i WHERE record_type='claim' AND state='claimed' LIMIT 10000", self::table()));
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot list pending frames.');
        return array_fill_keys($ids, true);
    }

    /** Startup only, before listeners accept data. Never replay old AX.25 sequences. */
    public static function reconcile(string $spool, callable $finish): array
    {
        self::ready();
        global $wpdb;
        $table = self::table();
        $summary = ['bids_repaired'=>0,'claims_repaired'=>0,'review'=>0,'corrupt'=>0];
        foreach (self::listReceivingBids(200) as $bid) {
            $peer = (string) $bid['source_map_peer'];
            if ($peer === '') continue;
            try {
                if (self::repairStoredBid($peer, $bid['bid_key'])) ++$summary['bids_repaired'];
                else ++$summary['review'];
            } catch (Throwable $e) { ++$summary['review']; }
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT peer,owner_session,frame_id,payload,resolution FROM %i WHERE record_type='claim' AND state='claimed'
             ORDER BY (resolution='cleanup_ready') DESC,updated_at LIMIT 10000", $table), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) throw new RuntimeException('Recovery inventory unavailable.');
        foreach ($rows as $row) {
            $peer = $row['peer'];
            $id = $row['frame_id'];
            if ($row['resolution'] !== 'cleanup_ready') { ++$summary['review']; continue; }
            $held = false;
            try {
                self::validateFrameId($id);
                self::validateSession($row['owner_session']);
                if (!($held = self::acquireMaintenance($peer))) { ++$summary['review']; continue; }
                $fresh = self::get(hash('sha256','claim:' . $id));
                $proof = json_decode($row['payload'], true);
                $checkpoint = self::loadCheckpoint($peer, true);
                $blocked = $wpdb->get_var($wpdb->prepare(
                    "SELECT record_id FROM %i WHERE peer=%s AND record_type='intent' AND (state='uncertain' OR resolution='do_not_retry') LIMIT 1", $table, $peer));
                if ($wpdb->last_error !== '' || $blocked !== null || ($checkpoint['peer'] ?? null) !== $peer
                    || !is_array($checkpoint['pending_queue_ids'] ?? null) || !is_string($checkpoint['phase'] ?? null)
                    || in_array($id, $checkpoint['pending_queue_ids'], true)
                    || ($fresh['resolution'] ?? '') !== 'cleanup_ready' || $fresh['state'] !== 'claimed'
                    || $fresh['peer'] !== $peer || $fresh['owner_session'] !== $row['owner_session']
                    || $fresh['payload'] !== $row['payload'] || ($proof['spool'] ?? '') !== hash('sha256',$spool)
                    || !preg_match('/^[a-f0-9]{64}$/D', $proof['digest'] ?? '') || !self::ownerIsHeld($peer)) {
                    ++$summary['review'];
                    continue;
                }
                $pendingBid = $wpdb->get_var($wpdb->prepare(
                    "SELECT bid_key FROM %i WHERE source_map_peer=%s AND state='receiving' LIMIT 1",
                    CM_FIDO_Packet_Bulletins::bids_table(), $peer));
                if ($wpdb->last_error !== '' || $pendingBid !== null || !self::ownerIsHeld($peer)) {
                    ++$summary['review'];
                    continue;
                }
                $path = "$spool/$id.json";
                clearstatcache(true, $path);
                if (is_link($path) || file_exists($path)) {
                    if (self::spoolDigest($spool,$id) !== $proof['digest']) { ++$summary['corrupt']; continue; }
                    if (!$finish($id)) { ++$summary['review']; continue; }
                } elseif (!is_readable($spool) || !is_executable($spool)) {
                    ++$summary['review'];
                    continue;
                }
                if (self::completeClaim($peer,$row['owner_session'],$id,true)) ++$summary['claims_repaired'];
                else ++$summary['review'];
            } catch (Throwable $e) { ++$summary['corrupt']; }
            finally { if ($held) self::releaseOwner($peer); }
        }
        return $summary;
    }

    public static function claim(string $peer, string $session, string $frameId, bool $requireOwner = false): bool
    {
        self::ready();
        self::validateSession($session);
        self::validateFrameId($frameId);
        $peer = self::normalizePeer($peer);
        if ($requireOwner && !self::ownerIsHeld($peer)) return false;
        $id = hash('sha256', 'claim:' . $frameId);
        $payload = '{}';
        $inserted = self::insert($id, 'claim', $peer, $session, 0, $frameId, 'claimed', $payload);
        if ($inserted) return true;
        $row = self::get($id);
        if (is_array($row) && $row['record_type'] === 'claim' && $row['peer'] === $peer
            && $row['owner_session'] === $session && $row['frame_id'] === $frameId && $row['state'] === 'claimed') return true;
        if (is_array($row) && $row['record_type'] === 'claim' && $row['frame_id'] === $frameId
            && $row['state'] === 'resolved' && $row['resolution'] === 'retry_authorized') {
            global $wpdb;
            $table = self::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consume only an explicit sysop retry authorization.
            return $wpdb->query($wpdb->prepare("UPDATE %i SET peer=%s,owner_session=%s,state='claimed',resolution='',resolution_note='',resolved_by=NULL,version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND state='resolved' AND resolution='retry_authorized' AND version=%d", $table, $peer, $session, $id, (int) $row['version'])) === 1;
        }
        return false;
    }

    /** Mark a claim complete only after its checkpoint/message state is committed and spool cleanup succeeds. */
    public static function completeClaim(string $peer, string $session, string $frameId, bool $requireOwner = false): bool
    {
        self::ready();
        $peer = self::normalizePeer($peer);
        self::validateSession($session);
        self::validateFrameId($frameId);
        if ($requireOwner && !self::ownerIsHeld($peer)) return false;
        global $wpdb;
        $table = self::table();
        $id = hash('sha256', 'claim:' . $frameId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Complete only the exact claim after the caller has cleaned the staged record.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution='checkpoint_committed',resolution_note='',version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND record_type='claim' AND peer=%s AND owner_session=%s AND frame_id=%s AND state='claimed'", $table, $id, $peer, $session, $frameId)) === 1;
    }

    public static function beginIntent(string $peer, string $session, int $sequence, array $outstanding): bool
    {
        self::ready();
        self::validateSession($session);
        if ($sequence < 1 || $sequence > 2147483647) throw new InvalidArgumentException('Invalid FBB intent sequence.');
        $peer = self::normalizePeer($peer);
        $clean = [];
        foreach ($outstanding as $id) { self::validateFrameId((string) $id); $clean[] = (string) $id; }
        if (count($clean) !== count(array_unique($clean)) || count($clean) > 4096) throw new InvalidArgumentException('Invalid FBB intent frame list.');
        $payload = wp_json_encode(array_values($clean), JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) throw new RuntimeException('Cannot encode FBB intent.');
        $id = hash('sha256', 'intent:' . $peer . ':' . $session . ':' . $sequence);
        global $wpdb;
        $lock = 'cmfbb_send_' . substr(hash('sha256', $peer), 0, 48);
        // Serialize the check-and-create across journal helpers without holding
        // the receive-owner lock. MySQL releases this lock when the helper exits.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Per-peer journal serialization.
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) return false;
        try {
        $row = self::get($id);
        if (is_array($row)) return $row['payload'] === $payload && $row['state'] === 'uncertain';
        // Any unresolved earlier send blocks a later send for this peer.
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fail closed on unresolved send outcomes.
        $pending = $wpdb->get_var($wpdb->prepare("SELECT record_id FROM %i WHERE peer=%s AND record_type='intent' AND (state='uncertain' OR resolution='do_not_retry') LIMIT 1", $table, $peer));
        if ($wpdb->last_error !== '' || $pending !== null) return false;
        return self::insert($id, 'intent', $peer, $session, $sequence, '', 'uncertain', $payload);
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release per-peer journal serialization.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Record the local link callback result; this never means remote message acceptance. */
    public static function finishIntent(string $peer, string $session, int $sequence, bool $acceptedByLink): bool
    {
        self::ready();
        $peer = self::normalizePeer($peer);
        self::validateSession($session);
        if ($sequence < 1 || $sequence > 2147483647) return false;
        global $wpdb;
        $table = self::table();
        $id = hash('sha256', 'intent:' . $peer . ':' . $session . ':' . $sequence);
        $result = $acceptedByLink ? 'accepted_by_link_queue' : 'confirmed_not_sent';
        $note = $acceptedByLink ? 'Local send callback accepted the bytes; remote message acceptance is unverified.' : 'Local send callback accepted no bytes.';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record the exact local callback result.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution=%s,resolution_note=%s,version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND record_type='intent' AND peer=%s AND owner_session=%s AND sequence_no=%d AND state='uncertain'", $table, $result, $note, $id, $peer, $session, $sequence)) === 1;
    }

    public static function saveCheckpoint(string $peer, array $checkpoint, bool $requireOwner = false): bool
    {
        self::ready();
        $peer = self::normalizePeer($peer);
        if ($requireOwner && !self::ownerIsHeld($peer)) return false;
        $payload = wp_json_encode($checkpoint, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($payload) || strlen($payload) > 4194304) return false;
        $id = hash('sha256', 'checkpoint:' . $peer);
        $row = self::get($id);
        if ($row === null) return self::insert($id, 'checkpoint', $peer, '', 0, '', 'current', $payload);
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Optimistic checkpoint update.
        return $wpdb->query($wpdb->prepare("UPDATE %i SET payload=%s,state='current',resolution='',resolution_note='',resolved_by=NULL,version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND record_type='checkpoint'", $table, $payload, $id)) === 1;
    }

    public static function loadCheckpoint(string $peer, bool $requireOwner = false): ?array
    {
        self::ready();
        $peer = self::normalizePeer($peer);
        if ($requireOwner && !self::ownerIsHeld($peer)) throw new RuntimeException('FBB peer ownership was lost.');
        $row = self::get(hash('sha256', 'checkpoint:' . $peer));
        if (!is_array($row) || $row['record_type'] !== 'checkpoint' || $row['state'] === 'resolved') return null;
        $value = json_decode((string) $row['payload'], true);
        if (!is_array($value)) throw new RuntimeException('Corrupt FBB checkpoint retained for operator review.');
        return $value;
    }

    public static function listPeer(string $peer): array
    {
        self::ready();
        global $wpdb;
        $table = self::table();
        // Do not return checkpoint contents or message bytes to the admin renderer.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sysop recovery view.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT record_id,record_type,peer,owner_session,sequence_no,frame_id,state,payload,version,resolution,resolution_note,resolved_by,created_at,updated_at FROM %i WHERE peer=%s ORDER BY updated_at DESC LIMIT 500', $table, self::normalizePeer($peer)), ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot read FBB recovery records.');
        return self::summarizeRows(is_array($rows) ? $rows : []);
    }

    public static function listRecent(int $limit = 200): array
    {
        self::ready();
        global $wpdb;
        $table = self::table();
        $limit = max(1, min(500, $limit));
        // Do not return checkpoint contents or message bytes to the admin renderer.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sysop recovery view.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT record_id,record_type,peer,owner_session,sequence_no,frame_id,state,payload,version,resolution,resolution_note,resolved_by,created_at,updated_at FROM %i ORDER BY (state IN (\'claimed\',\'uncertain\') OR resolution=\'do_not_retry\') DESC,updated_at DESC LIMIT %d', $table, $limit), ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot read FBB recovery records.');
        return self::summarizeRows(is_array($rows) ? $rows : []);
    }

    private static function summarizeRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $payload = (string) ($row['payload'] ?? '');
            $row['payload_bytes'] = strlen($payload);
            if ($row['record_type'] === 'checkpoint') {
                $checkpoint = json_decode($payload, true);
                if (!is_array($checkpoint)) $row['record_corrupt'] = true;
                else {
                    $row['checkpoint_phase'] = (string) ($checkpoint['phase'] ?? 'unknown');
                    $row['checkpoint_active'] = !empty($checkpoint['active']);
                    $row['checkpoint_receiving'] = !empty($checkpoint['receiving']);
                    $row['checkpoint_pending_frames'] = count((array) ($checkpoint['pending_queue_ids'] ?? []));
                }
            } elseif ($row['record_type'] === 'intent') {
                $ids = json_decode($payload, true);
                if (!is_array($ids) || array_values($ids) !== $ids) $row['record_corrupt'] = true;
                else $row['intent_frame_count'] = count($ids);
            } elseif ($row['record_type'] === 'bid') {
                $bid = json_decode($payload, true);
                if (!is_array($bid)) $row['record_corrupt'] = true;
                else $row['bid_key'] = (string) ($bid['bid'] ?? '');
            }
            unset($row['payload']);
        }
        unset($row);
        return $rows;
    }

    public static function listReceivingBids(int $limit = 200): array
    {
        self::ready();
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::bids_table();
        $limit = max(1, min(500, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sysop review of retained BID reservations.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT bid_key,message_type,storage_type,storage_id,source_map_peer,source_bbs,received_at,updated_at FROM %i WHERE state='receiving' ORDER BY received_at ASC LIMIT %d", $table, $limit), ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot read pending FBB BIDs.');
        return is_array($rows) ? $rows : [];
    }

    /**
     * Validate and resolve a stale receiving BID while holding the peer lock.
     * Retain an audit row. A retry decision removes only the empty reservation,
     * and only after all known inbound storage tables were checked successfully.
     */
    public static function resolveReceivingBid(string $peer, string $bid, string $decision, string $note, int $userId): bool
    {
        if ($userId < 1) return false;
        return self::reconcileBid($peer,$bid,$decision,$note,$userId);
    }

    private static function repairStoredBid(string $peer, string $bid): bool
    {
        return self::reconcileBid($peer,$bid,'confirm_existing_storage','Worker verified existing storage on startup',0);
    }

    private static function reconcileBid(string $peer, string $bid, string $decision, string $note, int $userId): bool
    {
        self::ready();
        $peer = self::normalizePeer($peer);
        $bid = strtoupper(trim($bid));
        if ($bid === '' || strlen($bid) > 64 || !preg_match('/\A[A-Z0-9_-]+\z/D', $bid)
            || !in_array($decision, ['confirm_existing_storage','authorize_retry'], true)
            || trim($note) === '' || strlen($note) > 2000) return false;
        if (!self::acquireMaintenance($peer)) return false;
        global $wpdb;
        $bidTable = CM_FIDO_Packet_Bulletins::bids_table();
        $auditId = hash('sha256', 'bid:' . $bid);
        $started = false;
        try {
            if ($wpdb->query('START TRANSACTION') === false) return false;
            $started = true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the BID row during operator reconciliation.
            $row = $wpdb->get_row($wpdb->prepare("SELECT bid_key,message_type,storage_type,storage_id,state,source_map_peer,source_bbs,received_at FROM %i WHERE bid_key=%s FOR UPDATE", $bidTable, $bid), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($row) || $row['state'] !== 'receiving' || strtoupper((string) $row['source_map_peer']) !== $peer || $row['storage_id'] !== null) return false;

            $tables = [
                ['type'=>'incoming','table'=>CM_FIDO_Packet_Bulletins::incoming_table(),'column'=>'bid_key'],
                ['type'=>'deferred','table'=>CM_FIDO_Packet_Bulletins::deferred_table(),'column'=>'bid_key'],
                ['type'=>'quarantine','table'=>CM_FIDO_Packet_Bulletins::quarantine_table(),'column'=>'bid'],
            ];
            $stored = null;
            foreach ($tables as $item) {
                $storageTable = $item['table'];
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify whether a completed storage transaction already wrote this BID.
                $storage = $wpdb->get_row($wpdb->prepare('SELECT id FROM %i WHERE ' . $item['column'] . '=%s LIMIT 1', $storageTable, $bid), ARRAY_A);
                if ($wpdb->last_error !== '') return false;
                if (is_array($storage)) { $stored = ['type'=>$item['type'],'id'=>(int) $storage['id']]; break; }
            }
            if ($userId === 0 && !self::ownerIsHeld($peer)) return false;
            if ($decision === 'confirm_existing_storage' && $stored === null) return false;
            if ($decision === 'authorize_retry' && $stored !== null) return false;

            $payload = wp_json_encode(['bid'=>$bid,'message_type'=>(string) $row['message_type'],'source_peer'=>$peer,
                'source_bbs'=>(string) $row['source_bbs'],'storage_found'=>$stored !== null], JSON_UNESCAPED_SLASHES);
            if (!is_string($payload)) return false;
            $audit = self::get($auditId);
            if ($audit === null) {
                if (!self::insert($auditId, 'bid', $peer, '', 0, '', 'resolved', $payload)) return false;
            } elseif ($audit['record_type'] !== 'bid' || $audit['peer'] !== $peer || $audit['state'] !== 'resolved') {
                return false;
            }
            $resolution = $decision === 'authorize_retry' ? 'retry_authorized' : 'confirmed_stored';
            $auditTable = self::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Record explicit sysop BID reconciliation.
            $auditOk = $wpdb->query($wpdb->prepare("UPDATE %i SET resolution=%s,resolution_note=%s,resolved_by=%d,version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND record_type='bid'", $auditTable, $resolution, sanitize_textarea_field($note), $userId, $auditId));
            if ($auditOk === false) return false;
            if ($stored !== null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reconcile BID ledger to verified existing storage.
                $changed = $wpdb->query($wpdb->prepare("UPDATE %i SET storage_type=%s,storage_id=%d,state='stored',updated_at=UTC_TIMESTAMP() WHERE bid_key=%s AND state='receiving' AND source_map_peer=%s", $bidTable, $stored['type'], $stored['id'], $bid, $peer));
            } else {
                // The audit row survives; the empty reservation is removed only after explicit authorization.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only the validated empty BID reservation.
                $changed = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE bid_key=%s AND state='receiving' AND source_map_peer=%s AND storage_id IS NULL", $bidTable, $bid, $peer));
            }
            if ($changed !== 1) return false;
            if ($wpdb->query('COMMIT') === false) return false;
            $started = false;
            return true;
        } finally {
            if ($started) $wpdb->query('ROLLBACK');
            self::releaseOwner($peer);
        }
    }

    /** Explicit, optimistic operator decision. Must be called while maintenance lock is held. */
    public static function resolve(string $recordId, int $expectedVersion, string $resolution, string $note, int $userId): bool
    {
        self::ready();
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $recordId) || $expectedVersion < 1 || $userId < 1
            || !in_array($resolution, ['confirmed_stored','confirmed_not_sent','retry_authorized','checkpoint_discarded'], true)
            || trim($note) === '' || strlen($note) > 2000) throw new InvalidArgumentException('Invalid FBB operator resolution.');
        global $wpdb;
        $row = self::get($recordId);
        if (!is_array($row) || (int) $row['version'] !== $expectedVersion) return false;
        $isUnknownSendHold = $row['record_type'] === 'intent' && $row['state'] === 'resolved'
            && in_array($row['resolution'], ['do_not_retry','accepted_by_link_queue'], true);
        if ($row['state'] === 'resolved' && !$isUnknownSendHold) return false;
        if (!self::acquireMaintenance((string) $row['peer'])) return false;
        try {
            $allowed = ['claim'=>['confirmed_stored','retry_authorized'], 'intent'=>['confirmed_not_sent','do_not_retry'], 'checkpoint'=>['checkpoint_discarded']];
            if (!in_array($resolution, $allowed[$row['record_type']] ?? [], true)) return false;
            if ($row['record_type'] === 'claim') {
                $bidTable = CM_FIDO_Packet_Bulletins::bids_table();
                // A pending BID from this peer must be independently reconciled first.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gate frame resolution behind BID review.
                $pendingBid = $wpdb->get_var($wpdb->prepare("SELECT bid_key FROM %i WHERE source_map_peer=%s AND state='receiving' LIMIT 1", $bidTable, $row['peer']));
                if ($wpdb->last_error !== '' || $pendingBid !== null) return false;
                // A claim associated with an uncertain send remains gated until
                // the corresponding intent has an explicit operator outcome.
                $table = self::table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check unresolved intent records before claim resolution.
                $intents = $wpdb->get_results($wpdb->prepare("SELECT payload FROM %i WHERE peer=%s AND record_type='intent' AND state='uncertain'", $table, $row['peer']), ARRAY_A);
                if ($wpdb->last_error !== '') return false;
                foreach ((array) $intents as $intent) {
                    $ids = json_decode((string) ($intent['payload'] ?? ''), true);
                    if (is_array($ids) && in_array((string) $row['frame_id'], $ids, true)) return false;
                }
            }
            if ($row['record_type'] === 'checkpoint') {
                $bidTable = CM_FIDO_Packet_Bulletins::bids_table();
                $claimTable = self::table();
                // A checkpoint may be discarded only after both related durable ledgers are reconciled.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gate checkpoint discard behind BID and claim review.
                $pendingBid = $wpdb->get_var($wpdb->prepare("SELECT bid_key FROM %i WHERE source_map_peer=%s AND state='receiving' LIMIT 1", $bidTable, $row['peer']));
                if ($wpdb->last_error !== '' || $pendingBid !== null) return false;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gate checkpoint discard behind frame-claim review.
                $pendingClaim = $wpdb->get_var($wpdb->prepare("SELECT record_id FROM %i WHERE peer=%s AND record_type='claim' AND state='claimed' LIMIT 1", $claimTable, $row['peer']));
                if ($wpdb->last_error !== '' || $pendingClaim !== null) return false;
            }
            if ($row['record_type'] === 'intent' && $resolution === 'confirmed_not_sent') {
                $ids = json_decode((string) $row['payload'], true);
                if (!is_array($ids) || array_values($ids) !== $ids) return false;
                foreach ($ids as $id) if (!is_string($id) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id)) return false;
            }
            $table = self::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit sysop resolution with optimistic version check.
            $resolved = $wpdb->query($wpdb->prepare("UPDATE %i SET state='resolved',resolution=%s,resolution_note=%s,resolved_by=%d,version=version+1,updated_at=UTC_TIMESTAMP() WHERE record_id=%s AND version=%d AND (state<>'resolved' OR resolution IN ('do_not_retry','accepted_by_link_queue'))", $table, $resolution, sanitize_textarea_field($note), $userId, $recordId, $expectedVersion)) === 1;
            if ($resolved && $row['record_type'] === 'claim' && $resolution === 'retry_authorized') {
                // The spool record remains untouched; the worker may re-stage it after this explicit decision.
            }
            return $resolved;
        } finally {
            self::releaseOwner((string) $row['peer']);
        }
    }

    private static function insert(string $id, string $type, string $peer, string $session, int $sequence, string $frameId, string $state, string $payload): bool
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic unique record creation across PHP processes.
        $ok = $wpdb->insert($table, ['record_id'=>$id,'record_type'=>$type,'peer'=>$peer,'owner_session'=>$session,'sequence_no'=>$sequence,'frame_id'=>$frameId,'state'=>$state,'payload'=>$payload,'resolution'=>'','resolution_note'=>'','resolved_by'=>null,'created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]);
        if ($ok === 1) return true;
        if ($wpdb->last_error === '') return false;
        return false;
    }

    private static function get(string $id): ?array
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current worker state across processes.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE record_id=%s', $table, $id), ARRAY_A);
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot read FBB recovery state.');
        return is_array($row) ? $row : null;
    }

    private static function normalizePeer(string $peer): string
    {
        $peer = strtoupper(trim($peer));
        self::validatePeer($peer);
        return $peer;
    }
    private static function validatePeer(string $peer): void
    {
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', strtoupper(trim($peer)))) throw new InvalidArgumentException('Invalid FBB peer.');
    }
    private static function validateSession(string $session): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $session)) throw new InvalidArgumentException('Invalid FBB session.');
    }
    private static function validateFrameId(string $id): void
    {
        if (!preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id)) throw new InvalidArgumentException('Invalid FBB frame ID.');
    }
}
