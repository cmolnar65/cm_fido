<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Retire one interrupted receiver session without inferring its send outcome. */
final class CM_FIDO_FBB_Retire_Receiver
{
    public const RESOLUTION = 'retired_no_replay';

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

    /** A fresh supervised reverse owner can safely retire a proposal with no body bytes. */
    public static function retireUnstartedB2(string $peer, string $root): ?string
    {
        try {
            $state = CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peer, true);
            $proposal = self::unstartedB2($state, $peer);
            if ($proposal === null) return null;
            self::archive($peer, $state['pending_queue_ids'][0], $root, null,
                'A new receiver archived an interrupted B2 proposal with no payload.', 0, true);
            return $proposal['bid_key'];
        } catch (RuntimeException $error) {
            return null; // The ordinary reconciliation guard still applies.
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
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Lock the reviewed rows until the preview or atomic retirement finishes.
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('Cannot start the recovery transaction.');
            }
            $transaction = true;
            [$session, $rows, $frames, $missing] = self::review($peer, $frame, $root);
            $receiving = CM_FIDO_FBB_Recovery_DB::listReceivingBids(0, 0, $peer);
            $retainedBids = array_column($receiving, 'bid_key');
            if ($automatic) self::verifyUnstartedArchive($peer, $rows, array_keys($frames), $missing, $retainedBids);
            $archive = wp_json_encode(['spool' => $root, 'records' => $rows, 'frames' => $frames,
                'missing_frames' => $missing, 'receiving_bids_retained' => $retainedBids], JSON_THROW_ON_ERROR);
            if (!is_string($archive) || strlen($archive) > 8388608) {
                throw new RuntimeException('The retained session is too large to archive in one transaction.');
            }
            $token = hash('sha256', $archive);
            $archiveId = hash('sha256', "rx-retirement:$peer:$session");
            $apply = $confirmation !== null || $automatic;
            if ($apply) {
                if ($confirmation !== null && !hash_equals($token, $confirmation)) {
                    throw new RuntimeException('The receiver records or spool changed. Run a new preview.');
                }
                self::retire($peer, $session, $rows, $archiveId, $archive, $note, $actor);
                CM_FIDO_FBB_Recovery_DB::requireCleanStart($peer);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Commit the evidence archive and all resolutions together.
                if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer) || $wpdb->query('COMMIT') === false) {
                    throw new RuntimeException('Cannot commit the recovery transaction.');
                }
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
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- End a preview or roll back an incomplete retirement.
            if ($transaction) $wpdb->query('ROLLBACK');
            if (!$automatic) CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
        }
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

    private static function review(string $peer, string $anchor, string $spool): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and lock the peer's current receiver barriers across workers.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE peer=%s AND (
                (record_type='claim' AND state='claimed')
                OR (record_type='intent' AND (state='uncertain' OR resolution='do_not_retry'))
                OR (record_type='checkpoint' AND state<>'resolved')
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
            throw new RuntimeException(__('Select one open frame claim to identify the receiver session.', 'anything-goes-bbs'));
        }
        $session = $matches[0]['owner_session'];
        $ids = array_column($claims, 'frame_id');
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $session) || count($intents) > 1) {
            throw new RuntimeException(__('The receiver records need separate review before they can be archived together.', 'anything-goes-bbs'));
        }
        $intent = $intents[0] ?? null;
        if ($intent !== null) {
            self::checkIntent($intent, $peer, $session, $ids);
        }
        $frames = [];
        $missing = [];
        foreach ($claims as $claim) {
            $id = $claim['frame_id'];
            if ($claim['owner_session'] !== $session || $claim['resolution'] !== ''
                || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id) || $claim['record_id'] !== hash('sha256', 'claim:' . $id)) {
                throw new RuntimeException('Another session or a certified cleanup claim needs separate review.');
            }
            $bytes = self::readFrame($spool, $peer, $id, $intent === null);
            if ($bytes === null) {
                $missing[] = $id;
            } else {
                $frames[$id] = $bytes;
            }
        }
        foreach ($rows as $row) {
            if ($row['record_type'] === 'checkpoint') {
                self::checkCheckpoint($row, $peer, $ids, $intent['created_at'] ?? null);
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

    private static function checkCheckpoint(array $row, string $peer, array $ids, ?string $intentCreated): void
    {
        $state = json_decode($row['payload'], true);
        if ($row['record_id'] !== hash('sha256', 'checkpoint:' . $peer) || ($intentCreated !== null && $row['updated_at'] > $intentCreated)
            || ($state['peer'] ?? null) !== $peer || !is_string($state['phase'] ?? null)
            || !is_array($state['pending_queue_ids'] ?? null) || !is_array($state['safe_queue_ids'] ?? [])) {
            throw new RuntimeException('The current checkpoint cannot be associated with the selected receiver session.');
        }
        $references = array_merge($state['pending_queue_ids'], $state['safe_queue_ids'] ?? []);
        if ($intentCreated === null && $references === [] && empty($state['receiving']) && empty($state['proposals'])
            && empty($state['line_buffer']) && empty($state['binary_payload_base64'])) {
            return;
        }
        if (!$references || array_filter($references, 'is_string') !== $references || array_diff($references, $ids)) {
            throw new RuntimeException('The current checkpoint references unreviewed receiver data.');
        }
    }

    private static function readFrame(string $spool, string $peer, string $id, bool $allowMissing): ?string
    {
        $path = "$spool/$id.json";
        if ($allowMissing && !is_link($path) && !file_exists($path)) {
            $archive = "$spool/.quarantine";
            if (is_link($archive) || (file_exists($archive) && (!is_dir($archive) || !is_executable($archive)))) {
                throw new RuntimeException(__('WordPress cannot safely check the AX/IP archive for the staged frame.', 'anything-goes-bbs'));
            }
            $path = "$archive/$id.json";
            if (!is_link($path) && !file_exists($path)) {
                return null;
            }
        }
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('The original staged frame is missing or unsafe: ' . $id);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preserve the exact bytes of the bounded original local spool record.
        $bytes = @file_get_contents($path, false, null, 0, 65537);
        $record = is_string($bytes) ? json_decode($bytes, true) : null;
        if (!is_string($bytes) || strlen($bytes) > 65536 || ($record['peer_callsign'] ?? null) !== $peer
            || !is_string($record['frame_base64'] ?? null) || !base64_decode($record['frame_base64'], true)) {
            throw new RuntimeException('Cannot verify the original staged frame: ' . $id);
        }
        return base64_encode($bytes);
    }

    private static function retire(string $peer, string $session, array $rows, string $archiveId, string $archive, string $note, int $actor): void
    {
        global $wpdb;
        $table = CM_FIDO_FBB_Recovery_DB::table();
        $lock = CM_FIDO_FBB_Recovery_DB::ownerLockName($peer);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Preserve the complete evidence and audit data only on the connection holding the peer lock.
        $archived = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (record_id,record_type,peer,owner_session,state,payload,resolution,resolution_note,resolved_by,created_at,updated_at)
             SELECT %s,'rx_retirement',%s,%s,'resolved',%s,%s,%s,%d,UTC_TIMESTAMP(),UTC_TIMESTAMP()
             WHERE IS_USED_LOCK(%s)=CONNECTION_ID()",
            $table, $archiveId, $peer, $session, $archive, self::RESOLUTION, $note, $actor, $lock
        ));
        if ($archived !== 1) {
            throw new RuntimeException('Cannot preserve the receiver evidence. The hold remains in place.');
        }
        foreach ($rows as $row) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Resolve only the versioned receiver records in the evidence archive under the peer lock.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state='resolved',resolution=%s,resolution_note=%s,resolved_by=%d,version=version+1,updated_at=UTC_TIMESTAMP()
                 WHERE record_id=%s AND version=%d AND IS_USED_LOCK(%s)=CONNECTION_ID()",
                $table, self::RESOLUTION, $note, $actor, $row['record_id'], (int) $row['version'], $lock
            ));
            if ($updated !== 1) {
                throw new RuntimeException('A receiver record changed during retirement.');
            }
        }
    }
}
