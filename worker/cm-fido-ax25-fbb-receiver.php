<?php
declare(strict_types=1);

/**
 * Receive uncompressed FBB message blocks carried in AX.25 connected-mode I frames.
 *
 * This is intentionally a receive-only, FBB-basic implementation. It advertises
 * F (blocked ASCII forwarding), but never advertises compressed B/B1/B2 support.
 * Completed B messages are staged for the later toss/validation phase; P and T
 * messages are held privately for their future handlers.
 */
final class CM_FIDO_AX25_FBB_Receiver
{
    private const MAX_PROPOSALS = 5;
    private const MAX_MESSAGE_BYTES = 1048576;
    private const MAX_SESSION_BYTES = 2097152;

    private $localCall;
    private $bbsName;
    private $sessionDirectory;
    private $sessions = [];
    private $log;
    private $sendText;

    public function __construct(string $localCall, string $spoolDirectory, callable $sendText, callable $log)
    {
        $this->localCall = self::normalizeCall($localCall);
        $this->bbsName = self::baseCall($this->localCall);
        $this->sessionDirectory = rtrim($spoolDirectory, '/') . '/.fbb-sessions';
        $this->sendText = $sendText;
        $this->log = $log;
        if (!is_dir($this->sessionDirectory)) {
            @mkdir($this->sessionDirectory, 0750, true);
        }
        if (is_dir($this->sessionDirectory)) {
            @chmod($this->sessionDirectory, 0750);
        }
    }

