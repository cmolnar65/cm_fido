<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-fbb-event.php';
require_once __DIR__ . '/class-cm-fido-fbb-calling-station.php';

require_once __DIR__ . '/class-cm-fido-fbb-encoder.php';
require_once __DIR__ . '/class-cm-fido-netrom-terminal-circuit.php';

/** Scheduled outbound FBB sessions over the existing AX.25/AXIP link engine. */
final class CM_FIDO_AX25_FBB_Forwarder
{
    private array $sessions = [];
    private array $lastAttempt = [];
    private array $disconnectWhenIdle = [];
    private array $unsupportedSettingsLogged = [];
    private string $bbsCall;
    private CM_FIDO_FBB_Encoder $encoder;
    private $sendText;
    private $log;
    private $prepareIncoming;
    private $abandonIncoming;
    private array $routeWarnings = [];

    private array $pollDeferrals = [];
    /** Direct polls retain ownership while an idle link is being recycled. */
    private array $pollHandoffs = [];
    private bool $queueBatchErrorLogged = false;
    private array $manualPolls = [];
    private array $beaconPolls = [];
    private array $beaconCooldown = [];
    private array $netrom = [];
    private int $netromId = 0;
    private array $queuedRetry = [];
    private array $connectionRetry = [];
    private array $lastTransferProgress = [];
    private const CONNECTION_RETRY_SECONDS = 300;
    private const QUEUED_RETRY_BASE = 30;
    private const QUEUED_RETRY_MAX = 300;

    public function __construct(string $bbsCall, callable $sendText, callable $log, ?callable $prepareIncoming = null, ?callable $abandonIncoming = null, private string $localAx25Call = '', private bool $queuedRetryBackoff = false, private int $transportPort = 1, private string $transport = 'ax25', private bool $journal = false,
        private ?array $environment = null, private ?Closure $retireFrame = null, private ?Closure $archiveBanner = null,
        private ?Closure $startReverseReceiver = null)
    {
        $this->bbsCall = strtoupper(trim($bbsCall));
        $this->sendText = $sendText;
        $this->log = $log;
        $this->prepareIncoming = $prepareIncoming;
        $this->abandonIncoming = $abandonIncoming;
        $this->encoder = new CM_FIDO_FBB_Encoder();
        $saved = $this->environment && $this->transport === 'pickup' ? [] : get_option($this->runtimeOption(), []);
        $this->lastAttempt = is_array($saved) ? $saved : [];
    }

    private function warnRoute(string $partner, string $reason): void
    {
        if ($this->transport !== 'ax25' || ($this->routeWarnings[$partner] ?? '') === $reason) return;
        $this->routeWarnings[$partner] = $reason;
        ($this->log)(['event'=>'packet_fbb_configuration_warning','peer'=>$partner,'reason'=>$reason]);
    }

    private function runtimeOption(): string
    {
        return 'cm_fido_packet_forwarding_runtime' . ($this->transportPort === 1 ? '' : '_port_' . $this->transportPort);
    }

    public static function rfPeers(array $routes, int $port): array
    {
        $peers = [];
        foreach ($routes as $route) {
            $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
            if (!empty($route['enabled']) && !empty($route['fbb_blocked']) && empty($route['netrom_mailbox'])
                && $script !== null && $script['port'] === $port && $script['peer'] !== '') {
                $peers[] = $script['peer'];
            }
        }
        return array_values(array_unique($peers));
    }

    public function activePeers(): array
    {
        return $this->sessions;
    }

    /**
     * Peers reserved for direct FBB work must not be automatically connected.
     * NET/ROM sessions keep their neighbor link under the normal node policy.
     *
     * @return array<string, bool> Peer callsigns reserved from auto-connect.
     */
    public function autoConnectReservations(): array
    {
        $reserved = [];
        foreach ($this->pollHandoffs as $peer => $_partner) {
            $reserved[(string) $peer] = true;
        }
        foreach ($this->sessions as $peer => $session) {
            if (empty($session['partner']['netrom_mailbox'])) {
                $reserved[(string) $peer] = true;
            }
        }
        foreach ($this->disconnectWhenIdle as $peer => $_pending) {
            if (!isset($this->netrom[$peer])) {
                $reserved[(string) $peer] = true;
            }
        }
        return $reserved;
    }

    private function releasePollHandoff(string $peer, string $reason): void
    {
        if (!isset($this->pollHandoffs[$peer])) {
            return;
        }
        unset($this->pollHandoffs[$peer]);
        ($this->log)(['event' => 'packet_fbb_link_reservation_released', 'peer' => $peer, 'reason' => $reason]);
    }

    public function reverseMode(string $peer): ?string
    {
        $session = $this->sessions[$peer] ?? [];
        return in_array($session['phase'] ?? '', ['waiting_reverse_receiver', 'reverse_receive'], true) ? $session['mode'] : null;
    }

    /** Inline compatibility path also hands off only the bytes after the reply. */
    public function takeHandoff(string $peer): ?string
    {
        $remaining=$this->sessions[$peer]['handoff'] ?? null;
        unset($this->sessions[$peer]['handoff']);
        return $remaining;
    }

    public function isAwaitingReverseSidAck(string $peer): bool
    {
        return ($this->sessions[$peer]['phase'] ?? '') === 'waiting_reverse_sid_ack';
    }

    public function requestPoll(string $call, array $routes, array $peerCalls, array $unavailable, bool $reverseOnly = false): string
    {
        if ($reverseOnly && ($this->transport !== 'ax25' || $this->transportPort !== 1)) {
            return 'A reverse-only NET/ROM poll requires Port 1 AX/IP.';
        }
        // The CLI takes the MAP callsign, which can differ from the partner callsign.
        $matches = array_values(array_filter($routes, fn(array $route): bool => $reverseOnly
            ? !empty($route['enabled']) && !empty($route['fbb_blocked']) && !empty($route['netrom_mailbox'])
                && $this->routeTransportPeer($route, $peerCalls) === $call
            : $route['callsign'] === $call));
        $route = count($matches) === 1 ? $matches[0] : [];
        if (empty($route['enabled']) || empty($route['fbb_blocked'])) {
            return $reverseOnly ? "Exactly one enabled NET/ROM FBB route is required for MAP $call."
                : 'An enabled FBB forwarding partner is required.';
        }
        $peer = $this->routeTransportPeer($route, $peerCalls);
        if ($peer === '') {
            return "No usable Port 1 MAP for $call.";
        }
        if ($reverseOnly && empty($route['request_reverse'])
            && !str_contains(self::connectSteps((string) ($route['connect_script'] ?? ''))['types'] ?? '', 'R')) {
            return "Reverse forwarding is disabled for $call.";
        }
        if (isset($unavailable[$peer])) {
            return "Port 1 transport is stopped or unavailable for $call.";
        }
        if (isset($this->sessions[$peer]) || isset($this->netrom[$peer])) {
            return "A forwarding session is already active on $peer.";
        }
        if (!$this->withinTimes((string) ($route['times'] ?? ''), time())) {
            return "Outside the allowed forwarding times for $call.";
        }
        $partner = $route['callsign'];
        if (($this->manualPolls[$partner]['expires'] ?? 0) > time()) {
            return "An immediate poll is already pending for $call.";
        }
        $this->manualPolls[$partner] = ['expires' => time() + 300, 'reverse_peer' => $reverseOnly ? $peer : ''];
        return $reverseOnly ? "Reverse-only NET/ROM poll scheduled for $call, subject to link availability."
            : "Immediate poll scheduled for $call, subject to link availability.";
    }

