<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-fbb-calling-station.php';

/** Mailbox session for an endpoint-verified AX.25 forwarding partner. */
final class CM_FIDO_AXIP_Inbound_FBB
{
    public string $output;
    public bool $closing = false;
    public int $lastInput;
    private string $sidBuffer = '';
    private bool $callerVerified = false;
    private array $sidIds = [];
    private ?string $mode = null;
    private ?CM_FIDO_AX25_FBB_Receiver $receiver = null;
    private ?Closure $reverse;
    private bool $started = false;
    private Closure $spool;
    private ?CM_FIDO_AX25_FBB_Forwarder $pickup = null;
    private Closure $finish;
    private Closure $log;

    public function __construct(
        public string $peer,
        private string $destination,
        private array $route,
        private string $spoolDirectory,
        callable $spool,
        callable $finish,
        callable $log,
        private string $transportCall,
        string $sessionNamespace = 'inbound-application:',
        private ?CM_FIDO_AXIP_FBB_Service $service = null,
        private ?CM_FIDO_AXIP_Pressure $pressure = null,
        private ?array $environment = null,
        private bool $durableFallback = false
    ) {
        $this->spool = Closure::fromCallable($spool);
        $this->finish = Closure::fromCallable($finish);
        $this->log = Closure::fromCallable($log);
        $this->lastInput = time();
        $script = CM_FIDO_AX25_FBB_Forwarder::connectSteps((string) ($route['connect_script'] ?? ''));
        $text = !empty($script['mbl']);
        $this->reverse = !$text && (empty($route['forward_nts']) || empty($route['nts_pickup_only'])) ? null : function () use ($destination, $log): bool {
            $sender = new CM_FIDO_AX25_FBB_Forwarder($destination, function (string $peer, string $bytes): bool {
                if ($this->pressure && !$this->pressure->admit($peer,strlen($bytes))) return false;
                $this->output .= $bytes;
                if ($bytes === "FQ\r" || $bytes === "*** DONE\r") {
                    $this->closing = true;
                }
                return true;
            }, $log, transport:'pickup', journal:$this->pressure !== null,
                environment:$this->environment, retireFrame:$this->finish);
            if ($this->environment) {
                $this->pickup = $sender;
                return $sender->beginIsolatedPickup($this->peer,$this->mode==='MBL-IN' ? 'MBL' : $this->mode,$this->route);
            }
            $routes = CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes();
            $started = $this->mode === 'MBL-IN'
                ? $sender->beginMblPickup($this->peer, $this->route, $routes)
                : $sender->beginTrafficPickup($this->peer, $this->mode, $this->route, $routes);
            if (!$started) {
                return false;
            }
            $this->pickup = $sender;
            return true;
        };
        if ($this->service === null) {
            $recovery = $this->durableFallback
                ? ['useDatabaseCheckpoint'=>true, 'recordSendIntents'=>true, 'discardFailed'=>$this->finish]
                : [];
            $this->receiver = new CM_FIDO_AX25_FBB_Receiver(
                $destination, $spoolDirectory,
                function (string $peer, string $line): bool {
                    $this->output .= $line;
                    if ($line === "FQ\r") $this->closing = true;
                    return true;
                }, $log, $sessionNamespace, $this->reverse, ...$recovery
            );
            if (!$this->durableFallback) $this->receiver->onLinkConnected($peer);
        }
        $binary = !empty($route['allow_binary']);
        $flags = $binary ? 'B' : '';
        $flags .= $binary && !empty($route['use_b1']) ? '1' : '';
        $flags .= $binary && !empty($route['use_b2']) ? '2' : '';
        $sid = '[ANYGO-' . CM_FIDO_VERSION . '-' . ($text ? 'HM$]' : $flags . 'FHIM$]');
        $this->output = $sid . "\rde " . explode('-', $destination, 2)[0] . ">\r";
        $this->pressure?->watch($this);
        $log(['event' => 'packet_fbb_inbound_mailbox_opened', 'peer' => $peer,
            'destination' => $destination, 'local_sid' => $sid]);
    }