    /**
     * Consume one in-sequence PID 0xF0 information field.
     *
     * Return spool IDs only after their bytes are durably represented by the
     * session file or database. Unknown applications remain in the AX/IP spool.
     */
    public function handleInformation(string $peerCall, string $information, string $queueId): array
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || $information === '' || !class_exists('wpdb')) {
            return [];
        }
        $state = $this->loadSession($peerCall);
        $state['peer'] = $peerCall;
        $state['updated_at'] = gmdate('c');
        $state['handled'] = !empty($state['active']);
        $state['safe_queue_ids'] = [];
        $previousBuffer = base64_decode((string) ($state['line_buffer'] ?? ''), true);
        if (!is_string($previousBuffer)) {
            $previousBuffer = '';
        }
        if (empty($state['active']) && !self::couldStartSession($previousBuffer . $information)) {
            return [];
        }
        $state['pending_queue_ids'][] = $queueId;
        if (!empty($state['receiving'])) {
            $this->consumeMessageBytes($state, $information, $peerCall);
        } else {
            $this->consumeCommandBytes($state, $information, $peerCall);
        }

        if (empty($state['receiving']) && empty($state['proposals'])) {
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
        }

        if (empty($state['active']) && empty($state['handled'])) {
            return [];
        }
        if (!$this->saveSession($peerCall, $state)) {
            ($this->log)(['event' => 'packet_fbb_session_persist_failed', 'peer' => $peerCall]);
            return [];
        }
        $safe = array_values(array_unique(array_filter((array) ($state['safe_queue_ids'] ?? []), 'is_string')));
        $state['pending_queue_ids'] = array_values(array_diff((array) ($state['pending_queue_ids'] ?? []), $safe));
        if ($safe !== []) {
            $this->saveSession($peerCall, $state);
        }
        return $safe;
    }

    private function consumeCommandBytes(array &$state, string $bytes, string $peerCall): void
    {
        $buffer = base64_decode((string) ($state['line_buffer'] ?? ''), true);
        if (!is_string($buffer)) {
            $buffer = '';
        }
        $buffer .= $bytes;
        if (strlen($buffer) > self::MAX_SESSION_BYTES) {
            ($this->log)(['event' => 'packet_fbb_session_rejected', 'peer' => $peerCall, 'reason' => 'command_buffer_limit']);
            $this->sendLine($peerCall, "FQ\r");
            $state = $this->emptySession($peerCall);
            return;
        }
        $recognized = !empty($state['active']);
        while (($position = strcspn($buffer, "\r\n")) < strlen($buffer)) {
            $line = substr($buffer, 0, $position);
            $delimiter = $buffer[$position];
            $buffer = substr($buffer, $position + 1);
            if ($delimiter === "\r" && isset($buffer[0]) && $buffer[0] === "\n") {
                $buffer = substr($buffer, 1);
            }
            $line = rtrim($line, "\0");
            if ($line === '') {
                continue;
            }
            if (preg_match('/^BBS$/i', trim($line))) {
                $recognized = true;
                $state['active'] = true;
                $state['greeted'] = true;
                $state['phase'] = 'fbb';
                $this->sendGreeting($peerCall);
                ($this->log)(['event' => 'packet_fbb_bbs_entered', 'peer' => $peerCall]);
                continue;
            }
            if (preg_match('/^\[[^\]\r\n]{1,120}\]$/', trim($line))) {
                $recognized = true;
                $state['active'] = true;
                $state['phase'] = 'fbb';
                if (empty($state['greeted'])) {
                    $state['greeted'] = true;
                    $this->sendGreeting($peerCall);
                }
                $state['remote_sid'] = substr(trim($line), 1, -1);
                ($this->log)(['event' => 'packet_fbb_sid_received', 'peer' => $peerCall]);
                continue;
            }
            if (preg_match('/^(?:FA|FB|FC|FF|FQ|FS)(?:\s|$)|^F>(?:\s|[0-9A-Fa-f]{1,4}$|$)/i', $line)) {
                $recognized = true;
                $state['active'] = true;
                $state['phase'] = 'fbb';
                if (empty($state['greeted'])) {
                    $state['greeted'] = true;
                    $this->sendGreeting($peerCall);
                }
                $this->consumeFbbLine($state, $line, $peerCall);
                continue;
            }
            if (!empty($state['active'])) {
                // Ignore harmless human-readable greeting text between the SID
                // and the first FBB command, as BPQ does before its prompt.
                continue;
            }
            // Do not claim arbitrary connected-mode text as packet mail.
            $recognized = false;
        }
        $state['line_buffer'] = base64_encode($buffer);
        if ($recognized || !empty($state['active']) || self::couldStartSession($buffer)) {
            $state['active'] = !empty($state['active']) || $recognized || self::couldStartSession($buffer);
            $state['handled'] = true;
        }
    }

    private function consumeFbbLine(array &$state, string $line, string $peerCall): void
    {
        $trimmed = trim($line);
        if (preg_match('/^F(?:B|A|C)\s/i', $trimmed) && count((array) ($state['proposals'] ?? [])) >= self::MAX_PROPOSALS) {
            ($this->log)(['event' => 'packet_fbb_proposal_limit_exceeded', 'peer' => $peerCall]);
            $this->releaseReservations((array) ($state['proposals'] ?? []));
            $this->sendLine($peerCall, "FQ\r");
            $state['proposals'] = [];
            $state['proposal_checksum'] = 0;
            $state['active'] = false;
            return;
        }
        if (preg_match('/^F[AB]\s/i', $trimmed)) {
            $this->addProposal($state, $trimmed, $peerCall);
            return;
        }
        if (preg_match('/^FC\s/i', $trimmed)) {
            // Compressed proposals are explicitly not advertised yet. Reject
            // them per proposal instead of misreading binary data as text.
            $state['proposal_checksum'] = ((int) ($state['proposal_checksum'] ?? 0) + array_sum(array_values(unpack('C*', $line . "\r")))) & 0xFF;
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'reason' => 'compression_not_advertised'];
            ($this->log)(['event' => 'packet_fbb_compressed_proposal_rejected', 'peer' => $peerCall]);
            return;
        }
        if (preg_match('/^F>/', $trimmed)) {
            $this->finishProposalBlock($state, $trimmed, $peerCall);
            return;
        }
        if (strcasecmp($trimmed, 'FF') === 0) {
            $this->sendLine($peerCall, "FQ\r");
            ($this->log)(['event' => 'packet_fbb_remote_finished', 'peer' => $peerCall]);
            $state['active'] = false;
            $state['phase'] = 'complete';
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
            $state['proposals'] = [];
            return;
        }
        if (strcasecmp($trimmed, 'FQ') === 0) {
            $state['active'] = false;
            $state['phase'] = 'complete';
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
            ($this->log)(['event' => 'packet_fbb_remote_quit', 'peer' => $peerCall]);
            return;
        }
        if (preg_match('/^FS\s+/i', $trimmed)) {
            ($this->log)(['event' => 'packet_fbb_reply_unexpected', 'peer' => $peerCall]);
        }
    }

    private function addProposal(array &$state, string $line, string $peerCall): void
    {
        $state['proposal_checksum'] = ((int) ($state['proposal_checksum'] ?? 0) + array_sum(array_values(unpack('C*', $line . "\r")))) & 0xFF;
        $parts = preg_split('/\s+/', trim($line));
        if (!is_array($parts) || !in_array(count($parts), [6, 7], true) || !in_array(strtoupper((string) $parts[0]), ['FA', 'FB'], true)) {
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'reason' => 'invalid_proposal'];
            ($this->log)(['event' => 'packet_fbb_proposal_rejected', 'peer' => $peerCall, 'reason' => 'invalid_proposal']);
            return;
        }
        if (count($parts) === 6) {
            [, $type, $from, $at, $to, $sizeText] = $parts;
            $bid = '';
        } else {
            [, $type, $from, $at, $to, $bid, $sizeText] = $parts;
        }
        $type = strtoupper((string) $type);
        $bidKey = in_array(trim((string) $bid), ['', '-'], true) ? '' : self::canonicalBid((string) $bid);
        $size = ctype_digit((string) $sizeText) ? (int) $sizeText : -1;
        $missingBidBulletin = $type === 'B' && $bidKey === '';
        if (!in_array($type, ['B', 'P', 'T'], true)
            || ($bidKey === '' && !$missingBidBulletin)
            || strlen((string) $from) > 6
            || strlen((string) $at) > 40
            || strlen((string) $to) > 6
            || strlen((string) $bid) > 12
            || $size < 0
            || $size > self::MAX_MESSAGE_BYTES) {
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'reason' => $bidKey === '' ? 'missing_bid' : 'invalid_proposal'];
            ($this->log)(['event' => $bidKey === '' ? 'packet_fbb_missing_bid_rejected' : 'packet_fbb_proposal_rejected', 'peer' => $peerCall, 'message_type' => $type]);
            return;
        }
        if ($bidKey !== '' && !$this->reserveBid($bidKey, $type, $peerCall, (string) $from)) {
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'bid_key' => $bidKey, 'reason' => 'duplicate_bid'];
            $this->recordEvent($bidKey, $type, 'duplicate_rejected', $peerCall, (string) $from, 'Duplicate BID refused at proposal.');
            ($this->log)(['event' => 'packet_fbb_duplicate_rejected', 'peer' => $peerCall, 'message_type' => $type, 'bid' => $bidKey]);
            return;
        }
        $state['proposals'][] = [
            'accepted' => true,
            'mark' => '+',
            'type' => $type,
            'from' => self::limit((string) $from, 128),
            'at' => self::limit((string) $at, 255),
            'to' => self::limit((string) $to, 128),
            'bid_key' => $bidKey,
            'size' => $size,
        ];
        $event = ['event' => 'packet_fbb_proposal_accepted', 'peer' => $peerCall, 'message_type' => $type];
        if ($bidKey !== '') {
            $event['bid'] = $bidKey;
        }
        ($this->log)($event);
    }

    private function finishProposalBlock(array &$state, string $line, string $peerCall): void
    {
        $proposals = array_values((array) ($state['proposals'] ?? []));
        if ($proposals === []) {
            $this->sendLine($peerCall, "FS \r");
            return;
        }
        $reply = '';
        $accepted = [];
        foreach ($proposals as $index => $proposal) {
            $mark = (string) ($proposal['mark'] ?? '-');
            $reply .= $mark;
            if (!empty($proposal['accepted'])) {
                $accepted[] = $index;
            }
        }
        $checksum = trim(substr($line, 2));
        if ($checksum !== '' && !preg_match('/^[0-9A-Fa-f]{1,4}$/', $checksum)) {
            ($this->log)(['event' => 'packet_fbb_bad_checksum_field', 'peer' => $peerCall]);
            $this->releaseReservations($proposals);
            $this->sendLine($peerCall, "FQ\r");
            $state['proposals'] = [];
            $state['proposal_checksum'] = 0;
            $state['active'] = false;
            return;
        }
        if ($checksum !== '' && (((int) ($state['proposal_checksum'] ?? 0) + hexdec($checksum)) & 0xFF) !== 0) {
            ($this->log)(['event' => 'packet_fbb_proposal_checksum_failed', 'peer' => $peerCall]);
            $this->releaseReservations($proposals);
            $this->sendLine($peerCall, "FQ\r");
            $state['proposals'] = [];
            $state['proposal_checksum'] = 0;
            $state['active'] = false;
            return;
        }
        $this->sendLine($peerCall, 'FS ' . $reply . "\r");
        if ($accepted === []) {
            $state['proposals'] = [];
            $state['proposal_checksum'] = 0;
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
            $state['phase'] = 'fbb';
            return;
        }
        $state['accepted_indexes'] = $accepted;
        $state['receive_index'] = 0;
        $state['proposal_checksum'] = 0;
        $this->startNextMessage($state);
        ($this->log)(['event' => 'packet_fbb_proposal_block_accepted', 'peer' => $peerCall, 'accepted_count' => count($accepted), 'proposal_count' => count($proposals)]);
    }

    private function startNextMessage(array &$state): void
    {
        $indexes = (array) ($state['accepted_indexes'] ?? []);
        $index = (int) ($state['receive_index'] ?? 0);
        if (!isset($indexes[$index])) {
            $state['receiving'] = false;
            $state['current_message'] = '';
            $state['proposals'] = [];
            $state['accepted_indexes'] = [];
            $state['receive_index'] = 0;
            $state['phase'] = 'fbb';
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
            $this->sendLine((string) ($state['peer'] ?? ''), "FF\r");
            return;
        }
        $state['current_proposal'] = $state['proposals'][$indexes[$index]] ?? [];
        $state['current_message'] = '';
        $state['receiving'] = true;
        $state['phase'] = 'receiving';
    }

    private function consumeMessageBytes(array &$state, string $bytes, string $peerCall): void
    {
        $message = (string) ($state['current_message'] ?? '') . $bytes;
        while (($terminator = strpos($message, "\x1A")) !== false && !empty($state['receiving'])) {
            $complete = substr($message, 0, $terminator + 1);
            $message = substr($message, $terminator + 1);
            if (!$this->storeCompletedMessage((array) ($state['current_proposal'] ?? []), $complete, $peerCall)) {
                $state['current_message'] = $complete . $message;
                $state['receiving'] = true;
                ($this->log)(['event' => 'packet_fbb_message_store_failed', 'peer' => $peerCall, 'message_type' => (string) (($state['current_proposal']['type'] ?? ''))]);
                return;
            }
            $state['receive_index'] = (int) ($state['receive_index'] ?? 0) + 1;
            $this->startNextMessage($state);
        }
        if (!empty($state['receiving'])) {
            $proposedSize = (int) (($state['current_proposal']['size'] ?? 0));
            $messageLimit = min(self::MAX_MESSAGE_BYTES, max(1024, $proposedSize + 1024));
            if (strlen($message) > $messageLimit) {
                ($this->log)(['event' => 'packet_fbb_message_too_large', 'peer' => $peerCall]);
                $this->sendLine($peerCall, "FQ\r");
                $state = $this->emptySession($peerCall);
                return;
            }
            $state['current_message'] = $message;
        } elseif ($message !== '') {
            $this->consumeCommandBytes($state, $message, $peerCall);
        }
    }

    private function storeCompletedMessage(array $proposal, string $rawMessage, string $peerCall): bool
    {
        global $wpdb;
        $bidKey = (string) ($proposal['bid_key'] ?? '');
        $type = strtoupper((string) ($proposal['type'] ?? ''));
        if (!in_array($type, ['B', 'P', 'T'], true)) {
            return false;
        }
        if ($bidKey === '') {
            if ($type !== 'B') {
                return false;
            }
            [$subject, $body] = self::splitSubject($rawMessage);
            $quarantined = $wpdb->insert(CM_FIDO_Packet_Bulletins::quarantine_table(), [
                'message_type' => $type,
                'bid' => '',
                'area_tag' => self::limit((string) ($proposal['to'] ?? ''), 64),
                'reason' => 'missing_bid',
                'detail' => 'Bulletin received without a BID; it was quarantined and must not create an area.',
                'message_metadata' => wp_json_encode([
                    'from' => (string) ($proposal['from'] ?? ''),
                    'to' => (string) ($proposal['to'] ?? ''),
                    'at' => (string) ($proposal['at'] ?? ''),
                    'subject' => $subject,
                    'source_map_peer' => $peerCall,
                ]),
                'raw_headers' => self::extractHeaderText($body),
                'raw_message' => $rawMessage,
                'source_map_peer' => $peerCall,
                'source_bbs' => self::limit((string) ($proposal['from'] ?? ''), 32),
                'received_at' => current_time('mysql', true),
            ]);
            if ($quarantined !== 1) {
                return false;
            }
            $this->recordEvent('', $type, 'missing_bid_quarantined', $peerCall, (string) ($proposal['from'] ?? ''), 'Bulletin without a BID stored in quarantine.');
            ($this->log)(['event' => 'packet_fbb_missing_bid_quarantined', 'peer' => $peerCall, 'message_type' => $type]);
            return true;
        }
        [$subject, $body] = self::splitSubject($rawMessage);
        $existing = $wpdb->get_row($wpdb->prepare(
            'SELECT storage_type, storage_id, state, source_map_peer FROM ' . CM_FIDO_Packet_Bulletins::bids_table() . ' WHERE bid_key = %s',
            $bidKey
        ), ARRAY_A);
        if (is_array($existing) && in_array((string) ($existing['state'] ?? ''), ['pending_toss', 'deferred'], true)) {
            $table = (string) ($existing['storage_type'] ?? '') === 'incoming'
                ? CM_FIDO_Packet_Bulletins::incoming_table()
                : ((string) ($existing['storage_type'] ?? '') === 'deferred' ? CM_FIDO_Packet_Bulletins::deferred_table() : '');
            if ($table !== '' && (string) ($existing['source_map_peer'] ?? '') === $peerCall) {
                $stored = $wpdb->get_var($wpdb->prepare("SELECT raw_message FROM {$table} WHERE id = %d", (int) $existing['storage_id']));
                if (is_string($stored) && hash_equals(hash('sha256', $stored), hash('sha256', $rawMessage))) {
                    return true;
                }
            }
            return false;
        }
        $now = current_time('mysql', true);
        $wpdb->query('START TRANSACTION');
        try {
            if ($type === 'B') {
                $ok = $wpdb->insert(CM_FIDO_Packet_Bulletins::incoming_table(), [
                    'bid_key' => $bidKey,
                    'message_type' => $type,
                    'from_field' => (string) ($proposal['from'] ?? ''),
                    'to_field' => (string) ($proposal['to'] ?? ''),
                    'at_route' => (string) ($proposal['at'] ?? ''),
                    'subject' => self::limit($subject, 255),
                    'proposal_size' => (int) ($proposal['size'] ?? 0),
                    'raw_message' => $rawMessage,
                    'source_map_peer' => $peerCall,
                    'source_bbs' => self::limit((string) ($proposal['from'] ?? ''), 32),
                    'state' => 'pending_toss',
                    'received_at' => $now,
                ]);
                $storageType = 'incoming';
                $state = 'pending_toss';
            } else {
                $ok = $wpdb->insert(CM_FIDO_Packet_Bulletins::deferred_table(), [
                    'bid_key' => $bidKey,
                    'message_type' => $type,
                    'from_field' => (string) ($proposal['from'] ?? ''),
                    'to_field' => (string) ($proposal['to'] ?? ''),
                    'at_route' => (string) ($proposal['at'] ?? ''),
                    'subject' => self::limit($subject, 255),
                    'message_date' => '',
                    'raw_headers' => self::extractHeaderText($body),
                    'raw_message' => $rawMessage,
                    'source_map_peer' => $peerCall,
                    'source_bbs' => self::limit((string) ($proposal['from'] ?? ''), 32),
                    'state' => 'pending',
                    'received_at' => $now,
                ]);
                $storageType = 'deferred';
                $state = 'deferred';
            }
            if ($ok !== 1) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            $storageId = (int) $wpdb->insert_id;
            $updated = $wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(), [
                'storage_type' => $storageType,
                'storage_id' => $storageId,
                'state' => $state,
                'updated_at' => $now,
            ], ['bid_key' => $bidKey, 'state' => 'receiving']);
            if ($updated !== 1) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            $wpdb->query('COMMIT');
            $this->recordEvent($bidKey, $type, $type === 'B' ? 'bulletin_staged' : 'deferred_message_staged', $peerCall, (string) ($proposal['from'] ?? ''), 'Complete FBB message stored for its next processing phase.');
            ($this->log)(['event' => 'packet_fbb_message_staged', 'peer' => $peerCall, 'message_type' => $type, 'bid' => $bidKey, 'storage' => $storageType]);
            return true;
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            ($this->log)(['event' => 'packet_fbb_storage_error', 'peer' => $peerCall, 'message_type' => $type]);
            return false;
        }
    }

    private function reserveBid(string $bidKey, string $type, string $peerCall, string $sourceBbs): bool
    {
        global $wpdb;
        $now = current_time('mysql', true);
        $inserted = $wpdb->insert(CM_FIDO_Packet_Bulletins::bids_table(), [
            'bid_key' => $bidKey,
            'message_type' => $type,
            'storage_type' => 'incoming',
            'storage_id' => null,
            'state' => 'receiving',
            'source_map_peer' => $peerCall,
            'source_bbs' => self::limit($sourceBbs, 32),
            'received_at' => $now,
            'updated_at' => $now,
        ]);
        return $inserted === 1;
    }

    private function releaseReservations(array $proposals): void
    {
        global $wpdb;
        foreach ($proposals as $proposal) {
            if (!empty($proposal['accepted']) && !empty($proposal['bid_key'])) {
                $wpdb->delete(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key' => (string) $proposal['bid_key'], 'state' => 'receiving']);
            }
        }
    }

    private function recordEvent(string $bidKey, string $type, string $event, string $peerCall, string $sourceBbs, string $detail): void
    {
        global $wpdb;
        $wpdb->insert(CM_FIDO_Packet_Bulletins::events_table(), [
            'bid_key' => $bidKey,
            'message_type' => $type,
            'event_type' => $event,
            'source_map_peer' => $peerCall,
            'source_bbs' => self::limit($sourceBbs, 32),
            'detail' => $detail,
            'occurred_at' => current_time('mysql', true),
        ]);
    }

    private function sendGreeting(string $peerCall): void
    {
        // BPQ advertises its system ID followed by a human-readable prompt.
        // We advertise F (ASCII blocked forwarding) only; compressed formats
        // are intentionally absent until their decoders are available.
        $this->sendLine($peerCall, '[BPQ-0.1.1.0-F]' . "\r" . 'de ' . $this->bbsName . ">\r\n");
    }

    private function sendLine(string $peerCall, string $text): void
    {
        ($this->sendText)($peerCall, $text);
    }

    private function loadSession(string $peerCall): array
    {
        if (isset($this->sessions[$peerCall])) {
            $state = $this->sessions[$peerCall];
            $message = base64_decode((string) ($state['current_message_base64'] ?? ''), true);
            $state['current_message'] = is_string($message) ? $message : '';
            return $state;
        }
        $path = $this->sessionPath($peerCall);
        $json = @file_get_contents($path);
        $state = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($state)) {
            $state = $this->emptySession($peerCall);
        }
        $state['line_buffer'] = isset($state['line_buffer']) ? (string) $state['line_buffer'] : '';
        $message = base64_decode((string) ($state['current_message_base64'] ?? ''), true);
        $state['current_message'] = is_string($message) ? $message : '';
        $state['pending_queue_ids'] = array_values(array_unique((array) ($state['pending_queue_ids'] ?? [])));
        $this->sessions[$peerCall] = $state;
        return $state;
    }

    private function saveSession(string $peerCall, array $state): bool
    {
        $state['peer'] = $peerCall;
        $state['current_message_base64'] = base64_encode((string) ($state['current_message'] ?? ''));
        unset($state['current_message']);
        $path = $this->sessionPath($peerCall);
        if (!is_dir($this->sessionDirectory) && !@mkdir($this->sessionDirectory, 0750, true)) {
            return false;
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || strlen($json) > self::MAX_SESSION_BYTES * 2) {
            return false;
        }
        $temporary = $path . '.tmp.' . getmypid();
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        @chmod($path, 0640);
        $this->sessions[$peerCall] = $state;
        return true;
    }

    private function sessionPath(string $peerCall): string
    {
        return $this->sessionDirectory . '/' . hash('sha256', $peerCall) . '.json';
    }

    private function emptySession(string $peerCall): array
    {
        return [
            'peer' => $peerCall,
            'active' => false,
            'greeted' => false,
            'phase' => 'idle',
            'line_buffer' => '',
            'proposals' => [],
            'proposal_checksum' => 0,
            'accepted_indexes' => [],
            'receive_index' => 0,
            'receiving' => false,
            'current_message' => '',
            'current_proposal' => [],
            'pending_queue_ids' => [],
            'updated_at' => gmdate('c'),
        ];
    }

    private static function couldStartSession(string $buffer): bool
    {
        $candidate = strtoupper(ltrim($buffer));
        if ($candidate === '') {
            return false;
        }
        foreach (['BBS', '[', 'FB', 'FA', 'FC', 'F>', 'FF', 'FQ', 'FS'] as $prefix) {
            if (substr($prefix, 0, strlen($candidate)) === $candidate || substr($candidate, 0, strlen($prefix)) === $prefix) {
                return true;
            }
        }
        return false;
    }

    private static function splitSubject(string $raw): array
    {
        $position = strcspn($raw, "\r\n\x1A");
        $subject = trim(substr($raw, 0, $position));
        $body = substr($raw, $position);
        return [$subject, $body];
    }

    private static function extractHeaderText(string $body): string
    {
        $end = strpos($body, "\r\n\r\n");
        if ($end === false) {
            $end = strpos($body, "\n\n");
        }
        return $end === false ? '' : substr($body, 0, $end);
    }

    private static function canonicalBid(string $bid): string
    {
        $bid = strtoupper(trim($bid));
        if ($bid === '' || strlen($bid) > 12 || preg_match('/[\x00-\x20\x7F]/', $bid)) {
            return '';
        }
        return $bid;
    }

    private static function normalizeCall(string $call): string
    {
        $call = strtoupper(trim($call));
        return preg_match('/^[A-Z0-9]{1,6}(?:-[0-9]{1,2})?$/', $call) ? $call : '';
    }

    private static function baseCall(string $call): string
    {
        return explode('-', $call, 2)[0] ?? $call;
    }

    private static function limit(string $value, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
    }
}
