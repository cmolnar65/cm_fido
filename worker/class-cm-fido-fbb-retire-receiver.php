<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Retire one interrupted receiver session without inferring its send outcome. */
final class CM_FIDO_FBB_Retire_Receiver
{
    public const RESOLUTION = 'retired_no_replay';
    public const FAILED_RECEIVE = 'receive_failed';

    public static function cli(array $args, array $options): void
    {
        if (!current_user_can('manage_options')) {
            WP_CLI::error('Run as a WordPress administrator using --user.');
        }
        try {
            $result = self::run($args[0], $args[1], $options['spool'] ?? CM_FIDO_AXIP_Inventory::ROOT,
                $options['apply'] ?? null, $options['note'] ?? '', get_current_user_id());
            WP_CLI::line(wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            WP_CLI::error($error->getMessage());
        }
    }

    public static function run(string $peer, string $frame, string $spool, ?string $confirmation, string $note, int $actor): array
    {
        $peer = strtoupper(trim($peer));
        $note = trim(sanitize_textarea_field($note));
        if ($actor < 1 || !user_can($actor, 'manage_options')) {
            throw new RuntimeException('FBB retirement requires a WordPress administrator.');
        }
        if (!preg_match('/\A[0-9]{14}-(?:[a-f0-9]{16})?\z/D', $frame)
            || ($confirmation !== null && (!preg_match('/\A[a-f0-9]{64}\z/D', $confirmation) || $note === '' || strlen($note) > 2000))) {
            throw new InvalidArgumentException('Supply a frame ID or UTC frame timestamp followed by a hyphen. Apply requires the preview token and an operator note.');
        }
        $root = realpath($spool);
        if ($root === false || $root === '/' || !is_dir($root) || !is_readable($root) || !is_executable($root)) {
            throw new RuntimeException('The AX/IP spool is unavailable. Specify the worker spool with --spool.');
        }
        return self::archive($peer, $frame, $root, $confirmation, $note, $actor);
    }

    /** A fresh owner never resumes another connection's input or replies. */
    public static function failAbandonedReceive(string $peer, string $root): ?array
    {
        global $wpdb;
        if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB owner lost.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find the abandoned receiver under the fresh peer lock.
        $frame = $wpdb->get_var($wpdb->prepare("SELECT frame_id FROM %i WHERE peer=%s AND record_type='claim' AND state='claimed' LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(), $peer));
        if ($wpdb->last_error !== '') throw new RuntimeException('Cannot identify the abandoned receiver.');
        if ($frame === null) return null;
        return self::archive($peer, $frame, $root, null, 'Abandoned FBB receive failed; allow a fresh peer offer.', 0, true);
    }

    public static function startFreshReceive(string $peer, string $root, callable $log): array
    {
        try {
            $failed = self::failAbandonedReceive($peer, $root);
            CM_FIDO_FBB_Recovery_DB::requireCleanStart($peer);
        } catch (Throwable $error) {
            CM_FIDO_FBB_Recovery_DB::holdReceiverRecords($peer);
            $log(['event'=>'packet_fbb_recovery_held_for_review', 'peer'=>$peer]);
            return [];
        }
        if ($failed === null) return [];
        $log(['event'=>'packet_fbb_abandoned_receive_failed', 'peer'=>$peer]);
        foreach ($failed['released_bids'] as $bid) $log(['event'=>'packet_fbb_receive_retry_allowed', 'peer'=>$peer, 'bid'=>$bid]);
        foreach ($failed['stored_bids'] as $bid) $log(['event'=>'packet_fbb_receive_storage_recovered', 'peer'=>$peer, 'bid'=>$bid]);
        return $failed['discard_frames'];
    }

    /** Recover persisted work for configured MAPs as the updated Port 1 worker starts. */
    public static function recoverConfiguredReceivers(array $peers, string $spool, callable $finish, callable $log): void
    {
        if (!$peers) return;
        global $wpdb;
        $bids = CM_FIDO_Packet_Bulletins::bids_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Discover only peers with recovery work and AX/IP-owned reservations.
        $pending = $wpdb->get_col($wpdb->prepare("SELECT peer FROM %i
            WHERE (record_type='claim' AND state='claimed') OR (record_type='checkpoint' AND state='current')
                OR (record_type='intent' AND (state='uncertain' OR (state='resolved' AND resolution='do_not_retry')))
            UNION SELECT source_map_peer FROM %i WHERE state='receiving' AND receiver_session<>''", CM_FIDO_FBB_Recovery_DB::table(), $bids));
        if ($wpdb->last_error !== '') {
            $log(['event'=>'packet_fbb_startup_recovery_deferred']);
            return;
        }
        foreach (array_intersect($peers, $pending) as $peer) {
            try {
                if (!CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) continue;
                try {
                    foreach (self::startFreshReceive($peer, $spool, $log) as $id => $digest) {
                        CM_FIDO_FBB_Recovery_DB::discardFailedFrame($spool, $id, $digest, $finish);
                    }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Repair orphaned reservations that never reached a checkpoint.
                    $orphans = $wpdb->get_col($wpdb->prepare("SELECT bid_key FROM %i WHERE source_map_peer=%s
                        AND state='receiving' AND receiver_session<>''", $bids, $peer));
                    if ($wpdb->last_error !== '') throw new RuntimeException('Cannot list orphaned AX/IP BIDs.');
                    foreach ($orphans as $bid) {
                        $result = CM_FIDO_FBB_Recovery_DB::takeOverReceivingBid($peer, null, $bid, '', '');
                        if ($result === 'released' || $result === 'duplicate_bid') {
                            $log(['event'=>$result === 'released' ? 'packet_fbb_receive_retry_allowed' : 'packet_fbb_receive_storage_recovered',
                                'peer'=>$peer, 'bid'=>$bid]);
                        }
                    }
                } finally {
                    CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
                }
            } catch (Throwable $error) {
                // A storage error for this peer should not keep the listener down.
                $log(['event'=>'packet_fbb_startup_recovery_deferred', 'peer'=>$peer]);
            }
        }
    }

    private static function archive(string $peer, string $frame, string $root, ?string $confirmation,
        string $note, int $actor, bool $automatic = false): array
    {
        if ($automatic) {
            if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) throw new RuntimeException('FBB owner lost.');
        } elseif (!CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) {
            throw new RuntimeException('The receiver owns this peer. Try during an idle period.');
        }
        global $wpdb;
        $transaction = false;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the reviewed rows until the preview or atomic retirement finishes.
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('Cannot start the recovery transaction.');
            }
            $transaction = true;
            [$session, $rows, $frames, $missing] = self::review($peer, $frame, $root, $automatic);
            if ($automatic) {
                $bids = self::failReservations($peer, $session, $rows);
                $metadata = wp_json_encode(['frames'=>array_keys($frames), 'missing_frames'=>$missing] + $bids, JSON_THROW_ON_ERROR);
                self::retire($peer, $session, $rows, hash('sha256', "rx-retirement:$peer:$session"), $metadata, $note, 0, $frames, $root);
                self::commit($peer);
                $transaction = false;
                return $bids + ['discard_frames'=>$frames];
            }
            $receiving = CM_FIDO_FBB_Recovery_DB::listReceivingBids(0, 0, $peer);
            $retainedBids = array_column($receiving, 'bid_key');
            $archive = wp_json_encode(['spool' => $root, 'records' => $rows, 'frames' => $frames,
                'missing_frames' => $missing, 'receiving_bids_retained' => $retainedBids], JSON_THROW_ON_ERROR);
            if (!is_string($archive) || strlen($archive) > 8388608) {
                throw new RuntimeException('The retained session is too large to archive in one transaction.');
            }
            $token = hash('sha256', $archive);
            $archiveId = hash('sha256', "rx-retirement:$peer:$session");
            $apply = $confirmation !== null;
            if ($apply) {
                if (!hash_equals($token, $confirmation)) {
                    throw new RuntimeException('The receiver records or spool changed. Run a new preview.');
                }
                self::retire($peer, $session, $rows, $archiveId, $archive, $note, $actor);
                self::commit($peer);
                $transaction = false;
            }
            return [
                'action' => $apply ? 'retired' : 'preview',
                'peer' => $peer,
                'session' => $session,
                'reviewed_records' => array_map(static fn(array $row): array => array_intersect_key($row,
                    array_flip(['record_id', 'record_type', 'frame_id', 'sequence_no', 'state', 'version', 'updated_at'])), $rows),
                'preserved_frames' => array_keys($frames),
                'missing_frames' => $missing,
                'receiving_bids_retained' => $retainedBids,
                'archive_id' => $archiveId,
                'preview_token' => $token,
            ];
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- End a preview or roll back an incomplete retirement.
            if ($transaction) $wpdb->query('ROLLBACK');
            if (!$automatic) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
        }
    }

    private static function commit(string $peer): void
    {
        global $wpdb;
        CM_FIDO_FBB_Recovery_DB::requireCleanStart($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit the receiver, BID and frame decisions together.
        if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer) || $wpdb->query('COMMIT') === false) {
            throw new RuntimeException('Cannot commit the recovery transaction.');
        }
    }

    /** Release only accepted offers from this checkpoint with no completed storage. */
    private static function failReservations(string $peer, string $session, array $rows): array
    {
        global $wpdb;
        $proposals = [];
        foreach ($rows as $row) {
            if ($row['record_type'] !== 'checkpoint') continue;
            $state = json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR);
            $proposals = $state['proposals'] ?? [];
            if (!is_array($proposals) || count($proposals) > 5) throw new RuntimeException('Invalid abandoned FBB proposals.');
        }
        $candidates = [];
        foreach ($proposals as $proposal) {
            if (($proposal['accepted'] ?? false) !== true || empty($proposal['bid_key'])) continue;
            $bid = $proposal['bid_key'];
            if (!is_string($bid) || strlen($bid) > 12 || $bid !== strtoupper($bid) || preg_match('/[\x00-\x20\x7f@]/', $bid)) {
                throw new RuntimeException('Invalid abandoned FBB BID.');
            }
            $candidates[$bid] = true;
        }
        $table = CM_FIDO_Packet_Bulletins::bids_table();
        $released = $storedBids = [];
        ksort($candidates, SORT_STRING);
        foreach (array_keys($candidates) as $bid) {
            $bid = (string) $bid;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Protect the reservation until its storage and the receiver state are reconciled.
            $row = $wpdb->get_row($wpdb->prepare('SELECT source_map_peer,state,storage_type,storage_id,receiver_session FROM %i WHERE bid_key=%s FOR UPDATE', $table, $bid), ARRAY_A);
            if ($wpdb->last_error !== '') throw new RuntimeException('Cannot verify the abandoned FBB reservation.');
            if (($row['source_map_peer'] ?? '') !== $peer || $row['state'] !== 'receiving') continue;
            if ($row['receiver_session'] !== '' && $row['receiver_session'] !== $session) continue;
            if ($row['storage_type'] !== 'incoming' || $row['storage_id'] !== null) throw new RuntimeException('Invalid abandoned FBB reservation.');
            $stored = CM_FIDO_FBB_Recovery_DB::findStoredBid($bid);
            if ($stored === false || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) {
                throw new RuntimeException('Cannot verify completed FBB storage.');
            }
            $match = ['bid_key'=>$bid] + $row;
            if ($stored === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drop only the locked, empty reservation so the peer can offer it again.
                if ($wpdb->delete($table, $match) !== 1) throw new RuntimeException('Cannot release the abandoned FBB reservation.');
                $released[] = $bid;
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep duplicate detection for an already stored message.
                if ($wpdb->update($table, ['state'=>'stored', 'storage_type'=>$stored['type'], 'storage_id'=>$stored['id'],
                    'updated_at'=>gmdate('Y-m-d H:i:s')], $match) !== 1) throw new RuntimeException('Cannot reconcile completed FBB storage.');
                $storedBids[] = $bid;
            }
        }
        return ['released_bids'=>$released, 'stored_bids'=>$storedBids];
    }

    private static function unstartedB2(?array $state, string $peer): ?array
    {
        $proposal = $state['current_proposal'] ?? null;
        $pending = $state['pending_queue_ids'] ?? null;
        if (($state['peer'] ?? null) !== $peer || ($state['phase'] ?? null) !== 'receiving'
            || ($state['receiving'] ?? null) !== true || ($state['binary_header_received'] ?? null) !== false
            || ($state['receive_index'] ?? null) !== 0 || ($state['accepted_indexes'] ?? null) !== [0]
            || !is_array($pending) || empty($pending) || array_values($pending) !== $pending
            || array_filter($pending, 'is_string') !== $pending
            || !is_array($proposal) || ($state['proposals'] ?? null) !== [$proposal]
            || ($proposal['accepted'] ?? null) !== true || ($proposal['format'] ?? null) !== 'FC'
            || ($proposal['type'] ?? null) !== 'B2' || !is_string($proposal['bid_key'] ?? null)
            || !is_int($proposal['uncompressed_size'] ?? null) || !is_int($proposal['compressed_size'] ?? null)
            || !empty($proposal['restart_offset']) || !empty($state['safe_queue_ids'])) {
            return null;
        }
        foreach (['line_buffer', 'record_buffer_base64', 'binary_payload_base64', 'current_message_base64',
            'binary_title', 'binary_checksum', 'restart_header'] as $field) {
            if (!empty($state[$field])) return null;
        }
        return $proposal;
    }

    private static function verifyUnstartedArchive(string $peer, array $rows, array $frames, array $missing, array $bids): array
    {
        $checkpoint = null;
        foreach ($rows as $row) {
            if (($row['record_type'] ?? null) === 'intent') throw new RuntimeException('An unresolved send needs review.');
            if (($row['record_type'] ?? null) === 'checkpoint' && is_string($row['payload'] ?? null)) {
                $checkpoint = json_decode($row['payload'], true);
            }
        }
        $proposal = is_array($checkpoint) ? self::unstartedB2($checkpoint, $peer) : null;
        if ($proposal === null || $missing || !in_array($proposal['bid_key'], $bids, true)) {
            throw new RuntimeException('The receiver has data beyond an unstarted B2 proposal.');
        }
        $pending = $checkpoint['pending_queue_ids'];
        sort($pending, SORT_STRING);
        sort($frames, SORT_STRING);
        if ($pending !== $frames) throw new RuntimeException('The archive does not cover the exact B2 proposal frames.');
        return $proposal;
    }

    /** Use a preserved, exact proposal to reattach the existing receiving BID to its source peer. */
    public static function canResumeB2(string $peer, array $proposal): bool
    {
        if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) return false;
        global $wpdb;
        $bid = $proposal['bid_key'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the exact reservation before accepting a fresh offer.
        $reservation = $wpdb->get_row($wpdb->prepare(
            "SELECT state, storage_type, storage_id, source_map_peer, received_at FROM %i WHERE bid_key=%s",
            CM_FIDO_Packet_Bulletins::bids_table(), $bid
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || ($reservation['state'] ?? null) !== 'receiving'
            || $reservation['storage_type'] !== 'incoming' || $reservation['storage_id'] !== null
            || $reservation['source_map_peer'] !== $peer) return false;

        // A retirement contains a JSON checkpoint string. Search for its encoded BID field, then verify the archive itself.
        $lookup = substr(wp_json_encode('"bid_key":"' . $bid . '"', JSON_THROW_ON_ERROR), 1, -1);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the most recent possible archive for this reservation and peer.
        $payload = $wpdb->get_var($wpdb->prepare(
            "SELECT payload FROM %i WHERE peer=%s AND record_type='rx_retirement' AND state='resolved'
            AND resolution=%s AND created_at >= %s AND payload LIKE %s ORDER BY created_at DESC, record_id DESC LIMIT 1",
            CM_FIDO_FBB_Recovery_DB::table(), $peer, self::RESOLUTION, $reservation['received_at'], '%' . $wpdb->esc_like($lookup) . '%'
        ));
        if ($wpdb->last_error !== '' || !is_string($payload)) return false;
        $archive = json_decode($payload, true);
        if (!is_array($archive['frames'] ?? null) || !is_array($archive['records'] ?? null)
            || !is_array($archive['missing_frames'] ?? null) || !is_array($archive['receiving_bids_retained'] ?? null)) return false;
        try {
            $previous = self::verifyUnstartedArchive($peer, $archive['records'], array_keys($archive['frames']),
                $archive['missing_frames'], $archive['receiving_bids_retained']);
        } catch (RuntimeException $error) {
            return false;
        }
        foreach (['bid_key', 'uncompressed_size', 'compressed_size'] as $field) {
            if ($proposal[$field] !== $previous[$field]) return false;
        }
        return CM_FIDO_FBB_Recovery_DB::findStoredBid($bid) === null && CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer);
    }

    private static function review(string $peer, string $anchor, string $spool, bool $automatic): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and lock the peer's current receiver barriers across workers.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE peer=%s AND (
                (record_type='claim' AND state='claimed')
                OR (record_type='intent' AND (state='uncertain' OR (state='resolved' AND resolution='do_not_retry')))
                OR (record_type='checkpoint' AND state NOT IN ('resolved','held'))
            ) ORDER BY record_id LIMIT 259 FOR UPDATE",
            CM_FIDO_FBB_Recovery_DB::table(), $peer
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows) || count($rows) >= 259) {
            throw new RuntimeException('Cannot review the receiver records as one bounded transaction.');
        }
        $claims = array_values(array_filter($rows, static fn(array $row): bool => $row['record_type'] === 'claim'));
        $matches = array_values(array_filter($claims, static fn(array $row): bool => str_starts_with($row['frame_id'], $anchor)));
        $intents = array_values(array_filter($rows, static fn(array $row): bool => $row['record_type'] === 'intent'));
        if (count($matches) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep CLI errors plain. The recovery page escapes messages at display time.
            throw new RuntimeException(__('Select one open frame claim to identify the receiver session.', 'anything-goes-bbs'));
        }
        $session = $matches[0]['owner_session'];
        $ids = array_column($claims, 'frame_id');
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $session) || count($intents) > 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep CLI errors plain. The recovery page escapes messages at display time.
            throw new RuntimeException(__('The receiver records need separate review before they can be archived together.', 'anything-goes-bbs'));
        }
        $intent = $intents[0] ?? null;
        if ($intent !== null) {
            if ($automatic && $intent['resolution'] === 'do_not_retry') throw new RuntimeException('The receiver has an operator hold.');
            self::checkIntent($intent, $peer, $session, $ids);
        }
        $frames = [];
        $missing = [];
        foreach ($claims as $claim) {
            $id = $claim['frame_id'];
            if ($claim['owner_session'] !== $session || ($claim['resolution'] !== '' && (!$automatic || $claim['resolution'] !== 'cleanup_ready'))
                || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id) || $claim['record_id'] !== hash('sha256', 'claim:' . $id)) {
                throw new RuntimeException('Another session or a certified cleanup claim needs separate review.');
            }
            $bytes = self::readFrame($spool, $peer, $id, $automatic || $intent === null, $automatic);
            if ($bytes === null) {
                $missing[] = $id;
            } else {
                $frames[$id] = $bytes;
            }
        }
        foreach ($rows as $row) {
            if ($row['record_type'] === 'checkpoint') {
                self::checkCheckpoint($row, $peer, $ids, $intent['created_at'] ?? null, $automatic ? $session : null);
            }
        }
        return [$session, $rows, $frames, $missing];
    }

    private static function checkIntent(array $intent, string $peer, string $session, array $ids): void
    {
        $expectedId = hash('sha256', "intent:$peer:$session:" . $intent['sequence_no']);
        if ($intent['owner_session'] !== $session || $intent['record_id'] !== $expectedId) {
            throw new RuntimeException('The send intent and selected claim do not belong to the same receiver session.');
        }
        $intentFrames = json_decode($intent['payload']);
        if (!is_array($intentFrames) || array_values($intentFrames) !== $intentFrames
            || array_filter($intentFrames, 'is_string') !== $intentFrames) {
            throw new RuntimeException('The send intent has an invalid frame list.');
        }
        sort($ids, SORT_STRING);
        sort($intentFrames, SORT_STRING);
        if ($intentFrames !== $ids) {
            throw new RuntimeException('The send intent must identify the exact set of unresolved frame claims.');
        }
    }

    private static function checkCheckpoint(array $row, string $peer, array $ids, ?string $intentCreated, ?string $session): void
    {
        $state = json_decode($row['payload'], true);
        if ($row['record_id'] !== hash('sha256', 'checkpoint:' . $peer) || ($intentCreated !== null && $row['updated_at'] > $intentCreated)
            || ($state['peer'] ?? null) !== $peer || !is_string($state['phase'] ?? null)
            || !is_array($state['pending_queue_ids'] ?? null) || !is_array($state['safe_queue_ids'] ?? [])) {
            throw new RuntimeException('The current checkpoint cannot be associated with the selected receiver session.');
        }
        $references = array_merge($state['pending_queue_ids'], $state['safe_queue_ids'] ?? []);
        $hasPartialInput = $state['pending_queue_ids'] || !empty($state['receiving']) || !empty($state['proposals'])
            || !empty($state['line_buffer']) || !empty($state['binary_payload_base64'])
            || !empty($state['record_buffer_base64']) || !empty($state['current_message_base64']);
        // A crash after the first claim can leave the previous, completed
        // exchange's checkpoint behind without any of its partial input.
        if ($intentCreated === null && !$hasPartialInput && ($references === [] || $session !== null)) {
            return;
        }
        if (!$references || array_filter($references, 'is_string') !== $references) {
            throw new RuntimeException('The current checkpoint references unreviewed receiver data.');
        }
        foreach (array_diff($references, $ids) as $id) {
            if ($session === null || !CM_FIDO_FBB_Recovery_DB::hasCompletedClaim($peer, $session, $id)) {
                throw new RuntimeException('The current checkpoint references unreviewed receiver data.');
            }
        }
    }

    private static function readFrame(string $spool, string $peer, string $id, bool $allowMissing, bool $digestOnly): ?string
    {
        $path = "$spool/$id.json";
        if ($allowMissing && !is_link($path) && !file_exists($path)) {
            if ($digestOnly) return null;
            $archive = "$spool/.quarantine";
            if (is_link($archive) || (file_exists($archive) && (!is_dir($archive) || !is_executable($archive)))) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep CLI errors plain. The recovery page escapes messages at display time.
                throw new RuntimeException(__('WordPress cannot safely check the AX/IP archive for the staged frame.', 'anything-goes-bbs'));
            }
            $path = "$archive/$id.json";
            if (!is_link($path) && !file_exists($path)) {
                return null;
            }
        }
        if (is_link($path) || !is_file($path)) {
            if ($digestOnly) return null;
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Frame ID passed strict timestamp and hex validation. Escape only at HTML output.
            throw new RuntimeException('The original staged frame is missing or unsafe: ' . $id);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preserve the exact bytes of the bounded original local spool record.
        $bytes = @file_get_contents($path, false, null, 0, 65537);
        $record = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_string($bytes) || strlen($bytes) > 65536 || ($record['peer_callsign'] ?? null) !== $peer
            || !is_string($record['frame_base64'] ?? null) || !base64_decode($record['frame_base64'], true)) {
            if ($digestOnly) return null;
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Frame ID passed strict timestamp and hex validation. Escape only at HTML output.
            throw new RuntimeException('Cannot verify the original staged frame: ' . $id);
        }
        return $digestOnly ? hash('sha256', $bytes) : base64_encode($bytes);
    }

    private static function retire(string $peer, string $session, array $rows, string $archiveId, string $archive,
        string $note, int $actor, array $frames = [], string $spool = ''): void
    {
        global $wpdb;
        $table = CM_FIDO_FBB_Recovery_DB::table();
        $lock = CM_FIDO_FBB_Recovery_DB::ownerLockName($peer);
        $resolution = $actor === 0 ? self::FAILED_RECEIVE : self::RESOLUTION;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve the complete evidence and audit data only on the connection holding the peer lock.
        $archived = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (record_id,record_type,peer,owner_session,state,payload,resolution,resolution_note,resolved_by,created_at,updated_at)
             SELECT %s,'rx_retirement',%s,%s,'resolved',%s,%s,%s,%d,UTC_TIMESTAMP(),UTC_TIMESTAMP()
             WHERE IS_USED_LOCK(%s)=CONNECTION_ID()",
            $table, $archiveId, $peer, $session, $archive, $resolution, $note, $actor, $lock
        ));
        if ($archived !== 1) {
            throw new RuntimeException('Cannot preserve the receiver evidence. The hold remains in place.');
        }
        foreach ($rows as $row) {
            $payload = $row['payload'];
            if ($actor === 0 && $row['record_type'] === 'checkpoint') $payload = '{}';
            if ($actor === 0 && isset($frames[$row['frame_id']])) {
                $payload = wp_json_encode(['spool'=>hash('sha256', $spool), 'digest'=>$frames[$row['frame_id']]], JSON_THROW_ON_ERROR);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Resolve only the versioned receiver records in the evidence archive under the peer lock.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state='resolved',resolution=%s,resolution_note=%s,resolved_by=%d,payload=%s,version=version+1,updated_at=UTC_TIMESTAMP()
                 WHERE record_id=%s AND version=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",
                $table, $resolution, $note, $actor, $payload, $row['record_id'], (int) $row['version'], $lock
            ));
            if ($updated !== 1) {
                throw new RuntimeException('A receiver record changed during retirement.');
            }
        }
    }
}
