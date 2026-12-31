<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-fbb-decoder.php';
require_once __DIR__ . '/class-cm-fido-fbb-recovery-db.php';

/**
 * Receive FBB binary blocks carried in AX.25 connected-mode I frames.
 *
 * B1 (CRC and LZHUF) and B2 message envelopes are decoded before completed
 * bulletins are tossed into numbered areas. Personal and NTS
 * messages use the private message table for account delivery or operator review.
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
    private $lastTossAttempt = 0;
    private bool $useDatabaseCheckpoint = false;
    private string $recoverySession = '';
    private array $frameClaims = [];
    private array $fallbackOwners = [];
    private bool $recordSendIntents = false;
    private int $sendSequence = 1;

    public function __construct(string $localCall, private string $spoolDirectory, callable $sendText, callable $log,
        private string $sessionNamespace = '', private ?Closure $onReverseRequest = null, bool $useDatabaseCheckpoint = false,
        string $recoverySession = '', bool $recordSendIntents = false, private bool $supervised = false,
        bool $maintenanceOnly = false, private int $mailPort = 1, private ?Closure $discardFailed = null)
    {
        $this->localCall = self::normalizeCall($localCall);
        $this->useDatabaseCheckpoint = $useDatabaseCheckpoint;
        $this->recoverySession = $recoverySession !== '' ? $recoverySession : bin2hex(random_bytes(16));
        $this->recordSendIntents = $recordSendIntents;
        if ($this->useDatabaseCheckpoint && !preg_match('/\\A[a-f0-9]{32}\\z/D', $this->recoverySession)) {
            throw new InvalidArgumentException('Invalid FBB recovery session.');
        }
        $this->bbsName = self::baseCall($this->localCall);
        $this->sessionDirectory = rtrim($spoolDirectory, '/') . '/.fbb-sessions';
        $this->sendText = $sendText;
        $this->log = $log;
        if ($maintenanceOnly) return; // No session files or unrelated pending toss during historical recovery.
        if (!is_dir($this->sessionDirectory)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Preserve local FBB spool and checkpoint atomicity and permissions.
            @mkdir($this->sessionDirectory, 0750, true);
        }
        if (is_dir($this->sessionDirectory)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve local FBB spool and checkpoint atomicity and permissions.
            @chmod($this->sessionDirectory, 0750);
        }
        $this->tossPendingBulletins();
    }

    /**
     * Consume one in-sequence PID 0xF0 information field.
     *
     * Return spool IDs only after their bytes are durably represented by the
     * session or classified as non-FBB application traffic.
     */
    public function handleInformation(string $peerCall, string $information, string $queueId, ?string $reverseMode = null): array
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '' || $information === '' || !preg_match('/^\d{14}-[a-f0-9]{16}$/D', $queueId) || !class_exists('wpdb')) {
            return [];
        }
        if ($this->supervised && !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peerCall)) {
            throw new RuntimeException('FBB owner lost.');
        }
        $this->enterFallback($peerCall);
        if ($this->useDatabaseCheckpoint) {
            if (!CM_FIDO_FBB_Recovery_DB::claim($peerCall, $this->sessionOwner($peerCall), $queueId, true)) {
                ($this->log)(['event'=>'packet_fbb_frame_claim_blocked','peer'=>$peerCall]);
                if ($this->supervised) throw new RuntimeException('FBB claim unavailable.');
                if (!in_array($peerCall, $this->frameClaims, true)) $this->disconnectFallback($peerCall);
                return [];
            }
            $this->frameClaims[$queueId] = $peerCall;
        }
        if (time() - $this->lastTossAttempt >= 15) {
            $this->tossPendingBulletins();
        }
        $state = $this->loadSession($peerCall);
        $state['peer'] = $peerCall;
        $state['updated_at'] = gmdate('c');
        if (($state['phase'] ?? '') === 'rejected') {
            return [];
        }
        $state['handled'] = !empty($state['active']);
        $state['safe_queue_ids'] = [];
        $previousBuffer = base64_decode((string) ($state['line_buffer'] ?? ''), true);
        if (!is_string($previousBuffer)) {
            $previousBuffer = '';
        }
        if (!in_array($reverseMode, ['MBL', 'MBL-IN'], true) && empty($state['active']) && empty($state['receiving']) && empty($state['proposals'])
            && !self::couldStartSession($previousBuffer . $information)) {
            // A PID F0 frame that cannot begin an FBB session is unrelated
            // application traffic (for example a BPQ monitor/beacon banner).
            // Persist the classification and clear partial candidate state
            // before allowing the worker to remove any associated spool rows.
            $discarded_ids = array_values(array_unique(array_filter(
                array_merge((array) ($state['pending_queue_ids'] ?? []), [$queueId]),
                static function ($id): bool {
                    return is_string($id) && preg_match('/^\d{14}-[a-f0-9]{16}$/D', $id) === 1;
                }
            )));
            $reset = $this->emptySession($peerCall);
            $reset['updated_at'] = gmdate('c');
            if (!$this->saveSession($peerCall, $reset)) {
                ($this->log)(['event' => 'packet_fbb_non_session_classification_persist_failed', 'peer' => $peerCall]);
                return [];
            }
            ($this->log)([
                'event' => 'packet_fbb_non_session_application_discarded',
                'peer' => $peerCall,
                'queue_count' => count($discarded_ids),
                'information_bytes' => strlen($information),
            ]);
            return $discarded_ids;
        }
        $state['pending_queue_ids'][] = $queueId;
        if ($reverseMode === 'MBL' || $reverseMode === 'MBL-IN') {
            $this->consumeMbl($state, $information, $peerCall, $reverseMode === 'MBL-IN');
        } elseif (!empty($state['receiving'])) {
            $this->consumeMessageBytes($state, $information, $peerCall, $reverseMode);
        } else {
            $this->consumeCommandBytes($state, $information, $peerCall, $reverseMode);
        }

        $pendingCommand = base64_decode((string) ($state['line_buffer'] ?? ''), true);
        $hasPartialCommand = !is_string($pendingCommand) || $pendingCommand !== '';
        if (empty($state['receiving']) && empty($state['proposals']) && !$hasPartialCommand) {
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
        $safe = array_values(array_unique(array_filter((array) ($state['safe_queue_ids'] ?? []), static function ($id): bool {
            return is_string($id) && preg_match('/^\d{14}-[a-f0-9]{16}$/D', $id) === 1;
        })));
        $state['pending_queue_ids'] = array_values(array_diff((array) ($state['pending_queue_ids'] ?? []), $safe));
        if ($safe !== []) {
            $this->saveSession($peerCall, $state);
        }
        return $safe;
    }

    /** A fallback receiver can enter via link-up, reverse negotiation or data. */
    private function enterFallback(string $peer): void
    {
        if (!$this->useDatabaseCheckpoint || $this->supervised) return;
        if (isset($this->fallbackOwners[$peer])) {
            if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) return;
            $this->disconnectFallback($peer);
            throw new RuntimeException('FBB peer ownership was lost.');
        }
        if (!CM_FIDO_FBB_Recovery_DB::acquireOwner($peer)) throw new RuntimeException('FBB peer busy.');
        try {
            if ($this->discardFailed !== null) {
                require_once __DIR__ . '/class-cm-fido-fbb-retire-receiver.php';
                $discard = CM_FIDO_FBB_Retire_Receiver::startFreshReceive($peer, $this->spoolDirectory, $this->log);
                foreach ($discard as $id => $digest) {
                    CM_FIDO_FBB_Recovery_DB::discardFailedFrame($this->spoolDirectory, $id, $digest, $this->discardFailed);
                }
            } else {
                CM_FIDO_FBB_Recovery_DB::requireCleanStart($peer);
            }
            $this->fallbackOwners[$peer] = $this->discardFailed === null ? $this->recoverySession : bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
            throw $error;
        }
    }

    private function sessionOwner(string $peer): string
    {
        return $this->fallbackOwners[$peer] ?? $this->recoverySession;
    }

    public function disconnectFallback(string $peer): void
    {
        if (!isset($this->fallbackOwners[$peer])) return;
        unset($this->fallbackOwners[$peer], $this->sessions[$peer]);
        $this->frameClaims = array_diff($this->frameClaims, [$peer]);
        CM_FIDO_FBB_Recovery_DB::releaseOwner($peer);
    }

    public function prepareCleanup(string $id, string $spool): bool
    {
        $peer = $this->frameClaims[$id] ?? null;
        if (!$peer) return !$this->supervised;
        return CM_FIDO_FBB_Recovery_DB::markDurable($peer, $this->sessionOwner($peer), $id, $spool);
    }

    /** Reset parser state for a new AX.25 link without consuming old spool rows. */
    public function onLinkConnected(string $peerCall): void
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '') {
            return;
        }
        $this->disconnectFallback($peerCall);
        $this->enterFallback($peerCall);
        try {
            $this->resetLink($peerCall);
        } finally {
            $this->disconnectFallback($peerCall);
        }
    }

    private function resetLink(string $peerCall): void
    {
        $state = $this->loadSession($peerCall);
        $pendingIds = array_values(array_unique(array_filter((array) ($state['pending_queue_ids'] ?? []), 'is_string')));
        $proposals = (array) ($state['proposals'] ?? []);
        if (empty($state['active']) && empty($state['receiving']) && $pendingIds === [] && $proposals === []
            && ($state['phase'] ?? '') !== 'rejected') {
            return;
        }

        // A new AX.25 connection starts a new FBB conversation. Drop only
        // incomplete BID reservations; their validated frame records remain
        // in the AX/IP spool so the transfer can be recovered or retried.
        $this->saveRestart($peerCall, $state);
        $this->releaseReservations($proposals);
        $fresh = $this->emptySession($peerCall);
        if (!$this->saveSession($peerCall, $fresh)) {
            $this->sessions[$peerCall] = $fresh;
            ($this->log)(['event' => 'packet_fbb_session_reset_persist_failed', 'peer' => $peerCall]);
        }
        if ($pendingIds !== []) {
            ($this->log)([
                'event' => 'packet_fbb_incomplete_retained',
                'peer' => $peerCall,
                'spool_record_count' => count($pendingIds),
            ]);
        }
    }

    /** Prepare the inbound parser for an FBB reverse exchange on an outbound link. */
    public function hasActiveConversation(string $peerCall): bool
    {
        $session = $this->sessions[$peerCall] ?? [];
        return !empty($session['active']) && (int) strtotime((string) ($session['updated_at'] ?? '')) >= time() - 120;
    }

    public function conversationComplete(string $peerCall): bool
    {
        return ($this->sessions[self::normalizeCall($peerCall)]['phase'] ?? '') === 'complete';
    }

    public function beginFbbConversation(string $peerCall, bool $persist = true): void
    {
        $peerCall = self::normalizeCall($peerCall);
        if ($peerCall === '') {
            return;
        }
        $this->enterFallback($peerCall);
        $state = $this->loadSession($peerCall);
        $state['peer'] = $peerCall;
        $state['active'] = true;
        $state['greeted'] = true;
        $state['phase'] = 'fbb';
        $state['updated_at'] = gmdate('c');
        if ($persist) {
            $this->saveSession($peerCall, $state);
        } else {
            // A reverse owner waiting for its first frame has no durable input yet.
            $this->sessions[$peerCall] = $state;
        }
    }

    private function consumeMbl(array &$state, string $bytes, string $peerCall, bool $inbound): void
    {
        $buffer = (string) base64_decode((string) $state['line_buffer'], true) . $bytes;
        $state['active'] = $state['handled'] = true;
        $prompt = $inbound ? ">\r" : "F>\r";
        while ($buffer !== '') {
            $receiving = $state['proposals'] !== [];
            $length = strcspn($buffer, $receiving ? "\r\n\x1a" : "\r\n");
            if ($length === strlen($buffer)) {
                break;
            }
            $line = substr($buffer, 0, $length);
            $delimiter = $buffer[$length];
            $buffer = substr($buffer, $length + 1);
            if ($delimiter === "\r" && ($buffer[0] ?? '') === "\n") {
                $buffer = substr($buffer, 1);
            }
            if ($receiving) {
                $raw = (string) base64_decode((string) $state['current_message'], true);
                if (strcasecmp(trim($line), '/ex') === 0 || $delimiter === "\x1a") {
                    if ($delimiter === "\x1a" && $line !== '') {
                        $raw .= $line . "\r\n";
                    }
                    if (!$this->storeCompletedMessage($state['proposals'][0], $raw, $peerCall)) {
                        $state['phase'] = 'rejected';
                        $this->sendLine($peerCall, "NO - STORE FAILED\r");
                        return;
                    }
                    $state['proposals'] = [];
                    $state['current_message'] = '';
                    $this->sendLine($peerCall, $prompt);
                } elseif (strlen($raw) + strlen($line) + 2 <= self::MAX_MESSAGE_BYTES) {
                    $state['current_message'] = base64_encode($raw . $line . "\r\n");
                } else {
                    $state['phase'] = 'rejected';
                    $this->sendLine($peerCall, "NO - MESSAGE TOO LARGE\r");
                    return;
                }
                continue;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (strcasecmp($line, '*** DONE') === 0 || strcasecmp($line, 'B') === 0
                || ($inbound && strcasecmp($line, 'F>') === 0)) {
                $state['phase'] = 'complete';
                $state['active'] = false;
                $buffer = '';
                if ($inbound && strcasecmp($line, 'F>') === 0
                    && ($this->onReverseRequest === null || !($this->onReverseRequest)())) {
                    $this->sendLine($peerCall, "*** DONE\r");
                }
                break;
            }
            if (preg_match('/^S([BPT])? +([A-Z0-9]{1,6})(?: +@ +([A-Z0-9.#_-]{1,40}))? +< +([A-Z0-9]{1,6}) +\$([A-Z0-9_-]{1,12})$/iD', $line, $parts)) {
                [, $type, $to, $at, $from, $bid] = array_map('strtoupper', $parts);
                $type = $type !== '' ? $type : 'P';
                $bid = self::canonicalBid($bid);
                $reservation = $bid === '' ? 'invalid' : $this->reserveBid($bid, $type, $peerCall, $from);
                if ($reservation === 'reserved') {
                    $state['proposals'] = [['accepted' => true, 'type' => $type, 'to' => $to, 'at' => $at,
                        'from' => $from, 'bid_key' => $bid, 'format' => 'MBL']];
                    $this->sendLine($peerCall, "OK\r");
                } elseif ($reservation === 'invalid') {
                    $this->sendLine($peerCall, "NO - INVALID OFFER\r" . $prompt);
                } else {
                    $refusal = $this->bidRefusal($bid, $type, $peerCall, $from, $reservation);
                    $reply = $refusal['mark'] === '-' ? "NO - BID\r" : "NO - TRY LATER\r";
                    $this->sendLine($peerCall, $reply . $prompt);
                }
            } elseif (stripos($line, 'S') === 0) {
                $this->sendLine($peerCall, "NO - INVALID OFFER\r" . $prompt);
            }
        }
        if (strlen($buffer) > self::MAX_MESSAGE_BYTES
            || ($state['proposals'] !== [] && strlen((string) base64_decode($state['current_message'], true)) + strlen($buffer) > self::MAX_MESSAGE_BYTES)) {
            $state['phase'] = 'rejected';
            $this->sendLine($peerCall, "NO - MESSAGE TOO LARGE\r");
            return;
        }
        $state['line_buffer'] = base64_encode($buffer);
    }

    private function consumeCommandBytes(array &$state, string $bytes, string $peerCall, ?string $reverseMode): void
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
                $state['remote_capabilities'] = $this->parseCapabilities($state['remote_sid']);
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
                $this->consumeFbbLine($state, $line, $peerCall, $reverseMode);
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

    private function consumeFbbLine(array &$state, string $line, string $peerCall, ?string $reverseMode): void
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
        if ($reverseMode !== null && preg_match('/^(FA|FB|FC)\s/i', $trimmed, $match)
            && strtoupper($match[1]) !== $reverseMode) {
            $state['proposal_checksum'] = ((int) ($state['proposal_checksum'] ?? 0)
                + array_sum(unpack('C*', $trimmed . "\r"))) & 0xFF;
            $state['proposals'][] = ['accepted' => false, 'mark' => '=', 'reason' => 'format_not_negotiated'];
            ($this->log)(['event' => 'packet_fbb_proposal_rejected', 'peer' => $peerCall, 'reason' => 'format_not_negotiated']);
            return;
        }
        if (preg_match('/^F[AB]\s/i', $trimmed)) {
            $this->addProposal($state, $trimmed, $peerCall);
            return;
        }
        if (preg_match('/^FC\s/i', $trimmed)) {
            $this->addB2Proposal($state, $trimmed, $peerCall, $reverseMode === 'FC');
            return;
        }
        if (preg_match('/^F>/', $trimmed)) {
            $this->finishProposalBlock($state, $trimmed, $peerCall);
            return;
        }
        if (strcasecmp($trimmed, 'FF') === 0) {
            $proposals = (array) ($state['proposals'] ?? []);
            $hasIncompleteAcceptedMessage = $this->hasAcceptedProposal($proposals);
            $this->releaseReservations($proposals);
            if ($hasIncompleteAcceptedMessage || $this->onReverseRequest === null || !($this->onReverseRequest)()) {
                $this->sendLine($peerCall, "FQ\r");
            }
            ($this->log)(['event' => 'packet_fbb_remote_finished', 'peer' => $peerCall]);
            if ($hasIncompleteAcceptedMessage) {
                $safeQueueIds = (array) ($state['safe_queue_ids'] ?? []);
                $pendingCount = count((array) ($state['pending_queue_ids'] ?? []));
                $state = $this->emptySession($peerCall);
                $state['safe_queue_ids'] = $safeQueueIds;
                if ($pendingCount > 0) {
                    ($this->log)(['event' => 'packet_fbb_incomplete_retained', 'peer' => $peerCall, 'spool_record_count' => $pendingCount]);
                }
                return;
            }
            $state['active'] = false;
            $state['phase'] = 'complete';
            $state['safe_queue_ids'] = array_merge($state['safe_queue_ids'], (array) ($state['pending_queue_ids'] ?? []));
            $state['pending_queue_ids'] = [];
            $state['proposals'] = [];
            return;
        }
        if (strcasecmp($trimmed, 'FQ') === 0) {
            $proposals = (array) ($state['proposals'] ?? []);
            $hasIncompleteAcceptedMessage = $this->hasAcceptedProposal($proposals);
            $this->releaseReservations($proposals);
            if ($hasIncompleteAcceptedMessage) {
                $safeQueueIds = (array) ($state['safe_queue_ids'] ?? []);
                $pendingCount = count((array) ($state['pending_queue_ids'] ?? []));
                $state = $this->emptySession($peerCall);
                $state['safe_queue_ids'] = $safeQueueIds;
                if ($pendingCount > 0) {
                    ($this->log)(['event' => 'packet_fbb_incomplete_retained', 'peer' => $peerCall, 'spool_record_count' => $pendingCount]);
                }
                return;
            }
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
        $format = strtoupper((string) $parts[0]);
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
        $reservation = $bidKey !== '' ? $this->reserveBid($bidKey, $type, $peerCall, (string) $from) : 'reserved';
        if ($reservation !== 'reserved') {
            $state['proposals'][] = $this->bidRefusal($bidKey, $type, $peerCall, (string) $from, $reservation);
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
            'format' => $format,
            'compressed' => $format === 'FA',
            'b1_crc' => $format === 'FA',
        ];
        $event = ['event' => 'packet_fbb_proposal_accepted', 'peer' => $peerCall, 'message_type' => $type];
        if ($bidKey !== '') {
            $event['bid'] = $bidKey;
        }
        ($this->log)($event);
    }

    private function addB2Proposal(array &$state, string $line, string $peerCall, bool $reverse): void
    {
        $state['proposal_checksum'] = ((int) ($state['proposal_checksum'] ?? 0) + array_sum(array_values(unpack('C*', $line . "\r")))) & 0xFF;
        $parts = preg_split('/\s+/', trim($line));
        // B2 proposals use FC <type> <BID> <uncompressed-size> <compressed-size> <offset>.
        if (!is_array($parts) || count($parts) < 6 || strtoupper((string) $parts[0]) !== 'FC'
            || strtoupper((string) $parts[1]) !== 'EM') {
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'reason' => 'invalid_b2_proposal'];
            ($this->log)(['event' => 'packet_fbb_proposal_rejected', 'peer' => $peerCall, 'reason' => 'invalid_b2_proposal']);
            return;
        }
        $bidKey = self::canonicalBid((string) $parts[2]);
        $uncompressedSize = ctype_digit((string) $parts[3]) ? (int) $parts[3] : -1;
        $compressedSize = ctype_digit((string) $parts[4]) ? (int) $parts[4] : -1;
        $offset = ctype_digit((string) $parts[5]) ? (int) $parts[5] : -1;
        if ($bidKey === '' || $uncompressedSize < 1 || $uncompressedSize > self::MAX_MESSAGE_BYTES
            || $compressedSize < 1 || $compressedSize > self::MAX_MESSAGE_BYTES + 65536 || $offset !== 0) {
            $state['proposals'][] = ['accepted' => false, 'mark' => '-', 'reason' => $bidKey === '' ? 'missing_bid' : 'invalid_b2_proposal'];
            ($this->log)(['event' => $bidKey === '' ? 'packet_fbb_missing_bid_rejected' : 'packet_fbb_proposal_rejected', 'peer' => $peerCall, 'message_type' => 'B2']);
            return;
        }
        $proposal = [
            'accepted' => true, 'mark' => '+', 'type' => 'B2', 'from' => '', 'at' => '', 'to' => '',
            'bid_key' => $bidKey, 'size' => $uncompressedSize, 'format' => 'FC', 'compressed' => true,
            'b1_crc' => true, 'uncompressed_size' => $uncompressedSize, 'compressed_size' => $compressedSize,
        ];
        $reservation = $this->reserveBid($bidKey, 'B2', $peerCall, '');
        if ($reservation !== 'reserved') {
            if ($reservation !== 'bid_in_progress' || !$reverse || !$this->supervised
                || in_array($bidKey, array_column($state['proposals'], 'bid_key'), true)
                || !CM_FIDO_FBB_Retire_Receiver::canResumeB2($peerCall, $proposal)
                || CM_FIDO_FBB_Recovery_DB::takeOverReceivingBid($peerCall, $this->sessionOwner($peerCall), $bidKey, '', '', true) !== 'reserved') {
                $state['proposals'][] = $this->bidRefusal($bidKey, 'B2', $peerCall, '', $reservation);
                return;
            }
            $proposal['retained_reservation'] = true;
            ($this->log)(['event' => 'packet_fbb_b2_reservation_reused', 'peer' => $peerCall, 'bid' => $bidKey]);
        }
        $state['proposals'][] = $proposal;
        ($this->log)(['event' => 'packet_fbb_proposal_accepted', 'peer' => $peerCall, 'message_type' => 'B2']);
    }

    private function parseCapabilities(string $sid): array
    {
        $features = strtoupper((string) (preg_replace('/^.*?-[0-9][^\]-]*-/', '', $sid) ?? ''));
        return [
            'fbb' => strpos($features, 'F') !== false,
            'b1' => strpos($features, '1') !== false || strpos($features, '2') !== false,
            'b2' => strpos($features, '2') !== false,
        ];
    }

    private function finishProposalBlock(array &$state, string $line, string $peerCall): void
    {
        $proposals = array_values((array) ($state['proposals'] ?? []));
        if ($proposals === []) {
            $this->sendLine($peerCall, "FS \r");
            return;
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
        $reply = '';
        $accepted = [];
        foreach ($proposals as $index => $proposal) {
            if (empty($proposal['accepted'])) {
                $reply .= $proposal['mark'] ?? '-';
                continue;
            }
            $prefix = $this->loadRestart($peerCall, $proposal);
            if ($prefix !== '') {
                $proposal['restart_offset'] = strlen($prefix);
                $state['proposals'][$index] = $proposal;
                $reply .= '!' . $proposal['restart_offset'];
            } else {
                $reply .= '+';
            }
            $accepted[] = $index;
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
        $state['record_buffer'] = '';
        $state['binary_payload'] = '';
        $state['binary_checksum'] = 0;
        $state['binary_title'] = '';
        $state['binary_header_received'] = false;
        $state['restart_header'] = '';
        $state['receiving'] = true;
        $state['phase'] = 'receiving';
    }

    private function hasAcceptedProposal(array $proposals): bool
    {
        foreach ($proposals as $proposal) {
            if (!empty($proposal['accepted'])) {
                return true;
            }
        }
        return false;
    }

    private function consumeMessageBytes(array &$state, string $bytes, string $peerCall, ?string $reverseMode): void
    {
        $buffer = (string) ($state['record_buffer'] ?? '') . $bytes;
        if (strlen($buffer) > self::MAX_MESSAGE_BYTES + 65536) {
            $this->rejectCurrentTransfer($state, $peerCall, 'record_buffer_limit');
            return;
        }
        while (!empty($state['receiving']) && $buffer !== '') {
            $recordType = ord($buffer[0]);
            if ($recordType === 1 || $recordType === 2) {
                if (strlen($buffer) < 2) {
                    break;
                }
                $length = ord($buffer[1]);
                $length = $length === 0 ? 256 : $length;
                if (strlen($buffer) < $length + 2) {
                    break;
                }
                $record = substr($buffer, 0, $length + 2);
                $buffer = substr($buffer, $length + 2);
                $data = substr($record, 2);
                if ($recordType === 1) {
                    if (!$this->validateBinaryHeader($data, $state)) {
                        $this->rejectCurrentTransfer($state, $peerCall, 'invalid_binary_header');
                        return;
                    }
                    $state['binary_payload'] = '';
                    $state['restart_header'] = '';
                    $state['binary_checksum'] = 0;
                    $state['binary_header_received'] = true;
                    continue;
                }
                if (empty($state['binary_header_received'])) {
                    $this->rejectCurrentTransfer($state, $peerCall, 'data_before_binary_header');
                    return;
                }
                $state['binary_checksum'] = ((int) ($state['binary_checksum'] ?? 0) + array_sum(array_values(unpack('C*', $data)))) & 0xFF;
                $proposal = (array) ($state['current_proposal'] ?? []);
                $restart = (int) ($proposal['restart_offset'] ?? 0);
                if ($restart > 0 && $state['binary_payload'] === '') {
                    $data = (string) base64_decode((string) ($state['restart_header'] ?? ''), true) . $data;
                    if (strlen($data) < 6) {
                        $state['restart_header'] = base64_encode($data);
                        continue;
                    }
                    $prefix = $this->loadRestart($peerCall, $proposal);
                    if (strlen($prefix) !== $restart || !hash_equals(substr($prefix, 0, 6), substr($data, 0, 6))) {
                        $this->rejectCurrentTransfer($state, $peerCall, 'restart_prefix_mismatch');
                        return;
                    }
                    $state['binary_payload'] = $prefix;
                    $state['restart_header'] = '';
                    $data = substr($data, 6);
                }
                $state['binary_payload'] .= $data;
                if (strlen((string) $state['binary_payload']) > self::MAX_MESSAGE_BYTES + 65536) {
                    $this->rejectCurrentTransfer($state, $peerCall, 'encoded_payload_limit');
                    return;
                }
                continue;
            }
            if ($recordType === 4) {
                if (strlen($buffer) < 2) {
                    break;
                }
                if (empty($state['binary_header_received'])) {
                    $this->rejectCurrentTransfer($state, $peerCall, 'end_before_binary_header');
                    return;
                }
                $checksum = ord($buffer[1]);
                $buffer = substr($buffer, 2);
                $state['binary_checksum'] = ((int) ($state['binary_checksum'] ?? 0) + $checksum) & 0xFF;
                if ($state['binary_checksum'] !== 0) {
                    $this->rejectCurrentTransfer($state, $peerCall, 'binary_checksum_failed');
                    return;
                }
                try {
                    $proposal = (array) ($state['current_proposal'] ?? []);
                    $encoded = (string) ($state['binary_payload'] ?? '');
                    $decoded = (new CM_FIDO_FBB_Decoder())->decode(
                        $encoded,
                        !empty($proposal['b1_crc']),
                        !empty($proposal['compressed']),
                        self::MAX_MESSAGE_BYTES
                    );
                    if (strtoupper((string) ($proposal['format'] ?? '')) === 'FC') {
                        $expectedCompressed = (int) ($proposal['compressed_size'] ?? -1);
                        if (!in_array($expectedCompressed, [strlen($encoded), max(0, strlen($encoded) - 6)], true)
                            || strlen($decoded) !== (int) ($proposal['uncompressed_size'] ?? -1)) {
                            throw new RuntimeException('B2 proposal sizes do not match its payload.');
                        }
                        $proposal = self::decodeB2Envelope($decoded, $proposal);
                    } elseif (strlen($decoded) !== (int) ($proposal['size'] ?? -1)) {
                        if (($proposal['format'] ?? '') !== 'FA') {
                            throw new RuntimeException('Decoded FBB message size does not match its proposal.');
                        }
                        // Classic compressed forwarding can add routing lines after the proposal size is calculated.
                        // The decoder has already checked the B1 CRC and bounded embedded uncompressed size.
                        ($this->log)([
                            'event' => 'packet_fbb_fa_size_adjusted',
                            'peer' => $peerCall,
                            'bid' => (string) ($proposal['bid_key'] ?? ''),
                            'proposal_bytes' => (int) ($proposal['size'] ?? 0),
                            'decoded_bytes' => strlen($decoded),
                        ]);
                    }
                    if (in_array($proposal['type'] ?? '', ['B', 'P', 'T'], true) && empty($proposal['b2'])) {
                        // Classic FBB carries the title in the binary header, outside the compressed body.
                        $proposal['binary_subject'] = trim((string) ($state['binary_title'] ?? ''));
                    }
                    if (!$this->storeCompletedMessage($proposal, $decoded, $peerCall)) {
                        ($this->log)(['event' => 'packet_fbb_message_store_failed', 'peer' => $peerCall, 'message_type' => (string) ($proposal['type'] ?? '')]);
                        $this->rejectCurrentTransfer($state, $peerCall, 'storage_failed');
                        return;
                    }
                } catch (Throwable $error) {
                    ($this->log)([
                        'event' => 'packet_fbb_decode_failed',
                        'peer' => $peerCall,
                        'format' => (string) ($proposal['format'] ?? ''),
                        'bid' => (string) ($proposal['bid_key'] ?? ''),
                        'encoded_bytes' => strlen($encoded),
                        'expected_message_bytes' => (int) ($proposal['size'] ?? 0),
                        'detail' => $error instanceof RuntimeException ? $error->getMessage() : get_class($error),
                    ]);
                    $this->rejectCurrentTransfer($state, $peerCall, 'decode_or_validation_failed');
                    return;
                }
                $this->forgetRestart($peerCall, (array) ($state['current_proposal'] ?? []));
                $state['receive_index'] = (int) ($state['receive_index'] ?? 0) + 1;
                $this->startNextMessage($state);
                continue;
            }
            $this->rejectCurrentTransfer($state, $peerCall, 'unknown_record_type');
            return;
        }
        $state['record_buffer'] = $buffer;
        if (empty($state['receiving']) && $buffer !== '') {
            $state['record_buffer'] = '';
            $this->consumeCommandBytes($state, $buffer, $peerCall, $reverseMode);
        }
    }

    private function validateBinaryHeader(string $header, array &$state): bool
    {
        if (!empty($state['binary_header_received'])) {
            return false;
        }
        $nul = strpos($header, "\0");
        if ($nul === false) {
            return false;
        }
        $title = substr($header, 0, $nul);
        $offsetText = substr($header, $nul + 1);
        if (strlen($offsetText) > 7 || !preg_match('/^ *([0-9]{1,6})\x00$/D', $offsetText, $fields)
            || (int) $fields[1] !== (int) ($state['current_proposal']['restart_offset'] ?? 0)) {
            return false;
        }
        $state['binary_title'] = self::limit($title, 255);
        $state['binary_payload'] = '';
        $state['binary_checksum'] = 0;
        $state['binary_header_received'] = true;
        return true;
    }

    public static function decodeB2Envelope(string $message, array $proposal): array
    {
        $separator = strpos($message, "\r\n\r\n");
        $separatorLength = 4;
        if ($separator === false) {
            $separator = strpos($message, "\n\n");
            $separatorLength = 2;
        }
        if ($separator === false) {
            throw new RuntimeException('B2 message has no header/body separator.');
        }
        $headerText = substr($message, 0, $separator);
        $body = substr($message, $separator + $separatorLength);
        $headers = [];
        foreach (preg_split('/\r?\n/', $headerText) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtoupper(trim(substr($line, 0, $colon)));
            $headers[$name] = trim(substr($line, $colon + 1));
        }
        $mid = self::canonicalBid((string) ($headers['MID'] ?? ''));
        $bodyLength = ctype_digit((string) ($headers['BODY'] ?? '')) ? (int) $headers['BODY'] : -1;
        $typeText = strtoupper((string) ($headers['TYPE'] ?? ''));
        $type = strpos($typeText, 'BULLETIN') !== false ? 'B'
            : (strpos($typeText, 'TRAFFIC') !== false ? 'T' : (strpos($typeText, 'PRIVATE') !== false ? 'P' : ''));
        if ($mid === '' || !hash_equals((string) ($proposal['bid_key'] ?? ''), $mid)
            || $bodyLength !== strlen($body) || !in_array($type, ['B', 'P', 'T'], true)) {
            throw new RuntimeException('B2 MID, type, or body length is invalid.');
        }
        $to = (string) ($headers['TO'] ?? '');
        $area = $to;
        $at = '';
        if (strpos($to, '@') !== false) {
            [$area, $at] = array_pad(explode('@', $to, 2), 2, '');
        }
        $proposal['type'] = $type;
        $proposal['from'] = self::limit((string) ($headers['FROM'] ?? ''), 128);
        $proposal['to'] = self::limit($type === 'B' ? $area : $to, 128);
        $proposal['at'] = self::limit($at, 255);
        $proposal['subject'] = self::limit((string) ($headers['SUBJECT'] ?? ''), 255);
        $proposal['message_date'] = self::limit((string) ($headers['DATE'] ?? ''), 64);
        $proposal['raw_headers'] = $headerText;
        $proposal['body'] = $body;
        $proposal['b2'] = true;
        $proposal['message_size'] = strlen($message);
        return $proposal;
    }

    private function rejectCurrentTransfer(array &$state, string $peerCall, string $reason): void
    {
        $this->forgetRestart($peerCall, (array) ($state['current_proposal'] ?? []));
        $this->releaseReservations((array) ($state['proposals'] ?? []));
        ($this->log)(['event' => 'packet_fbb_transfer_rejected', 'peer' => $peerCall, 'reason' => $reason]);
        $this->sendLine($peerCall, "FQ\r");
        $safeQueueIds = (array) ($state['safe_queue_ids'] ?? []);
        $state = $this->emptySession($peerCall);
        $state['safe_queue_ids'] = $safeQueueIds;
        $state['handled'] = true;
        // The sender may still have bytes from the rejected block in flight.
        $state['phase'] = 'rejected';
    }

    /** Import only a validated historical message while the caller holds the peer and spool locks. */
    public function recoverHistorical(array $proposal, string $body, string $peer): bool
    {
        if (!CM_FIDO_FBB_Recovery_DB::canStartReceiver($peer) || $proposal['to']==='WP'
            || self::canonicalBid($proposal['bid_key'])!==$proposal['bid_key']
            || $this->reserveBid($proposal['bid_key'],$proposal['type'],$peer,$proposal['from'])!=='reserved') return false;
        if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer) && $this->storeCompletedMessage($proposal,$body,$peer)) return true;
        if (CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peer)) $this->releaseReservations([['accepted'=>true]+$proposal]);
        return false;
    }

    private function storeCompletedMessage(array $proposal, string $rawMessage, string $peerCall): bool
    {
        global $wpdb;
        $bidKey = (string) ($proposal['bid_key'] ?? '');
        $type = strtoupper((string) ($proposal['type'] ?? ''));
        if (!in_array($type, ['B', 'P', 'T'], true)) {
            return false;
        }
        [$subject, $body] = !empty($proposal['b2'])
            ? [(string) ($proposal['subject'] ?? ''), (string) ($proposal['body'] ?? '')]
            : self::splitSubject($rawMessage);
        if (isset($proposal['binary_subject'])) {
            $subject = wp_check_invalid_utf8($proposal['binary_subject'], true);
            $body = $rawMessage;
        }
        if ($bidKey === '') {
            if ($type !== 'B') {
                return false;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $quarantined = $wpdb->insert(CM_FIDO_Packet_Bulletins::quarantine_table(), [
                'message_type' => $type,
                'bid' => '',
                'area_tag' => self::limit((string) ($proposal['to'] ?? ''), 64),
                'reason' => 'missing_bid',
                'detail' => 'Bulletin received without a BID; it was quarantined without adding an area.',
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
        $destination = explode('@', strtoupper(trim((string) ($proposal['to'] ?? ''))), 2)[0];
        $whitePages = $destination === 'WP' && in_array($type, ['P', 'B'], true);
        $privateUpdate = false;
        if ($whitePages && $type === 'P') {
            $packetSettings = get_option('cm_fido_packet_mail_config', []);
            $node = strtoupper((string) ($packetSettings['nodecall'] ?? ''));
            $local = [explode('-', $node, 2)[0], $node, strtoupper((string) ($packetSettings['bbs_appl_call'] ?? ''))];
            $via = explode('.', strtoupper(trim((string) ($proposal['at'] ?? ''))), 2)[0];
            $privateUpdate = $via === '' || in_array($via, $local, true);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $existing = $wpdb->get_row($wpdb->prepare(
            'SELECT storage_type, storage_id, state, source_map_peer FROM %i WHERE bid_key = %s', CM_FIDO_Packet_Bulletins::bids_table(),
            $bidKey
        ), ARRAY_A);
        if ($privateUpdate && ($existing['storage_type'] ?? '') === 'white_pages' && ($existing['state'] ?? '') === 'stored') {
            return true;
        }
        if (is_array($existing) && in_array((string) ($existing['state'] ?? ''), ['pending_toss', 'deferred'], true)) {
            $table = (string) ($existing['storage_type'] ?? '') === 'incoming'
                ? CM_FIDO_Packet_Bulletins::incoming_table()
                : ((string) ($existing['storage_type'] ?? '') === 'deferred' ? CM_FIDO_Packet_Bulletins::deferred_table() : '');
            if ($table !== '' && (string) ($existing['source_map_peer'] ?? '') === $peerCall) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
                $stored = $wpdb->get_var($wpdb->prepare("SELECT raw_message FROM %i WHERE id = %d", $table, (int) $existing['storage_id']));
                if (is_string($stored) && hash_equals(hash('sha256', $stored), hash('sha256', $rawMessage))) {
                    if ($type === 'B' && $table === CM_FIDO_Packet_Bulletins::incoming_table()) {
                        $this->tossIncomingBulletin((int) $existing['storage_id']);
                    }
                    return true;
                }
            }
            return false;
        }
        $now = current_time('mysql', true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('Could not begin FBB storage transaction.');
            }
            $wpCounts = $whitePages ? CM_FIDO_Packet_White_Pages::apply_message($body, $peerCall, $bidKey) : null;
            $transitId = 0;
            if ($whitePages && $type === 'P' && !$privateUpdate && class_exists('CM_FIDO_Packet_WP_Outbound')) {
                $transitId = CM_FIDO_Packet_WP_Outbound::queue_transit($bidKey, (string) ($proposal['from'] ?? ''),
                    strtoupper(trim((string) ($proposal['at'] ?? ''))), self::limit($subject, 255),
                    $body, $peerCall, !empty($proposal['b2']) ? $rawMessage : '');
                if ($transitId < 0) {
                    throw new RuntimeException('White Pages transit queue write failed.');
                }
            }
            if ($transitId > 0) {
                $ok = 1;
                $storageType = 'outgoing';
                $state = 'queued';
            } elseif ($privateUpdate) {
                $ok = 1;
                $storageType = 'white_pages';
                $state = 'stored';
            } elseif ($type === 'B') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                $ok = $wpdb->insert(CM_FIDO_Packet_Bulletins::incoming_table(), [
                    'bid_key' => $bidKey,
                    'message_type' => $type,
                    'from_field' => (string) ($proposal['from'] ?? ''),
                    'to_field' => (string) ($proposal['to'] ?? ''),
                    'at_route' => (string) ($proposal['at'] ?? ''),
                    'subject' => self::limit($subject, 255),
                    'proposal_size' => (int) ($proposal['size'] ?? $proposal['message_size'] ?? 0),
                    'raw_message' => $rawMessage,
                    'source_map_peer' => $peerCall,
                    'source_bbs' => self::limit((string) ($proposal['from'] ?? ''), 32),
                    'state' => 'pending_toss',
                    'received_at' => $now,
                ]);
                $storageType = 'incoming';
                $state = 'pending_toss';
            } else {
                $recipient = $type === 'P' && class_exists('CM_FIDO_Packet_Users')
                    ? CM_FIDO_Packet_Users::packetRecipient((string) ($proposal['to'] ?? ''))
                    : ['user_id' => 0, 'callsign' => '', 'status' => 'unmapped'];
                $recipientUserId = (int) ($recipient['user_id'] ?? 0);
                $origin = $type==='P' && method_exists(CM_FIDO_Packet_Bulletins::class,'mailboxPortColumn')
                    && CM_FIDO_Packet_Bulletins::mailboxPortColumn() ? ['mail_port'=>$this->mailPort] : [];
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                $ok = $wpdb->insert(CM_FIDO_Packet_Bulletins::deferred_table(), $origin + [
                    'bid_key' => $bidKey,
                    'message_type' => $type,
                    'from_field' => (string) ($proposal['from'] ?? ''),
                    'to_field' => (string) ($proposal['to'] ?? ''),
                    'at_route' => (string) ($proposal['at'] ?? ''),
                    'subject' => self::limit($subject, 255),
                    'message_date' => (string) ($proposal['message_date'] ?? ''),
                    'raw_headers' => (string) ($proposal['raw_headers'] ?? self::extractHeaderText($body)),
                    'raw_message' => $rawMessage,
                    'source_map_peer' => $peerCall,
                    'source_bbs' => self::limit((string) ($proposal['from'] ?? ''), 32),
                    'recipient_user_id' => $recipientUserId > 0 ? $recipientUserId : null,
                    'recipient_packet_id' => $recipient['packet_id'] ?? null,
                    'recipient_callsign' => $recipientUserId > 0 || !empty($recipient['packet_id']) ? (string) ($recipient['callsign'] ?? '') : '',
                    'recipient_status' => $type === 'P' ? (string) ($recipient['status'] ?? 'unmapped') : 'unmapped',
                    'state' => 'pending',
                    'received_at' => $now,
                ]);
                $storageType = 'deferred';
                $state = 'deferred';
            }
            if ($ok !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return false;
            }
            $storageId = $transitId > 0 ? $transitId : ($privateUpdate ? 0 : (int) $wpdb->insert_id);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $updated = $wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(), [
                'message_type' => $type,
                'storage_type' => $storageType,
                'storage_id' => $storageId,
                'state' => $state,
                'updated_at' => $now,
            ], ['bid_key' => $bidKey, 'state' => 'receiving']);
            if ($updated !== 1) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                $wpdb->query('ROLLBACK');
                return false;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Could not commit FBB storage transaction.');
            }
            ($this->log)(['event' => 'packet_fbb_inbound_message_committed', 'peer' => $peerCall, 'bid'=>$bidKey, 'message_type'=>$type]);
            if ($wpCounts !== null) {
                ($this->log)(['event' => 'packet_white_pages_processed', 'peer' => $peerCall, 'bid' => $bidKey] + $wpCounts);
            }
            if ($transitId > 0) {
                ($this->log)(['event' => 'packet_white_pages_transit_queued', 'peer' => $peerCall, 'bid' => $bidKey]);
                return true;
            }
            if ($privateUpdate) {
                return true;
            }
            if ($type === 'B') {
                if (!$this->tossIncomingBulletin($storageId)) {
                    ($this->log)(['event' => 'packet_fbb_bulletin_toss_pending', 'peer' => $peerCall, 'bid' => $bidKey]);
                }
            } else {
                $this->recordEvent($bidKey, $type, 'deferred_message_staged', $peerCall, (string) ($proposal['from'] ?? ''), 'Complete FBB message stored in the private deferred queue.');
                ($this->log)(['event' => 'packet_fbb_message_staged', 'peer' => $peerCall, 'message_type' => $type, 'bid' => $bidKey, 'storage' => $storageType]);
            }
            return true;
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            ($this->log)(['event' => 'packet_fbb_storage_error', 'peer' => $peerCall, 'message_type' => $type]);
            return false;
        }
    }

    /** Retry complete bulletin rows left pending by a temporary database failure. */
    private function tossPendingBulletins(): void
    {
        global $wpdb;
        $this->lastTossAttempt = time();
        if (!class_exists('CM_FIDO_Packet_Bulletins') || !isset($wpdb) || !is_object($wpdb)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i WHERE state = 'pending_toss' ORDER BY id ASC LIMIT 100",
            CM_FIDO_Packet_Bulletins::incoming_table()
        ));
        foreach ((array) $rows as $id) {
            $this->tossIncomingBulletin((int) $id);
        }
    }

    /**
     * Move one durable incoming row to a bulletin area or quarantine it.
     * The area counter, bulletin, BID state, audit event, and queue deletion
     * commit together so retries cannot create duplicate message numbers.
     */
    private function tossIncomingBulletin(int $incomingId): bool
    {
        global $wpdb;
        $incomingTable = CM_FIDO_Packet_Bulletins::incoming_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE id = %d AND state = 'pending_toss'",
            $incomingTable, $incomingId
        ), ARRAY_A);
        if (!is_array($row)) {
            return true;
        }

        $bidKey = (string) ($row['bid_key'] ?? '');
        $peerCall = (string) ($row['source_map_peer'] ?? '');
        $sourceBbs = (string) ($row['source_bbs'] ?? '');
        $rawMessage = (string) ($row['raw_message'] ?? '');
        $proposal = [
            'bid_key' => $bidKey,
            'type' => 'B',
            'from' => (string) ($row['from_field'] ?? ''),
            'to' => (string) ($row['to_field'] ?? ''),
            'at' => (string) ($row['at_route'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'message_date' => '',
            'raw_headers' => '',
            'body' => '',
        ];
        try {
            $headerEnd = strpos($rawMessage, "\r\n\r\n");
            if ($headerEnd === false) {
                $headerEnd = strpos($rawMessage, "\n\n");
            }
            $headerText = $headerEnd === false ? '' : substr($rawMessage, 0, $headerEnd);
            $looksLikeB2 = $headerText !== ''
                && preg_match('/^MID\s*:/im', $headerText)
                && preg_match('/^TYPE\s*:/im', $headerText)
                && preg_match('/^BODY\s*:/im', $headerText);
            if ($looksLikeB2) {
                $proposal = self::decodeB2Envelope($rawMessage, ['bid_key' => $bidKey]);
                if (strtoupper((string) ($proposal['type'] ?? '')) !== 'B') {
                    throw new RuntimeException('Stored B2 envelope is not a bulletin.');
                }
            } else {
                [$firstLine, $body] = self::splitSubject($rawMessage);
                // Older senders can repeat the title at the start of the payload.
                // A routing line belongs to the body even if an older import used it as the subject.
                $legacyTitle = $firstLine !== '' && $firstLine === (string) ($row['subject'] ?? '')
                    && !preg_match('/^R:\d{6}\/\d{4}/i', $firstLine);
                $proposal['body'] = $legacyTitle ? $body : $rawMessage;
                $proposal['raw_headers'] = self::extractHeaderText($proposal['body']);
            }
            $proposal['from'] = (string) ($row['from_field'] ?? ($proposal['from'] ?? ''));
            $proposal['to'] = (string) ($row['to_field'] ?? ($proposal['to'] ?? ''));
            $proposal['at'] = (string) ($row['at_route'] ?? ($proposal['at'] ?? ''));
            $proposal['subject'] = self::limit((string) ($row['subject'] ?? ($proposal['subject'] ?? '')), 255);
            if ($looksLikeB2) {
                // Keep the B2 date and body, while honoring the already stored proposal fields.
                $proposal['message_date'] = self::limit((string) ($proposal['message_date'] ?? ''), 64);
            }
            if (!isset($proposal['raw_headers']) || $proposal['raw_headers'] === '') {
                $proposal['raw_headers'] = self::extractHeaderText((string) ($proposal['body'] ?? ''));
            }
            if (!isset($proposal['body']) || !is_string($proposal['body'])) {
                throw new RuntimeException('Bulletin body could not be decoded.');
            }
        } catch (Throwable $error) {
            $proposal['reason'] = 'invalid_message';
            $proposal['detail'] = 'The completed bulletin could not be parsed safely.';
            $proposal['subject'] = self::limit((string) ($row['subject'] ?? ''), 255);
            $proposal['raw_headers'] = $headerText;
            $proposal['body'] = '';
            $proposal['message_date'] = '';
        }

        $areaTag = strtoupper(trim((string) ($row['to_field'] ?? '')));
        $invalidArea = !preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $areaTag);
        $invalidMessage = isset($proposal['reason']);
        $now = current_time('mysql', true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new RuntimeException('Could not begin bulletin toss transaction.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $bid = $wpdb->get_row($wpdb->prepare(
                'SELECT state, storage_type, storage_id FROM %i WHERE bid_key = %s FOR UPDATE', CM_FIDO_Packet_Bulletins::bids_table(),
                $bidKey
            ), ARRAY_A);
            if (!is_array($bid)) {
                throw new RuntimeException('BID reservation is missing.');
            }
            if ((string) ($bid['state'] ?? '') !== 'pending_toss'
                || (string) ($bid['storage_type'] ?? '') !== 'incoming'
                || (int) ($bid['storage_id'] ?? 0) !== $incomingId) {
                if (in_array((string) ($bid['state'] ?? ''), ['stored', 'quarantined'], true)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                    if ($wpdb->delete($incomingTable, ['id' => $incomingId]) !== 1) {
                        throw new RuntimeException('Could not discard duplicate pending bulletin row.');
                    }
                    if (!$this->recordEvent($bidKey, 'B', 'duplicate_discarded', $peerCall, $sourceBbs, 'A pending bulletin row referenced a BID already stored; duplicate content discarded.')) {
                        throw new RuntimeException('Could not record duplicate bulletin event.');
                    }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                    if ($wpdb->query('COMMIT') === false) {
                        throw new RuntimeException('Could not commit duplicate bulletin cleanup.');
                    }
                    ($this->log)(['event' => 'packet_fbb_duplicate_discarded', 'peer' => $peerCall, 'message_type' => 'B', 'bid' => $bidKey]);
                    return true;
                }
                throw new RuntimeException('BID reservation does not match the pending bulletin.');
            }

            if ($invalidMessage || $invalidArea) {
                $reason = $invalidMessage ? 'invalid_message' : 'invalid_area';
                $detail = $invalidMessage
                    ? (string) ($proposal['detail'] ?? 'The completed bulletin could not be parsed safely.')
                    : 'Bulletin area tag is invalid; no area was created.';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
                $quarantined = $wpdb->insert(CM_FIDO_Packet_Bulletins::quarantine_table(), [
                    'message_type' => 'B',
                    'bid' => $bidKey,
                    'area_tag' => self::limit($areaTag, 64),
                    'reason' => $reason,
                    'detail' => $detail,
                    'message_metadata' => wp_json_encode([
                        'from' => (string) ($proposal['from'] ?? ''),
                        'to' => (string) ($row['to_field'] ?? ''),
                        'at' => (string) ($row['at_route'] ?? ''),
                        'subject' => (string) ($proposal['subject'] ?? ''),
                        'source_map_peer' => $peerCall,
                    ]),
                    'raw_headers' => (string) ($proposal['raw_headers'] ?? ''),
                    'raw_message' => $rawMessage,
                    'source_map_peer' => $peerCall,
                    'source_bbs' => self::limit($sourceBbs, 32),
                    'received_at' => (string) ($row['received_at'] ?? $now),
                ]);
                if ($quarantined !== 1) {
                    throw new RuntimeException('Could not store bulletin quarantine row.');
                }
                $quarantineId = (int) $wpdb->insert_id;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                if ($wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(), [
                    'storage_type' => 'quarantine',
                    'storage_id' => $quarantineId,
                    'state' => 'quarantined',
                    'updated_at' => $now,
                ], ['bid_key' => $bidKey, 'state' => 'pending_toss']) !== 1) {
                    throw new RuntimeException('Could not finalize quarantined BID.');
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                if ($wpdb->delete($incomingTable, ['id' => $incomingId]) !== 1) {
                    throw new RuntimeException('Could not remove tossed input row.');
                }
                if (!$this->recordEvent($bidKey, 'B', $reason === 'invalid_area' ? 'invalid_area_quarantined' : 'invalid_message_quarantined', $peerCall, $sourceBbs, $detail)) {
                    throw new RuntimeException('Could not record bulletin quarantine event.');
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
                if ($wpdb->query('COMMIT') === false) {
                    throw new RuntimeException('Could not commit bulletin quarantine.');
                }
                ($this->log)(['event' => 'packet_fbb_bulletin_quarantined', 'peer' => $peerCall, 'bid' => $bidKey, 'reason' => $reason]);
                return true;
            }

            $areasTable = CM_FIDO_Packet_Bulletins::areas_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $areaInsert = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i (area_tag, display_name, enabled, next_message_number, created_at, updated_at) VALUES (%s, %s, 1, 1, %s, %s)",
                $areasTable, $areaTag,
                $areaTag,
                $now,
                $now
            ));
            if ($areaInsert === false) {
                throw new RuntimeException('Could not create bulletin area.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $area = $wpdb->get_row($wpdb->prepare(
                "SELECT id, next_message_number FROM %i WHERE area_tag = %s FOR UPDATE",
                $areasTable, $areaTag
            ), ARRAY_A);
            if (!is_array($area)) {
                throw new RuntimeException('Bulletin area is unavailable after creation.');
            }
            $messageNumber = max(1, (int) ($area['next_message_number'] ?? 1));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->update($areasTable, [
                'next_message_number' => $messageNumber + 1,
                'updated_at' => $now,
            ], ['id' => (int) $area['id']]) !== 1) {
                throw new RuntimeException('Could not advance bulletin area message number.');
            }
            $bulletinsTable = CM_FIDO_Packet_Bulletins::bulletins_table();
            $wireBody = $looksLikeB2 ? $proposal['body'] : $rawMessage;
            $adjustedColumns = [];
            // Legacy packet text can contain bytes the display columns cannot store.
            // Keep the original bytes in raw_message for forwarding and inspection.
            foreach (['body', 'raw_headers'] as $column) {
                $original = (string) ($proposal[$column] ?? '');
                $display = $wpdb->strip_invalid_text_for_column($bulletinsTable, $column, $original);
                if (!is_string($display)) {
                    throw new RuntimeException('Could not prepare bulletin display text.');
                }
                if ($display !== $original) {
                    $adjustedColumns[] = $column;
                    $proposal[$column] = $display;
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
            $inserted = $wpdb->insert($bulletinsTable, [
                'area_id' => (int) $area['id'],
                'message_number' => $messageNumber,
                'bid_key' => $bidKey,
                'message_type' => 'B',
                'from_field' => self::limit((string) ($proposal['from'] ?? ''), 128),
                'to_area' => $areaTag,
                'at_route' => self::limit((string) ($row['at_route'] ?? ''), 255),
                'subject' => self::limit((string) ($proposal['subject'] ?? ''), 255),
                'message_date' => self::limit((string) ($proposal['message_date'] ?? ''), 64),
                'body' => (string) ($proposal['body'] ?? ''),
                'raw_headers' => (string) ($proposal['raw_headers'] ?? ''),
                'raw_message' => $rawMessage,
                'source_map_peer' => $peerCall,
                'source_bbs' => self::limit($sourceBbs, 32),
                'received_at' => (string) ($row['received_at'] ?? $now),
                'created_at' => $now,
            ] + CM_FIDO_Packet_Bulletins::bulletin_date_fields(
                (string) ($proposal['message_date'] ?? ''),
                $looksLikeB2 ? '' : (string) ($proposal['body'] ?? ''),
                (string) ($row['received_at'] ?? $now)
            ));
            if ($inserted !== 1) {
                throw new RuntimeException('Could not store bulletin.');
            }
            $bulletinId = (int) $wpdb->insert_id;
            if (class_exists('CM_FIDO_Packet_Mail_Settings')
                && !CM_FIDO_Packet_Bulletins::queue_received_bulletin([
                    'bid' => $bidKey,
                    'area' => $areaTag,
                    'from' => (string) ($proposal['from'] ?? ''),
                    'distribution' => (string) ($proposal['at'] ?? ''),
                    'subject' => (string) ($proposal['subject'] ?? ''),
                    'date' => (string) ($proposal['message_date'] ?: gmdate('Y/m/d H:i', strtotime(($row['received_at'] ?? $now) . ' UTC') ?: time())),
                    'source_peer' => $peerCall,
                    'body' => $wireBody,
                    'b2_headers' => $looksLikeB2 ? $headerText : '',
                ], $this->localCall, CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes())) {
                throw new RuntimeException('Could not queue received bulletin deliveries.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(), [
                'storage_type' => 'bulletin',
                'storage_id' => $bulletinId,
                'state' => 'stored',
                'updated_at' => $now,
            ], ['bid_key' => $bidKey, 'state' => 'pending_toss']) !== 1) {
                throw new RuntimeException('Could not finalize bulletin BID.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            if ($wpdb->delete($incomingTable, ['id' => $incomingId]) !== 1) {
                throw new RuntimeException('Could not remove tossed input row.');
            }
            if (!$this->recordEvent($bidKey, 'B', 'bulletin_tossed', $peerCall, $sourceBbs, 'Bulletin stored in area ' . $areaTag . ' as message ' . $messageNumber . '.')) {
                throw new RuntimeException('Could not record bulletin toss event.');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Could not commit bulletin toss.');
            }
            if ($areaInsert === 1 && class_exists('CM_FIDO_QWK_State')) {
                CM_FIDO_QWK_State::register_area('packet', (int) $area['id']);
            }
            if ($adjustedColumns !== []) {
                ($this->log)(['event' => 'packet_fbb_bulletin_display_text_adjusted', 'peer' => $peerCall, 'bid' => $bidKey, 'columns' => $adjustedColumns]);
            }
            ($this->log)(['event' => 'packet_fbb_bulletin_tossed', 'message_type'=>'B', 'peer' => $peerCall, 'bid' => $bidKey, 'area' => $areaTag, 'message_number' => $messageNumber]);
            return true;
        } catch (Throwable $error) {
            $databaseError = (string) $wpdb->last_error;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This statement controls the current database transaction.
            $wpdb->query('ROLLBACK');
            ($this->log)([
                'event' => 'packet_fbb_toss_failed',
                'peer' => $peerCall,
                'bid' => $bidKey,
                'detail' => get_class($error) === RuntimeException::class ? $error->getMessage() : get_class($error),
                'receiver_line' => $error->getFile() === __FILE__ ? $error->getLine() : null,
                'database_error' => $databaseError !== '',
            ]);
            return false;
        }
    }

    private function reserveBid(string $bidKey, string $type, string $peerCall, string $sourceBbs): string
    {
        global $wpdb;
        $table = CM_FIDO_Packet_Bulletins::bids_table();
        $owner = $this->supervised || $this->discardFailed !== null ? $this->sessionOwner($peerCall) : '';
        // Known duplicates and active reservations are normal protocol results.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current ledger state across workers.
        $existing = $wpdb->get_row($wpdb->prepare('SELECT state FROM %i WHERE bid_key = %s', $table, $bidKey), ARRAY_A);
        if ($wpdb->last_error !== '') {
            return $this->bidReservationError($peerCall, $bidKey, $type, 'lookup', true);
        }
        if (is_array($existing)) {
            if ($owner !== '' && $existing['state'] === 'receiving') {
                $result = CM_FIDO_FBB_Recovery_DB::takeOverReceivingBid($peerCall, $owner, $bidKey,
                    $type === 'B2' ? '' : $type, self::limit($sourceBbs, 32));
                if ($result === 'reserved') {
                    ($this->log)(['event'=>'packet_fbb_orphaned_bid_reclaimed', 'peer'=>$peerCall, 'bid'=>$bidKey]);
                } elseif ($result === 'bid_reservation_failed') {
                    return $this->bidReservationError($peerCall, $bidKey, $type, 'takeover', true);
                }
                return $result;
            }
            return self::existingBidResult($existing);
        }

        $now = current_time('mysql', true);
        // The primary key remains the atomic arbiter if another worker reserves
        // this BID after the lookup. Suppress only this INSERT's raw SQL error;
        // report unexpected failures below, and always restore wpdb's setting.
        $messageType = $type === 'B2' ? '' : $type;
        $source = self::limit($sourceBbs, 32);
        $previousSuppression = $wpdb->suppress_errors(true);
        try {
            if ($owner !== '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim the BID and its receiver session in one write under the live peer lock.
                $inserted = $wpdb->query($wpdb->prepare("INSERT INTO %i
                    (bid_key,message_type,storage_type,state,source_map_peer,source_bbs,receiver_session,received_at,updated_at)
                    SELECT %s,%s,'incoming','receiving',%s,%s,%s,%s,%s WHERE IS_USED_LOCK(%s)=CONNECTION_ID()",
                    $table, $bidKey, $messageType, $peerCall, $source, $owner, $now, $now, CM_FIDO_FBB_Recovery_DB::ownerLockName($peerCall)));
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Shared reservation for receivers outside the AX/IP ownership journal.
                $inserted = $wpdb->insert($table, ['bid_key'=>$bidKey, 'message_type'=>$messageType, 'storage_type'=>'incoming',
                    'state'=>'receiving', 'source_map_peer'=>$peerCall, 'source_bbs'=>$source, 'received_at'=>$now, 'updated_at'=>$now]);
            }
            $insertError = (string) $wpdb->last_error;
        } finally {
            $wpdb->suppress_errors($previousSuppression);
        }
        if ($inserted === 1) {
            return 'reserved';
        }

        // Confirm a competing reservation in the ledger only on an expected
        // duplicate-key error. Unknown or unrelated failures must remain visible
        // and retryable, rather than being mistaken for permanent rejection.
        if (stripos($insertError, 'Duplicate entry ') === 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the competing ledger row across workers.
            $existing = $wpdb->get_row($wpdb->prepare('SELECT state FROM %i WHERE bid_key = %s', $table, $bidKey), ARRAY_A);
            if ($wpdb->last_error !== '') {
                return $this->bidReservationError($peerCall, $bidKey, $type, 'conflict_lookup', true);
            }
            if (is_array($existing)) {
                $result = self::existingBidResult($existing);
                if ($result !== 'bid_reservation_failed') {
                    return $result;
                }
            }
            return $this->bidReservationError($peerCall, $bidKey, $type, 'conflict_unconfirmed', true);
        }
        return $this->bidReservationError($peerCall, $bidKey, $type, 'insert', $insertError !== '');
    }

    private static function existingBidResult(array $existing): string
    {
        $state = $existing['state'] ?? null;
        if ($state === 'receiving') {
            return 'bid_in_progress';
        }
        return in_array($state, ['stored', 'quarantined', 'pending_toss', 'deferred', 'queued', 'forwarded'], true)
            ? 'duplicate_bid'
            : 'bid_reservation_failed';
    }

    private function bidReservationError(string $peerCall, string $bidKey, string $type, string $stage, bool $databaseError): string
    {
        // Keep genuine errors observable without emitting a raw SQL statement.
        ($this->log)(['event' => 'packet_fbb_bid_reservation_error', 'peer' => $peerCall, 'bid' => $bidKey,
            'message_type' => $type, 'stage' => $stage, 'database_error' => $databaseError]);
        return 'bid_reservation_failed';
    }

    private function bidRefusal(string $bidKey, string $type, string $peerCall, string $sourceBbs, string $reason): array
    {
        $duplicate = $reason === 'duplicate_bid';
        if ($duplicate) {
            $this->recordEvent($bidKey, $type === 'B2' ? '' : $type, 'duplicate_rejected', $peerCall, $sourceBbs, 'Duplicate BID refused at proposal.');
        }
        ($this->log)([
            'event' => $duplicate ? 'packet_fbb_duplicate_rejected' : 'packet_fbb_bid_deferred',
            'peer' => $peerCall,
            'message_type' => $type,
            'bid' => $bidKey,
            'reason' => $reason,
        ]);
        return ['accepted' => false, 'mark' => $duplicate ? '-' : '=', 'bid_key' => $bidKey, 'reason' => $reason];
    }

    private function releaseReservations(array $proposals): void
    {
        global $wpdb;
        foreach ($proposals as $proposal) {
            if (!empty($proposal['accepted']) && !empty($proposal['bid_key']) && empty($proposal['retained_reservation'])) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->delete(CM_FIDO_Packet_Bulletins::bids_table(), ['bid_key' => (string) $proposal['bid_key'], 'state' => 'receiving']);
            }
        }
    }

    private function recordEvent(string $bidKey, string $type, string $event, string $peerCall, string $sourceBbs, string $detail): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert(CM_FIDO_Packet_Bulletins::events_table(), [
            'bid_key' => $bidKey,
            'message_type' => $type,
            'event_type' => $event,
            'source_map_peer' => $peerCall,
            'source_bbs' => self::limit($sourceBbs, 32),
            'detail' => $detail,
            'occurred_at' => current_time('mysql', true),
        ]) === 1;
    }

    private function sendGreeting(string $peerCall): void
    {
        // B2 includes B1's CRC and LZHUF block encoding. F enables FBB proposals.
        $this->sendLine($peerCall, '[BPQ-0.1.1.0-B2F]' . "\r" . 'de ' . $this->bbsName . ">\r\n");
    }

    private function sendLine(string $peerCall, string $text): void
    {
        if (!$this->useDatabaseCheckpoint || !$this->recordSendIntents) {
            ($this->sendText)($peerCall, $text);
            return;
        }
        if ($this->sendSequence > 2147483647) {
            throw new RuntimeException('FBB send intent sequence exhausted.');
        }
        $sequence = $this->sendSequence++;
        $outstanding = [];
        foreach ($this->frameClaims as $id => $owner) if ($owner === $peerCall) $outstanding[] = $id;
        try {
            if (!CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peerCall)
                || !CM_FIDO_FBB_Recovery_DB::beginIntent($peerCall, $this->sessionOwner($peerCall), $sequence, $outstanding)) {
                throw new RuntimeException('FBB send blocked by recovery.');
            }
            $accepted = ($this->sendText)($peerCall, $text);
            if (!is_bool($accepted) || !CM_FIDO_FBB_Recovery_DB::ownerIsHeld($peerCall)
                || !CM_FIDO_FBB_Recovery_DB::finishIntent($peerCall, $this->sessionOwner($peerCall), $sequence, $accepted)) {
                throw new RuntimeException('FBB send outcome uncertain.');
            }
        } catch (Throwable $error) {
            ($this->log)(['event'=>'packet_fbb_send_outcome_uncertain','peer'=>$peerCall]);
            $this->disconnectFallback($peerCall);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal protocol exception, not HTML. Preserve the original failure for the CLI supervisor.
            throw new RuntimeException('FBB send outcome uncertain.',0,$error);
        }
        if (!$accepted) {
            $this->disconnectFallback($peerCall);
            throw new RuntimeException('FBB send queue refused the frame.');
        }
    }

    private function loadSession(string $peerCall): array
    {
        if (isset($this->sessions[$peerCall])) {
            $state = $this->sessions[$peerCall];
            foreach (['current_message', 'record_buffer', 'binary_payload'] as $field) {
                $decoded = base64_decode((string) ($state[$field . '_base64'] ?? ''), true);
                $state[$field] = is_string($decoded) ? $decoded : '';
            }
            return $state;
        }
        $path = $this->sessionPath($peerCall);
        if ($this->useDatabaseCheckpoint) {
            $state = CM_FIDO_FBB_Recovery_DB::loadCheckpoint($peerCall, true);
        } else {
            $json = @file_get_contents($path);
            $state = is_string($json) ? json_decode($json, true) : null;
        }
        if (!is_array($state)) {
            $state = $this->emptySession($peerCall);
        }
        $state['line_buffer'] = isset($state['line_buffer']) ? (string) $state['line_buffer'] : '';
        foreach (['current_message', 'record_buffer', 'binary_payload'] as $field) {
            $decoded = base64_decode((string) ($state[$field . '_base64'] ?? ''), true);
            $state[$field] = is_string($decoded) ? $decoded : '';
        }
        $state['pending_queue_ids'] = array_values(array_unique(array_filter((array) ($state['pending_queue_ids'] ?? []), static function ($id): bool {
            return is_string($id) && preg_match('/^\d{14}-[a-f0-9]{16}$/D', $id) === 1;
        })));
        $this->sessions[$peerCall] = $state;
        return $state;
    }

    private function saveSession(string $peerCall, array $state): bool
    {
        $state['peer'] = $peerCall;
        foreach (['current_message', 'record_buffer', 'binary_payload'] as $field) {
            $state[$field . '_base64'] = base64_encode((string) ($state[$field] ?? ''));
            unset($state[$field]);
        }
        $path = $this->sessionPath($peerCall);
        if ($this->useDatabaseCheckpoint) {
            $saved = CM_FIDO_FBB_Recovery_DB::saveCheckpoint($peerCall, $state, true);
            if (!$saved) {
                $this->disconnectFallback($peerCall);
                throw new RuntimeException('FBB checkpoint unavailable.');
            }
            if ($saved) $this->sessions[$peerCall] = $state;
            return $saved;
        }
        if (self::isEmptySession($state)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local FBB spool and checkpoint atomicity and permissions.
            if ((is_file($path) || is_link($path)) && !@unlink($path)) {
                return false;
            }
            $this->sessions[$peerCall] = $state;
            return true;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Preserve local FBB spool and checkpoint atomicity and permissions.
        if (!is_dir($this->sessionDirectory) && !@mkdir($this->sessionDirectory, 0750, true)) {
            return false;
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || strlen($json) > self::MAX_SESSION_BYTES * 2) {
            return false;
        }
        $temporary = $path . '.tmp.' . getmypid();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Preserve local FBB spool and checkpoint atomicity and permissions.
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false || !@rename($temporary, $path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local FBB spool and checkpoint atomicity and permissions.
            @unlink($temporary);
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve local FBB spool and checkpoint atomicity and permissions.
        @chmod($path, 0640);
        $this->sessions[$peerCall] = $state;
        return true;
    }

    /** Complete the matching database claim after the worker removed its spool record. */
    public function completeFrameClaim(string $frameId): bool
    {
        $peer = $this->frameClaims[$frameId] ?? null;
        if (!is_string($peer) || !$this->useDatabaseCheckpoint) return false;
        if (!CM_FIDO_FBB_Recovery_DB::completeClaim($peer, $this->sessionOwner($peer), $frameId, true)) return false;
        unset($this->frameClaims[$frameId]);
        $state = $this->sessions[$peer] ?? [];
        if (!$this->supervised && self::isEmptySession($state) && !in_array($peer, $this->frameClaims, true)) {
            $this->disconnectFallback($peer);
        }
        return true;
    }

    private static function isEmptySession(array $state): bool
    {
        if (!in_array($state['phase'] ?? '', ['idle', 'complete'], true)
            || ($state['pending_queue_ids'] ?? null) !== []
            || !empty($state['active']) || !empty($state['receiving'])) {
            return false;
        }
        foreach (['proposals', 'current_proposal', 'accepted_indexes', 'line_buffer', 'restart_header',
            'current_message_base64', 'record_buffer_base64', 'binary_payload_base64'] as $field) {
            if (isset($state[$field]) && $state[$field] !== [] && $state[$field] !== '') {
                return false;
            }
        }
        return true;
    }

    /** Sweep historic empty parser state without touching frame or restart files. */
    public static function cleanupEmptySessions(string $spool, int $now): int
    {
        $removed = 0;
        foreach (glob(rtrim($spool, '/') . '/.fbb-sessions/*.json') ?: [] as $path) {
            if (is_link($path) || !is_file($path) || !preg_match('/^[a-f0-9]{64}\.json$/D', basename($path))) {
                continue;
            }
            $stat = @stat($path);
            if (!$stat || $now - $stat['mtime'] < 120 || $stat['size'] > 8192) {
                continue;
            }
            $json = @file_get_contents($path, false, null, 0, 8193);
            $state = is_string($json) ? json_decode($json, true) : null;
            // Legacy completed checkpoints can retain an obsolete active flag.
            // Preserve them while any referenced frame still exists.
            if (is_array($state) && ($state['phase'] ?? '')==='complete' && is_array($state['safe_queue_ids'] ?? null)) {
                foreach ($state['safe_queue_ids'] as $id) {
                    if (!is_string($id) || !preg_match('/^\d{14}-[a-f0-9]{16}$/D',$id)
                        || file_exists("$spool/$id.json") || file_exists("$spool/.quarantine/$id.json")) continue 2;
                }
                $state['active']=false;
            }
            if (!is_array($state) || !self::isEmptySession($state)) {
                continue;
            }
            clearstatcache(true, $path);
            $current = @lstat($path);
            if ($current && $current['ino'] === $stat['ino'] && $current['dev'] === $stat['dev']
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local FBB spool and checkpoint atomicity and permissions.
                && $current['mtime'] === $stat['mtime'] && @unlink($path)) {
                ++$removed;
            }
        }
        return $removed;
    }

    /** One bounded restart checkpoint per peer, keyed to the exact message proposal. */
    private function restartKey(array $proposal): string
    {
        if (empty($proposal['b1_crc']) || empty($proposal['bid_key'])) {
            return '';
        }
        unset($proposal['restart_offset']);
        return hash('sha256', serialize($proposal));
    }

    private function loadRestart(string $peerCall, array $proposal): string
    {
        $key = $this->restartKey($proposal);
        if ($key === '') {
            return '';
        }
        $path = $this->sessionPath($peerCall) . '.restart';
        if ($this->useDatabaseCheckpoint) return CM_FIDO_FBB_Recovery_DB::restartPrefix($peerCall,$key);
        if (is_link($path) || !is_file($path)) return '';
        $mtime = @filemtime($path);
        if ($mtime === false || time() - $mtime > 2 * 86400) {
            return '';
        }
        $data = @file_get_contents($path, false, null, 0, 1000064);
        if (!is_string($data) || strlen($data) < 70 || strlen($data) > 1000063 || !hash_equals($key, substr($data, 0, 64))) {
            return '';
        }
        $prefix = substr($data, 64);
        if (isset($proposal['compressed_size']) && strlen($prefix) > (int) $proposal['compressed_size'] + 6) {
            return '';
        }
        return $prefix;
    }

    private function saveRestart(string $peerCall, array $state): void
    {
        $payload = (string) ($state['binary_payload'] ?? '');
        $key = $this->restartKey((array) ($state['current_proposal'] ?? []));
        if (empty($state['receiving']) || $key === '' || strlen($payload) < 6) {
            return;
        }
        $path = $this->sessionPath($peerCall) . '.restart';
        $temporary = $path . '.tmp.' . getmypid();
        $data = $key . substr($payload, 0, 999999);
        if (@file_put_contents($temporary, $data, LOCK_EX) === strlen($data)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve local FBB spool and checkpoint atomicity and permissions.
            @chmod($temporary, 0640);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Preserve local FBB spool and checkpoint atomicity and permissions.
            if (@rename($temporary, $path)) {
                clearstatcache(true, $path);
                return;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local FBB spool and checkpoint atomicity and permissions.
        @unlink($temporary);
        ($this->log)(['event' => 'packet_fbb_restart_checkpoint_failed', 'peer' => $peerCall]);
    }

    private function forgetRestart(string $peerCall, array $proposal): void
    {
        if ($this->useDatabaseCheckpoint) {
            CM_FIDO_FBB_Recovery_DB::restartPrefix($peerCall,$this->restartKey($proposal),true);
            return;
        }
        if ($this->loadRestart($peerCall, $proposal) !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve local FBB spool and checkpoint atomicity and permissions.
            @unlink($this->sessionPath($peerCall) . '.restart');
        }
    }

    private function sessionPath(string $peerCall): string
    {
        return $this->sessionDirectory . '/' . hash('sha256', $this->sessionNamespace . $peerCall) . '.json';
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
            'record_buffer' => '',
            'binary_payload' => '',
            'binary_checksum' => 0,
            'binary_title' => '',
            'binary_header_received' => false,
            'current_proposal' => [],
            'remote_capabilities' => [],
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
        // BPQ strips optional @MPS@R relay decoration from BIDs before
        // duplicate lookup; keep the same global duplicate-key behavior.
        if (strpos($bid, '@') !== false) {
            $bid = explode('@', $bid, 2)[0];
        }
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