    public function requestBeaconPoll(string $source, array $routes, array $peerCalls, callable $verified, callable $forStation): bool
    {
        $now = time();
        $matches = [];
        foreach ($routes as $route) {
            $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
            if ($script === null || empty($route['enabled']) || empty($route['fbb_blocked'])
                || (empty($route['request_reverse']) && strpos($script['types'], 'R') === false)) {
                continue;
            }
            $peer = $this->routeTransportPeer($route, $peerCalls, $script);
            $call = (string) $route['callsign'];
            $remoteBbs = preg_split('/\s+/', strtoupper(trim((string) ($route['at_callsign'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY);
            if ($peer !== '' && in_array($source, array_merge([$peer, $call, explode('-', $peer, 2)[0]], $remoteBbs), true)
                && $verified($peer)) {
                $matches[] = [$call, $peer, (string) ($route['times'] ?? '')];
            }
        }
        if (count($matches) !== 1) {
            return false;
        }
        [$call, $peer, $times] = $matches[0];
        if (($this->beaconCooldown[$peer] ?? 0) > $now || !$this->withinTimes($times, $now)
            || !$forStation()) {
            return false;
        }
        $this->beaconCooldown[$peer] = $now + 300;
        $this->beaconPolls[$call] = $now + 300;
        ($this->log)(['event' => 'packet_mail_for_poll_requested', 'peer' => $peer, 'partner' => $call]);
        return true;
    }

    /** Automatic connection eligibility is shared by all poll sources on this worker/port. */
    public function automaticRetryAfter(string $peer): int
    {
        return max($this->connectionRetry[$peer] ?? 0, $this->queuedRetry[$peer]['until'] ?? 0);
    }

    private function deferConnectionRetry(string $peer, string $reason): void
    {
        $seconds = max(30,min(86400,(int)($this->sessions[$peer]['partner']['retry_cooldown'] ?? self::CONNECTION_RETRY_SECONDS)));
        $this->connectionRetry[$peer] = time() + $seconds;
        ($this->log)(['event' => 'packet_fbb_connection_retry_backoff', 'peer' => $peer,
            'port' => $this->transportPort, 'reason' => $reason,
            'retry_after_seconds' => $seconds,
            'retry_at' => $this->connectionRetry[$peer]]);
    }

    /** An RF beacon admits a one-shot pickup on its own connected AX.25 port. */
    public function beginRfPickup(string $peer, array $route, CM_FIDO_AX25_Link_Engine $links, callable $sendFrame): bool
    {
        if (isset($this->sessions[$peer]) || $links->isConnected($peer) || $links->isConnecting($peer)
            || $this->automaticRetryAfter($peer) > time()
            || !$this->withinTimes((string) ($route['times'] ?? ''), time())) {
            return false;
        }
        $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
        if ($script === null || (empty($route['request_reverse']) && strpos($script['types'], 'R') === false)) {
            return false;
        }
        $route['netrom_mailbox'] = false;
        $this->sessions[$peer] = [
            'partner' => $route, 'script' => $script, 'reverse_due' => true, 'reverse_only' => true,
            'phase' => 'connecting', 'buffer' => '', 'started_at' => microtime(true),
            'sent_payload' => false, 'remote_sid' => '',
        ];
        if (!$links->connectPeer($peer, $sendFrame, $this->log, true)) {
            unset($this->sessions[$peer]);
            return false;
        }
        ($this->log)(['event' => 'packet_fbb_outbound_session_started', 'peer' => $peer,
            'transport' => 'kiss', 'reverse_poll' => true, 'mail_for_poll' => true]);
        return true;
    }

    /** Check the independent forwarding and reverse poll schedules. */
    public function tick(array $routes, CM_FIDO_AX25_Link_Engine|CM_FIDO_VARA_Port $links, array $peerCalls, callable $sendFrame, array $terminalPeers = [], ?callable $hasInboundConversation = null, bool $batchQueueLookup = false, ?array $queueSnapshot = null, ?callable $selection = null, array $draining = []): void
    {
        // Keep each peer's queued and unacknowledged data until its AX.25
        // window is drained; do not make other peers wait for that drain.
        foreach (array_keys($this->disconnectWhenIdle) as $peer) {
            if (!isset($this->netrom[$peer]) && !isset($terminalPeers[$peer])
                && ((!$links->isConnected($peer) && !$links->isConnecting($peer) && !$links->isDisconnecting($peer))
                    || $links->disconnectPeer($peer, $sendFrame, $this->log, true))) {
                unset($this->disconnectWhenIdle[$peer]);
            }
        }
        // A reload blocks new work only. It must never obstruct existing DISC/UA cleanup.
        $terminalPeers += $draining;
        $now = time();
        // A pending direct-link handoff must not outlive its configured route,
        // allowed window, or a terminal/inbound reservation for that peer.
        if ($this->pollHandoffs !== []) {
            $eligible = [];
            foreach ($routes as $route) {
                if (!is_array($route) || empty($route['enabled']) || empty($route['fbb_blocked'])
                    || !empty($route['netrom_mailbox'])
                    || !$this->withinTimes((string) ($route['times'] ?? ''), $now)) {
                    continue;
                }
                $routePeer = strtoupper(trim((string) ($route['callsign'] ?? '')));
                $mapped = $this->routeTransportPeer($route, $peerCalls);
                if ($routePeer !== '' && $mapped !== '') {
                    $eligible[$mapped][$routePeer] = true;
                }
            }
            foreach ($this->pollHandoffs as $peer => $partner) {
                if (empty($eligible[$peer][$partner]) || isset($terminalPeers[$peer])
                    || ($hasInboundConversation !== null && $hasInboundConversation((string) $peer))) {
                    $this->releasePollHandoff((string) $peer, 'route_or_peer_unavailable');
                }
            }
        }
        foreach ($this->manualPolls as $call => $poll) {
            if ($poll['expires'] <= $now) {
                unset($this->manualPolls[$call]);
                ($this->log)(['event' => 'packet_fbb_manual_poll_expired', 'partner' => $call]);
            }
        }
        $this->beaconPolls = array_filter($this->beaconPolls, static fn(int $expires): bool => $expires > $now);
        $queueBatchChecked = false;
        $queuedPartners = null;
        foreach ($routes as $route) {
            if ($this->transportPort > 1 && ($this->sessions || $this->disconnectWhenIdle)) {
                break;
            }
            if (!is_array($route) || empty($route['enabled'])) {
                continue;
            }
            $routePeer = strtoupper(trim((string) ($route['callsign'] ?? '')));
            if (empty($route['fbb_blocked'])) {
                if ($routePeer !== '' && empty($this->unsupportedSettingsLogged[$routePeer])) {
                    ($this->log)(['event' => 'packet_fbb_outbound_disabled', 'peer' => $routePeer, 'reason' => 'fbb_blocked_mode_required']);
                    $this->unsupportedSettingsLogged[$routePeer] = true;
                }
                continue;
            }
            $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
            if ($script === null) {
                $this->warnRoute($routePeer, 'invalid_connect_script');
                continue;
            }
            $peer = $this->routeTransportPeer($route, $peerCalls, $script);
            if ($this->transport === 'ax25' && $script['port'] <= 1) {
                if ($script['peer'] === '' && $peer !== $routePeer) {
                    $baseCounts ??= array_count_values(array_map(static fn($call)=>explode('-', $call)[0], $peerCalls));
                }
                if ($peer === '') $this->warnRoute($routePeer, 'no_available_map');
                elseif ($script['peer'] === '' && $peer !== $routePeer && ($baseCounts[explode('-', $routePeer)[0]] ?? 0) > 1) {
                    $this->warnRoute($routePeer, 'ambiguous_map_ssid');
                }
                elseif (!$script['mbl'] && (empty($route['allow_binary']) || (empty($route['use_b1']) && empty($route['use_b2'])))) {
                    $this->warnRoute($routePeer, 'no_binary_mode_enabled');
                } else unset($this->routeWarnings[$routePeer]);
            }
            $route['script_types'] = $script['types'];
            // A different partner sharing this MAP must not steal a handoff.
            if (isset($this->pollHandoffs[$peer]) && $this->pollHandoffs[$peer] !== $routePeer) {
                continue;
            }
            if ($routePeer === '' || $peer === '' || $links->isDisconnecting($peer)
                || isset($this->sessions[$peer]) || isset($this->netrom[$peer])
                || ($this->transportPort > 1 && $links->isConnecting($peer))) {
                continue;
            }
            if (!$this->withinTimes((string) ($route['times'] ?? ''), $now)) {
                continue;
            }
            [$last, $interval, $reverseInterval] = $this->schedule($route, $peer, $now);
            $manualPoll = $this->manualPolls[$routePeer] ?? null;
            $manual = $manualPoll !== null;
            $reversePeer = $manualPoll['reverse_peer'] ?? '';
            $reverseOnly = $reversePeer !== '';
            $beaconPoll = isset($this->beaconPolls[$routePeer]);
            $reverseEnabled = !empty($route['request_reverse']) || str_contains($script['types'], 'R');
            if ($reverseOnly && ($reversePeer !== $peer || empty($route['netrom_mailbox']) || !$reverseEnabled)) {
                continue;
            }
            $forwardDue = !$reverseOnly && ($manual || $now - (int) ($last['forward'] ?? 0) >= $interval);
            $reverseDue = $reverseEnabled
                && ($manual || $beaconPoll || $now - (int) ($last['reverse'] ?? 0) >= $reverseInterval);
            // A sysop's explicit one-shot poll may override the automatic cooldown,
            // but still respects allowed times, reservations and live session checks.
            if (!$manual && $now < $this->automaticRetryAfter($peer)) {
                if (($this->pollHandoffs[$peer] ?? '') === $routePeer) {
                    $this->releasePollHandoff($peer, 'retry_backoff');
                }
                continue;
            }
            if (isset($draining[$peer])) continue;
            // Combine near-due automatic work on the same route. Never postpone queued mail.
            $merge = $this->transport === 'ax25' && !$manual && !$beaconPoll ? 10 : 0;
            $forwardSoon = $merge && $now + $merge >= ($last['forward'] ?? 0) + $interval;
            $reverseSoon = $merge && (!empty($route['request_reverse']) || str_contains($script['types'], 'R'))
                && $now + $merge >= ($last['reverse'] ?? 0) + $reverseInterval;
            $lookForMail = !$reverseOnly && (($reverseDue && $forwardSoon) || $forwardDue || !empty($route['send_new_without_poll']));
            if ($batchQueueLookup && $lookForMail && !$forwardDue && !$reverseDue) {
                if (!$queueBatchChecked) {
                    $queuedPartners = $queueSnapshot ?? $this->queuedImmediatePartners($routes);
                    $queueBatchChecked = true;
                }
                $lookForMail = $queuedPartners === null || isset($queuedPartners[$routePeer]);
            }
            $message = null;
            if ($lookForMail) {
                if ($selection === null && $this->journal && $this->transport === 'ax25' && $this->transportPort === 1) {
                    $this->recoverBeforeSelection($routePeer, $peer);
                }
                $message = $selection ? $selection($routePeer,$peer,$routes) : $this->nextMessage($routePeer,$route,$routes,$peer);
                if ($message === false) continue;
            }
            if (!$forwardDue && !$reverseDue && !$message) {
                if (($this->pollHandoffs[$peer] ?? '') === $routePeer) {
                    $this->releasePollHandoff($peer, 'poll_no_longer_due');
                }
                continue;
            }

            $deferred = '';
            if (isset($terminalPeers[$peer])) {
                $deferred = 'terminal_reserved_or_transport_unavailable';
            } elseif ($hasInboundConversation !== null && $hasInboundConversation($peer)) {
                $deferred = 'inbound_fbb_active';
            } elseif (empty($route['netrom_mailbox']) && $links->isConnected($peer)) {
                if ($hasInboundConversation === null || !$links->disconnectPeer($peer, $sendFrame, $this->log, true)) {
                    $deferred = 'connected_link_not_ready';
                } else {
                    // Reserve the peer until the poll has taken ownership of
                    // its fresh connection, including the DISC/UA handoff.
                    $this->pollHandoffs[$peer] = $routePeer;
                    ($this->log)(['event' => 'packet_fbb_link_reservation_acquired', 'peer' => $peer, 'partner' => $routePeer]);
                    ($this->log)(['event' => 'packet_fbb_idle_link_closed_for_poll', 'peer' => $peer]);
                    $deferred = 'reconnecting_idle_link';
                }
            }
            if ($deferred !== '') {
                if (($this->pollDeferrals[$peer] ?? '') !== $deferred) {
                    ($this->log)(['event' => 'packet_fbb_poll_deferred', 'peer' => $peer, 'reason' => $deferred]);
                    $this->pollDeferrals[$peer] = $deferred;
                }
                continue;
            }
            unset($this->pollDeferrals[$peer]);

            if ($reverseOnly) {
                // Open the mapped mailbox without executing arbitrary saved SEND steps.
                $script['commands'] = [['send', 'BBS']];
                $script['mbl'] = false;
            }
            $this->sessions[$peer] = [
                'partner' => $route,
                'script' => $script,
                'mbl_routes' => $routes,
                'message' => $message,
                'reverse_due' => $reverseDue,
                'reverse_only' => $reverseOnly,
                'phase' => 'connecting',
                'buffer' => '',
                'started_at' => microtime(true),
                'sent_payload' => false,
                'remote_sid' => '',
            ];
            if (($forwardSoon && !$forwardDue) || ($reverseSoon && !$reverseDue)) {
                $forwardDue = $forwardDue || $forwardSoon;
                $reverseDue = $reverseDue || $reverseSoon;
                $this->sessions[$peer]['reverse_due'] = $reverseDue;
                $this->sessions[$peer]['merged'] = true;
            }
            $this->releasePollHandoff($peer, 'session_started');
            if (!$links->isConnected($peer) && !$links->connectPeer($peer, $sendFrame, $this->log, empty($route['netrom_mailbox']))) {
                if (is_object($message)) {
                    $this->deferQueuedRetry($peer, 'connect_rejected');
                }
                unset($this->sessions[$peer]);
                ($this->log)(['event' => 'packet_fbb_outbound_connect_rejected', 'peer' => $peer]);
                continue;
            }
            unset($this->manualPolls[$routePeer], $this->beaconPolls[$routePeer]);
            if ($forwardDue) {
                $last['forward'] = $now;
            }
            if ($reverseDue) {
                $last['reverse'] = $now;
            }
            if ($forwardDue || $reverseDue) {
                $this->lastAttempt[$peer] = $last;
                if (!$this->environment || $this->transport==='kiss') update_option($this->runtimeOption(), $this->lastAttempt, false);
            }
            ($this->log)(['event' => 'packet_fbb_outbound_session_started', 'peer' => $peer, 'transport' => empty($route['netrom_mailbox']) ? $this->transport : 'netrom', 'coalesced'=>!empty($this->sessions[$peer]['merged']), 'message_queued' => (bool) $message, 'forward_poll' => $forwardDue, 'reverse_poll' => $reverseDue, 'manual_poll' => $manual, 'mail_for_poll' => $beaconPoll && $reverseDue]
                + ($reverseOnly ? ['reverse_only' => true] : []));
        }
        foreach ($this->sessions as $peer => $session) {
            if (isset($session['bbs_deadline']) && microtime(true) >= $session['bbs_deadline']) {
                // A split SID gets one additional window, never an indefinite wait.
                if (empty($session['sid_grace']) && preg_match('/^\s*\[[A-Za-z0-9.+_$-]{0,114}\]?$/D', $session['buffer'])) {
                    $this->sessions[$peer]['sid_grace'] = true;
                    $this->sessions[$peer]['bbs_deadline'] = microtime(true) + 1.5;
                    continue;
                }
                unset($this->sessions[$peer]['bbs_deadline']);
                $this->runConnectScript($peer);
                continue;
            }
            if ($session['phase'] === 'script_delay' && microtime(true) >= $session['script_resume']) {
                $this->runConnectScript($peer);
                continue;
            }
            if ($session['phase'] === 'finished' && !isset($this->netrom[$peer]) && $links->disconnectPeer($peer, $sendFrame, $this->log, true)) {
                unset($this->sessions[$peer]);
                continue;
            }
            if (!empty($session['await_link']) && isset($session['message']->attempt)
                && $links instanceof CM_FIDO_AX25_Link_Engine && $links->transitWindowReady($peer)
                && (!$this->usesNetrom($peer) || (isset($this->netrom[$peer]) && $this->netrom[$peer]['pending'] === ''
                    && $this->netrom[$peer]['circuit']->ready()))) {
                $session['message']->attempt->advance('queued','link_ack');
                $this->sessions[$peer]['await_link'] = false;
            }
            $field = match ($session['phase']) {
                'waiting_idmsg','waiting_prompt','script_prompt','mbl_ready' => 'prompt_timeout',
                'reverse_receive','waiting_reverse_sid_ack','waiting_reverse_receiver' => 'reverse_timeout',
                default => '',
            };
            $sessionTimeout = self::sessionTimeout($session['partner'], $field);
            if (!empty($session['sent_payload'])) {
                // Large blocked transfers can take longer than the connect
                // timeout; allow time for the remote FBB final acknowledgement.
                $sessionTimeout = max($sessionTimeout, 1800);
            }
            if (microtime(true) - (float) $session['started_at'] > $sessionTimeout) {
                $this->fail($peer, 'session_timeout', ['timeout_seconds' => $sessionTimeout,
                    'elapsed_seconds' => (int) (microtime(true) - (float) $session['started_at'])]);
            }
        }
    }

    private static function sessionTimeout(array $partner, string $field): int
    {
        if ($field !== '' && !empty($partner[$field])) return max(30, min(3600, (int) $partner[$field]));
        return max(30, (int) ($partner['incoming_timeout'] ?? 120));
    }

    public function onLinkConnected(string $peer): void
    {
        if (!isset($this->sessions[$peer])) {
            return;
        }
        // A new SABM invalidates all pending writes from the previous sequence space.
        if ($this->applicationActive($peer)) {
            $this->fail($peer,'application_link_reset');
            unset($this->netrom[$peer],$this->disconnectWhenIdle[$peer]);
            return;
        }
        if (!$this->usesNetrom($peer)) {
            $commands = $this->sessions[$peer]['script']['commands'];
            // A standard single BBS step may actually point directly at a mailbox.
            // Never reorder SKIPPROMPT, EXPECT, login or multi-hop commands.
            if ($this->environment && $this->transport === 'ax25' && count($commands) === 1
                && $commands[0][0] === 'send' && strcasecmp($commands[0][1], 'BBS') === 0) {
                $this->sessions[$peer]['phase'] = 'waiting_prompt';
                $this->sessions[$peer]['bbs_deadline'] = microtime(true) + 1.5;
            } else {
                $this->runConnectScript($peer);
            }
        }
        if (isset($this->sessions[$peer])) {
            $this->sessions[$peer]['started_at'] = microtime(true);
        }
    }

    private function runConnectScript(string $peer): void
    {
        $state = &$this->sessions[$peer];
        $state['phase'] = 'waiting_prompt';
        while ($step = array_shift($state['script']['commands'])) {
            [$kind, $value] = $step;
            if ($kind === 'delay') {
                $state['script_resume'] = microtime(true) + $value;
                $state['phase'] = 'script_delay';
                return;
            }
            if ($kind === 'expect') {
                $state['script_expect'] = $value;
                $state['phase'] = 'script_prompt';
                return;
            }
            if (!(($this->sendText)($peer, $value . "\r"))) {
                $this->fail($peer, 'connect_script_send_failed');
                return;
            }
            $state['script_sent'] = true;
            if (strcasecmp($value, 'BBS') === 0) {
                $state['bbs_sent'] = true;
                ($this->log)(['event' => 'packet_fbb_outbound_bbs_requested', 'peer' => $peer, 'reason' => 'configured_connect_script']);
            }
            if ($kind !== 'send_now' && ($state['script']['commands'][0][0] ?? '') !== 'expect'
                && $state['script']['commands'] !== []) {
                $state['phase'] = 'script_prompt';
                return;
            }
        }
    }

    public function usesNetrom(string $peer): bool
    {
        return isset($this->netrom[$peer]) || !empty($this->sessions[$peer]['partner']['netrom_mailbox']);
    }

    private ?CM_FIDO_AXIP_Pressure $pressure = null;

    public function setPressure(CM_FIDO_AXIP_Pressure $pressure): void { $this->pressure = $pressure; }

    public function pendingBytes(): array
    {
        return array_map(static fn($entry) => strlen($entry['pending']), $this->netrom);
    }

    public function diagnostics(string $peer): array
    {
        $state = $this->sessions[$peer] ?? [];
        $sid = (string)($state['remote_sid'] ?? '');
        return ['phase'=>$state['phase'] ?? 'idle','mode'=>$state['mode'] ?? '',
            'sid'=>preg_match('/^[a-zA-Z0-9._+$-]{1,120}$/D',$sid) ? $sid : '',
            'retry'=>$this->automaticRetryAfter($peer),'pending'=>strlen($this->netrom[$peer]['pending'] ?? ''),
            'age'=>empty($this->netrom[$peer]['pending']) ? 0 : time()-($this->netrom[$peer]['since'] ?? time())];
    }

    public function queueDirectAxipText(string $peer, string $bytes, CM_FIDO_AX25_Link_Engine $links): bool
    {
        $session = $this->sessions[$peer] ?? [];
        // BPQ B2 waits for another turn after a fully duplicate block. Admit FS
        // and FF as one write so backpressure cannot split the reply.
        if ($this->transport === 'ax25' && $this->transportPort === 1
            && ($session['phase'] ?? '') === 'reverse_receive' && ($session['mode'] ?? '') === 'FC'
            && strncasecmp($session['remote_sid'] ?? '', 'BPQ-', 4) === 0
            && preg_match('/\AFS -{1,5}\r\z/', $bytes)) {
            $bytes .= "FF\r";
        }
        return $links->sendApplication($peer, $bytes);
    }

    public function queueNetromText(string $peer, string $bytes): bool
    {
        if (!isset($this->netrom[$peer]) || $this->netrom[$peer]['circuit']->closed) {
            return false;
        }
        // JNOS waits for a post-block line even when FS accepted no payload.
        // Queue both lines together so backpressure cannot split the response.
        if ($this->reverseMode($peer) === 'FA'
            && strncasecmp($this->sessions[$peer]['remote_sid'] ?? '', 'JNOS-', 5) === 0
            && preg_match('/\AFS [-=]+\r\z/', $bytes)) {
            $bytes .= "FF\r";
        }
        if ($this->pressure && !$this->pressure->admit($peer,strlen($bytes))) return false;
        if ($this->netrom[$peer]['pending'] === '') $this->netrom[$peer]['since'] = time();
        $this->netrom[$peer]['pending'] .= $bytes;
        return true;
    }

    public function tickNetrom(CM_FIDO_AX25_Link_Engine $links, string $local): void
    {
        foreach ($this->sessions as $peer => $session) {
            if (empty($session['partner']['netrom_mailbox']) || isset($this->netrom[$peer]) || !$links->isConnected($peer)) {
                continue;
            }
            $this->netromId = $this->netromId % 255 + 1;
            // Use a separate circuit index from the terminal bridge's client slots.
            $this->netrom[$peer] = [
                'circuit' => new CM_FIDO_NETROM_Terminal_Circuit($local, $peer, $peer, $this->bbsCall, 26, $this->netromId),
                'pending' => '',
            ];
            ($this->log)(['event' => 'packet_fbb_netrom_circuit_started', 'peer' => $peer]);
        }
        foreach ($this->netrom as $peer => $state) {
            $circuit = $state['circuit'];
            $phase = $this->sessions[$peer]['phase'] ?? '';
            if ($circuit->closed) {
                if ($links->isConnected($peer) && $circuit->hasCloseReply()) {
                    $circuit->tick($links);
                    if ($circuit->hasCloseReply()) {
                        continue;
                    }
                }
                if ($phase !== '' && $phase !== 'finished') {
                    $reason = $circuit->remoteDisconnect ? 'remote_netrom_disconnect_before_fbb_finish' : 'netrom_circuit_closed';
                    if ($circuit->remoteDisconnect && $phase === 'waiting_reverse_sid_ack') {
                        $reason = 'remote_netrom_disconnect_before_reverse_turn';
                    }
                    $this->fail($peer, $reason);
                }
                unset($this->netrom[$peer], $this->sessions[$peer], $this->disconnectWhenIdle[$peer]);
                continue;
            }
            if ($phase === '' || ($phase === 'finished' && $state['pending'] === '' && $circuit->ready())) {
                $circuit->tick($links);
                $circuit->disconnect($links);
                unset($this->netrom[$peer], $this->sessions[$peer], $this->disconnectWhenIdle[$peer]);
                continue;
            }
            if ($phase === 'waiting_reverse_sid_ack' && $state['pending'] === '' && $circuit->ready()) {
                ($this->log)(['event' => 'packet_fbb_reverse_sid_acknowledged', 'peer' => $peer]);
                $this->finishSending($peer, $this->sessions[$peer]);
                // Reload the queue because finishSending() queued the reverse turn.
                $state = $this->netrom[$peer];
            }
            if ($state['pending'] !== '' && $circuit->ready()) {
                $circuit->write(substr($state['pending'], 0, 159));
                $this->netrom[$peer]['pending'] = substr($state['pending'], 159);
            }
            $circuit->tick($links);
        }
    }

    public function matchesNetrom(string $peer, string $bytes): bool
    {
        return isset($this->netrom[$peer]) && $this->netrom[$peer]['circuit']->matches($peer, $bytes);
    }

    public function receiveNetrom(string $peer, string $bytes): string
    {
        $circuit = $this->netrom[$peer]['circuit'];
        $connected = $circuit->connected;
        $circuit->receive($bytes);
        $output = $circuit->output;
        $circuit->output = '';
        if (!$connected && $circuit->connected && isset($this->sessions[$peer])) {
            // "OK" is a terminal bridge notification, outside the FBB stream.
            $commands = $this->sessions[$peer]['script']['commands'];
            if ($commands && $commands !== [['send', 'BBS']]) {
                $this->runConnectScript($peer);
            } else {
                $this->sessions[$peer]['phase'] = !empty($this->sessions[$peer]['script']['mbl']) ? 'waiting_prompt' : 'waiting_idmsg';
            }
            $this->sessions[$peer]['started_at'] = microtime(true);
            ($this->log)(['event' => 'packet_fbb_netrom_circuit_connected', 'peer' => $peer]);
            return '';
        }
        return $output;
    }

    /** Process outbound FBB text responses. Incoming proposals remain with the receiver. */
    public function isWaitingForMailboxPrompt(string $peer): bool
    {
        return ($this->sessions[$peer]['phase'] ?? '') === 'waiting_prompt';
    }

    /** BPQ can refuse a second mailbox on a link that already has an application. */
    public function handleBusyMailbox(string $peer, string $bytes): bool
    {
        $phase = $this->sessions[$peer]['phase'] ?? '';
        if (!in_array($phase, ['waiting_idmsg','waiting_prompt','script_prompt','script_delay','application','proposal_sent'], true)
            || preg_match('/\AAlready Connected[.!]?(?:\r\n?|\n)\z/i', $bytes) !== 1) return false;
        $this->fail($peer, 'remote_mailbox_busy');
        return true;
    }

    public function handleInformation(string $peer, string $bytes, string $queueId = '', ?array &$handledIds = null,
        bool $receiverOwnsQuit = false): bool
    {
        if (!isset($this->sessions[$peer])) {
            return false;
        }
        if ($this->sessions[$peer]['phase'] === 'waiting_reverse_receiver') {
            if (self::hasReverseInput($bytes)) {
                $this->sessions[$peer]['reverse_peer_started'] = true;
            }
            return false; // The supervised child holds early input until ready.
        }
        if ($this->applicationActive($peer)) {
            $this->sessions[$peer]['started_at'] = microtime(true);
            try {
                $this->sessions[$peer]['application']->submit(['op'=>'input','data'=>base64_encode($bytes)],$queueId);
            } catch (Throwable $e) {
                $this->fail($peer,'application_input_limit');
            }
            return true;
        }
        if ($this->sessions[$peer]['phase'] === 'reverse_receive') {
            $this->sessions[$peer]['started_at'] = microtime(true);
        }
        if (preg_match('/[\x00-\x08\x0E-\x1F\x7F]/', $bytes)) {
            return false;
        }
        $state = &$this->sessions[$peer];
        if ($state['phase'] === 'reverse_receive') {
            $reverseBuffer = (string) ($state['reverse_buffer'] ?? '') . $bytes;
            while (($position = strcspn($reverseBuffer, "\r\n")) < strlen($reverseBuffer)) {
                $line = trim(substr($reverseBuffer, 0, $position));
                $delimiter = $reverseBuffer[$position];
                $reverseBuffer = substr($reverseBuffer, $position + 1);
                if ($delimiter === "\r" && isset($reverseBuffer[0]) && $reverseBuffer[0] === "\n") {
                    $reverseBuffer = substr($reverseBuffer, 1);
                }
                $quit = strcasecmp($line, 'FQ') === 0;
                if ($quit || (($state['mode'] ?? '') === 'MBL' && strcasecmp($line, '*** DONE') === 0)) {
                    ($this->log)(['event' => 'packet_fbb_reverse_fq_received', 'peer' => $peer]);
                    if ($quit && $receiverOwnsQuit && ($state['mode'] ?? '') !== 'MBL') {
                        // The supervised receiver may still be committing an earlier frame or reply.
                        $state['reverse_buffer'] = '';
                        return false;
                    }
                    unset($this->queuedRetry[$peer], $this->connectionRetry[$peer]);
                    $this->disconnectWhenIdle[$peer] = true;
                    unset($state);
                    unset($this->sessions[$peer]);
                    return false;
                }
            }
            $state['reverse_buffer'] = substr($reverseBuffer, -4096);
            unset($state);
            return false;
        }
        $state['started_at'] = microtime(true);
        if ($state['phase'] === 'connecting') {
            unset($state);
            return true;
        }
        if ($queueId !== '' && $state['phase'] === 'waiting_prompt') {
            // Track a bounded set of sign-on fragments until the mailbox prompt
            // is parsed. Overflow records stay in the spool.
            if (count($state['signon_queue_ids'] ?? []) < 256) {
                $state['signon_queue_ids'][] = $queueId;
            }
        }
        $state['input_id']=$queueId;
        $state['buffer'] .= $bytes;
        if (strlen($state['buffer']) > 65536) {
            unset($state);
            $this->fail($peer, 'text_buffer_limit');
            return true;
        }
        while ($state['buffer'] !== '') {
            if (!isset($this->sessions[$peer])) return true;
            // A response and the first incoming proposal can share an I frame.
            if ($this->insideApplication && $state['phase'] === 'turn') break;
            if (in_array($state['phase'], ['waiting_reverse_receiver','reverse_receive'], true)
                && ($queueId!=='' || $this->transport==='kiss')) {
                $state['handoff']=$state['buffer'];
                $state['buffer']='';
                return false;
            }
            $position = strcspn($state['buffer'], "\r\n");
            if ($position < strlen($state['buffer'])) {
                $line = trim(substr($state['buffer'], 0, $position));
                $delimiter = $state['buffer'][$position];
                $state['buffer'] = substr($state['buffer'], $position + 1);
                if ($delimiter === "\r" && isset($state['buffer'][0]) && $state['buffer'][0] === "\n") {
                    $state['buffer'] = substr($state['buffer'], 1);
                }
            } elseif (isset($state['bbs_deadline']) && str_ends_with(rtrim($state['buffer']), '>')) {
                $line = trim($state['buffer']);
                $state['buffer'] = '';
            } elseif ($state['phase'] === 'script_prompt' && !empty($state['script_expect'])
                && stripos($state['buffer'], $state['script_expect']) !== false) {
                $line = trim($state['buffer']);
                $state['buffer'] = '';
            } elseif ((in_array($state['phase'], ['script_prompt', 'mbl_ready', 'mbl_offer', 'mbl_ack'], true)
                    || ($state['phase'] === 'waiting_prompt' && ($state['remote_sid'] !== '' || !empty($state['script']['mbl']))))
                && substr(rtrim($state['buffer']), -1) === '>') {
                // Some mailboxes omit the line ending after their prompt.
                $line = trim($state['buffer']);
                $state['buffer'] = '';
            } else {
                break;
            }
            if ($line === '') {
                continue;
            }
            if ($this->transport === 'ax25' && in_array($state['phase'], ['waiting_prompt','waiting_idmsg','script_prompt','script_delay'], true)) {
                $failure = match (true) {
                    (bool)preg_match('/^(?:\*+\s*)?(?:(?:BBS|MAILBOX|SYSTEM|NODE)\s+)?BUSY(?:[.! ]|$)/i', $line) => 'remote_busy',
                    (bool)preg_match('/^(?:\*+\s*)?(?:(?:BBS|MAILBOX|APPLICATION) (?:IS )?(?:UNAVAILABLE|NOT AVAILABLE|CLOSED|OFFLINE)|NO SUCH APPLICATION)\b/i', $line) => 'remote_mailbox_unavailable',
                    (bool)preg_match('/^(?:\*+\s*)?(?:INVALID COMMAND|UNKNOWN COMMAND|ACCESS DENIED|COMMAND REJECTED)\b/i', $line) => 'remote_command_rejected',
                    default => null,
                };
                if ($failure && empty($state['script_expect'])) {
                    $this->fail($peer, $failure);
                    return true;
                }
                // Only an unsolicited SID is evidence. A node prompt alone proves nothing.
                if (empty($state['script_sent']) && empty($state['bbs_sent']) && empty($state['rf_bbs_requested'])
                    && preg_match('/^\[([A-Z0-9][A-Z0-9.+_-]{0,48}-[A-Z0-9.+_-]{1,32}-([A-Z0-9]{1,32})\$?)\]$/iD', $line, $sid)
                    && (str_contains(strtoupper($sid[2]), 'F') || str_ends_with($sid[1], '$'))) {
                    $flags = strtoupper($sid[2]);
                    $state['direct_mode'] = preg_match('/B(?:12|2)/', $flags) ? 'B2' : (str_contains($flags, 'B1') ? 'B1' : 'Normal');
                    if (isset($state['bbs_deadline']) || ($state['phase'] === 'waiting_idmsg')
                        || (in_array($state['phase'], ['script_delay','script_prompt'], true)
                            && empty($state['script_expect']) && $state['script']['commands'] === [['send','BBS']])) {
                        unset($state['bbs_deadline']);
                        $state['script']['commands'] = [];
                        $state['phase'] = 'waiting_prompt';
                    }
                    if ($state['phase'] === 'waiting_prompt') {
                        $state['remote_sid'] = $sid[1];
                        continue;
                    }
                }
                if (isset($state['direct_mode']) && empty($state['script_sent']) && empty($state['bbs_sent'])
                    && $state['phase'] === 'waiting_prompt' && str_ends_with($line, '>')) {
                    ($this->log)(['event'=>'packet_fbb_direct_mailbox','peer'=>$peer,
                        'advertised_mode'=>$state['direct_mode'],'bbs_sent'=>false,
                        'transport'=>$this->usesNetrom($peer) ? 'netrom' : $this->transport]);
                    unset($state['direct_mode']);
                }
                if (isset($state['bbs_deadline']) && (str_ends_with($line, '>') || str_starts_with($line, '['))) continue;
            }
            if ($state['phase'] === 'script_prompt') {
                if (preg_match('/\b(?:BUSY|DISCONNECTED|FAILED TO CONNECT|NO CONNECTION TO|INVALID COMMAND)\b/i', $line)) {
                    $this->fail($peer, 'connect_script_remote_failed');
                    return true;
                }
                $expect = $state['script_expect'] ?? '';
                if (($expect !== '' && stripos($line, $expect) !== false)
                    || ($expect === '' && (substr($line, -1) === '>' || preg_match('/\b(?:CONNECTED|OK|LINK MADE|VIRTUAL CIRCUIT ESTABLISHED)\b/i', $line)))) {
                    unset($state['script_expect']);
                    $this->runConnectScript($peer);
                    if (!isset($this->sessions[$peer])) {
                        return true;
                    }
                }
                continue;
            }
            if ($state['phase'] === 'script_delay') {
                continue;
            }
            if (!empty($state['script']['mbl']) && $this->handleMblResponse($peer, $state, $line)) {
                if (!isset($this->sessions[$peer])) {
                    return true;
                }
                $this->completeMblSignon($state,$handledIds);
                continue;
            }
            if (preg_match('/^(?:(?:FA|FB|FC)(?:\s|$)|F>)/i', $line)) {
                unset($state);
                return false;
            }
            if (in_array($state['phase'], ['waiting_idmsg', 'waiting_prompt'], true)
                && CM_FIDO_FBB_Calling_Station::isCommand($line)) {
                if (!CM_FIDO_FBB_Calling_Station::matches($line, $peer)) {
                    unset($state);
                    $this->fail($peer, 'remote_calling_station_id_mismatch');
                    return true;
                }
                ($this->log)(['event' => 'packet_fbb_remote_calling_station_verified', 'peer' => $peer]);
                continue;
            }
            if ($state['phase'] === 'waiting_idmsg'
                && preg_match('/^\[([^\[\]\s]+-[A-Z0-9]*F[A-Z0-9]*\$?)\]$/iD', $line, $match)) {
                $state['remote_sid'] = $match[1];
                $state['phase'] = 'waiting_prompt';
                continue;
            }
            if ($state['phase'] === 'waiting_idmsg') {
                if ($this->environment && $this->transport === 'ax25' && $state['script']['commands'] === [['send','BBS']]) {
                    // NET/ROM may deliver a node banner and unsolicited SID in one block.
                    $state['phase'] = 'waiting_prompt';
                    $state['bbs_deadline'] = microtime(true) + 1.5;
                    continue;
                }
                if (!(($this->sendText)($peer, "BBS\r"))) {
                    $this->fail($peer, 'bbs_command_send_failed');
                    return true;
                }
                $state['bbs_sent'] = true;
                $state['phase'] = 'waiting_prompt';
                continue;
            }
            if (preg_match('/^\[([^\]]+)\]$/', $line, $match)) {
                $state['remote_sid'] = (string) $match[1];
                continue;
            }
            if ($state['phase'] === 'waiting_prompt' && substr($line, -1) === '>') {
                if ($state['remote_sid'] === '') {
                    if (!empty($state['reverse_only']) && empty($state['script']['commands']) && empty($state['rf_bbs_requested'])
                        && !(($this->sendText)($peer, "BBS\r"))) {
                        $this->fail($peer, 'bbs_command_send_failed');
                        return true;
                    }
                    if (!empty($state['reverse_only']) && empty($state['script']['commands'])) $state['bbs_sent'] = true;
                    $state['rf_bbs_requested'] = true;
                    continue;
                }
                $sidReason = null;
                $mode = self::negotiateMode($state['partner'], $state['remote_sid'], $sidReason);
                if ($mode === null && !empty($state['reverse_only']) && !$this->usesNetrom($peer)
                    && preg_match('/-[A-Z0-9]+\$?$/iD', $state['remote_sid'])
                    && !preg_match('/-[A-Z0-9]*F[A-Z0-9]*\$?$/iD', $state['remote_sid'])) {
                    $state['script']['mbl'] = true;
                    $this->handleMblResponse($peer, $state, $line);
                    if (!isset($this->sessions[$peer])) return true;
                    $this->completeMblSignon($state,$handledIds);
                    continue;
                }
                if ($mode === null) {
                    // Report only bounded SID-shaped text and boolean capability settings,
                    // never arbitrary mailbox output, script commands or credentials.
                    $sid = $state['remote_sid'];
                    $details = [
                        'remote_sid' => preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\-]{0,119}\$?$/D', $sid) ? $sid : '(invalid SID format)',
                        'sid_reason' => $sidReason,
                        'allow_binary' => !empty($state['partner']['allow_binary']),
                        'use_b1' => !empty($state['partner']['use_b1']),
                        'use_b2' => !empty($state['partner']['use_b2']),
                    ];
                    unset($state);
                    $this->fail($peer, 'incompatible_fbb_sid', $details);
                    return true;
                }
                $state['mode'] = $mode;
                $flags = $mode === 'FC' ? 'B2F' : 'B1F';
                $sid = '[ANYGO-' . CM_FIDO_VERSION . '-' . $flags . 'HIM$]';
                $opening = $sid . "\r";
                // LinBPQ uses the ;FW preamble for Winlink exchanges, not merely for I.
                if (preg_match('/-(?=[A-Z0-9]*I)(?=[A-Z0-9]*W)[A-Z0-9]+\$?$/iD', $state['remote_sid'])) {
                    $callingCall = $this->usesNetrom($peer) ? $this->bbsCall : ($this->localAx25Call ?: $this->bbsCall);
                    $opening = ';FW: ' . $callingCall . "\r" . $opening;
                }
                if (!(($this->sendText)($peer, $opening))) {
                    unset($state);
                    $this->fail($peer, 'sid_send_failed');
                    return true;
                }
                // A frame containing bytes beyond the prompt may also carry
                // application data. Leave this group staged in that case.
                if (!empty($state['signon_queue_ids'])) {
                    $signon = $state['signon_queue_ids'];
                    if ($state['buffer'] !== '') {
                        if ($this->transport === 'kiss') $signon = array_diff($signon, [$queueId]);
                        else $signon = [];
                    }
                    $handledIds = array_merge($handledIds ?? [], $signon);
                }
                unset($state['signon_queue_ids']);
                ($this->log)(['event' => 'packet_fbb_outbound_mailbox_ready', 'peer' => $peer, 'local_sid' => $sid, 'remote_sid' => $state['remote_sid'], 'proposal_format' => $mode]);
                if ($mode === 'FA' && $this->usesNetrom($peer) && !empty($state['reverse_due']) && empty($state['message'])) {
                    // Keep this B1 reverse-only SID in a separate acknowledged NET/ROM frame.
                    $state['phase'] = 'waiting_reverse_sid_ack';
                } else {
                    $this->sendProposal($peer, $state);
                }
                continue;
            }
            if ($state['phase'] === 'proposal_sent' && preg_match('/^FS\s*(.*)$/i', $line, $match)) {
                $reply = trim((string) $match[1]);
                if (isset($state['message']) && preg_match('/^[!A]([0-9]{1,6})$/iD', $reply, $restart)) {
                    $offset = (int) $restart[1];
                    if (!in_array($state['wire_format'], ['FA', 'FC'], true) || $offset < 6
                        || $offset > strlen($state['wire_payload'])) {
                        $this->fail($peer, 'invalid_restart_offset');
                    } else {
                        $this->sendMessage($peer, $state, $offset);
                    }
                } elseif (isset($state['message']) && in_array(strtoupper($reply), ['+', 'Y', 'H'], true)) {
                    $this->sendMessage($peer, $state);
                } elseif (isset($state['message']) && in_array(strtoupper($reply), ['-', 'N'], true)) {
                    $this->markRemoteDuplicate($peer, $state['message']);
                    $this->finishSending($peer, $state);
                } else {
                    if (isset($state['message'])) {
                        // BPQ's R/E responses are explicit refusals. Keep
                        // temporary responses such as =/L on the existing retry path.
                        $reason = in_array(strtoupper($reply), ['R', 'E'], true) ? 'remote_refused' : 'remote_rejected';
                        $this->deferMessage($state['message'], $reason);
                    }
                    $this->finishSending($peer, $state);
                }
                continue;
            }
            if ($state['phase'] === 'message_sent' && strcasecmp($line, 'FF') === 0) {
                $this->finishMessage($peer, $state, 'forwarded');
                ($this->log)(['event' => 'packet_fbb_outbound_message_accepted', 'peer' => $peer]);
                $this->finishSending($peer, $state);
                continue;
            }
            if (strcasecmp($line, 'FQ') === 0) {
                if ($receiverOwnsQuit && !empty($state['reverse_completed'])) {
                    // The circuit still has to acknowledge our queued reply.
                    continue;
                }
                if (!empty($state['sent_payload'])) {
                    unset($state);
                    $this->fail($peer, 'remote_quit_before_ack');
                    return true;
                }
                if (isset($state['message'])) {
                    if (isset($state['message']->attempt)) $state['message']->attempt->finish('ready_route','offer_interrupted');
                    $this->deferQueuedRetry($peer, 'remote_quit_before_offer');
                    $this->deferConnectionRetry($peer, 'remote_quit_before_offer');
                } else {
                    unset($this->queuedRetry[$peer], $this->connectionRetry[$peer]);
                }
                $this->disconnectWhenIdle[$peer] = true;
                unset($state);
                unset($this->sessions[$peer]);
                return true;
            }
        }
        $handled = true;
        unset($state);
        return $handled;
    }

    public function completeReverse(string $peer): void
    {
        if (($this->sessions[$peer]['phase'] ?? '') !== 'reverse_receive') return;
        unset($this->queuedRetry[$peer], $this->connectionRetry[$peer]);
        $this->sessions[$peer]['phase'] = 'finished';
        $this->sessions[$peer]['reverse_completed'] = true;
        ($this->log)(['event'=>'packet_fbb_reverse_completed','peer'=>$peer,'reason'=>'receiver_complete']);
    }

    public function failReverse(string $peer, string $diagnostic): void
    {
        if ($this->reverseMode($peer) !== null) {
            $this->fail($peer, 'reverse_receiver_failed', ['diagnostic'=>$diagnostic]);
        }
    }

    public function onLinkDisconnected(string $peer, string $reason): void
    {
        if ($reason === 'operator_stopped') {
            $this->releasePollHandoff($peer, 'operator_stopped');
        }
        if (($this->sessions[$peer]['phase'] ?? '') === 'finished') {
            unset($this->sessions[$peer]);
        } elseif (isset($this->sessions[$peer])) {
            $this->fail($peer, $reason);
        }
        unset($this->disconnectWhenIdle[$peer]);
    }

    private function completeMblSignon(array &$state, ?array &$handled): void
    {
        if ($state['phase'] !== 'mbl_ready' || empty($state['signon_queue_ids'])) return;
        // Never retire the frame containing additional application bytes.
        $ids = $state['signon_queue_ids'];
        if ($state['buffer'] !== '') array_pop($ids);
        $handled = array_merge($handled ?? [],$ids);
        unset($state['signon_queue_ids']);
    }

    private function handleMblResponse(string $peer, array &$state, string $line): bool
    {
        if ($state['phase'] === 'waiting_prompt' && substr($line, -1) === '>') {
            $state['mode'] = 'MBL';
            if (!(($this->sendText)($peer, '[ANYGO-' . CM_FIDO_VERSION . "-HM$]\r"))) {
                $this->fail($peer, 'mbl_sid_send_failed');
            } else {
                $state['phase'] = 'mbl_ready';
            }
            return true;
        }
        if ($state['phase'] === 'mbl_ready' && substr($line, -1) === '>') {
            if (!$this->environment && empty($state['message']) && empty($state['reverse_only'])) {
                $state['message'] = $this->nextMessage((string) $state['partner']['callsign'], $state['partner'], $state['mbl_routes'], $peer);
            }
            $this->sendProposal($peer, $state);
            return true;
        }
        if ($state['phase'] === 'mbl_offer') {
            if (preg_match('/^OK(?:\s|$)/i', $line)) {
                $row = $state['message'];
                $title = preg_replace('/[\x00-\x1f\x7f]/', ' ', (string) $row->subject);
                $ending = empty($state['partner']['ctrl_z']) ? "/ex\r" : "\x1a";
                $bytes = substr($title, 0, 240) . "\r" . $state['mbl_body'] . $ending;
                if (!$this->markInTransfer($row) || !(($this->sendText)($peer, $bytes))) {
                    $this->fail($peer, 'mbl_payload_queue_failed');
                    return true;
                }
                $state['transfer'] = ['bytes' => strlen($bytes), 'queued' => strlen($bytes)];
                $state['sent_payload'] = true;
                if (isset($state['message']->attempt)) {
                    $state['await_link'] = $state['message']->attempt->advance('payload','queued');
                }
                $state['phase'] = 'mbl_ack';
            } elseif (preg_match('/^NO(?:\s|$)/i', $line)) {
                if (preg_match('/\b(?:BID|DUPLICATE)\b/i', $line)) {
                    $this->markRemoteDuplicate($peer, $state['message']);
                } else {
                    $reason = strcasecmp(trim($line), 'NO - TRY LATER') === 0 ? 'remote_rejected' : 'remote_refused';
                    $this->deferMessage($state['message'], $reason);
                }
                unset($state['message'], $state['transfer']);
                $state['phase'] = 'mbl_ready';
            }
            return true;
        }
        if ($state['phase'] === 'mbl_ack' && preg_match('/^(?:NO|ERROR|\*\*\* ERROR)(?:\s|$)/i', $line)) {
            $this->fail($peer, 'mbl_remote_rejected_payload');
            return true;
        }
        if ($state['phase'] === 'mbl_ack' && substr($line, -1) === '>') {
            $this->finishMessage($peer, $state, 'forwarded');
            ($this->log)(['event' => 'packet_fbb_outbound_message_accepted', 'peer' => $peer, 'transport' => 'mbl']);
            $state['sent_payload'] = false;
            $state['await_link'] = false;
            $state['message'] = $this->nextMessage((string) $state['partner']['callsign'], $state['partner'], $state['mbl_routes'], $peer);
            $this->sendProposal($peer, $state);
            return true;
        }
        return false;
    }

    private bool $insideApplication = false;

    /** Parent retains the link, script, reverse turn, scheduling and staged files. */
    private function startApplication(string $peer, array &$state, string $role): void
    {
        $message = (array)($state['message'] ?? []);
        foreach (['raw_message','raw_headers','subject'] as $field) {
            if (isset($message[$field])) $message[$field] = base64_encode((string)$message[$field]);
        }
        $state['phase'] = 'application';
        $state['application'] = new CM_FIDO_AXIP_Application($this->environment,[
            'port'=>$this->transportPort,'transport'=>$this->transport,
            'role'=>$role,'peer'=>$peer,'local'=>$this->localAx25Call,'bbs'=>$this->bbsCall,
            'mode'=>$state['mode'],'partner'=>$state['partner'],'message'=>$message,
        ]);
        if ($state['buffer'] !== '') {
            $state['application']->submit(['op'=>'input','data'=>base64_encode($state['buffer'])],$state['input_id'] ?? '');
            $state['buffer'] = '';
        }
    }

    /** Runs only on the dedicated application connection. Never shares an attempt across workers. */
    public function applicationStep(string $peer, array $request): array
    {
        $this->insideApplication = true;
        $op = $request['op'];
        if ($op === 'start') {
            $route = $request['partner'];
            $mode = $request['mode'];
            $routes = $mode==='MBL' || $request['role']==='pickup'
                ? CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() : [];
            if ($request['role']==='pickup') {
                $started = $mode==='MBL' ? $this->beginMblPickup($peer,$route,$routes)
                    : $this->beginTrafficPickup($peer,$mode,$route,$routes);
                if (!$started) return ['phase'=>'turn','sent'=>false];
            } else {
                $message = $request['message'];
                foreach (['raw_message','raw_headers','subject'] as $field) {
                    if (isset($message[$field])) $message[$field] = base64_decode($message[$field],true);
                }
                $row = $message ? (object)$message : $this->nextMessage($route['callsign'],$route,$routes,$peer);
                $this->sessions[$peer] = ['partner'=>$route,'mode'=>$mode,'message'=>$row,'phase'=>'application',
                    'script'=>['mbl'=>$mode==='MBL'],'mbl_routes'=>$routes,'buffer'=>'','started_at'=>microtime(true)];
                $this->sendProposal($peer,$this->sessions[$peer]);
            }
        } elseif ($op === 'input') {
            if (!$this->handleInformation($peer,base64_decode($request['data'],true))) {
                throw new RuntimeException('Unexpected data during outbound turn.');
            }
        } elseif ($op === 'drain') {
            $session = $this->sessions[$peer];
            if (!empty($session['await_link'])) {
                $session['message']->attempt->advance('queued','link_ack');
                $this->sessions[$peer]['await_link'] = false;
            }
        } else {
            throw new RuntimeException('Invalid application operation.');
        }
        $session = $this->sessions[$peer] ?? [];
        return ['phase'=>$session['phase'] ?? 'failed',
            'remaining'=>($session['phase'] ?? '')==='turn' ? base64_encode($session['buffer']) : '',
            'sent'=>!empty($session['sent_payload']),
            'await_link'=>!empty($session['await_link']),'partial'=>!empty($session['buffer']),
            'transfer'=>$session['transfer'] ?? null, 'last_transfer'=>$this->lastTransferProgress[$peer] ?? null];
    }

    /** Nonblocking and fair across peers. A write receipt is issued only after complete local admission. */
    public function pumpApplications(?CM_FIDO_AX25_Link_Engine $links = null, ?callable $dispatch = null): void
    {
        foreach (array_keys($this->sessions) as $peer) {
            $app = $this->sessions[$peer]['application'] ?? null;
            if (!$app) continue;
            try {
                $result = $app->poll(fn($bytes)=>($this->sendText)($peer,$bytes));
                $state = &$this->sessions[$peer];
                if ($result !== null) {
                    foreach ($result['events'] as $event) {
                        $event['peer'] = $peer;
                        $event['transport'] = $this->usesNetrom($peer) ? 'netrom' : $this->transport;
                        ($this->log)($event);
                        if (in_array($event['event'],['packet_fbb_outbound_message_accepted','packet_fbb_outbound_duplicate_skipped'],true)) {
                            unset($this->queuedRetry[$peer]);
                        }
                    }
                    if ($result['phase']==='failed') throw new RuntimeException('Outbound application failed.');
                    $state['sent_payload'] = $result['sent'];
                    $state['await_link'] = $result['await_link'] ?? false;
                    $state['transfer'] = $result['transfer'] ?? null;
                    if (is_array($result['last_transfer'] ?? null)) {
                        $this->rememberTransfer($peer, $result['last_transfer']);
                    }
                    $waiting = $result['waiting'] ?? [];
                    if (($result['remaining'] ?? '') !== '') {
                        array_unshift($waiting, [['data'=>$result['remaining']], $result['frame']]);
                    }
                    $incoming = [];
                    $hasReverseInput = false;
                    foreach ($waiting as [$request, $id]) {
                        $bytes = base64_decode($request['data'], true);
                        if ($id === '' || $bytes === false || $bytes === '') {
                            throw new RuntimeException('Invalid reverse handoff.');
                        }
                        $incoming[] = [$bytes, $id];
                        $hasReverseInput = $hasReverseInput || self::hasReverseInput($bytes);
                    }
                    // A configured reverse partner may start its own turn before
                    // our next scheduled reverse poll. Pickup sessions remain send-only.
                    if ($hasReverseInput && in_array($this->transport,['ax25','kiss'],true) && (!empty($state['partner']['request_reverse'])
                        || str_contains((string)($state['script']['types'] ?? ''),'R'))) {
                        $state['reverse_due']=true;
                    }
                    if ($hasReverseInput && (!$dispatch || empty($state['reverse_due']))) {
                        throw new RuntimeException('No receiver for remaining input.');
                    }
                    if ($result['frame'] !== '' && empty($result['remaining'])) {
                        $state['reply_ids'][] = $result['frame'];
                        if (count($state['reply_ids'])>256) throw new RuntimeException('Too many reply fragments.');
                    }
                    if (empty($result['partial']) || $result['phase'] === 'turn') {
                        foreach ($state['reply_ids'] ?? [] as $id) ($this->retireFrame)($id);
                        unset($state['reply_ids']);
                    }
                    if (in_array($result['phase'],['turn','finished'],true)) {
                        $app->close();
                        unset($state['application']);
                        if ($result['phase']==='turn') {
                            if (!$hasReverseInput) {
                                foreach ($incoming as [, $id]) ($this->retireFrame)($id);
                                $incoming = [];
                            }
                            $this->finishSending($peer, $state, $hasReverseInput);
                            if (!isset($this->sessions[$peer])) continue;
                            foreach ($incoming as [$bytes, $id]) {
                                if (!$this->reverseMode($peer)) {
                                    throw new RuntimeException('Invalid reverse handoff.');
                                }
                                $dispatch($peer,$bytes,$id,$this->usesNetrom($peer));
                            }
                        } else $state['phase']='finished';
                        continue;
                    }
                }
                if ($links && $app->idle() && !empty($state['await_link']) && $links->transitWindowReady($peer)
                    && (!$this->usesNetrom($peer) || (isset($this->netrom[$peer]) && $this->netrom[$peer]['pending']===''
                        && $this->netrom[$peer]['circuit']->ready()))) {
                    $app->submit(['op'=>'drain']);
                }
            } catch (Throwable $error) {
                $diagnostic = match ($error->getMessage()) {
                    'AX/IP application deadline.' => 'child_deadline',
                    'Application exited.' => 'child_exit',
                    'Application pipe closed.' => 'pipe_closed',
                    'Outbound application failed.' => 'child_reported_failure',
                    'Invalid reverse handoff.', 'No receiver for remaining input.' => 'reverse_handoff',
                    default => 'application_error',
                };
                $this->fail($peer,'application_failed',['diagnostic'=>$diagnostic]);
            } finally {
                unset($state);
            }
        }
    }

    public function applicationActive(string $peer): bool
    {
        return isset($this->sessions[$peer]['application']);
    }

    public function closeApplication(string $peer): void
    {
        $attempt = $this->sessions[$peer]['message']->attempt ?? null;
        if ($this->transportPort === 1 && $this->transport === 'ax25' && $attempt instanceof CM_FIDO_AXIP_Outbound) {
            $attempt->releaseUnsentOffer();
        }
    }

    public function runtimeSnapshot(): array { return $this->lastAttempt; }

    private static function hasReverseInput(string $bytes): bool
    {
        // Only FBB line padding is ignorable. Keep other bytes and partial commands intact.
        return trim($bytes, " \t\r\n") !== '';
    }

    private function finishSending(string $peer, array &$state, bool $alreadySending = false): void
    {
        unset($state['message']);
        unset($state['transfer']);
        $state['sent_payload'] = false;
        if ($this->insideApplication) {
            $state['phase']='turn';
            return;
        }
        $mbl = ($state['mode'] ?? '') === 'MBL';
        if (!empty($state['reverse_due'])) {
            $state['phase'] = 'waiting_reverse_receiver';
            $state['started_at'] = microtime(true);
            $state['reverse_peer_started'] = $alreadySending || self::hasReverseInput((string) ($state['buffer'] ?? ''));
            if ($this->startReverseReceiver !== null) {
                try {
                    ($this->startReverseReceiver)($peer, $this->usesNetrom($peer),
                        self::sessionTimeout($state['partner'], 'reverse_timeout'));
                    $state['reverse_receiver_owned'] = true;
                } catch (Throwable $error) {
                    $this->failReverse($peer, 'receiver_start_failed');
                }
                return;
            }
            if (is_callable($this->prepareIncoming)) {
                try {
                    ($this->prepareIncoming)($peer);
                } catch (Throwable $error) {
                    $this->failReverse($peer, 'receiver_start_failed');
                    return;
                }
            }
            $this->reverseReceiverReady($peer);
            return;
        }
        $quit = !$mbl ? "FQ\r" : (!empty($state['mbl_pickup']) ? "*** DONE\r" : "B\r");
        if (!(($this->sendText)($peer, $quit))) {
            $this->fail($peer, 'quit_send_failed');
            return;
        }
        unset($this->connectionRetry[$peer]);
        $state['phase'] = 'finished';
    }

    /** Only the current supervised reverse owner can open the receive turn. */
    public function reverseReceiverReady(string $peer): void
    {
        if (($this->sessions[$peer]['phase'] ?? '') !== 'waiting_reverse_receiver') return;
        $state = &$this->sessions[$peer];
        $state['phase'] = 'reverse_receive';
        $state['started_at'] = microtime(true);
        $requestSent = empty($state['reverse_peer_started']);
        if ($requestSent && !(($this->sendText)($peer, $state['mode'] === 'MBL' ? "F>\r" : "FF\r"))) {
            $this->fail($peer, 'reverse_request_send_failed');
            return;
        }
        unset($state['reverse_peer_started']);
        $state['reverse_buffer'] = '';
        ($this->log)(['event' => 'packet_fbb_reverse_requested', 'peer' => $peer, 'request_sent' => $requestSent]);
    }

    private function sendProposal(string $peer, array &$state): void
    {
        $row = $state['message'] ?? null;
        if ($this->environment && ($row || ($state['mode']==='MBL' && empty($state['reverse_only'])))) {
            try {
                $this->startApplication($peer,$state,'offer');
            } catch (Throwable $error) {
                $this->fail($peer,'application_start_failed');
            }
            return;
        }
        if (!is_object($row)) {
            $this->finishSending($peer, $state);
            return;
        }
        $raw = (string) $row->raw_message;
        $bid = strtoupper((string) $row->bid_key);
        $type = (string) $row->message_type;
        $from = strtoupper((string) $row->from_callsign);
        $to = $type === 'B' ? strtoupper((string) $row->area_tag) : strtoupper((string) $row->to_callsign);
        $at = strtoupper(trim((string) $row->route_target));
        if ($bid === '' || strlen($bid) > 12) {
            $this->deferMessage($row, 'fbb_header_field_too_long');
            ($this->sendText)($peer, "FQ\r");
            $state['phase'] = 'finished';
            return;
        }
        $b2 = $state['mode'] === 'FC';
        $received = $type === 'B' && isset($row->from_user_id) && (int) $row->from_user_id === 0 && empty($row->from_packet_id);
        $system_text = $type === 'P' && (int) ($row->from_user_id ?? 0) === 0
            && (in_array(($row->area_tag ?? ''), ['SYSTEM-NONDELIVERY', 'SYSTEM-WP-TRANSIT'], true)
                || str_starts_with((string) ($row->area_tag ?? ''), 'SYSTEM-WP:'));
        if ($type === 'B' && $state['mode'] !== 'MBL') {
            if ($received && $state['mode'] === 'FA') {
                // A relayed bulletin can store CALL@hierarchy. FA uses the sender callsign.
                $from = explode('@', $from, 2)[0];
            }
            $payload = $this->bulletinPayload($row, $raw, $bid, $received, $b2);
            if ($payload === null) {
                $this->deferMessage($row, 'invalid_relay_envelope');
                $this->finishSending($peer, $state);
                return;
            }
            $raw = $payload;
        } elseif (($type === 'T' || $system_text) && !$b2 && $state['mode'] !== 'MBL') {
            $separator = strpos($raw, "\r\n\r\n");
            if ($separator === false) {
                $this->deferMessage($row, 'invalid_relay_envelope');
                $this->finishSending($peer, $state);
                return;
            }
            $raw = substr($raw, $separator + 4);
        }
        $proposalAt = $at !== '' ? $at : ($type === 'P' ? (string) $row->route_peer : $this->bbsCall);
        if ($b2 && $type === 'P' && $at !== '') {
            $raw = preg_replace_callback('/\A(MID:[^\r\n]*\r?\n)TO:[^\r\n]*/i', static function (array $match) use ($to, $at): string {
                return $match[1] . 'TO: ' . $to . '@' . $at;
            }, $raw, 1) ?? $raw;
        }
        $b1 = $state['mode'] === 'FA';
        if (!$b2 && (strlen($from) > 6 || strlen($to) > 6 || strlen($at) > 40
            || ($received && !preg_match('/^[A-Z0-9]+$/D', $from)))) {
            $this->deferMessage($row, 'fbb_header_field_too_long');
            ($this->sendText)($peer, "FQ\r");
            $state['phase'] = 'finished';
            return;
        }
        if ($state['mode'] === 'MBL') {
            if (preg_match('/^MID:/i', $raw)) {
                $separator = strpos($raw, "\r\n\r\n");
                if ($separator === false) {
                    $this->deferMessage($row, 'invalid_relay_envelope');
                    $this->finishSending($peer, $state);
                    return;
                }
                $headers = substr($raw, 0, $separator);
                $raw = substr($raw, $separator + 4);
                if (preg_match('/^FILE:/im', $headers)
                    || !preg_match('/^BODY: *([0-9]{1,7})\r?$/im', $headers, $length)
                    || (int) $length[1] !== strlen($raw)) {
                    $this->deferMessage($row, 'mbl_requires_text_body');
                    $this->finishSending($peer, $state);
                    return;
                }
            }
            if ($type === 'B' && !$received) {
                $raw = $this->addBulletinOrigin($row, $raw, $bid);
            }
            $body = rtrim(str_replace(["\r\n", "\n"], "\r", $raw), "\r");
            if (!preg_match('/^[A-Z0-9]{1,6}$/D', $to) || !preg_match('/^[A-Z0-9]{1,6}$/D', $from)
                || !preg_match('/^[A-Z0-9.#_-]{1,40}$/D', $proposalAt)
                || !preg_match('/^[A-Z0-9_-]{1,12}$/D', $bid)
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]|(?:^|\r)\/ex(?:\r|$)/i', $body)) {
                $this->deferMessage($row, 'invalid_mbl_message');
                $this->finishSending($peer, $state);
                return;
            }
            $routing = 'R:' . gmdate('ymd/Hi') . 'Z @:' . ($this->localAx25Call ?: $this->bbsCall);
            $state['mbl_body'] = $type === 'B'
                ? $body . "\r"
                : $routing . "\r" . (str_starts_with($body, 'R:') ? '' : "\r") . $body . "\r";
            if (!$this->reserveOffer($peer,$row) || !(($this->sendText)($peer, "S$type $to @ $proposalAt < $from \$$bid\r"))) {
                $this->fail($peer, 'mbl_proposal_send_failed');
                return;
            }
            $ending = empty($state['partner']['ctrl_z']) ? "/ex\r" : "\x1a";
            $state['transfer'] = ['bytes' => min(240, strlen((string) $row->subject)) + 1 + strlen($state['mbl_body']) + strlen($ending),
                'queued' => 0];
            $state['phase'] = 'mbl_offer';
            return;
        }
        try {
            if ($b2) {
                $encoded = $this->encoder->encode($raw, true, true);
                $line = 'FC EM ' . $bid . ' ' . strlen($raw) . ' ' . strlen($encoded) . " 0\r";
                $state['wire_format'] = 'FC';
            } elseif ($b1) {
                $encoded = $this->encoder->encode($raw, true, true);
                $line = 'FA ' . $type . ' ' . $from . ' ' . $proposalAt . ' ' . $to . ' ' . $bid . ' ' . strlen($raw) . "\r";
                $state['wire_format'] = 'FA';
            } else {
                $encoded = $this->encoder->encode($raw, false, false);
                $line = 'FB ' . $type . ' ' . $from . ' ' . $proposalAt . ' ' . $to . ' ' . $bid . ' ' . strlen($raw) . "\r";
                $state['wire_format'] = 'FB';
            }
        } catch (Throwable $error) {
            $this->deferMessage($row, 'fbb_encode_failed');
            ($this->log)(['event' => 'packet_fbb_outbound_encode_failed', 'peer' => $peer, 'reason' => $error->getMessage()]);
            ($this->sendText)($peer, "FQ\r");
            $state['phase'] = 'finished';
            return;
        }
        if (!$this->reserveOffer($peer,$row) || !$this->sendEncoded($peer, $line, $encoded)) {
            $this->fail($peer, 'proposal_send_failed');
            return;
        }
        $state['wire_payload'] = $encoded;
        $payloadBytes = strlen($encoded);
        $state['transfer'] = ['bytes' => $payloadBytes + 2 * (int) ceil($payloadBytes / 250)
            + min(240, strlen((string) $row->subject)) + 12, 'queued' => 0];
        $state['proposal_line'] = $line;
        $state['phase'] = 'proposal_sent';
        $state['started_at'] = microtime(true);
    }

    private function bulletinPayload(object $row, string $raw, string $bid, bool $received, bool $b2): ?string
    {
        // An onward relay already has its local hop and the original trace.
        if ($received && $b2) {
            return $raw;
        }
        $separator = strpos($raw, "\r\n\r\n");
        if ($separator === false) {
            return null;
        }
        $body = substr($raw, $separator + 4);
        if (!$received) {
            $body = $this->addBulletinOrigin($row, $body, $bid);
        }
        if (!$b2) {
            return $body;
        }
        $headers = preg_replace('/^(BODY:)[ \t]*[0-9]+(?=\r?$)/mi', '${1} ' . strlen($body),
            substr($raw, 0, $separator), 1, $replaced);
        return $replaced === 1 ? $headers . "\r\n\r\n" . $body : null;
    }

    private function addBulletinOrigin(object $row, string $body, string $bid): string
    {
        // Serialize the origin on the wire only. It is not a visited forwarding partner,
        // and a different SSID of the local callsign may be an eligible uplink.
        $created = (string) ($row->created_at ?? '');
        $timestamp = $created === '' ? false : strtotime($created . ' UTC');
        $line = 'R:' . gmdate('ymd/Hi', $timestamp === false ? time() : $timestamp)
            . 'Z @:' . ($this->bbsCall ?: $this->localAx25Call) . ' $:' . $bid;
        return $line . (strncasecmp($body, 'R:', 2) === 0 ? "\r\n" : "\r\n\r\n") . $body;
    }

    private function sendEncoded(string $peer, string $proposal, string $encoded): bool
    {
        $sum = array_sum(array_values(unpack('C*', $proposal)));
        $check = (-$sum) & 0xFF;
        return (bool) ($this->sendText)($peer, $proposal . sprintf('F> %02X', $check) . "\r");
    }

    private function sendMessage(string $peer, array &$state, int $restart = 0): void
    {
        $title = substr((string) ($state['message']->subject ?? 'message'), 0, 240);
        $header = $title . "\0" . sprintf('%06d', $restart) . "\0";
        $bytes = "\x01" . chr(strlen($header)) . $header;
        $payload = (string) $state['wire_payload'];
        $sum = 0;
        if ($restart > 0) {
            // LinBPQ expects the repeated CRC/size header in its own STX record.
            $prefix = substr($payload, 0, 6);
            $bytes .= "\x02\x06" . $prefix;
            $sum = array_sum(array_values(unpack('C*', $prefix))) & 0xFF;
            $payload = substr($payload, $restart);
        }
        for ($offset = 0, $length = strlen($payload); $offset < $length; $offset += 250) {
            $chunk = substr($payload, $offset, 250);
            $sum = ($sum + array_sum(array_values(unpack('C*', $chunk)))) & 0xFF;
            $bytes .= "\x02" . chr(strlen($chunk)) . $chunk;
        }
        $bytes .= "\x04" . chr((- $sum) & 0xFF);
        if (!$this->markInTransfer($state['message'])) {
            $this->fail($peer, 'outbox_reservation_failed');
            return;
        }
        if (!(($this->sendText)($peer, $bytes))) {
            $this->fail($peer, 'payload_queue_failed');
            return;
        }
        $state['transfer'] = ['bytes' => strlen($bytes), 'queued' => strlen($bytes)];
        $state['sent_payload'] = true;
        if (isset($state['message']->attempt)) {
            $state['await_link'] = $state['message']->attempt->advance('payload','queued');
        }
        $state['phase'] = 'message_sent';
        $state['started_at'] = microtime(true);
    }

    public function beginIsolatedPickup(string $peer, string $mode, array $route): bool
    {
        $this->sessions[$peer] = ['partner'=>$route,'mode'=>$mode,'mbl_pickup'=>true,
            'started_at'=>microtime(true),'buffer'=>'','reverse_due'=>false];
        $this->startApplication($peer,$this->sessions[$peer],'pickup');
        return true;
    }

    public function beginMblPickup(string $peer, array $route, array $routes): bool
    {
        $row = $this->nextMessage((string) $route['callsign'], $route, $routes, $peer);
        if (!$row) {
            return false;
        }
        $this->sessions[$peer] = [
            'message' => $row, 'mode' => 'MBL', 'buffer' => '', 'phase' => 'mbl_ready',
            'script' => ['mbl' => true], 'mbl_pickup' => true, 'started_at' => microtime(true),
            'partner' => $route, 'mbl_routes' => $routes,
            'reverse_due' => false,
        ];
        $this->sendProposal($peer, $this->sessions[$peer]);
        return true;
    }

    public function beginTrafficPickup(string $peer, string $mode, array $route, array $routes): bool
    {
        $row = $this->nextTraffic($route, $routes, $peer, true);
        if (!$row) {
            return false;
        }
        $this->sessions[$peer] = [
            'message' => $row, 'mode' => $mode, 'buffer' => '', 'phase' => 'pickup',
            'started_at' => microtime(true), 'reverse_due' => false,
        ];
        $this->sendProposal($peer, $this->sessions[$peer]);
        return true;
    }

    private function nextTraffic(array $route, array $routes, string $transportPeer, bool $pickup)
    {
        global $wpdb;
        if (empty($route['forward_nts']) || (bool) ($route['nts_pickup_only'] ?? false) !== $pickup
            || !empty($route['personal_only'])) {
            return null;
        }
        $peer = strtoupper((string) $route['callsign']);
        $table = CM_FIDO_Packet_Bulletins::outgoing_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $traffic = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE route_peer=%s AND message_type='T' AND state='ready_route'
             ORDER BY created_at,id LIMIT 50", $table, $peer
        ));
        $ranks = [];
        foreach ((array) $traffic as $row) {
            $ranks[$row->id] = CM_FIDO_Packet_NTS::precedence((string) $row->raw_message);
        }
        $traffic = (array) $traffic;
        usort($traffic, static fn(object $left, object $right): int => $ranks[$right->id] <=> $ranks[$left->id]);
        foreach ($traffic as $row) {
            $selected = CM_FIDO_Packet_NTS::route($row->to_callsign, $row->route_target, $row->route_lines, $routes);
            if (strtoupper((string) ($selected['callsign'] ?? '')) === $peer
                && (bool) ($selected['nts_pickup_only'] ?? false) === $pickup
                && !CM_FIDO_Packet_NTS::visited($row->route_lines, $transportPeer)) {
                return $row;
            }
        }
        return null;
    }