    public static function eligibleMaps(array $peers,array $routes): array
    {
        $eligible = [];
        foreach ($peers as $call) {
            $route = self::eligibleRoute((string)$call,$routes);
            if ($route !== null) $eligible[$call] = $route;
        }
        return $eligible;
    }

    public static function eligibleRoute(string $peer, array $routes): ?array
    {
        global $wpdb;
        $base = explode('-', $peer, 2)[0];
        foreach ($routes as $route) {
            if (strtoupper((string) ($route['callsign'] ?? '')) !== $base
                || empty($route['enabled']) || empty($route['fbb_blocked'])) {
                continue;
            }
            $profiles = $wpdb->prefix . 'cm_fido_packet_users';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $profile = $wpdb->get_var($wpdb->prepare(
                "SELECT user_id FROM %i WHERE callsign=%s AND approval_status='approved' AND bbs_user=1 AND excluded=0 LIMIT 1",
                $profiles, $base
            ));
            if (!empty($wpdb->last_error)) return null;
            if ((int) $profile > 0) {
                return $route;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            $imported = $wpdb->get_row($wpdb->prepare(
                'SELECT source_flags FROM %i WHERE callsign_key=%s AND approved=1 AND COALESCE(wordpress_user_id,0)=0 LIMIT 1',
                CM_FIDO_BPQ_Import::users_table(), $base
            ));
            $flags = CM_FIDO_BPQ_Import::profile_flags(isset($imported->source_flags) ? (int) $imported->source_flags : null);
            if ($imported && !empty($flags['bbs_user']) && empty($flags['excluded'])) {
                return $route;
            }
        }
        return null;
    }

    public function receive(string $bytes, array $frame): void
    {
        if ($this->closing || $bytes === '') {
            return;
        }
        $this->lastInput = time();
        $id = ($this->spool)($frame);
        if ($this->pickup !== null) {
            $deferred = $this->pickup->applicationActive($this->peer);
            if ($this->pickup->handleInformation($this->peer, $bytes, $id) && !$deferred) {
                ($this->finish)($id);
            }
            if (!$this->pickup->activePeers()) {
                $this->closing = true;
            }
            return;
        }
        if ($this->mode === null) {
            $this->sidBuffer .= $bytes;
            $this->sidIds[] = $id;
            while (true) {
                $end = strcspn($this->sidBuffer, "\r\n");
                if ($end === strlen($this->sidBuffer) && $end <= 120) {
                    return;
                }
                $sid = substr($this->sidBuffer, 0, $end);
                if ($end > 120 || !CM_FIDO_FBB_Calling_Station::isCommand($sid)) {
                    break;
                }
                if ($this->callerVerified || !CM_FIDO_FBB_Calling_Station::matches($sid, $this->transportCall)) {
                    ($this->log)(['event' => 'packet_fbb_inbound_calling_station_rejected', 'peer' => $this->peer,
                        'reason' => 'calling_station_id_mismatch_or_duplicate']);
                    $this->output .= "FQ\r";
                    $this->closing = true;
                    return;
                }
                $this->callerVerified = true;
                ($this->log)(['event' => 'packet_fbb_inbound_calling_station_verified', 'peer' => $this->peer]);
                $length = $this->sidBuffer[$end] === "\r" && ($this->sidBuffer[$end + 1] ?? '') === "\n" ? 2 : 1;
                $this->sidBuffer = substr($this->sidBuffer, $end + $length);
            }
            $this->mode = $end <= 120 ? $this->negotiate($sid) : null;
            if ($this->mode === null) {
                ($this->log)(['event' => 'packet_fbb_inbound_sid_rejected', 'peer' => $this->peer]);
                $this->output .= "FQ\r";
                $this->closing = true;
                return;
            }
            ($this->log)(['event' => 'packet_fbb_inbound_sid_negotiated', 'peer' => $this->peer,
                'proposal_format' => $this->mode]);
            if ($this->service !== null) {
                try {
                    $this->service->mailbox($this->peer, $this->destination,
                        function (string $peer, string $bytes): bool {
                            if ($this->closing || strlen($this->output) + strlen($bytes) > 262144) return false;
                            if ($this->pressure && !$this->pressure->admit($peer,strlen($bytes))) return false;
                            $this->output .= $bytes;
                            return true;
                        },
                        $this->reverse === null ? null : function (): void {
                            if (!(($this->reverse)())) {
                                $this->output .= $this->mode === 'MBL-IN' ? "*** DONE\r" : "FQ\r";
                            }
                        },
                        function (): void { if ($this->pickup === null) $this->closing = true; },
                        function (): void { $this->closing = true; });
                    $this->started = true;
                } catch (Throwable $error) {
                    $this->closing = true;
                    throw $error;
                }
            } else {
                $this->receiver->beginFbbConversation($this->peer);
            }
            if ($this->mode === 'MBL-IN') {
                $this->output .= ">\r";
            }
            $bytes = $this->sidBuffer;
            $this->sidBuffer = '';
            array_pop($this->sidIds);
            if ($this->service === null) foreach ($this->sidIds as $sidId) {
                ($this->finish)($sidId);
            }
            if ($this->service === null) $this->sidIds = [];
        }
        if ($this->service !== null) {
            $this->service->submitMailbox($this->peer, $bytes, $id, $this->mode, $this->sidIds);
            $this->sidIds = [];
            return;
        }
        $handledIds = $this->receiver->handleInformation($this->peer, $bytes, $id, $this->mode);
        $complete = $this->receiver->conversationComplete($this->peer);
        foreach ($handledIds as $handled) {
            if (!$this->durableFallback) {
                ($this->finish)($handled);
            } elseif ($this->receiver->prepareCleanup($handled, $this->spoolDirectory)
                && ($this->finish)($handled)) {
                $this->receiver->completeFrameClaim($handled);
            }
        }
        if ($this->pickup === null && $complete) {
            $this->closing = true;
        }
    }

    private function negotiate(string $sid): ?string
    {
        $script = CM_FIDO_AX25_FBB_Forwarder::connectSteps((string) ($this->route['connect_script'] ?? ''));
        if (!empty($script['mbl'])) {
            return preg_match('/^\[[^\]\r\n]+-[A-Z0-9]*\$?\]$/iD', $sid)
                && !preg_match('/-([A-Z0-9]*F[A-Z0-9]*)\$?\]$/iD', $sid) ? 'MBL-IN' : null;
        }

        if (!preg_match('/^\[[^\]\r\n]+-([A-Z0-9]+\$?)\]$/iD', $sid, $match)
            || stripos($match[1], 'F') === false) {
            return null;
        }
        if (empty($this->route['allow_binary']) || stripos($match[1], 'B') === false) {
            return 'FB';
        }
        if (!preg_match('/B(12|1|2)/i', $match[1], $version)) {
            return null;
        }
        if (!empty($this->route['use_b2']) && strpos($version[1], '2') !== false) {
            return 'FC';
        }
        return !empty($this->route['use_b1']) || !empty($this->route['use_b2']) ? 'FA' : null;
    }

    public function inactivityTimeout(): int
    {
        return max(1, (int) ($this->route['incoming_timeout'] ?? 120));
    }

    public function tick(): void
    {
        if ($this->pickup && $this->environment) {
            $this->pickup->pumpApplications();
            if (!$this->pickup->activePeers()) $this->closing = true;
        }
        if (time() - $this->lastInput >= $this->inactivityTimeout()) {
            $this->closing = true;
        }
    }

    public function end(): void
    {
        if ($this->pickup !== null) {
            $this->pickup->onLinkDisconnected($this->peer, 'link_disconnected');
        }
        if ($this->started) {
            $this->service->stop($this->peer);
            $this->started = false;
        }
        if ($this->durableFallback) $this->receiver?->disconnectFallback($this->peer);
        else $this->receiver?->onLinkConnected($this->peer);
    }
}