    /** Find possible work only for this pass. A null result keeps the original lookups. */
    public function queuedImmediatePartners(array $routes): ?array
    {
        global $wpdb;
        if (!class_exists('CM_FIDO_Packet_Bulletins')) {
            return null;
        }

        $partners = [];
        foreach ($routes as $route) {
            if (empty($route['enabled']) || empty($route['fbb_blocked']) || empty($route['send_new_without_poll'])) {
                continue;
            }
            $call = strtoupper(trim((string) ($route['callsign'] ?? '')));
            if ($call !== '') {
                $partners[$call] = true;
            }
        }
        if ($partners === []) {
            return [];
        }

        $calls = array_keys($partners);
        $placeholders = implode(',', array_fill(0, count($calls), '%s'));
        $outgoing = CM_FIDO_Packet_Bulletins::outgoing_table();
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        // Keep this a superset of the existing selector, including per-peer
        // bulletin deliveries. Authorization, routing and claims run there.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Use the prepared plugin query against current database state. Generated placeholders and replacements are built from the same inputs.
        $rows = $wpdb->get_col($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The generated IN placeholders match the bound callsign values.
            "SELECT route_peer FROM %i
             WHERE route_peer IN ({$placeholders}) AND state='ready_route' AND message_type IN ('P','T')
             UNION
             SELECT route_peer FROM %i
             WHERE route_peer IN ({$placeholders}) AND state='ready_route'",
            array_merge([$outgoing], $calls, [$deliveries], $calls)
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        ));
        if (!is_array($rows) || $wpdb->last_error !== '') {
            if (!$this->queueBatchErrorLogged) {
                ($this->log)(['event' => 'packet_fbb_queue_batch_lookup_failed', 'fallback' => 'per_partner']);
                $this->queueBatchErrorLogged = true;
            }
            return null;
        }
        $this->queueBatchErrorLogged = false;
        return array_fill_keys(array_map('strtoupper', $rows), true);
    }

    /** Revalidate the configured transport before looking for an AX/IP poll candidate. */
    public function selectScheduled(string $partner, ?string $peer, array $routes, array $calls, bool $retryInterrupted = false): ?object
    {
        foreach ($routes as $route) {
            if (empty($route['enabled']) || empty($route['fbb_blocked']) || $partner !== $route['callsign']) continue;
            $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
            $resolvedPeer = $script ? $this->routeTransportPeer($route, $calls, $script) : '';
            if ($resolvedPeer === '' || ($peer !== null && $resolvedPeer !== $peer)) continue;
            $route['script_types'] = $script['types'];
            if ($retryInterrupted && $this->transport === 'ax25' && $this->transportPort === 1) {
                $this->recoverBeforeSelection($partner, $resolvedPeer);
            }
            return $this->nextMessage($partner, $route, $routes, $resolvedPeer);
        }
        throw new RuntimeException('Scheduled route changed.');
    }

    private function recoverBeforeSelection(string $partner, string $peer): void
    {
        try {
            CM_FIDO_AXIP_Outbound::prepareScheduledPoll($partner, $peer, $this->log);
        } catch (Throwable $error) {
            ($this->log)(['event'=>'packet_fbb_outbound_retry_unavailable', 'peer'=>$peer]);
        }
    }

    private function nextMessage(string $peer, array $route, array $configuredRoutes, string $transportPeer)
    {
        global $wpdb;
        if (!class_exists('CM_FIDO_Packet_Bulletins')) {
            return null;
        }
        $table = CM_FIDO_Packet_Bulletins::outgoing_table();
        $deliveries = CM_FIDO_Packet_Bulletins::bulletin_deliveries_table();
        $profiles = $wpdb->prefix . 'cm_fido_packet_users';
        // Keep native authors distinct from received bulletins and system notices.
        $nativeJoin = $nativePersonal = $nativeBulletin = $noAuthor = '';
        if (method_exists('CM_FIDO_Packet_Bulletins', 'mailboxPortColumn') && CM_FIDO_Packet_Bulletins::mailboxPortColumn()) {
            $nativeJoin = $wpdb->prepare(" LEFT JOIN %i c ON q.from_user_id=0 AND c.id=q.from_packet_id
                AND c.caller_state IN ('approved','') AND c.approved=1
                AND c.wordpress_user_id IS NULL AND c.callsign=q.from_callsign AND (c.source_flags & 1)=0",
                CM_FIDO_BPQ_Import::users_table());
            $noAuthor = ' AND q.from_packet_id=0';
            $nativePersonal = ' OR (c.source_flags & 4096)<>0';
            $nativeBulletin = ' OR (c.source_flags & 262144)=0';
        }
        $types = (string) ($route['script_types'] ?? 'BPTR');
        $timing=class_exists('CM_FIDO_DB_Diagnostics',false);
        $started=$timing && strpos($types,'P')!==false ? CM_FIDO_DB_Diagnostics::begin() : 0;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The native author join binds its table separately. Personal mail predicates are fixed SQL.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Select current queue entries with a prepared join and fixed author checks.
        $personal = strpos($types, 'P') === false ? [] : $wpdb->get_results($wpdb->prepare(
            "SELECT q.* FROM %i q LEFT JOIN %i p ON p.user_id=q.from_user_id {$nativeJoin}
             WHERE q.route_peer=%s AND q.message_type='P' AND q.state='ready_route'
               AND ((q.from_user_id=0 {$noAuthor} AND q.area_tag='SYSTEM-NONDELIVERY')
                    OR (q.from_user_id=0 {$noAuthor} AND (q.area_tag='SYSTEM-WP-TRANSIT' OR q.area_tag LIKE %s))
                    OR (q.from_user_id<>0 AND p.approval_status='approved' AND p.callsign=q.from_callsign AND p.permit_email=1) {$nativePersonal})
             ORDER BY q.created_at,q.id LIMIT 50",
            $table, $profiles, $peer, 'SYSTEM-WP:%'
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($started) CM_FIDO_DB_Diagnostics::finish('fbb-personal',$started,$wpdb->last_error!=='');
        $includeBulletins=strpos($types,'B')!==false && empty($route['personal_only'])
            && (!empty($route['bulletins_by_distribution']) || !empty($route['bulletin_routes']));
        $started=$timing && $includeBulletins ? CM_FIDO_DB_Diagnostics::begin() : 0;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The native author join binds its table separately. Bulletin predicates are fixed SQL.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Select current queue entries with a prepared join and fixed author checks.
        $bulletins = !$includeBulletins ? [] : $wpdb->get_results($wpdb->prepare(
            "SELECT q.*,d.route_peer AS delivery_peer FROM %i d
             INNER JOIN %i q ON q.id=d.outgoing_id
             LEFT JOIN %i p ON p.user_id=q.from_user_id {$nativeJoin}
             WHERE d.route_peer=%s AND d.state='ready_route' AND q.message_type='B' AND q.state='ready_route'
               AND ((q.from_user_id=0 {$noAuthor} AND %d=1)
                   OR (q.from_user_id<>0 AND p.approval_status='approved' AND p.callsign=q.from_callsign AND p.allow_sending_bulls=1) {$nativeBulletin})
             ORDER BY q.created_at,q.id LIMIT 50",
            $deliveries, $table, $profiles, $peer, !empty($route['forward_received_bulletins']) ? 1 : 0
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($started) CM_FIDO_DB_Diagnostics::finish('fbb-bulletins',$started,$wpdb->last_error!=='');
        $traffic = strpos($types, 'T') === false ? null : $this->nextTraffic($route, $configuredRoutes, $transportPeer, false);
        if ($traffic && CM_FIDO_Packet_NTS::precedence((string) $traffic->raw_message) >= 4) {
            return $traffic;
        }
        $rows = array_merge((array) $personal, (array) $bulletins, $traffic ? [$traffic] : []);
        usort($rows, static function (object $a, object $b): int {
            return strcmp($a->created_at, $b->created_at) ?: ((int) $a->id <=> (int) $b->id);
        });
        foreach ($rows as $row) {
            if ($row === $traffic) {
                return $row;
            }
            if (isset($row->delivery_peer)) {
                if (CM_FIDO_Packet_Bulletins::bulletin_matches_partner(
                    (string) $row->area_tag, (string) $row->route_target, (string) $row->route_lines, $route, $transportPeer, (int) $row->from_user_id === 0 && empty($row->from_packet_id)
                )) {
                    $row->route_peer = $row->delivery_peer;
                    return $row;
                }
                continue;
            }

            if (!empty($row->mail_port) && (int)$row->mail_port !== $this->transportPort) continue;
            $currentRoute = CM_FIDO_Packet_Bulletins::resolve_outgoing_route(
                (string) $row->message_type,
                (string) $row->to_callsign,
                (string) ($row->authored_route ?? $row->route_target),
                (string) $row->route_lines,
                $configuredRoutes,
                (string) $row->area_tag
            );
            if ((string) ($currentRoute['state'] ?? '') !== 'ready_route'
                || strtoupper((string) ($currentRoute['route_peer'] ?? '')) !== strtoupper($peer)
                || (string) $currentRoute['route_target'] !== (string) $row->route_target) {
                continue;
            }
            if ($this->routeContainsPeer((string) $row->route_lines, $peer)
                || (($row->area_tag ?? '') === 'SYSTEM-WP-TRANSIT' && $this->routeContainsPeer((string) $row->route_lines, $transportPeer))
                || $this->routeContainsPeer((string) $row->route_lines, (string) $row->route_target)) {
                continue;
            }
            return $row;
        }
        return null;
    }

    /** Forwarding peers use scheduled connections instead of idle AX.25 auto-connect. */
    public function scheduledPeers(array $routes, array $peerCalls): array
    {
        $scheduled = [];
        foreach ($routes as $route) {
            if (empty($route['enabled']) || empty($route['fbb_blocked'])) {
                continue;
            }
            $peer = $this->routeTransportPeer($route, $peerCalls);
            if ($peer !== '') {
                $scheduled[$peer] = true;
            }
        }
        return $scheduled;
    }

    private function schedule(array $route, string $peer, int $now): array
    {
        $last = $this->lastAttempt[$peer] ?? [];
        if (!is_array($last)) {
            $legacy = (int) $last - (current_time('timestamp') - $now);
            $last = ['forward' => $legacy, 'reverse' => $legacy];
        }
        $interval = max(60, (int) ($route['interval'] ?? 3600));
        return [$last, $interval, max(60, (int) ($route['reverse_interval'] ?? $interval))];
    }

    /** Publish status metadata only. Dates represent eligibility, subject to link availability. */
    public function partnerStatus(array $routes, array $peerCalls, CM_FIDO_AX25_Link_Engine|CM_FIDO_VARA_Port $links, CM_FIDO_AX25_FBB_Receiver|CM_FIDO_AXIP_FBB_Service $receiver, int $now): array
    {
        $status = [];
        $windowDue = [];
        foreach ($routes as $route) {
            $call = strtoupper(trim((string) ($route['callsign'] ?? '')));
            $script = self::connectSteps((string) ($route['connect_script'] ?? ''));
            $peer = $script === null ? '' : $this->routeTransportPeer($route, $peerCalls, $script);
            $windows = (string)($route['times'] ?? '');
            $entry = ['peer' => $peer, 'state' => 'idle', 'next_poll' => null,
                'windows'=>$windows, 'window_open'=>$this->withinTimes($windows,$now)];
            if (empty($route['enabled'])) {
                $entry['state'] = 'disabled';
            } elseif ($peer === '') {
                $entry['state'] = 'unmapped';
            } else {
                $phase = $this->sessions[$peer]['phase'] ?? '';
                if ($phase === 'connecting') {
                    $entry['state'] = 'connecting';
                } elseif ($phase === 'reverse_receive') {
                    $entry['state'] = 'receiving';
                } elseif ($phase !== '' && $phase !== 'finished') {
                    $entry['state'] = 'forwarding';
                } elseif ($links->isConnected($peer)) {
                    $entry['state'] = $receiver->hasActiveConversation($peer) ? 'receiving' : 'connected';
                } elseif (empty($route['fbb_blocked'])) {
                    $entry['state'] = 'blocked_mode_required';
                } elseif ($this->automaticRetryAfter($peer) > $now) {
                    $entry['state'] = 'retry_backoff';
                }
                if (is_array($transfer = $this->sessions[$peer]['transfer'] ?? null)) {
                    $queued = (int) $transfer['queued'];
                    $netrom = $this->usesNetrom($peer);
                    $remaining = $netrom ? null : $links->unacknowledgedApplicationBytes($peer);
                    if ($netrom && isset($this->netrom[$peer]) && $links instanceof CM_FIDO_AX25_Link_Engine
                        && $this->netrom[$peer]['pending'] === '' && $this->netrom[$peer]['circuit']->ready()
                        && $links->transitWindowReady($peer)) {
                        $remaining = 0;
                    }
                    $entry['transfer'] = $transfer + ['drained' => $remaining === null ? null : max(0, $queued - $remaining)];
                }
                if (isset($this->lastTransferProgress[$peer])) {
                    $entry['last_confirmed'] = $this->lastTransferProgress[$peer];
                }
                if (!empty($route['fbb_blocked'])) {
                    [$last, $interval, $reverseInterval] = $this->schedule($route, $peer, $now);
                    $due = (int) ($last['forward'] ?? 0) + $interval;
                    if (!empty($route['request_reverse']) || strpos($script['types'] ?? '', 'R') !== false) {
                        $due = min($due, (int) ($last['reverse'] ?? 0) + $reverseInterval);
                    }
                    $manual = ($this->manualPolls[$call]['expires'] ?? 0) > $now;
                    $due = $manual || ($this->beaconPolls[$call] ?? 0) > $now ? $now : max($now, $due);
                    if (!$manual) {
                        $due = max($due, $this->automaticRetryAfter($peer));
                    }
                    $windows = (string) ($route['times'] ?? '');
                    if ($this->withinTimes($windows, $due)) {
                        $entry['next_poll'] = $due;
                    } else {
                        $from = (intdiv($due, 60) + 1) * 60;
                        if (!isset($windowDue[$from]) || !array_key_exists($windows, $windowDue[$from])) {
                            $windowDue[$from][$windows] = null;
                            // Scan in real elapsed minutes so overnight and DST windows use the same rules as tick().
                            for ($time = $from; $time < $from + 26 * 3600; $time += 60) {
                                if ($this->withinTimes($windows, $time)) {
                                    $windowDue[$from][$windows] = $time;
                                    break;
                                }
                            }
                        }
                        $entry['next_poll'] = $windowDue[$from][$windows];
                    }
                }
            }
            $status[$call] = $entry;
        }
        return $status;
    }

    public static function connectSteps(string $script, ?int $localTime = null): ?array
    {
        $steps = ['peer' => '', 'port' => 0, 'commands' => [], 'mbl' => false, 'types' => 'BPT'];
        $skip = false;
        $band = false;
        $selectedBand = false;
        $activeBand = true;
        // BPQ Connect-script imports may store the initial connect and subsequent
        // node commands on one line separated by pipes. Do not split other text.
        $script = preg_replace_callback('/^(?:C|CONNECT) +[0-9]{1,3} +[A-Z0-9-]+\\|[^\\r\\n]*$/mi',
            static fn(array $match): string => str_replace('|', "\n", $match[0]), $script);
        foreach (preg_split('/\r\n|\r|\n/', $script) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^TIMES +([0-9]{4})[- ]([0-9]{4})$/iD', $line, $match)) {
                if ((int) substr($match[1], 0, 2) > 23 || (int) substr($match[2], 0, 2) > 23
                    || (int) substr($match[1], 2) > 59 || (int) substr($match[2], 2) > 59) {
                    return null;
                }
                $band = true;
                $now = $localTime ?? (int) wp_date('Hi', time());
                $activeBand = !$selectedBand && ($match[1] <= $match[2]
                    ? ($now >= $match[1] && $now <= $match[2])
                    : ($now >= $match[1] || $now <= $match[2]));
                $selectedBand = $selectedBand || $activeBand;
                continue;
            }
            if (!$activeBand) {
                continue;
            }
            if (strlen($line) > 240 || count($steps['commands']) >= 32 || preg_match('/[\x00-\x1f\x7f]/', $line)) {
                return null;
            }
            if ($steps['peer'] === '' && $steps['commands'] === []
                && preg_match('/^(?:C|CONNECT) +([0-9]{1,3}) +([A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?)$/iD', $line, $match)) {
                $steps['port'] = (int) $match[1];
                if ($steps['port'] < 1 || $steps['port'] === 2 || $steps['port'] > 255) {
                    return null;
                }
                $steps['peer'] = strtoupper($match[2]);
            } elseif (preg_match('/^MSGTYPE +([BPTR]{1,4})$/iD', $line, $match)) {
                $steps['types'] = strtoupper($match[1]);
            } elseif (strcasecmp($line, 'TEXTFORWARDING') === 0) {
                $steps['mbl'] = true;
            } elseif (strcasecmp($line, 'SKIPPROMPT') === 0) {
                $skip = true;
            } elseif (preg_match('/^DELAY +([0-9]{1,2})$/iD', $line, $match) && (int) $match[1] <= 60) {
                $steps['commands'][] = ['delay', (int) $match[1]];
            } elseif (preg_match('/^EXPECT +(.+)$/iD', $line, $match)) {
                $steps['commands'][] = ['expect', $match[1]];
            } elseif (preg_match('/^(?:ATTACH|TELNET|INTERLOCK|RADIO|SETCALLTOSENDER|RADIOONLY|SENDWL2K\w*|MSGTYPE|TIMES|ELSE|DELAY|EXPECT|SKIPCON|IDLETIME)\b/i', $line)
                || ($steps['peer'] === '' && $steps['commands'] === [] && preg_match('/^(?:C|CONNECT) +[0-9]+\b/i', $line))) {
                return null;
            } else {
                $steps['commands'][] = [$skip ? 'send_now' : 'send', $line];
                $skip = false;
            }
        }
        return $skip || ($band && !$selectedBand) ? null : $steps;
    }

    private function routeTransportPeer(array $route, array $peerCalls, ?array $steps = null): string
    {
        $steps = $steps ?? self::connectSteps((string) ($route['connect_script'] ?? ''));
        if ($steps === null || ($this->transportPort === 1 && $steps['port'] > 1)
            || ($this->transportPort > 1 && ($steps['port'] !== $this->transportPort || !empty($route['netrom_mailbox'])))) {
            return '';
        }
        if (empty($route['netrom_mailbox'])) {
            if ($steps['peer'] !== '') {
                return in_array($steps['peer'], $peerCalls, true) ? $steps['peer'] : '';
            }
        }
        return $this->mappedPeer((string) ($route['callsign'] ?? ''), $peerCalls);
    }

    /** Select the same B1/B2 intersection used by LinBPQ's reply SID. */
    private static function negotiateMode(array $route, string $sid, ?string &$reason = null): ?string
    {
        $reason = null;
        if (!preg_match('/-([A-Z0-9]+\$?)$/iD', $sid, $capabilities)) {
            $reason = 'invalid_capability_field';
            return null;
        }
        $flags = strtoupper($capabilities[1]);
        if (strpos($flags, 'F') === false) {
            $reason = 'remote_fbb_capability_missing';
            return null;
        }
        if (empty($route['allow_binary'])) {
            $reason = 'local_binary_disabled';
            return null;
        }
        if (preg_match('/B(12|1|2)/', $flags, $version)) {
            if (!empty($route['use_b2']) && strpos($version[1], '2') !== false) {
                return 'FC';
            }
            if (!empty($route['use_b1']) || (!empty($route['use_b2']) && $version[1] === '1')) {
                return 'FA';
            }
            $reason = 'no_common_binary_mode';
        } else {
            $reason = 'remote_binary_capability_missing';
        }
        return null;
    }

    private function mappedPeer(string $routePeer, array $peerCalls): string
    {
        $routePeer = strtoupper(trim($routePeer));
        foreach ($peerCalls as $candidate) {
            $candidate = strtoupper(trim((string) $candidate));
            if ($candidate === $routePeer) {
                return $candidate;
            }
        }
        $routeBase = preg_replace('/-\d{1,2}$/', '', $routePeer);
        foreach ($peerCalls as $candidate) {
            $candidate = strtoupper(trim((string) $candidate));
            if (preg_replace('/-\d{1,2}$/', '', $candidate) === $routeBase) {
                return $candidate;
            }
        }
        return '';
    }

    private function routeContainsPeer(string $routeLines, string $peer): bool
    {
        $peerBase = preg_replace('/-\d{1,2}$/', '', strtoupper(trim($peer)));
        foreach (preg_split('/[\r\n\s,]+/', strtoupper($routeLines)) ?: [] as $token) {
            $token = trim($token, " .;:/@\t");
            if ($token === '') {
                continue;
            }
            if ($token === strtoupper($peer) || preg_replace('/-\d{1,2}$/', '', $token) === $peerBase) {
                return true;
            }
        }
        return false;
    }

    /** Update only this partner's delivery, and reject acknowledgments from expired claims. */
    private function updateBulletinDelivery(object $row, array $changes, string $expected): int
    {
        global $wpdb;
        $where = ['outgoing_id' => (int) $row->id, 'route_peer' => (string) $row->delivery_peer, 'state' => $expected];
        if ($expected === 'in_transfer') {
            $where['claim_token'] = (string) ($row->delivery_claim ?? '');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        return (int) $wpdb->update(CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(), $changes, $where);
    }

    private function deliveryFields(object $row): array
    {
        return ['transport'=>$this->transport, 'partner'=>(string)($row->delivery_peer ?? $row->route_peer ?? '')]
            + CM_FIDO_FBB_Event::metadata(['bid'=>$row->bid_key ?? '', 'message_type'=>$row->message_type ?? '',
                'area'=>$row->area_tag ?? '']);
    }

    private function markRemoteDuplicate(string $peer, object $row): void
    {
        if (isset($row->attempt)) {
            if ($row->attempt->finish('sent','remote_duplicate')) {
                unset($this->queuedRetry[$peer]);
                ($this->log)(['event'=>'packet_fbb_outbound_duplicate_skipped','peer'=>$peer] + $this->deliveryFields($row));
            }
            else ($this->log)(['event'=>'axip_outbound_review_required','peer'=>$peer,'reason'=>'duplicate_update_failed'] + $this->deliveryFields($row));
            return;
        }
        global $wpdb;
        $now = current_time('mysql', true);
        $changes = ['state' => 'sent', 'state_detail' => 'remote_duplicate', 'sent_at' => $now, 'updated_at' => $now];
        if (isset($row->delivery_peer)) {
            $this->updateBulletinDelivery($row, $changes, 'ready_route');
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), $changes, [
                'id' => (int) $row->id, 'state' => 'ready_route', 'route_peer' => (string) $row->route_peer,
                'route_target' => (string) $row->route_target,
            ]);
        }
        unset($this->queuedRetry[$peer]);
        ($this->log)(['event' => 'packet_fbb_outbound_duplicate_skipped', 'peer' => $peer] + $this->deliveryFields($row));
    }

    private function reserveOffer(string $peer, object $row): bool
    {
        if (!$this->journal) return true;
        $row->attempt = CM_FIDO_AXIP_Outbound::reserve($peer,$row,$this->transport);
        return $row->attempt !== null;
    }

    private function markInTransfer(object $row): bool
    {
        if ($this->journal) return isset($row->attempt) && $row->attempt->advance('offered','payload');
        global $wpdb;
        if (isset($row->delivery_peer)) {
            $claim = wp_generate_uuid4();
            $updated = $this->updateBulletinDelivery($row, [
                'state' => 'in_transfer', 'state_detail' => 'fbb_transfer_started',
                'claim_token' => $claim, 'updated_at' => current_time('mysql', true),
            ], 'ready_route');
            if ($updated === 1) {
                $row->delivery_claim = $claim;
            }
            return $updated === 1;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
        $claimed = $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), ['state' => 'in_transfer', 'state_detail' => 'fbb_transfer_started', 'updated_at' => current_time('mysql', true)], ['id' => (int) $row->id, 'state' => 'ready_route', 'route_peer' => (string) $row->route_peer, 'route_target' => (string) $row->route_target]) === 1;
        if ($claimed && ($row->message_type ?? '') === 'T') {
            $row->nts_claimed = true;
        }
        return $claimed;
    }

    private function finishMessage(string $peer, array $state, string $detail): void
    {
        if (!isset($state['message']) || !is_object($state['message'])) {
            return;
        }
        if ($detail === 'forwarded' && !empty($state['transfer']['queued'])) {
            $this->rememberTransfer($peer, ['bytes' => (int) $state['transfer']['queued'], 'at' => time()]);
        }
        global $wpdb;
        $row = $state['message'];
        if (isset($row->attempt)) {
            if ($row->attempt->finish('sent',$detail)) {
                unset($this->queuedRetry[$peer]);
                ($this->log)(['event'=>'packet_fbb_outbound_message_finished','peer'=>$peer,'result'=>$detail]
                    + $this->deliveryFields($row));
            } else {
                ($this->log)(['event'=>'axip_outbound_review_required','peer'=>$peer,'reason'=>'delivery_update_failed'] + $this->deliveryFields($row));
            }
            return;
        }
        $now = current_time('mysql', true);
        $changes = ['state' => 'sent', 'state_detail' => $detail, 'sent_at' => $now, 'updated_at' => $now];
        if (isset($row->delivery_peer)) {
            $updated = $this->updateBulletinDelivery($row, $changes, 'in_transfer');
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $updated = $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), $changes, ['id' => (int) $row->id, 'state' => 'in_transfer', 'state_detail'=>'fbb_transfer_started']);
        }
        if ($updated === 1 && (string) $detail === 'forwarded'
            && !((string) $row->message_type === 'B' && isset($row->from_user_id) && (int) $row->from_user_id === 0 && empty($row->from_packet_id))) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(CM_FIDO_Packet_Bulletins::bids_table(), ['state' => 'forwarded', 'updated_at' => $now], ['bid_key' => (string) $row->bid_key]);
        }
        if ($updated === 1 && $detail === 'forwarded') {
            unset($this->queuedRetry[$peer]);
        }
        if ($updated === 1) {
            ($this->log)(['event'=>'packet_fbb_outbound_message_finished','peer'=>$peer,'result'=>$detail]
                + $this->deliveryFields($row));
        } else {
            ($this->log)(['event'=>'axip_outbound_review_required','peer'=>$peer,'reason'=>'delivery_update_failed']);
        }
    }

    private function rememberTransfer(string $peer, array $transfer): void
    {
        if (($this->lastTransferProgress[$peer] ?? null) === $transfer) {
            return;
        }
        unset($this->lastTransferProgress[$peer]);
        $this->lastTransferProgress[$peer] = $transfer;
        if (count($this->lastTransferProgress) > 128) {
            array_shift($this->lastTransferProgress);
        }
    }

    private function deferMessage(object $row, string $reason): void
    {
        global $wpdb;
        if (isset($row->attempt)) {
            $row->attempt->finish($reason === 'remote_refused' ? 'held' : 'deferred',$reason);
            return;
        }
        $changes = ['state' => $reason === 'remote_refused' ? 'held' : 'deferred',
            'state_detail' => $reason, 'updated_at' => current_time('mysql', true)];
        if (isset($row->delivery_peer)) {
            $this->updateBulletinDelivery($row, $changes, isset($row->delivery_claim) ? 'in_transfer' : 'ready_route');
        } else {
            $where = ['id' => (int) $row->id];
            if ($this->journal) $where += ['state'=>'ready_route','bid_key'=>$row->bid_key,'route_peer'=>$row->route_peer];
            if (($row->message_type ?? '') === 'T') {
                $where['state'] = !empty($row->nts_claimed) ? 'in_transfer' : 'ready_route';
                $where['route_peer'] = (string) $row->route_peer;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
            $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), $changes, $where);
        }
    }

    private function deferQueuedRetry(string $peer, string $reason): void
    {
        if (!$this->queuedRetryBackoff) {
            return;
        }
        $previous = $this->queuedRetry[$peer]['delay'] ?? 0;
        $delay = $previous === 0 ? self::QUEUED_RETRY_BASE : min(self::QUEUED_RETRY_MAX, 2 * $previous);
        $this->queuedRetry[$peer] = ['delay' => $delay, 'until' => time() + $delay];
        ($this->log)([
            'event' => 'packet_fbb_queued_retry_backoff',
            'peer' => $peer,
            'reason' => $reason,
            'retry_after_seconds' => $delay,
        ]);
    }

    private function fail(string $peer, string $reason, array $details = []): void
    {
        $state = $this->sessions[$peer] ?? [];
        if ($state !== [] && $reason !== 'operator_stopped') {
            $this->deferConnectionRetry($peer, $reason);
        }
        if (isset($state['partner'], $state['message']) && $reason !== 'operator_stopped') {
            $this->deferQueuedRetry($peer, $reason);
        }
        if (!$this->usesNetrom($peer)) {
            $this->disconnectWhenIdle[$peer] = true;
        }
        if ($this->archiveBanner && $state && $state['phase']==='waiting_prompt') {
            foreach ($state['signon_queue_ids'] ?? [] as $id) ($this->archiveBanner)($peer,$id);
        }
        if (isset($state['application'])) {
            $state['application']->close();
            ($this->log)(['event'=>'axip_outbound_review_required','peer'=>$peer,'reason'=>$reason,
                'phase'=>'application','diagnostic'=>$details['diagnostic'] ?? $reason,'mode'=>$state['mode'] ?? '', 'last_payload_sent'=>!empty($state['sent_payload']),
                'await_link'=>!empty($state['await_link']), 'transport'=>$this->usesNetrom($peer) ? 'netrom' : $this->transport]
                + CM_FIDO_FBB_Event::metadata(['bid'=>$state['message']->bid_key ?? '']));
        }
        if ($this->journal) {
            $attempt = $state['message']->attempt ?? null;
            if ($attempt && (!empty($state['sent_payload']) || !$attempt->finish('ready_route','offer_interrupted'))) {
                $attempt->release();
                ($this->log)(['event'=>'axip_outbound_review_required','peer'=>$peer,'reason'=>$reason]);
            }
        } elseif (!empty($state['sent_payload']) && isset($state['message']) && is_object($state['message'])
            && (!in_array($state['wire_format'] ?? '', ['FA', 'FC'], true)
                || !in_array($reason, ['session_timeout', 'link_disconnected', 'remote_quit_before_ack'], true))) {
            $this->deferMessage($state['message'], 'fbb_' . $reason);
        } elseif (isset($state['message']) && is_object($state['message'])) {
            global $wpdb;
            $row = $state['message'];
            $changes = ['state' => 'ready_route', 'state_detail' => 'fbb_' . $reason, 'updated_at' => current_time('mysql', true)];
            if (isset($row->delivery_peer)) {
                if (isset($row->delivery_claim)) {
                    $this->updateBulletinDelivery($row, $changes, 'in_transfer');
                }
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $wpdb->update(CM_FIDO_Packet_Bulletins::outgoing_table(), $changes, ['id' => (int) $row->id, 'state' => 'in_transfer', 'state_detail'=>'fbb_transfer_started']);
            }
        }
        unset($this->sessions[$peer]);
        if ((($state['phase'] ?? '') === 'reverse_receive' || !empty($state['reverse_receiver_owned']))
            && is_callable($this->abandonIncoming)) {
            ($this->abandonIncoming)($peer);
        }
        ($this->log)(['event' => 'packet_fbb_outbound_session_failed', 'peer' => $peer, 'reason' => $reason,
            'phase' => $state['phase'] ?? 'unknown', 'port' => $this->transportPort,
            'transport' => !empty($state['partner']['netrom_mailbox']) ? 'netrom' : $this->transport,
            'bbs_sent'=>!empty($state['bbs_sent']), 'remote_sid_received' => !empty($state['remote_sid']), 'payload_sent' => !empty($state['sent_payload'])] + $details);
    }

    private function withinTimes(string $windows, int $timestamp): bool
    {
        $windows = trim($windows);
        if ($windows === '') {
            return true;
        }
        $now = (int) wp_date('Hi', $timestamp);
        foreach (preg_split('/\r\n|\r|\n/', $windows) ?: [] as $window) {
            if (!preg_match('/^(\d{4})-(\d{4})$/', trim($window), $match)) {
                continue;
            }
            $start = (int) $match[1];
            $end = (int) $match[2];
            if (($start <= $end && $now >= $start && $now <= $end) || ($start > $end && ($now >= $start || $now <= $end))) {
                return true;
            }
        }
        return false;
    }
}
