<?php
declare(strict_types=1);

defined('ABSPATH') || exit;
require_once __DIR__ . '/../includes/class-cm-fido-js8-allcall.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-relay.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-relay-ledger.php';

require_once __DIR__ . '/../includes/class-cm-fido-radio-archive.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-message-log.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-radio-control.php';
require_once __DIR__ . '/class-cm-fido-js8-rx-protection.php';
require_once __DIR__ . '/class-cm-fido-js8-rf-backend.php';
require_once __DIR__ . '/class-cm-fido-js8modem-api.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-response-ownership.php';
require_once __DIR__ . '/../includes/class-cm-fido-js8-microblog.php';

/** Passive reader for JS8Call's newline-delimited TCP event stream. */
final class CM_FIDO_JS8_Port implements CM_FIDO_JS8_RF_Backend
{
    use CM_FIDO_JS8_Passive_Receive;

    private ?CM_FIDO_JS8Modem_API $modem = null;
    private bool $endpointEnabled = true;
    private string $modemError = '';

    public function supportsTransmit(): bool { return $this->modem === null || $this->modem->txAvailable(); }
    private const LINE_LIMIT = 16384;
    private const HB_RETRY_SECONDS = 5;
    private const HB_RETRY_WINDOW = 300;
    private const PREFLIGHT = [
        'STATION.GET_CONFIG' => 'STATION.CONFIG',
        'STATION.GET_CALLSIGN' => 'STATION.CALLSIGN',
        'STATION.GET_GRID' => 'STATION.GRID',
        'RIG.GET_PTT' => 'RIG.PTT_STATUS',
        'TX.GET_QUEUE_DEPTH' => 'TX.QUEUE_DEPTH',
        'TX.GET_TEXT' => 'TX.TEXT',
    ];
    private CM_FIDO_Radio_Archive $archive;
    private CM_FIDO_JS8_RX_Protection $rxProtection;
    private int $modePollId = 0;
    private ?int $modeSpeed = null;
    private int $modeTime = 0;
    private string $rxStatus = '';
    private bool $rxWasActive = false;
    private $socket = null;
    private string $buffer = '';
    private float $retryAt = 0;
    private string $generation;
    private int $sequence = 0;
    private array $events = [];
    private array $activityBuffers = [];
    /** Recent modem assembly progress; these are observations, not a live inventory. */
    private array $modemBuffers = [];
    private ?string $lastDecode = null;
    /** Physical receive observations since this worker instance started. */
    private int $receivedFrames = 0;
    private array $checks = [];
    private array $preflightIds = [];
    private ?array $job = null;
    private ?array $reply = null;
    private ?array $query = null;
    private ?array $outboundQuery = null;
    private ?array $observedTx = null;
    private ?array $messageLogTx = null;
    private ?array $observedHeartbeat = null;
    private bool $autoQueries = false;
    private bool $autoWeather = false;
    private ?array $pendingRepost = null;
    private int $mailCallTime = 0;
    private ?string $microblogGroup = null;
    private array $serviceCard = [];
    private array $relayEvents = [];
    private int $relayPoll = 0;
    private int $routingPoll = 0;
    private int $nextBlogReply = 0;
    private ?array $blogQuery = null;
    private bool $autoPickup = false;
    private ?array $pickup = null;
    private ?array $pickupAwaiting = null;
    private array $heard = [];
    private ?array $lastQueryReply = null;
    private int $requestId = 0;
    private int $deadline = 0;
    private int $interval = 0;
    private int $nextHeartbeat = 0;
    private ?array $pendingHeartbeat = null;
    private int $nextReply = 0;
    private int $nextSend = 0;
    private ?bool $rigOnline = null;
    private bool $rigLost = false;
    private string $rigStatus = '';
    private int $rigTime = 0;
    private bool $busy = false;
    private bool $listenOnly = true;
    private bool $mailEnabled = false;
    private int $ackRecheck = 0;
    private bool $mailAck = false;
    private int $guestDays = 7;
    private int $guestLimit = 20;
    private string $mailCall = '';
    private int $mailPoll = 0;
    private int $dialPoll = 0;
    private int $dialPollId = 0;
    private ?int $dial = null;
    private ?int $offset = null;
    /** Recent decoded offsets for JS8Modem heartbeat selection, scoped to a dial. */
    private array $heartbeatOffsets = [];
    /** Bounded recent heartbeat-frame identities suppress repeated decoder reports. */
    private array $heartbeatFrames = [];
    /** Recent decoded-command identifiers prevent repeated application actions. */
    private array $decodedCommands = [];
    private ?array $controlJob = null;
    private array $controlResult = [];
    private bool $radioHold = false;
    private string $radioHoldReason = 'none';
    private int $radioHoldSince = 0;
    private array $recovery = [];
    private int $recoveryNext = 0;
    private string $recoveryNotice = '';
    private int $tuneUntil = 0;
    private int $tuneStopRetry = 0;
    private bool $tuneStopPending = false;
    private int $dialTime = 0;
    private array $stationPollIds = [];
    private array $stationFields = [];
    private int $groupsPoll = 0;
    private int $groupsPollId = 0;
    private int $groupsTime = 0;
    private ?array $subscriptions = null;
    private int $mailPollId = 0;
    private int $foregroundTurns = 0;
    private int $nextBackground = 0;
    private bool $queueHeld = false;
    private ?array $mailQuery = null;

    public function __construct(private array $port, private array $receivedStations = [], private array $activityHistory = [], private string $localCall = '', private int $number = 0,
        private array $hearing = [], private array $groups = [])
    {
        $this->rxProtection = new CM_FIDO_JS8_RX_Protection();
        $this->rxProtection->configure($port);
        if (($port['driver'] ?? '') === 'js8modem') { $this->modem = new CM_FIDO_JS8Modem_API(); }
        $this->archive = new CM_FIDO_Radio_Archive($number ?: (int) ($port['portnum'] ?? 0), $port['driver'] ?? 'js8', $port);
        $this->archive->event('EVENT', 'worker.start', time(), ['local' => $localCall]);
        $this->generation = bin2hex(random_bytes(12));
        $this->listenOnly = (bool) ($port['listen_only'] ?? true);
        $this->receivedStations = CM_FIDO_JS8_Received::normalizeObservations($this->receivedStations);
        $this->hearing = CM_FIDO_JS8_Received::normalizeObservations($this->hearing);
    }

    public function tick(float $now): void
    {
        if (!$this->endpointEnabled) { return; }
        if (!is_resource($this->socket)) {
            if ($now < $this->retryAt) {
                return;
            }
            $host = $this->port['host'];
            if ($this->modem !== null && (!in_array($host,['127.0.0.1','::1'],true)
                || CM_FIDO_JS8Modem_API::token($this->number)==='')) {
                $this->modemError='JS8Modem requires loopback endpoint and configured API token';
                $this->retryAt=$now+5; return;
            }
            if (!$this->connectStep($now)) { return; }
            $this->archive->event('EVENT', 'api.connected', (int) $now, ['local' => $this->localCall]);
            if ($this->modem !== null) {
                $this->modemError='';
                if (!$this->rawWrite($this->modem->begin(CM_FIDO_JS8Modem_API::token($this->number),(int)$now),(int)$now)) { return; }
            }
        }
        if ($this->modem !== null) {
            $ping=$this->modem->ping((int)$now);
            if ($this->modem->failed() || $this->modem->expired((int)$now)) {
                $this->modemError='JS8Modem API ' . $this->modem->state() . ' or response timed out';
                $this->record($this->modemError,(int)$now);
                $this->disconnect($now); return;
            }
            $ping .= $this->modem->healthProbe((int) $now);
            if ($ping!=='' && !$this->rawWrite($ping,(int)$now)) { return; }
        }

        $bytes = @fread($this->socket, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the live TCP stream.
        if ($bytes === false) {
            $this->disconnect($now);
            return;
        }
        $this->buffer .= $bytes;
        while (($end = strpos($this->buffer, "\n")) !== false) {
            if ($end > ($this->modem===null?self::LINE_LIMIT:262144)) {
                $this->disconnect($now);
                return;
            }
            $line = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 1);
            if ($this->modem === null) { $this->receive($line,(int)$now); }
            else {
                [$out,$events]=$this->modem->accept($line,(int)$now,
                    $now-$this->dialTime<=45?$this->dial:null);
                if ($this->modem->failed()) {
                    $this->modemError='JS8Modem API ' . $this->modem->state();
                    $this->record($this->modemError,(int)$now); $this->disconnect($now); return;
                }
                if ($out!=='' && !$this->rawWrite($out,(int)$now)) { return; }
                foreach ($events as $event) { $this->modemEvent($event,(int)$now); }
            }
            if (!is_resource($this->socket)) { return; }
        }
        if (strlen($this->buffer) > ($this->modem===null?self::LINE_LIMIT:262144) || feof($this->socket)) {
            $this->disconnect($now);
        }
    }

    private function disconnect(float $now): void
    {
        $this->recovery = []; $this->recoveryNext = 0;
        $this->archive->event('EVENT', 'api.disconnected', (int) $now, ['local' => $this->localCall]);
        if ($this->modem !== null) {
            if ($this->modem->busy()) {
                $this->radioHold=true;
                $this->saveRadioHold(true, $this->tuneStopPending || $this->tuneUntil > 0, 'modem_tx_interrupted', (int) $now);
                $this->record('JS8Modem request interrupted; modem outcome unknown, transmit hold active',(int)$now);
            }
            $this->modem->disconnected();
        }
        fclose($this->socket); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the TCP stream.
        $this->socket = null;
        $this->buffer = '';
        $this->activityBuffers = [];
        $this->modemBuffers = [];
        $this->rxProtection->clear();
        $this->modePollId = $this->modeTime = 0;
        $this->modeSpeed = null;
        $this->retryAt = $now + 5;
        foreach ([$this->job, $this->outboundQuery] as $pending) {
            if (isset($pending['claim_owner'])) {
                CM_FIDO_JS8_Relay_Outbox::releaseInteractive($pending, (int) $now);
            } elseif ($pending !== null) {
                CM_FIDO_JS8_Queries::observe($pending, 'interrupted', (int) $now);
            }
        }
        if ($this->observedTx !== null && $this->observedTx['stage'] !== 'ended') {
            CM_FIDO_JS8_Queries::observe($this->observedTx, 'interrupted', (int) $now);
        }
        if ($this->observedHeartbeat !== null) {
            $this->record('HB observation interrupted: API disconnected', (int) $now);
        }
        $this->observedHeartbeat = null;
        $this->finishMessageLogTx('tx.interrupted', (int)$now);
        $this->observedTx = $this->pickup = $this->pickupAwaiting = null;
        $this->job = $this->reply = null;
        $this->query = $this->blogQuery = $this->lastQueryReply = $this->outboundQuery = null;
        $this->checks = [];
        $this->busy = false;
        $this->pendingRepost = null;
        $this->mailCallTime = 0;
        $this->mailCall = '';
        $this->mailPoll = 0;
        $this->mailPollId = 0;
        if ($this->rigOnline === true) $this->observeRig([], (int)$now);
        $this->rigStatus = '';
        $this->rigTime = 0;
        $this->dialPoll = $this->dialPollId = $this->dialTime = 0;
        $this->dial = $this->offset = null;
        $this->heartbeatOffsets = [];
        $this->stationPollIds = $this->stationFields = [];
        $this->groupsPoll = $this->groupsPollId = $this->groupsTime = 0;
        $this->subscriptions = null;
        if ($this->controlJob !== null) {
            $this->finishControl('API disconnected; operation unconfirmed', (int) $now, true);
        }
        if ($this->tuneUntil > 0) {
            $this->tuneUntil = 0;
            $this->tuneStopPending = true;
        }
        $this->allcallQueue = [];
        $this->mailQuery = null;
    }

    /** JS8Call may re-dispatch the same relay as a second directed command under the last hop's call. */
    private function relayEvent(array $message, int $now): bool
    {
        $params = $message['params'] ?? [];
        if (($message['type'] ?? '') !== 'RX.DIRECTED' || $this->localCall === ''
            || ($params['TO'] ?? '') !== $this->localCall || !is_string($params['FROM'] ?? null)) {
            return false;
        }
        $peer = $params['FROM'];
        $utc = $params['UTC'] ?? null;
        $timestamp = is_int($utc) || (is_float($utc) && floor($utc) === $utc);
        $key = $timestamp ? $peer . ':' . $utc : '';
        $text = $params['TEXT'] ?? $message['value'] ?? '';
        if (!is_string($params['CMD'] ?? null) || trim($params['CMD']) !== '>') {
            return ($key !== '' && ($this->relayEvents[$key] ?? 0) > $now)
                || (is_string($text) && preg_match('/ +\*DE\* +[A-Z0-9\/]+(?: +[♢♦])? *$/iD', $text));
        }
        if ($key !== '') {
            $this->relayEvents[$key] = $now + 60;
            if (count($this->relayEvents) > 128) {
                array_shift($this->relayEvents);
            }
        }
        $card = $this->serviceCard;
        if ((empty($card['js8_relay']['from']) && empty($card['js8_relay']['via'])) || ($card['station_query_callsign'] ?? '') !== $this->localCall) {
            return true;
        }
        $prefix = '~\A(?:' . preg_quote($peer, '~') . ': *)?' . preg_quote($this->localCall, '~') . ' *>~i';
        $route = null;
        $payload = '';
        $complete = is_string($text) && preg_match('/ +[♢♦]$/u', trim($text));
        if (is_string($text) && preg_match($prefix, trim($text), $match)) {
            $command = '>' . preg_replace('/ +[♢♦]$/u', '', substr(trim($text), strlen($match[0])));
            $route = CM_FIDO_JS8_Relay::parse($this->localCall, $peer, $command, true, $payload);
        }
        $band = CM_FIDO_JS8_Received::band(is_int($params['DIAL'] ?? null) ? $params['DIAL'] : null);
        $policy = $card['js8_relay'];
        $ack = $payload === 'ACK';
        if (!$ack && empty($policy['from'])) {
            return true;
        }
        $reason = $ack ? (!$route ? 'invalid_path_or_loop'
            : (CM_FIDO_JS8_Relay::blockedPath($policy, $route) ? 'station_blocked' : ''))
            : CM_FIDO_JS8_Relay::denied($card, $route, 'from', $band);
        $minutes = $policy[in_array($route['kind'] ?? '', ['query','pickup'], true) ? 'query_minutes' : 'text_minutes'];
        if ($reason === '' && (!$timestamp || $utc / 1000 > $now + 5 || $now - $utc / 1000 >= 60 * $minutes)) {
            $reason = 'stale_or_missing_timestamp';
        }
        if ($reason === '' && !$complete) {
            $reason = 'missing_end_marker';
        }
        if ($reason === '' && $ack) {
            $reason = CM_FIDO_JS8_Relay_Ledger::ack($card, $route, $band, (int) ($utc / 1000), $now);
        } elseif ($reason === '') {
            $wire = CM_FIDO_JS8_Relay::wire($route, $this->localCall, $payload);
            $forward = CM_FIDO_JS8_Allcall::enabled($card) && !empty($policy['forward']) && $wire !== '' && !$this->radioHold && !$this->listenOnly;
            if (preg_match('/^ACK\b/', $payload)) {
                $reason = 'unsupported_ack';
            } else {
                $reason = CM_FIDO_JS8_Relay_Ledger::reserve($card, $route, 'from', $band, $now,
                    $forward ? ['wire'=>$wire, 'received'=>(int) ($utc / 1000),
                        'stored'=>CM_FIDO_JS8_Routing::canStore($policy, $route)] : []);
                $reason = $reason ?: ($forward
                    ? (CM_FIDO_JS8_Routing::canStore($policy, $route) ? 'mail_held' : 'forward_queued')
                    : 'observed only');
            }
        }
        $this->record('JS8 relay RX ' . $reason . ' from ' . self::monitorText($peer, 30), $now);
        return true;
    }

    private function modemBufferObservation(string $type, array $params, int $now): void
    {
        $speed = $params['SPEED'] ?? null;
        $offset = $params['OFFSET'] ?? null;
        $dial = $params['DIAL'] ?? null;
        if (!is_int($speed) || !is_int($offset)) { return; }
        $this->modemBuffers = array_filter($this->modemBuffers, static fn(array $b): bool => $b['last'] >= $now - 120);
        $key = (is_int($dial) ? $dial : 0) . ':' . $speed . ':' . $offset;
        if (($params['OBS_TYPE'] ?? '') === 'RX.BUFFER') {
            if (!isset($this->modemBuffers[$key]) && count($this->modemBuffers) >= 32) { array_shift($this->modemBuffers); }
            $this->modemBuffers[$key] = ['call'=>self::monitorText($params['FROM'] ?? '', 30),
                'started'=>$this->modemBuffers[$key]['started'] ?? $now, 'last'=>$now,
                'frames'=>is_int($params['BUFFER_FRAMES'] ?? null) ? $params['BUFFER_FRAMES'] : 0];
        } else {
            foreach ($this->modemBuffers as $oldKey => $buffer) {
                $channel = explode(':', $oldKey);
                if ((int) ($channel[0] ?? 0) === (is_int($dial) ? $dial : 0)
                    && (int) ($channel[1] ?? -1) === $speed && abs((int) ($channel[2] ?? 0) - $offset) <= 5) {
                    unset($this->modemBuffers[$oldKey]);
                }
            }
        }
    }

    private function modemEvent(array $event, int $now): void
    {
        $type=$event['type']; $params=$event['params'];
        if (($type === 'JS8MODEM.OBSERVATION' && ($params['OBS_TYPE'] ?? '') === 'RX.BUFFER')
            || ($type === 'JS8MODEM.OBSERVATION' && ($params['OBS_TYPE'] ?? '') === 'RX.INCOMPLETE')
            || $type === 'RX.DIRECTED') {
            $this->modemBufferObservation($type, $params, $now);
        }
        if ($type === 'JS8MODEM.RECOVERY_STATUS') {
            $id = $params['id'] ?? '';
            if ($this->recovery && $now < ($this->recovery['deadline'] ?? 0)
                && is_string($id) && in_array($id, $this->recovery['ids'] ?? [], true)) {
                $kind = $params['kind'] ?? '';
                if (in_array($kind, ['TX.GET_STATUS','RIG.GET_STATUS'], true)
                    && ($this->recovery['ids'][$kind] ?? null) === $id) {
                    $this->recovery['responses'][$kind] = $params['status'] ?? [];
                }
            }
            return;
        }
        if ($type === 'JS8MODEM.COMPLETE_TEXT') {
            $this->handleModemText($event, $now);
            return;
        }
        if ($type === 'JS8MODEM.COMMAND' && ($params['TO'] ?? '') === '@ALLCALL') {
            if ($this->modem?->ready() && ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') === $this->localCall) {
                $this->receiveAllcall($event, $now);
            }
            return;
        }
        if ($type === 'JS8MODEM.COMMAND') {
            $this->handleModemCommand($event, $now);
            return;
        }
        if ($type === 'JS8MODEM.HEARTBEAT') {
            $this->queueModemHeartbeat($params, $now);
            return;
        }
        if ($type==='JS8MODEM.OBSERVATION') {
            if (($params['OBS_TYPE'] ?? '') === 'RX.FRAME') { ++$this->receivedFrames; }
            if (($params['OBS_TYPE'] ?? '') === 'RX.FRAME' && is_int($params['OFFSET'] ?? null)
                && is_int($params['DIAL'] ?? null) && $params['DIAL'] === $this->dial) {
                $this->heartbeatOffsets[] = ['offset'=>$params['OFFSET'], 'dial'=>$params['DIAL'], 'time'=>$now];
                $this->heartbeatOffsets = array_slice($this->heartbeatOffsets, -512);
            }
            $this->lastDecode=gmdate('c',$now);
            $passive=$event;
            $passive['type']='RX.DIRECTED'; // Only the passive observer sees this candidate.
            $passive['observation_only']=true;
            $spot = $this->observePassive($passive,$now);
            if (($params['OBS_TYPE'] ?? '') === 'RX.INCOMPLETE'
                && !empty($params['STRUCTURALLY_COMPLETE'])
                && ($params['MODEM_REASON'] ?? '') === 'integrity_not_available'
                && ($params['REASON'] ?? '') === 'complete, unverified'
                && is_int($params['OBSERVED_UTC'] ?? null)) {
                $this->observeOutboxResponse($params, $now, true, true);
            }
            if (($params['OBS_TYPE'] ?? '') === 'RX.FRAME') {
                $this->rememberHeard(strtoupper((string) ($params['FROM'] ?? '')), $params, $now);
            }
            // A station with a known grid remains on its existing band when
            // later observations have no grid. Do not invent a new map position.
            $call = strtoupper((string) ($params['FROM'] ?? ''));
            $dial = $params['DIAL'] ?? null;
            $band = CM_FIDO_JS8_Received::band(is_int($dial) ? $dial : null);
            $key = $call . ':' . $band;
            if ($spot === null && $band !== 'unknown' && isset($this->receivedStations[$key])
                && CM_FIDO_JS8_Received::hearingCall($call)) {
                $row = $this->receivedStations[$key];
                $row['time'] = $now;
                if (!is_int($params['FREQ'] ?? null)) { $row['frequency'] = null; }
                foreach (['SNR'=>'snr', 'DIAL'=>'dial', 'FREQ'=>'frequency'] as $source => $field) {
                    if (is_int($params[$source] ?? null)) { $row[$field] = $params[$source]; }
                }
                unset($this->receivedStations[$key]);
                $this->receivedStations[$key] = $row;
            }
            if (CM_FIDO_JS8_Received::hearingCall($params['FROM'] ?? '')) {
                $this->rememberActivity($params['FROM'],'JS8Modem observation: '.self::monitorText($event['value'],600),$now,null,$params);
            }
            // Header evidence can protect receive slots, but cannot authorize a reply.
            $passive['type']='RX.ACTIVITY';
            if (($params['OBS_TYPE'] ?? '') === 'RX.FRAME') { $this->rxProtection->receive($passive,$this->localCall,$now); }
            $observationType = in_array($params['OBS_TYPE'] ?? '', ['RX.FRAME','RX.INCOMPLETE','RX.DIRECTED','RX.SPOT','RX.BUFFER'], true)
                ? $params['OBS_TYPE'] : 'RX.FRAME';
            $archive = ['local'=>$this->localCall, 'from'=>$params['FROM'], 'to'=>$params['TO'],
                'text'=>$event['value'], 'status'=>'observation_only',
                'reason'=>$params['MODEM_REASON'] ?? '', 'dial_source'=>'recent_correlated_poll'];
            foreach (['GRID'=>'grid', 'DIAL'=>'dial', 'FREQ'=>'frequency', 'OFFSET'=>'offset',
                'SNR'=>'snr', 'SPEED'=>'speed', 'CMD'=>'command'] as $source => $field) {
                if (isset($params[$source])) { $archive[$field] = $params[$source]; }
            }
            if (!isset($archive['dial'])) { unset($archive['dial_source']); }
            $addressed = $this->localCall !== '' && strtoupper((string) $params['TO']) === strtoupper($this->localCall);
            $this->archive->event('RX', $observationType, $now, $archive, !$addressed);
            $reason = ($params['OBS_TYPE'] ?? '') === 'RX.INCOMPLETE' ? '; ' . ($params['MODEM_REASON'] ?? 'unknown') : '';
            if (isset($params['ASSEMBLY_DETAIL'])) $reason .= '; ' . $params['ASSEMBLY_DETAIL'];
            $details = [];
            // The dial comes from a recent correlated poll, not the RX frame itself.
            if (is_int($params['DIAL'] ?? null)) { $details[] = 'dial~' . $params['DIAL'] . 'Hz'; }
            if (is_int($params['FREQ'] ?? null)) { $details[] = 'rf~' . $params['FREQ'] . 'Hz'; }
            if (is_int($params['OFFSET'] ?? null)) { $details[] = 'offset=' . $params['OFFSET'] . 'Hz'; }
            if ($observationType === 'RX.INCOMPLETE' && ($params['TO'] ?? '') === '@ALLCALL'
                && ($params['REASON'] ?? '') !== 'bare query, unverified') {
                $this->allcallLog('incomplete', ($params['FROM'] ?? '') . ' ' . ($params['CMD'] ?? '') . $reason, $now);
            }
            $metadata = $details === [] ? '' : ' [' . implode(' ', $details) . ']';
            $this->record('JS8Modem observation ('.$params['REASON'].$reason.'): '.self::monitorText($event['value'],600).$metadata,$now);
            // Console-only hint: preserve the original monitor and archive records.
            $from = strtoupper((string) ($params['FROM'] ?? ''));
            $this->events[array_key_last($this->events)]['js8_modem_self'] = $from !== ''
                && $from === strtoupper($this->localCall);
            return;
        }
        if (str_starts_with($type,'TX.') && $this->observedTx!==null && $this->observedTx['stage']!=='ended') {
            $this->observedTx['observed_at']=$now;
        }
        if (str_starts_with($type,'TX.') && $this->messageLogTx!==null) { $this->messageLogTx['time']=$now; }
        if ($type==='TX.QUEUED') {
            $this->rfHistory('queued','modem-accepted',(string)($params['REQUEST_ID'] ?? ''),$now);
            if ($this->observedTx!==null && $this->observedTx['stage']==='submitted') {
                CM_FIDO_JS8_Queries::observe($this->observedTx,'submitted',$now);
                $this->observedTx['observed_at']=$now;
            }
            $this->archive->event('TX','TX.QUEUED',$now,['local'=>$this->localCall,'status'=>'modem_queued','transaction_id'=>$params['REQUEST_ID'] ?? '']);
            $this->record('TX.QUEUED modem accepted request (RF unconfirmed)',$now);
            return;
        }
        if (in_array($type,['TX.ERROR','TX.CANCEL'],true)) {
            $this->rfHistory($type==='TX.CANCEL'?'uncertain':'failed',
                $type==='TX.CANCEL'?'modem-cancelled':'modem-reported-error',(string)($params['REQUEST_ID'] ?? ''),$now);
            $reason=$params['REASON'] ?? 'modem request failed';
            if ($this->observedTx!==null && $this->observedTx['stage']!=='ended') {
                CM_FIDO_JS8_Queries::observe($this->observedTx,
                    $this->observedTx['stage']==='started'?'interrupted':'skipped',$now,$reason);
                $this->observedTx=null;
            }
            $this->archive->event('TX',$type,$now,['local'=>$this->localCall,'status'=>$reason,'transaction_id'=>$params['REQUEST_ID'] ?? '']);
            $this->finishMessageLogTx($type==='TX.CANCEL'?'tx.cancelled':'tx.modem_error',$now);
            $this->observedHeartbeat=null; $this->busy=false;
            $this->record($type.' '.$reason,$now);
            return;
        }
        if (str_starts_with($type,'JS8MODEM.')) { $this->record($event['value'],$now); return; }
        if ($type==='TX.START') { $this->busy=true; }
        if ($type==='TX.END') { $this->busy=false; }
        if ($type==='RX.DIRECTED' && (!$this->endpointEnabled || $this->serviceCard===[] || ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') !== $this->localCall)) { return; }
        $this->receive(json_encode($event,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),$now);
    }

    private function receive(string $line, int $now): void
    {
        $message = json_decode($line, true, 16);
        if (!is_array($message)) {
            return;
        }
        $this->archiveRadioEvent($message, $now);
        if (in_array($message['type'] ?? '',['TX.START','TX.END'],true)) {
            $started=$message['type']==='TX.START';
            $this->rfHistory($started?'transmitting':'completed',$started?'modem-tx-start':'modem-tx-end',
                (string)($message['params']['REQUEST_ID'] ?? ''),$now);
        }
        $relay = $this->relayEvent($message, $now);
        $this->handleRadioEvent($message, $now, $relay);
        $spot = $this->observePassive($message, $now);
        $type = $message['type'] ?? '';
        if ($this->modem === null && $type === 'RX.ACTIVITY'
            && is_string($message['value'] ?? null) && trim($message['value']) !== '') {
            ++$this->receivedFrames;
        }
        if (!in_array($type, ['RX.ACTIVITY', 'RX.DIRECTED'], true) || !is_string($message['value'] ?? null)) {
            return;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if (!$relay && $type === 'RX.DIRECTED' && $this->mailEnabled && $this->mailCall === $this->localCall
            && $this->mailCallTime >= $now - 45 && !empty($this->serviceCard['js8_group_mail']['enabled'])) {
            $copies = CM_FIDO_JS8_Group_Mail::deliver($this->serviceCard, $params, $this->localCall,
                $this->subscriptions, $this->groupsTime, $now);
            if ($copies > 0) {
                $this->record('JS8 group mail ' . $params['TO'] . ' delivered locally', $now);
            }
        }
        if ($this->microblogGroup !== null && $type === 'RX.DIRECTED') {
            $post = CM_FIDO_JS8_Microblog::event($message, $this->microblogGroup, $this->localCall, $now);
            if ($post !== null) {
                $number = null;
                $result = CM_FIDO_JS8_Microblog::store($post, $this->number, $now, 0, $number);
                if ($result === 'stored' && !$relay && $number && !$this->pendingRepost && !$this->radioHold
                    && ($this->serviceCard['js8_repost']['mode'] ?? '') === 'auto') {
                    $this->pendingRepost = CM_FIDO_JS8_Repost::automatic($this->serviceCard, $number, $this->localCall, $now);
                    if ($this->pendingRepost) {
                        $this->pendingRepost['queued'] = $now;
                        $this->record('Microblog repost pending #' . $number, $now);
                    }
                }
                if ($result !== 'duplicate') {
                    $this->record('Microblog ' . $result . ': ' . $post['author'] . ' via ' . $post['sender'] . ' [' . $post['group'] . ']', $now);
                }
            }
        }
        $game = !$relay && $type === 'RX.DIRECTED' && $this->receiveGame($message, $now);
        $mailTrace = !$game && !$relay && $type === 'RX.DIRECTED' ? CM_FIDO_JS8_Message_Log::inbound($this->number, $this->localCall, $params, $now) : null;
        $mailbox = !$relay && $type === 'RX.DIRECTED' ? $this->mailboxReply($message, $params, $now) : null;
        if (!$relay && $type === 'RX.DIRECTED' && $mailbox === null && $this->autoPickup) {
            $this->receivePickupOffer($params, $now);
        }
        if (!$game && !$relay && $this->mailEnabled && $type === 'RX.DIRECTED' && ($mailbox['kind'] ?? '') !== 'message') {
            $this->receiveMail($message, $now, $mailTrace);
        } elseif ($mailTrace !== null && !$this->mailEnabled && ($mailbox['kind'] ?? '') !== 'message'
            && in_array($mailTrace['command'], ['MSG','MSG TO:'], true)) {
            CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'mail.rejected', $now, $mailTrace + ['reason'=>'mail_disabled']);
        }
        $value = self::monitorText($message['value'], 300);
        $from = self::monitorText($params['FROM'] ?? '', 30);
        $to = self::monitorText($params['TO'] ?? '', 30);
        if ($from !== '') {
            // Some API versions include the sender in the value as well as in FROM.
            $prefix = $from . ':';
            if (strncasecmp($value, $prefix, strlen($prefix)) === 0) {
                $value = ltrim(substr($value, strlen($prefix)));
            }
            if ($to !== '' && strncasecmp($value . ' ', $to . ' ', strlen($to) + 1) === 0) {
                $value = ltrim(substr($value, strlen($to)));
            }
            $value = $from . ($to !== '' ? ' > ' . $to : '') . ': ' . $value;
        }
        $details = [];
        foreach (['SNR' => 'SNR', 'DIAL' => 'dial', 'OFFSET' => 'offset', 'SPEED' => 'speed'] as $key => $label) {
            if (is_int($params[$key] ?? null) || is_float($params[$key] ?? null)) {
                $details[] = $label . '=' . $params[$key];
            }
        }
        $description = $type . ' ' . $value;
        if ($details !== []) {
            $description .= ' [' . implode(' ', $details) . ']';
        }
        $this->lastDecode = gmdate('c', $now);
        $this->record($description, $now, $mailbox);
        if ($type === 'RX.DIRECTED' && $from !== '') {
            $this->rememberActivity($from, $description, $now, $this->remoteSnr($params, $value), $params);
        }
        if ($type === 'RX.ACTIVITY') {
            if (((is_int($params['BITS'] ?? null) && ($params['BITS'] & 3) === 3) || ($spot !== null && $spot['to'] === '@HB'))
                && preg_match('~\A([A-Z0-9]+(?:/[A-Z0-9]+){0,2}):~i', $value, $match)) {
                $this->rememberActivity($match[1], $description, $now, null, $params);
            }
            $this->assembleActivity($message['value'], $params, $now);
        }
    }

    /** API records are observations, not a guarantee of complete RF capture. */
    private function archiveRadioEvent(array $message, int $now): void
    {
        $type = $message['type'] ?? '';
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $data = ['local' => $this->localCall, 'mode' => 'JS8'];
        if ($this->modem!==null && is_string($params['REQUEST_ID'] ?? null)) { $data['transaction_id']=$params['REQUEST_ID']; }
        foreach (['FROM' => 'from', 'TO' => 'to', 'GRID' => 'grid', 'DIAL' => 'dial', 'FREQ' => 'frequency',
            'OFFSET' => 'offset', 'SNR' => 'snr', 'SPEED' => 'speed'] as $key => $field) {
            if (isset($params[$key])) {
                $data[$field] = $params[$key];
            }
        }
        if (isset($data['dial'])) { $data['dial_source'] = $this->modem !== null ? 'recent_correlated_poll' : 'api_event'; }
        if (!isset($data['from']) && is_string($params['CALL'] ?? null)) {
            $data['from'] = $params['CALL'];
        }
        if (is_int($params['DIAL'] ?? null) && is_int($params['OFFSET'] ?? null) && !isset($data['frequency'])) {
            $data['frequency'] = $params['DIAL'] + $params['OFFSET'];
        }
        // A current poll is distinct from the frequency reported on the actual event.
        // Never silently attribute an old dial to an RX frame containing no frequency.
        if (in_array($type, ['RX.ACTIVITY', 'RX.DIRECTED', 'RX.SPOT'], true)) {
            if ($type !== 'RX.SPOT' && is_string($message['value'] ?? null)) {
                $data['text'] = is_string($params['TEXT'] ?? null) && $params['TEXT'] !== '' ? $params['TEXT'] : $message['value'];
            }
            $to = is_string($data['to'] ?? null) ? strtoupper(trim($data['to'])) : '';
            $addressed = $this->localCall !== '' && $to === strtoupper($this->localCall);
            $data['status'] = 'api_received';
            $this->archive->event('RX', $type, $now, $data, !$addressed);
        } elseif (in_array($type, ['TX.START', 'TX.END', 'TX.FRAME', 'RIG.PTT'], true)) {
            $data['status'] = match ($type) {
                'TX.START' => 'api_tx_started', 'TX.END' => 'api_tx_ended',
                'TX.FRAME' => 'api_tx_frame', default => ($params['PTT'] ?? true) === false ? 'api_ptt_off' : 'api_ptt_on',
            };
            if (is_string($params['TEXT'] ?? null)) {
                $data['text'] = $params['TEXT'];
            } elseif ($type === 'TX.FRAME' && is_string($message['value'] ?? null)) {
                $data['text'] = $message['value'];
            }
            $this->archive->event('TX', $type, $now, $data);
        }
    }

    public function archiveStop(int $now): void
    {
        if ($this->modem!==null && $this->modem->busy()) {
            $this->saveRadioHold(true, $this->tuneStopPending || $this->tuneUntil > 0, 'worker_shutdown_tx', $now);
        }
        if (($this->tuneUntil > 0 || $this->tuneStopPending) && is_resource($this->socket)) {
            // Best effort on graceful shutdown; persisted stop intent is replayed on startup.
            $this->write(self::command('RIG.SET_TUNE', 'false', ++$this->requestId), $now);
        }
        $this->cancelConnect();
        $this->archive->event('EVENT', 'worker.stop', $now, ['local' => $this->localCall]);
    }

    private function receiveMail(array $message, int $now, ?array $trace = null): void
    {
        if ($this->mailCall !== $this->localCall) {
            if ($trace !== null) { CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'mail.rejected', $now, $trace + ['reason'=>'modem_identity_mismatch']); }
            return;
        }
        $event = CM_FIDO_JS8_Mail::event($message, $this->mailCall);
        if ($event === null) {
            if ($trace !== null && in_array($trace['command'], ['MSG','MSG TO:','QUERY','QUERY MSGS','QUERY MSGS?'], true)) {
                CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'mail.rejected', $now, $trace + ['reason'=>'parser_rejected']);
            }
            return;
        }
        if ($event['kind'] === 'store') {
            $diagnostic = null;
            $id = CM_FIDO_JS8_Mail::store($event, $this->number, $this->mailAck, $this->guestDays, $this->guestLimit, $now, 0, $diagnostic);
            if ($id > 0 && $event['command'] === 'MSG TO:') {
                CM_FIDO_JS8_Relay_Outbox::reply($this->serviceCard, $event, (int) ($diagnostic['recipient_user_id'] ?? 0), $id, $now);
            }
            CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'mail.storage', $now,
                ($trace ?? []) + ($diagnostic ?? []) + ['mail_id'=>$id, 'reason'=>'storage_unconfirmed', 'text'=>$event['body']]);
        } elseif (!$this->listenOnly && $this->mailQuery === null) {
            $this->mailQuery = $event + ['queued'=>$now, 'expires' => $now + 90, 'trace_id'=>$trace['trace_id'] ?? ''];
            if ($trace !== null) { CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'query.queued', $now, $trace); }
        } elseif ($trace !== null) {
            CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'query.skipped', $now, $trace + ['reason'=>'listen_only_or_query_pending']);
        }
    }

    private function receiveGame(array $message, int $now): bool
    {
        if (!class_exists('CM_FIDO_Fleet_Commands')) {
            return false;
        }
        $request = CM_FIDO_Fleet_Commands::radioRequest($message, $this->localCall);
        if ($request === null || !CM_FIDO_Fleet::radioEnabled()) {
            return false;
        }
        if (!$this->listenOnly && $this->autoQueries && $this->query === null
            && ($this->serviceCard['station_query_callsign'] ?? '') === $this->localCall
            && CM_FIDO_Fleet::radioPlayer($request['call']) !== null) {
            $this->query = $request + ['kind' => 'query', 'command' => 'GAME', 'queued' => $now, 'expires' => $now + 45];
        }
        return true;
    }

    private static function monitorText($value, int $limit): string
    {
        // Keep escape sequences and line breaks from controlling the terminal.
        return is_string($value) ? substr(trim((string) preg_replace('/[^\x20-\x7e]/', ' ', $value)), 0, $limit) : '';
    }

    private function assembleActivity(string $frame, array $params, int $now): void
    {
        $bits = $params['BITS'] ?? null;
        $dial = $params['DIAL'] ?? null;
        $offset = $params['OFFSET'] ?? null;
        $speed = $params['SPEED'] ?? null;
        if (!is_int($bits) || !is_int($dial) || !is_int($offset) || !is_int($speed)) {
            return;
        }

        $this->activityBuffers = array_filter($this->activityBuffers,
            static fn(array $buffer): bool => $buffer['last'] >= $now - 60);
        $channel = $dial . ':' . $speed . ':';
        $key = $channel . $offset;
        // Varicode::JS8CallFirst and Varicode::JS8CallLast.
        $first = ($bits & 1) !== 0;
        $last = ($bits & 2) !== 0;
        if ($first) {
            unset($this->activityBuffers[$key]);
            if ($last || !preg_match('~\A\s*((?=[A-Z0-9/]*[0-9])[A-Z0-9]{1,8}(?:/[A-Z0-9]{1,8}){0,2}):~i', $frame, $match)) {
                return;
            }
            if (count($this->activityBuffers) >= 32) {
                array_shift($this->activityBuffers);
            }
            // Tag the raw monitor event just recorded. Console clients can fold only
            // frames that actually belong to this assembly, even across snapshots.
            $this->events[array_key_last($this->events)]['js8_fragment'] = $this->sequence;
            $this->activityBuffers[$key] = ['text' => $frame, 'started'=>$now, 'last' => $now, 'call' => $match[1], 'first_seq' => $this->sequence];
            return;
        }

        if (!isset($this->activityBuffers[$key])) {
            // Follow small offset drift only when there is one unambiguous nearby buffer.
            $nearby = [];
            for ($delta = -2; $delta <= 2; ++$delta) {
                $candidate = $channel . ($offset + $delta);
                if (isset($this->activityBuffers[$candidate])) {
                    $nearby[] = $candidate;
                }
            }
            if (count($nearby) === 1) {
                $key = $nearby[0];
            }
        }
        $buffer = $this->activityBuffers[$key] ?? null;
        if ($buffer === null) {
            return;
        }
        $buffer['text'] .= $frame;
        if (strlen($buffer['text']) > 2048) {
            unset($this->activityBuffers[$key]);
            return;
        }
        $this->events[array_key_last($this->events)]['js8_fragment'] = $buffer['first_seq'];
        if ($last) {
            unset($this->activityBuffers[$key]);
            $description = 'RX.ASSEMBLED ' . self::monitorText($buffer['text'], 2048);
            $this->archive->event('RX', 'RX.ASSEMBLED', $now, ['local' => $this->localCall,
                'from' => $buffer['call'], 'dial' => $dial, 'dial_source' => 'api_event', 'frequency' => $dial + $offset, 'offset' => $offset,
                'speed' => $speed, 'mode' => 'JS8', 'status' => 'locally_assembled', 'text' => $buffer['text']], true);
            if ($this->localCall !== '' && preg_match('~\A\s*[^:]+:\s*' . preg_quote($this->localCall, '~') . ' +MSG(?: |$)~i', $buffer['text'])) {
                CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'rx.locally_assembled', $now,
                    ['from'=>$buffer['call'], 'to'=>$this->localCall, 'local'=>$this->localCall, 'text'=>$buffer['text'], 'status'=>'monitor_only_not_mail_delivery']);
            }
            $this->record($description, $now);
            $this->events[array_key_last($this->events)]['js8_complete'] = $buffer['first_seq'];
            $this->rememberActivity($buffer['call'], $description, $now, null, $params);
            return;
        }
        $buffer['last'] = $now;
        $this->activityBuffers[$key] = $buffer;
    }

    private function receivePickupOffer(array $params, int $now): void
    {
        $from = $params['FROM'] ?? '';
        $command = is_string($params['CMD'] ?? null) ? trim($params['CMD']) : '';
        $text = $params['TEXT'] ?? null;
        if (($params['TO'] ?? '') !== $this->localCall || !is_string($from) || $from === $this->localCall
            || !preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $from)
            || !in_array($command, ['YES', 'ACK', 'SNR', 'HEARTBEAT SNR'], true) || !is_string($text)) {
            return;
        }
        $prefix = preg_quote($this->localCall . ' ' . $command, '~');
        $report = in_array($command, ['SNR', 'HEARTBEAT SNR'], true) ? ' +[+-]?[0-9]{1,2}' : '';
        if (preg_match('~\A' . $prefix . $report . ' +MSG(?: +ID +([1-9][0-9]{0,18})(?: +\+[0-9]+\)?)?)? +♢ *\z~uD', $text, $offer)) {
            $this->queuePickup($from, $offer[1] ?? '', $now);
        }
    }

    private function queuePickup(string $station, string $message, int $now): void
    {
        $key = 'cm_fido_js8_pickup_' . md5($this->localCall . ':' . $station . ':' . $message);
        if (!$this->autoPickup || $this->pickup !== null || $this->pickupAwaiting !== null
            || ($this->observedTx['kind'] ?? '') === 'auto-pickup' || get_transient($key) !== false) {
            return;
        }
        $this->pickup = [
            'kind' => 'auto-pickup', 'destination' => $station, 'operator' => $this->localCall,
            'command' => $message === '' ? 'QUERY MSGS' : 'QUERY MSG ' . $message,
            'queued'=>$now, 'expires' => $now + 180, 'pickup_key' => $key, 'id' => wp_generate_uuid4(),
        ];
        $this->record('Automatic pickup queued: ' . $station . ' ' . $this->pickup['command'], $now);
    }

    private function mailboxReply(array $message, array $params, int $now): ?array
    {
        $manual = empty($this->observedTx['cross']) ? $this->observedTx : null;
        $automatic = $this->pickupAwaiting;
        $request = $manual;
        if (($automatic['destination'] ?? null) === ($params['FROM'] ?? '')
            && (($manual['destination'] ?? null) !== $automatic['destination'] || ($manual['stage'] ?? '') !== 'ended')) {
            $request = $automatic;
        }
        if (($request['stage'] ?? '') !== 'ended' || empty($request['id'])
            || ($params['FROM'] ?? null) !== $request['destination'] || ($params['TO'] ?? null) !== $request['operator']
            || !is_string($params['CMD'] ?? null) || !is_string($params['TEXT'] ?? null)) {
            return null;
        }
        $auto = ($request['kind'] ?? '') === 'auto-pickup';
        if ($auto && $now - $request['observed_at'] > 180) {
            return null;
        }
        $command = trim($params['CMD']);
        $target = preg_quote($request['operator'], '~');
        $code = preg_quote($command, '~');
        if (!preg_match('~\A' . $target . ' +' . $code . '(?: +(.*?))? +♢ *\z~uD', $params['TEXT'], $match)) {
            return null;
        }
        $body = self::monitorText($match[1] ?? '', 2048);
        $lookup = strtoupper(trim($request['command']));
        $listing = in_array($lookup, ['QUERY MSGS', 'QUERY MSGS?'], true);
        $retrieval = preg_match('/\AQUERY MSG +([1-9][0-9]{0,18})\z/D', $lookup) === 1;
        $reply = ['request' => $request['id'], 'station' => $request['destination']];
        if (($listing || $retrieval) && $command === 'NO' && $body === '') {
            $reply['kind'] = 'no';
        } elseif ($listing && $command === 'YES' && preg_match('/\AMSG ID ([1-9][0-9]{0,18})(?: \+([0-9]+))?\z/D', $body, $offer)) {
            $reply += ['kind' => 'offer', 'id' => $offer[1], 'more' => $offer[2] ?? '0'];
        } elseif ($retrieval && $command === 'MSG'
            && (preg_match('~ FROM [A-Z0-9]+(?:/[A-Z0-9]+){0,2}(?: NEXT MSG ID [1-9][0-9]{0,18}(?: \+[0-9]+)?)?\z~D', $body)
                || str_starts_with($body, 'LONG MESSAGE HTTPS://'))) {
            $reply += ['kind' => 'message', 'text' => $body, 'saved' => 'no'];
            $user = (int) ($request['user'] ?? 0);
            $event = CM_FIDO_JS8_Mail::event($message, $request['operator'], true);
            if ($user > 0 && $event !== null
                && ($auto || CM_FIDO_JS8_Queries::operator($user, (int) ($request['packet'] ?? 0)) === $request['operator'])) {
                $diagnostic = null;
                $id = CM_FIDO_JS8_Mail::store($event, $this->number, $this->mailAck, $this->guestDays, $this->guestLimit, $now, $user, $diagnostic);
                if ($id > 0) {
                    $reply['saved'] = !$auto && CM_FIDO_Packet_Users::mark_personal_read($user, $id) ? 'read' : 'unread';
                }
            }
            CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'pickup.storage', $now,
                ['trace_id'=>CM_FIDO_JS8_Message_Log::rxTrace($request['operator'], $request['destination'], (int)($params['UTC'] ?? 0), 'MSG'),
                 'request_id'=>$request['id'], 'from'=>$request['destination'], 'to'=>$request['operator'],
                 'text'=>$body, 'status'=>$reply['saved']] + ($diagnostic ?? []) + ['reason'=>'retrieval_not_saved']);
            if (preg_match('/ NEXT MSG ID ([1-9][0-9]{0,18})(?: \+([0-9]+))?\z/D', $body, $offer)) {
                $reply += ['id' => $offer[1], 'more' => $offer[2] ?? '0'];
            }
        } else {
            return null;
        }
        if (in_array($reply['kind'], ['offer','no'], true)) {
            CM_FIDO_JS8_Message_Log::write($this->number, 'RX', 'pickup.' . $reply['kind'], $now,
                ['trace_id'=>$request['id'], 'from'=>$request['destination'], 'to'=>$request['operator'],
                 'text'=>$params['TEXT'], 'mail_id'=>$reply['id'] ?? '', 'status'=>'remote_reported']);
        }
        if ($auto) {
            $this->pickupAwaiting = null;
            $saved = ($reply['saved'] ?? '') === 'unread';
            $this->record('Automatic pickup from ' . $request['destination'] . ': ' . match ($reply['kind']) {
                'offer' => 'message ID ' . $reply['id'],
                'no' => 'no message available',
                default => $saved ? 'saved unread in Personal Mail' : 'Personal Mail save was not confirmed',
            }, $now);
            if ($saved) {
                set_transient($request['pickup_key'], 1, DAY_IN_SECONDS);
            }
            if (isset($reply['id']) && ($reply['kind'] === 'offer' || $saved)) {
                $this->queuePickup($request['destination'], $reply['id'], $now);
            }
        } else {
            $this->observedTx = null;
        }
        return $reply;
    }

    private function record(string $description, int $now, ?array $mailbox = null): void
    {
        if (str_starts_with($description, 'TX skipped:')) {
            $this->archive->event('TX', 'request.skipped', $now, ['local' => $this->localCall,
                'status' => 'skipped', 'origin' => substr($description, 0, 120)]);
        }
        $event = ['seq' => ++$this->sequence, 'time' => $now, 'js8' => $description];
        if ($mailbox !== null) {
            $event['js8_mailbox'] = $mailbox;
        }
        $this->events[] = $event;
        if (count($this->events) > 64) {
            array_shift($this->events);
        }
    }

    private function driverName(): string
    {
        return $this->modem === null ? 'JS8Call' : 'JS8Modem';
    }

    private function voxAllowed(): bool
    {
        return defined('CM_FIDO_JS8MODEM_VOX_PORTS') && is_array(CM_FIDO_JS8MODEM_VOX_PORTS)
            && in_array($this->number, CM_FIDO_JS8MODEM_VOX_PORTS, true);
    }

    private function voxPolicyBlock(): string
    {
        if ($this->modem?->pttMode() !== 'vox') return '';
        if (!$this->voxAllowed()) return 'external VOX disabled for this port';
        if (!$this->modem->recoveryCapable()) return 'external VOX requires TX.GET_STATUS';
        return '';
    }

    private function voxProbe(): array
    {
        return $this->modem?->pttMode() === 'vox' && $this->modem->recoveryCapable()
            ? ['TX.GET_STATUS'=>'TX.GET_STATUS'] : [];
    }

    private function rigDescription(array $params): string
    {
        $ptt = match ($params['PTT'] ?? null) { true=>'on', false=>'off', default=>'unknown' };
        if ($this->modem === null) {
            return 'JS8Call rig connectivity unreported, PTT ' . $ptt;
        }
        if ($this->modem->pttMode() === 'vox') {
            return 'JS8Modem external VOX, CAT unavailable, physical PTT unknown, BBS VOX '
                . ($this->voxAllowed() ? 'enabled' : 'disabled');
        }
        $online = match ($params['ONLINE'] ?? null) { true=>'online', false=>'offline', default=>'unknown' };
        return 'JS8Modem ' . $this->modem->pttMode() . ' rig ' . $online . ', PTT ' . $ptt;
    }

    /** Only correlated samples change the displayed state. Never use cached status to authorize a send. */
    private function observeRig(array $params, int $now): void
    {
        $this->rigStatus = $this->rigDescription($params);
        $this->rigTime = $now;
        if ($this->modem === null || $this->modem->pttMode() !== 'hamlib') return;
        $online = $params['ONLINE'] ?? null;
        if ($online !== true) {
            $this->dial = null;
            $this->dialTime = 0;
            $this->heartbeatOffsets = [];
        }
        if ($online !== $this->rigOnline) {
            if ($online === true) {
                if ($this->rigOnline === false || $this->rigLost) $this->record('JS8Modem rig connection restored', $now);
                $this->rigLost = false;
            } else {
                $this->record('JS8Modem rig ' . ($online === false ? 'offline' : 'status unknown') . ', transmission inhibited', $now);
                $this->rigLost = true;
            }
            $this->rigOnline = $online;
        }
    }

    private function busyReason(array $checks, int $now): string
    {
        $rig = $checks['RIG.PTT_STATUS']['params'] ?? [];
        $depth = $checks['TX.QUEUE_DEPTH']['params']['DEPTH'] ?? null;
        $text = $checks['TX.TEXT']['value'] ?? null;
        $mode = $this->modem?->pttMode();
        if ($mode === 'vox') {
            // A failed Hamlib read must never select this path. Require independent, fresh evidence.
            $tx = $checks['TX.GET_STATUS'] ?? [];
            if (($block = $this->voxPolicyBlock()) !== '') return $block;
            if (($rig['EXTERNAL_VOX'] ?? null) !== true || ($checks['STATION.CONFIG']['params']['PTT_MODE'] ?? '') !== 'vox'
                || ($checks['STATION.CONFIG']['params']['TX_ENABLED'] ?? null) !== true) return 'inconsistent VOX configuration';
            if (($tx['received_at'] ?? 0) < $now - 1 || ($tx['received_at'] ?? 0) > $now) return 'stale VOX readiness';
            if (($tx['params']['IDLE'] ?? false) !== true) return 'VOX modem busy or idle unconfirmed';
            if (($tx['params']['CAPTURE_READY'] ?? false) !== true) return 'VOX capture unavailable';
        } else {
            if ($mode === 'unknown') return 'unknown PTT mode';
            if ($mode === 'hamlib' && ($rig['ONLINE'] ?? null) !== true) {
                return ($rig['ONLINE'] ?? null) === false ? 'rig offline, PTT unknown' : 'rig connectivity unknown';
            }
            if (!is_bool($rig['PTT'] ?? null)) return 'PTT unknown';
            if ($rig['PTT']) return 'PTT active';
        }
        if ($this->busy || $this->modem?->busy()) return 'transmission active or pending';
        if (!is_int($depth) || $depth < 0) return 'TX queue depth unknown';
        if ($depth > 0) return 'TX queue busy (depth ' . $depth . ')';
        if (!is_string($text)) return 'TX text unknown';
        return $text === '' ? '' : 'TX text pending';
    }

    /** Only retry before a write, with a new set of request IDs and the original reply deadline. */
    private function retryReply(array $job, string $reason, int $now): void
    {
        $attempt = ($job['retries'] ?? 0) + 1;
        if ($attempt > 2 || $now + self::HB_RETRY_SECONDS >= $job['expires'] || $this->reply !== null) {
            $this->record('TX skipped: ' . $reason . ', heartbeat reply retry limit or expiry reached', $now);
            return;
        }
        unset($job['kind']);
        $job['reason'] = $reason;
        $job['retries'] = $attempt;
        $job['retry_at'] = $now + self::HB_RETRY_SECONDS;
        $this->reply = $job;
        $this->record('TX skipped: ' . $reason . ', heartbeat reply retry ' . $attempt . '/2 in 5s', $now);
    }

    private function handleRadioEvent(array $message, int $now, bool $relay = false): void
    {
        $type = $message['type'] ?? '';
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if (in_array($type, ['RIG.FREQ','RIG.PTT_STATUS'], true) && isset($params['_ID'])) {
            $id = (string)$params['_ID'];
            if (($type === 'RIG.FREQ' && $this->dialPollId > 0 && $id === (string)$this->dialPollId)
                || (isset($this->controlJob['ids'][$type]) && $id === (string)$this->controlJob['ids'][$type])
                || ($this->job !== null && isset($this->preflightIds[$type]) && $id === (string)$this->preflightIds[$type])) {
                if ($this->modem !== null || $type === 'RIG.PTT_STATUS') $this->observeRig($params, $now);
            }
        }
        if ($type === 'TX.GET_STATUS') $message['received_at'] = $now;
        if ($type === 'MODE.SPEED' && $this->modePollId > 0
            && (string) ($params['_ID'] ?? '') === (string) $this->modePollId) {
            $this->modeSpeed = is_int($params['SPEED'] ?? null) ? $params['SPEED'] : null;
            $this->modeTime = $now;
            $this->modePollId = 0;
        }
        $beforeProtection = $this->rxProtection->status($now);
        $this->rxProtection->receive($message, $this->localCall, $now);
        $afterProtection = $this->rxProtection->status($now);
        if ($this->rxWasActive && $beforeProtection !== $afterProtection
            && str_contains($beforeProtection, 's remaining)') && explode(' (', $beforeProtection, 2)[0] === explode(' (', $afterProtection, 2)[0]) {
            $this->record('RX protection extended: ' . $afterProtection, $now);
        }
        $this->rxProtection->txEvent(is_string($type) ? $type : '', $params, $now);
        $this->logRxProtection($now);
        if ($type === 'RIG.FREQ' && $this->dialPollId > 0
            && (string) ($params['_ID'] ?? -1) === (string) $this->dialPollId
            && is_int($params['DIAL'] ?? null) && $params['DIAL'] > 0) {
            if ($this->dial !== $params['DIAL']) {
                $this->heartbeatOffsets = [];
                $this->archive->event('EVENT', 'rig.frequency', $now, ['local' => $this->localCall,
                    'dial' => $params['DIAL'], 'dial_source' => 'correlated_poll', 'status' => 'api_observed']);
            }
            $this->dial = $params['DIAL'];
            $this->offset = is_int($params['OFFSET'] ?? null) ? $params['OFFSET'] : null;
            $this->dialTime = $now;
            $this->dialPollId = 0;
        }
        if (is_string($type) && isset($this->stationPollIds[$type])
            && (string) ($params['_ID'] ?? '') === (string) $this->stationPollIds[$type]) {
            $this->stationFields[$type] = ['value' => self::monitorText($message['value'] ?? '', 120)];
            unset($this->stationPollIds[$type]);
        }
        if ($this->modem === null && $type === 'STATION.CONFIG' && $this->groupsPollId > 0
            && (string) ($params['_ID'] ?? -1) === (string) $this->groupsPollId) {
            $this->subscriptions = CM_FIDO_JS8_Groups::subscriptions($params['MY_GROUPS'] ?? null);
            $this->groupsTime = $now;
            $this->groupsPollId = 0;
        }
        if ($type === 'STATION.CALLSIGN' && $this->mailPollId > 0
            && (string) ($params['_ID'] ?? -1) === (string) $this->mailPollId) {
            $this->mailCall = is_string($message['value'] ?? null) ? $message['value'] : '';
            $this->mailCallTime = $now;
            $this->mailPollId = 0;
        }
        if ($this->controlJob !== null && is_string($type) && isset($this->controlJob['ids'][$type])
            && (string) ($params['_ID'] ?? '') === (string) $this->controlJob['ids'][$type]) {
            $this->controlJob['responses'][$type] = $message;
        }
        if ($type === 'RIG.PTT') {
            if ($this->modem === null) $this->observeRig($params, $now);
            $this->busy = ($params['PTT'] ?? true) !== false;
            $this->record(match ($params['PTT'] ?? null) {true=>'TX PTT on', false=>'TX PTT off', default=>'TX PTT unknown'}, $now);
        } elseif ($type === 'TX.START' || $type === 'TX.END') {
            $this->record($type, $now);
        } elseif ($type === 'TX.FRAME' && $this->observedHeartbeat === null) {
            $text = self::monitorText($params['TEXT'] ?? $message['value'] ?? '', 300);
            $this->record('TX.FRAME' . ($text === '' ? '' : ' ' . $text), $now);
        } elseif ($this->job !== null && isset($this->preflightIds[$type])
            && (string) ($params['_ID'] ?? -1) === (string) $this->preflightIds[$type]) {
            $this->checks[$type] = $message;
        }
        $this->observeHeartbeatTx(is_string($type) ? $type : '', $params, $now);
        if ($relay) {
            return;
        }
        $this->observeMessageLogTx(is_string($type) ? $type : '', $params, $now);
        if ($type === 'RX.DIRECTED') { $this->observeOutboxResponse($params, $now, false, false); }
        $this->observeCallerTx(is_string($type) ? $type : '', $params, $now);
        if ($type === 'RX.DIRECTED' || $type === 'RX.ACTIVITY') {
            if ($type === 'RX.DIRECTED' && ($params['TO'] ?? '') === '@ALLCALL') {
                $this->receiveAllcall($message, $now);
                return;
            }
            $this->receiveQuery($message, $params, $now);
        }
        if ($this->listenOnly || !CM_FIDO_JS8_Allcall::enabled($this->serviceCard) || $type !== 'RX.DIRECTED' || $now < $this->nextReply || $this->reply !== null
            || ($params['TO'] ?? '') !== '@HB' || (!is_string($params['CMD'] ?? null) || !in_array(trim($params['CMD']), ['HB', 'HEARTBEAT'], true))) {
            return;
        }
        $call = $params['FROM'] ?? null;
        $snr = $params['SNR'] ?? null;
        if (is_string($call) && preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $call)
            && is_int($snr) && $snr >= -60 && $snr <= 60) {
            $this->reply = ['call' => $call, 'snr' => max(-30, min(31, $snr)), 'queued'=>$now, 'expires' => $now + 20];
        }
    }

    /** Only these decoded group queries use per-port JS8Modem subscriptions. */
    private function modemGroupQueryAllowed(string $to, string $command, int $now): bool
    {
        return $this->modem !== null && $this->endpointEnabled
            && in_array($command, ['SNR?','INFO?','GRID?','STATUS?','HEARING?'], true)
            && CM_FIDO_JS8_Groups::subscribable($to)
            && is_array($this->subscriptions) && $this->groupsTime >= $now - 90
            && $this->groupsTime <= $now && in_array($to, $this->subscriptions, true);
    }

    /** Act only on the adapter's allowlisted complete checksum-less commands. */
    private function handleModemCommand(array $event, int $now): void
    {
        $params = $event['params'] ?? [];
        $id = $params['FRAME_ID'] ?? '';
        $command = $params['CMD'] ?? '';
        $to = $params['TO'] ?? '';
        $groupQuery = is_string($to) && is_string($command)
            && $this->modemGroupQueryAllowed($to, $command, $now);
        if ($this->modem === null || !$this->endpointEnabled || !$this->modem->ready()
            || $this->serviceCard === [] || $this->localCall === ''
            || ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') !== $this->localCall
            || ($this->serviceCard['station_query_callsign'] ?? '') !== $this->localCall
            || ($to !== $this->localCall && !$groupQuery) || ($params['FROM'] ?? '') === $this->localCall
            || !is_string($id) || !preg_match('/\\A[0-9a-f]{64}\\z/D', $id)) {
            return;
        }
        $this->decodedCommands = array_filter($this->decodedCommands, static fn(int $at): bool => $at > $now - 120);
        if (isset($this->decodedCommands[$id])) { return; }
        if (count($this->decodedCommands) >= 256) { array_shift($this->decodedCommands); }
        $this->decodedCommands[$id] = $now;
        if ($command === 'ACK') {
            // Existing matchers record possible ACK only; never confirm delivery.
            $this->observeMessageLogTx('JS8MODEM.COMMAND', $params, $now);
            $this->observeOutboxResponse($params, $now, true, false);
            $this->observeCallerTx('JS8MODEM.COMMAND', $params, $now);
        } elseif (in_array($command, ['SNR','HEARTBEAT SNR'], true)) {
            $this->rememberActivity($params['FROM'], 'Decoded SNR report: ' . $event['value'],
                $now, $params['REPORTED_SNR'], $params);
            if ($this->autoPickup) {
                $offer = $params;
                $offer['TEXT'] .= ' ♢'; // Internal parser boundary, not checksum verification.
                $this->receivePickupOffer($offer, $now);
            }
        } elseif (in_array($command, ['YES','NO'], true)) {
            $replyParams = $params;
            $replyParams['TEXT'] .= ' ♢'; // Reuse only the correlated offer/no parser.
            $mailbox = $this->mailboxReply($event, $replyParams, $now);
            if ($mailbox !== null) {
                $this->record('Mailbox response observed (unverified): ' . $event['value'], $now, $mailbox);
            } elseif ($command === 'YES' && $this->autoPickup) {
                $this->receivePickupOffer($replyParams, $now);
            }
        } elseif (in_array($command, ['QUERY MSGS','QUERY MSGS?'], true)
            && ($params['COMMAND_FORM'] ?? '') === 'bare_query_msgs') {
            if (!$this->listenOnly && $this->mailEnabled && $this->mailCall === $this->localCall
                && $this->mailCallTime >= $now - 45 && $this->mailQuery === null) {
                $this->rxProtection->receive($event, $this->localCall, $now);
                $this->logRxProtection($now);
                // Same list job as JS8Call's mail parser, without manufacturing RX.DIRECTED or EOT.
                $this->mailQuery = ['from'=>$params['FROM'], 'kind'=>'list', 'queued'=>$now,
                    'expires'=>$now + 90, 'trace_id'=>''];
                $this->record('Bare QUERY MSGS observed; BBS mailbox query queued (no message checksum)', $now);
            }
        } elseif (in_array($command, ['SNR?','INFO?','GRID?','STATUS?','HEARING?','AGN?'], true)) {
            $this->rxProtection->receive($event, $this->localCall, $now);
            $this->logRxProtection($now);
            $this->receiveQuery($event, $params, $now);
        }
    }

    /** Handle only the adapter's narrowly scoped, structurally complete free text. */
    private function handleModemText(array $event, int $now): void
    {
        $p = $event['params'] ?? [];
        $id = $p['FRAME_ID'] ?? '';
        $to = $p['TO'] ?? '';
        if ($this->modem === null || !$this->endpointEnabled || !$this->modem->ready()
            || $this->serviceCard === [] || $this->localCall === ''
            || ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') !== $this->localCall
            || ($this->serviceCard['station_query_callsign'] ?? '') !== $this->localCall
            || !in_array($to, array_filter([$this->localCall, $this->microblogGroup]), true)
            || ($p['FROM'] ?? '') === $this->localCall
            || !is_string($id) || !preg_match('/\A[0-9a-f]{64}\z/D', $id)) { return; }
        $this->decodedCommands = array_filter($this->decodedCommands, static fn(int $at): bool => $at > $now - 120);
        if (isset($this->decodedCommands[$id])) { return; }
        if (count($this->decodedCommands) >= 256) { array_shift($this->decodedCommands); }
        $this->decodedCommands[$id] = $now;
        if ($this->microblogGroup !== null) {
            $post = CM_FIDO_JS8_Microblog::event($event, $this->microblogGroup, $this->localCall, $now);
            if ($post !== null) {
                $number = null;
                $result = CM_FIDO_JS8_Microblog::store($post, $this->number, $now, 0, $number);
                if ($result === 'stored' && $number && !$this->pendingRepost && !$this->radioHold
                    && ($this->serviceCard['js8_repost']['mode'] ?? '') === 'auto') {
                    $this->pendingRepost = CM_FIDO_JS8_Repost::automatic($this->serviceCard, $number, $this->localCall, $now);
                    if ($this->pendingRepost) {
                        $this->pendingRepost['queued'] = $now;
                        $this->record('Microblog repost pending #' . $number, $now);
                    }
                }
                if ($result !== 'duplicate') {
                    $this->record('Microblog ' . $result . ': ' . $post['author'] . ' via ' . $post['sender'] . ' [' . $post['group'] . '] (unverified)', $now);
                }
            }
        }
        if (!$this->listenOnly) {
            $protection = $event;
            $protection['type'] = 'JS8MODEM.COMMAND';
            $this->rxProtection->receive($protection, $this->localCall, $now);
            $this->logRxProtection($now);
            $this->receiveQuery($event, $p, $now);
        }
    }

    /** Accept only the adapter's decoded normal heartbeat exception, not arbitrary observations. */
    private function queueModemHeartbeat(array $params, int $now): void
    {
        $call = $params['FROM'] ?? null;
        $snr = $params['SNR'] ?? null;
        $observed = $params['OBSERVED'] ?? null;
        $id = $params['FRAME_ID'] ?? null;
        if ($this->modem === null || !$this->endpointEnabled || !$this->modem->ready()
            || $this->listenOnly || $this->serviceCard === [] || !CM_FIDO_JS8_Allcall::enabled($this->serviceCard)
            || empty($this->serviceCard['js8_auto_reply'])
            || ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') !== $this->localCall
            || ($this->serviceCard['station_query_callsign'] ?? '') !== $this->localCall
            || $this->localCall === '' || $now < $this->nextReply || $this->reply !== null
            || ($this->job['kind'] ?? '') === 'reply'
            || !is_string($call) || $call === $this->localCall
            || !preg_match('~\\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\\z~D', $call)
            || !is_int($snr) || $snr < -60 || $snr > 60 || !is_int($observed)
            || $observed < $now - 20 || $observed > $now + 5
            || !is_string($id) || !preg_match('/\\A[0-9a-f]{64}\\z/D', $id)) {
            return;
        }
        $this->heartbeatFrames = array_filter($this->heartbeatFrames, static fn(int $at): bool => $at > $now - 120);
        if (isset($this->heartbeatFrames[$id])) { return; }
        if (count($this->heartbeatFrames) >= 256) { array_shift($this->heartbeatFrames); }
        $this->heartbeatFrames[$id] = $now;
        $this->reply = ['call'=>$call, 'snr'=>max(-30, min(31, $snr)),
            'queued'=>$now, 'expires'=>min($now + 20, $observed + 20)];
        $this->record('Decoded heartbeat from ' . $call . '; BBS reply queued (frame not message-checksum verified)', $now);
    }

    /** Stock JS8Call replies with the HB request ID, but TX events carry no ID or decoded text. */
    private function observeHeartbeatTx(string $type, array $params, int $now): void
    {
        if ($this->observedHeartbeat === null) {
            return;
        }
        $hb = $this->observedHeartbeat;
        if (($this->modem===null || !$this->modem->busy()) && $now - $hb['time'] > 180 && $type!=='TX.END') {
            $this->record('HB observation expired (RF transmission unconfirmed): ' . $hb['label'], $now);
            $this->observedHeartbeat = null;
            return;
        }
        if ($type === 'STATION.SEND_HB' && (string) ($params['_ID'] ?? '') === (string) $hb['id'] && !$hb['ack']) {
            $this->observedHeartbeat['ack'] = true;
            $this->record('HB API response (not RF confirmation): ' . $hb['label'], $now);
        } elseif ($type === 'TX.START' && !$hb['started']) {
            $this->observedHeartbeat['started'] = true;
            $this->record('HB possible TX.START (' . $hb['kind'] . '): ' . $hb['label'], $now);
        } elseif ($type === 'TX.FRAME' && $hb['started']) {
            ++$this->observedHeartbeat['frames'];
            $this->record('HB possible TX.FRAME ' . $this->observedHeartbeat['frames'] . ': ' . $hb['label'], $now);
        } elseif ($type === 'TX.END' && $hb['started']) {
            $this->record('HB possible TX.END (' . $hb['frames'] . ' observed frames; RF unconfirmed): ' . $hb['label'], $now);
            $this->observedHeartbeat = null;
        }
    }

    private function finishMessageLogTx(string $stage, int $now): void
    {
        if ($this->messageLogTx !== null && $this->messageLogTx['stage'] !== 'ended') {
            CM_FIDO_JS8_Message_Log::write($this->number, 'TX', $stage, $now, $this->messageLogTx['data']);
        }
        $this->messageLogTx = null;
    }

    private function observeMessageLogTx(string $type, array $params, int $now): void
    {
        if ($this->messageLogTx === null) { return; }
        $job = $this->messageLogTx;
        if (($this->modem===null || !$this->modem->busy()) && $now - $job['time'] > 180) {
            $this->finishMessageLogTx('tx.observation_expired', $now);
            return;
        }
        $stage = null;
        if ($type === 'TX.START' && $job['stage'] === 'submitted') {
            $stage = 'possible_start';
            $this->messageLogTx['stage'] = 'started';
        } elseif ($type === 'TX.END' && $job['stage'] === 'started') {
            $stage = 'possible_end';
            $this->messageLogTx['stage'] = 'ended';
        } elseif ($type === 'TX.START' && $job['stage'] === 'ended') {
            $this->messageLogTx = null;
        }

        if ($stage !== null) {
            CM_FIDO_JS8_Message_Log::write($this->number, 'TX', 'tx.' . $stage, $now, $job['data']);
        }
    }

    /** Match direct responses independently of the currently transmitting job. */
    private function observeOutboxResponse(array $params, int $now, bool $unverified, bool $observation): void
    {
        if (!$this->endpointEnabled || $this->serviceCard === [] || $this->localCall === ''
            || ($params['TO'] ?? '') !== $this->localCall || ($params['FROM'] ?? '') === $this->localCall
            || ($this->modem !== null && ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') !== $this->localCall)) { return; }
        $peer = $params['FROM'] ?? '';
        $kind = is_string($params['CMD'] ?? null) ? trim($params['CMD']) : '';
        if (!is_string($peer) || !CM_FIDO_JS8_Received::hearingCall($peer)
            || !in_array($kind, $observation ? ['SNR','HEARING','GRID','INFO','STATUS'] : ['ACK','SNR','HEARING','GRID','INFO','STATUS'], true)) { return; }
        $utc = $params[$observation ? 'OBSERVED_UTC' : 'UTC'] ?? null;
        if (is_int($utc)) {
            $observed = $utc > 100000000000 ? intdiv($utc, 1000) : $utc;
        } elseif ($this->modem === null) {
            $observed = $now; // Older JS8Call observations can omit a timestamp.
        } else { return; }
        $result = CM_FIDO_JS8_Relay_Outbox::observeResponse($this->number,
            CM_FIDO_RF_Beacon::endpoint($this->port + ['channel'=>0]), $this->localCall, $peer, $kind, $observed, $now, $unverified);
        if ($result === 'ambiguous') {
            $this->record('JS8 response from ' . $peer . ' is ambiguous; no request assigned', $now);
        } elseif (str_starts_with($result, 'matched:')) {
            $id = substr($result, 8);
            CM_FIDO_JS8_Queries::observeDirectResponse($id, $kind, $now);
            if ($kind === 'ACK') {
                CM_FIDO_JS8_Message_Log::write($this->number, 'TX', 'tx.possible_remote_ack', $now,
                    ['trace_id'=>$id, 'from'=>$this->localCall, 'to'=>$peer, 'status'=>'unverified_possible_match']);
            }
        }
    }

    private function observeCallerTx(string $type, array $params, int $now): void
    {
        if ($this->observedTx === null) {
            return;
        }
        $job = $this->observedTx;
        // JS8Call sends unsolicited TX events and RF ACKs without a request ID.
        if (($this->modem===null || !$this->modem->busy()) && $now - $job['observed_at'] > 180 || ($type === 'TX.START' && $job['stage'] === 'ended')) {
            $this->observedTx = null;
            return;
        }
        // A multi-frame send can outlast the original observation window.
        // Refresh liveness without publishing individual frames to the Console.
        if ($type === 'TX.FRAME' && $job['stage'] === 'started' && isset($job['relay_number'])) {
            if ($now - $job['observed_at'] >= 60) {
                $this->observedTx['observed_at'] = $now;
                CM_FIDO_JS8_Relay_Outbox::update($job['id'], 'TX_ACTIVE', $now);
            }
            return;
        }
        $stage = null;
        if ($type === 'TX.START' && $job['stage'] === 'submitted') {
            $stage = 'started';
        } elseif ($type === 'TX.END' && $job['stage'] === 'started') {
            $stage = 'ended';
        }

        if ($stage !== null) {
            CM_FIDO_JS8_Queries::observe($job, $stage, $now);
            if ($stage === 'ended' && ($job['kind'] ?? '') === 'auto-pickup') {
                $this->pickupAwaiting = array_replace($job, ['stage' => 'ended', 'observed_at' => $now]);
                $this->observedTx = null;
                return;
            }
            $this->observedTx = $stage === 'ack' ? null : array_replace($job, ['stage' => $stage, 'observed_at' => $now]);
        }
    }

    public function canQueueStationQuery(): bool
    {
        return $this->endpointEnabled && is_resource($this->socket) && !$this->listenOnly
            && ($this->modem===null || ($this->modem->txAvailable() && !$this->modem->busy())) && $this->outboundQuery === null && ($this->job['kind'] ?? null) !== 'station-query';
    }

    public function queueStationQuery(array $job): void
    {
        if (!isset($job['claim_owner']) && isset($job['relay_number']) && !CM_FIDO_JS8_Relay_Outbox::update($job['id'], 'WAITING_RADIO', time())) {
            return;
        }
        $this->outboundQuery = ['kind' => 'station-query'] + $job;
        CM_FIDO_JS8_Message_Log::job($this->number, $this->outboundQuery, 'tx.worker_queued', time());
    }

    public function restoreRadioHold(): void
    {
        $path = $this->holdPath();
        if (!is_file($path) || is_link($path)) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read bounded local private worker state, not a URL.
        $raw = @file_get_contents($path, false, null, 0, 2048);
        $state = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($state)) {
            // Unknown stop intent: fail closed until the modem is idle and a sysop resumes.
            $this->radioHold = $this->tuneStopPending = true;
            $this->radioHoldReason = 'unknown'; $this->radioHoldSince = 0;
        } elseif (($state['endpoint'] ?? '') === CM_FIDO_RF_Beacon::endpoint($this->port)) {
            $this->radioHold = !empty($state['hold']);
            $this->tuneStopPending = !empty($state['tuning']);
            $this->radioHoldReason = $this->radioHold && is_string($state['reason'] ?? null)
                && isset(self::HOLD_REASONS[$state['reason']]) ? $state['reason'] : ($this->radioHold ? 'unknown' : 'none');
            $this->radioHoldSince = $this->radioHold && is_int($state['since'] ?? null) && $state['since'] > 0
                ? $state['since'] : 0;
        }
        if ($this->radioHold) {
            $this->record('BBS transmit hold restored: ' . $this->holdDescription(), time());
            if (in_array($this->radioHoldReason, ['modem_tx_interrupted','worker_shutdown_tx'], true)) {
                $this->recoveryNotice = $this->recoveryDescription();
            }
        }
    }

    private function holdPath(): string
    {
        return CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/radio-hold-' . (int) $this->port['portnum'] . '.json';
    }

    private const HOLD_REASONS = [
        'manual_halt'=>'manual HALT', 'tuning'=>'tuning or stop intent',
        'control_uncertain'=>'unconfirmed radio control', 'modem_tx_interrupted'=>'modem connection lost during TX',
        'worker_shutdown_tx'=>'worker stopped with TX outcome unknown', 'unknown'=>'unknown or legacy hold',
    ];

    private function recoveryDescription(): string
    {
        if ($this->modem === null) {
            return 'automatic recovery unavailable for this driver; manual resume required';
        }
        if (!$this->modem->ready()) {
            return 'automatic recovery checking JS8Modem connection and capabilities';
        }
        if ($this->modem->pttMode() !== 'hamlib') {
            return 'physical PTT unavailable, verify the radio before manual resume';
        }
        if (!$this->modem->recoveryCapable()) {
            return 'automatic recovery unavailable: modem does not advertise TX.GET_STATUS; manual resume required';
        }
        if (is_int($this->recovery['since'] ?? null) && $this->recovery['since'] > 0) {
            return 'automatic recovery stable-idle checks started '
                . gmdate('Y-m-d H:i:s', $this->recovery['since'])
                . ' UTC; interrupted checks reset the delay';
        }
        return 'automatic recovery supported; waiting for eligible port, stable modem idle and rig PTT off';
    }

    private function holdDescription(): string
    {
        if (!$this->radioHold) { return 'off'; }
        $reason = self::HOLD_REASONS[$this->radioHoldReason] ?? self::HOLD_REASONS['unknown'];
        return $reason . ($this->radioHoldSince > 0 ? ' since ' . gmdate('Y-m-d H:i:s', $this->radioHoldSince) . ' UTC' : '')
            . (in_array($this->radioHoldReason, ['modem_tx_interrupted','worker_shutdown_tx'], true)
                ? '; ' . $this->recoveryDescription()
                : '; manual resume required');
    }

    /** Publish capability and recovery-check transitions once, without changing the hold. */
    private function reportRecoveryStatus(int $now): void
    {
        if (!$this->radioHold || !in_array($this->radioHoldReason, ['modem_tx_interrupted','worker_shutdown_tx'], true)) {
            $this->recoveryNotice = '';
            return;
        }
        $description = $this->recoveryDescription();
        if ($description !== $this->recoveryNotice) {
            $this->recoveryNotice = $description;
            $this->record('BBS transmit hold recovery: ' . $description, $now);
        }
    }

    private function saveRadioHold(bool $hold, bool $tuning, ?string $reason = null, int $now = 0): bool
    {
        $path = $this->holdPath();
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            return false;
        }
        $newReason = 'none'; $since = 0;
        if ($hold) {
            $newReason = $reason !== null && isset(self::HOLD_REASONS[$reason]) ? $reason
                : (isset(self::HOLD_REASONS[$this->radioHoldReason]) ? $this->radioHoldReason : 'unknown');
            // Preserve a manual HALT or other nonautomatic hold when interruptions overlap.
            if (($this->radioHoldReason === 'manual_halt' && $newReason !== 'manual_halt')
                || (in_array($newReason, ['modem_tx_interrupted','worker_shutdown_tx'], true)
                    && in_array($this->radioHoldReason, ['tuning','control_uncertain','unknown'], true))) {
                $newReason = $this->radioHoldReason;
            }
            $since = $newReason === $this->radioHoldReason
                ? $this->radioHoldSince : ($now > 0 ? $now : time());
        }
        $raw = wp_json_encode(['endpoint'=>CM_FIDO_RF_Beacon::endpoint($this->port), 'hold'=>$hold,
            'tuning'=>$tuning, 'reason'=>$newReason, 'since'=>$since]);
        if (!is_string($raw)) {
            return false;
        }
        // Atomic replacement of worker-owned, private state. Never send TUNE ON without preserving stop intent.
        $temp = $path . '.tmp';
        if (is_link($temp) || (file_exists($temp) && !is_file($temp))) {
            return false;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Worker-owned state must be written locally with locking.
        $saved = file_put_contents($temp, $raw, LOCK_EX) === strlen($raw)
            && rename($temp, $path); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Private worker state replacement.
        if ($saved) {
            $changed = $this->radioHoldReason !== $newReason;
            $this->radioHoldReason = $newReason; $this->radioHoldSince = $since;
            if ($changed) {
                $description = $hold ? 'BBS transmit hold: ' . (self::HOLD_REASONS[$newReason] ?? 'unknown') : 'BBS transmit hold released';
                $when = $now > 0 ? $now : time();
                $this->record($description, $when);
                $this->archive->event('EVENT', $hold ? 'hold.set' : 'hold.released', $when,
                    ['local'=>$this->localCall, 'reason'=>$newReason]);
            }
        }
        return $saved;
    }

    /**
     * Only interruption holds are eligible. Repeated correlated snapshots must
     * stay idle for the configured interval; an unknown snapshot restarts it.
     * The rig observation is separate and cannot reserve the transmitter.
     */
    private function recoveryTick(int $now, array $saved, bool $endpointMatches): void
    {
        if ($this->modem === null || !$this->radioHold
            || !in_array($this->radioHoldReason, ['modem_tx_interrupted','worker_shutdown_tx'], true)
            || !$endpointMatches || $this->modem->pttMode() !== 'hamlib' || !$this->modem->recoveryCapable() || $this->listenOnly
            || $this->tuneStopPending || $this->tuneUntil > 0 || $this->controlJob !== null) {
            $this->recovery = []; $this->recoveryNext = 0;
            return;
        }
        if ($this->recovery && !empty($this->recovery['ids'])) {
            if (count($this->recovery['responses']) === 2) {
                $tx = $this->recovery['responses']['TX.GET_STATUS'] ?? [];
                $rig = $this->recovery['responses']['RIG.GET_STATUS'] ?? [];
                $valid = is_array($tx) && is_array($rig)
                    && is_string($tx['instance_id'] ?? null)
                    && preg_match('/\\A[0-9a-f]{32}\\z/D', $tx['instance_id']) === 1
                    && is_int($tx['generation'] ?? null) && $tx['generation'] >= 0
                    && ($tx['state'] ?? null) === 'idle' && ($tx['idle'] ?? null) === true
                    && array_key_exists('active', $tx) && $tx['active'] === null
                    && isset($tx['queued_request_ids']) && $tx['queued_request_ids'] === []
                    && ($tx['engine_running'] ?? null) === true && ($tx['core_transmitting'] ?? null) === false
                    && ($tx['tx_enabled'] ?? null) === true && ($tx['stopping'] ?? null) === false
                    && ($rig['online'] ?? null) === true && ($rig['ptt'] ?? null) === false;
                if (!$valid) {
                    $this->recovery = [];
                } else {
                    if (($this->recovery['instance'] ?? '') !== $tx['instance_id']
                        || ($this->recovery['generation'] ?? null) !== $tx['generation']) {
                        $this->recovery['instance'] = $tx['instance_id'];
                        $this->recovery['generation'] = $tx['generation'];
                        $this->recovery['since'] = $now;
                    }
                    $delay = max(1, min(1440, (int) ($saved['js8_recovery_minutes'] ?? 5))) * 60;
                    if ($now - $this->recovery['since'] >= $delay) {
                        // The old request is never replayed; its outcome remains unknown.
                        if ($this->modem->clearRecoveredUncertainty() && $this->saveRadioHold(false, false, null, $now)) {
                            $this->radioHold = false;
                            $this->nextSend = max($this->nextSend, $now + 5);
                            $this->record('JS8Modem interruption hold automatically released after recovery; prior TX delivery unknown', $now);
                            $this->recovery = []; $this->recoveryNext = 0;
                            return;
                        }
                    }
                    $this->recovery['ids'] = $this->recovery['responses'] = [];
                }
            } elseif ($now >= ($this->recovery['deadline'] ?? 0)) {
                $this->recovery = [];
            } else {
                return;
            }
        }
        if ($now < $this->recoveryNext) { return; }
        $this->recoveryNext = $now + 10;
        $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
        $ids = ['TX.GET_STATUS'=>(string) ++$this->requestId, 'RIG.GET_STATUS'=>(string) ++$this->requestId];
        $this->recovery['ids'] = $ids;
        $this->recovery['responses'] = [];
        $this->recovery['deadline'] = $now + 5;
        try {
            $wire = $this->modem->recoveryProbe($ids['TX.GET_STATUS'], 'TX.GET_STATUS')
                . $this->modem->recoveryProbe($ids['RIG.GET_STATUS'], 'RIG.GET_STATUS');
            if ($wire === '' || !$this->rawWrite($wire, $now)) { $this->recovery = []; }
        } catch (RuntimeException $e) {
            $this->recovery = [];
            $this->disconnect($now);
        }
    }

    private function controlEvent(array $request, string $message, int $now): void
    {
        $message = self::monitorText($message, 1400);
        $this->controlResult = ['user'=>(int) ($request['user'] ?? 0), 'time'=>$now,
            'line'=>self::monitorText($request['line'] ?? '', 256), 'message'=>$message];
        $controlEvents = array_keys(array_filter($this->events, static fn(array $e): bool => isset($e['js8_control'])));
        if (count($controlEvents) >= 8) {
            unset($this->events[$controlEvents[0]]);
            $this->events = array_values($this->events);
        }
        $this->events[] = ['seq'=>++$this->sequence, 'time'=>$now, 'js8_control'=>$this->controlResult];
        if (count($this->events) > 64) {
            array_shift($this->events);
        }
    }

    private function finishControl(string $message, int $now, bool $uncertain = false): void
    {
        if ($this->controlJob !== null) {
            if ($uncertain && in_array($this->controlJob['command']['action'], ['set_freq','set_speed'], true)
                && in_array($this->controlJob['stage'] ?? '', ['settle','settle_speed','verify'], true)) {
                $this->radioHold = true;
                $this->saveRadioHold(true, false, 'control_uncertain', $now);
                $message .= '; BBS TX held until sysop verifies radio and resumes';
            }
            $this->controlEvent($this->controlJob['request'], $message, $now);
        }
        $this->controlJob = null;
    }

    /** All commands use the same socket and individually correlated response IDs. */
    private function controlRequests(array $commands, string $stage, int $now): void
    {
        if ($stage === 'preflight' || ($this->controlJob['command']['action'] ?? '') === 'status') {
            $commands += $this->voxProbe();
        }
        if ($stage === 'read' && ($this->controlJob['command']['action'] ?? '') === 'status' && $this->modem !== null) {
            $this->controlJob['healthRequested'] = $now;
            $probe = $this->modem->healthProbe($now, true);
            if ($probe !== '' && !$this->rawWrite($probe, $now)) return;
        }
        $this->controlJob['stage'] = $stage;
        $this->controlJob['deadline'] = $now + 5;
        $this->controlJob['ids'] = $this->controlJob['responses'] = [];
        $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
        $wire = '';
        foreach ($commands as $type => $response) {
            $id = ++$this->requestId;
            $this->controlJob['ids'][$response] = $id;
            $wire .= self::command($type, '', $id);
        }
        $this->write($wire, $now);
    }

    private function controlMutation(string $type, string $value, array $params, string $response, int $now): void
    {
        $id = ++$this->requestId;
        $this->controlJob['stage'] = 'mutation';
        $this->controlJob['deadline'] = $now + 5;
        $this->controlJob['responses'] = [];
        $this->controlJob['ids'] = [$response=>$id];
        $this->write(self::command($type, $value, $id, $params), $now);
    }

    private function cancelForHold(int $now): void
    {
        CM_FIDO_JS8_Relay_Outbox::stopInteractive($this->number, $now);
        CM_FIDO_JS8_Queries::observe($this->job ?? [], 'skipped', $now);
        CM_FIDO_JS8_Queries::observe($this->outboundQuery ?? [], 'skipped', $now);
        CM_FIDO_JS8_Relay_Ledger::discard($this->number, false, $now);
        $this->allcallQueue = [];
        $this->job = $this->reply = $this->query = $this->blogQuery = $this->outboundQuery = $this->pickup = $this->mailQuery = null;
        if ($this->pendingHeartbeat !== null) {
            $this->cancelHeartbeat('sysop transmit hold', $now);
        }
    }

    private function radioControlTick(int $now, array $saved, bool $endpointMatches, ?array $request): bool
    {
        // A tuning timeout is independent of the BBS heartbeat interval. Retry only the
        // safety stop (never the tune start) after an interrupted API connection.
        if ($this->tuneUntil > 0 && ($now >= $this->tuneUntil || !$endpointMatches || $this->listenOnly)) {
            $this->tuneUntil = 0;
            $this->tuneStopPending = true;
            $this->record('TUNE timeout or port disabled; requesting TUNE OFF', $now);
        }
        if ($this->tuneStopPending && is_resource($this->socket) && $now >= $this->tuneStopRetry
            && ($this->controlJob['command']['action'] ?? '') !== 'tune_off') {
            if ($this->controlJob !== null) {
                $this->finishControl('Interrupted by automatic TUNE OFF', $now);
            }
            $this->tuneStopRetry = $now + 5;
            $this->controlJob = ['request'=>['line'=>'TUNE OFF (automatic)', 'user'=>0],
                'command'=>['action'=>'tune_off','args'=>[]], 'automatic'=>true];
            $this->controlMutation('RIG.SET_TUNE', 'false', [], 'RIG.SET_TUNE', $now);
        }
        if ($request !== null) {
            $command = $endpointMatches ? CM_FIDO_JS8_Radio_Control::authorize($request, $this->number ?: (int) $this->port['portnum'], $saved, $now) : null;
            if ($command === null) {
                $this->controlEvent($request, 'Rejected: expired, endpoint changed or sysop authorization revoked', $now);
            } elseif ($this->modem !== null && in_array($command['action'], ['groups','add_group','remove_group','set_groups'], true)) {
                $this->controlEvent($request, CM_FIDO_KISS_Port_Settings::changeModemGroups(
                    $this->number ?: (int) $this->port['portnum'], $request, $command), $now);
            } elseif ($this->modem!==null && !in_array($command['action'],['status','freq','speed','set_freq','set_speed','halt','resume','heartbeat','version'],true)) {
                $this->controlEvent($request,'Control unavailable on JS8Modem API v1',$now);
            } elseif ($this->modem!==null && $command['action']==='set_speed' && !in_array($command['args']['SPEED'],[0,1,4],true)) {
                $this->controlEvent($request,'JS8Modem supports A, B and E only',$now);
            } elseif ($this->modem!==null && $command['action']==='halt') {
                $this->radioHold=true;
                if (!$this->saveRadioHold(true, false, 'manual_halt', $now)) {
                    $this->radioHoldReason='manual_halt'; $this->radioHoldSince=$now;
                    $this->record('Manual transmit hold could not be persisted; check private worker storage', $now);
                }
                $this->cancelForHold($now);
                $cancel=$this->modem->cancel(++$this->requestId);
                if ($cancel!=='') { $this->rawWrite($cancel,$now); }
                $this->controlEvent($request,'BBS transmit hold active; modem cancellation requested if a request is known (await TX.CANCEL)',$now);
            } elseif ($command['action'] === 'heartbeat') {
                $this->controlEvent($request, sprintf('BBS HB interval %d min; next due %s UTC; pending %s; retry %s; expires %s; transmit hold %s; queue hold %s',
                    $this->interval, $this->interval > 0 ? gmdate('Y-m-d H:i:s', $this->nextHeartbeat) : 'off',
                    $this->pendingHeartbeat['kind'] ?? 'none',
                    $this->pendingHeartbeat !== null ? gmdate('H:i:s', $this->pendingHeartbeat['retry_at']) : '-',
                    $this->pendingHeartbeat !== null ? gmdate('H:i:s', $this->pendingHeartbeat['expires']) : '-',
                    $this->radioHold ? 'ON (' . $this->holdDescription() . ')' : 'OFF', $this->queueHeld ? 'ON' : 'OFF'), $now);
            } elseif (!is_resource($this->socket)) {
                $this->controlEvent($request, $this->driverName() . ' disconnected', $now);
            } elseif (CM_FIDO_JS8_Radio_Control::urgent($command)) {
                if ($this->controlJob !== null) {
                    $this->finishControl('Interrupted by sysop stop', $now);
                }
                $this->radioHold = true;
                $savedHold = $this->saveRadioHold(true, $this->tuneStopPending || $this->tuneUntil > 0 || $command['action'] === 'tune_off',
                    $command['action'] === 'halt' ? 'manual_halt' : 'tuning', $now);
                if (!$savedHold) {
                    $this->record('Radio transmit hold could not be persisted; check private worker storage', $now);
                }
                $this->cancelForHold($now);
                $this->controlJob = ['request'=>$request, 'command'=>$command];
                if ($command['action'] === 'halt') {
                    $this->tuneStopPending = $this->tuneStopPending || $this->tuneUntil > 0;
                    $this->tuneUntil = 0;
                    $this->controlMutation('RIG.TX_HALT', '', [], 'RIG.TX_HALT', $now);
                } else {
                    $this->tuneUntil = 0;
                    $this->tuneStopPending = true;
                    $this->tuneStopRetry = $now + 5;
                    $this->controlMutation('RIG.SET_TUNE', 'false', [], 'RIG.SET_TUNE', $now);
                }
            } elseif ($this->controlJob !== null || $this->job !== null) {
                $this->controlEvent($request, 'Radio control busy; try again after the current request', $now);
            } else {
                $this->controlJob = ['request'=>$request, 'command'=>$command];
                $reads = match ($command['action']) {
                    'status'=>['STATION.GET_CALLSIGN'=>'STATION.CALLSIGN','RIG.GET_FREQ'=>'RIG.FREQ','RIG.GET_PTT'=>'RIG.PTT_STATUS','TX.GET_QUEUE_DEPTH'=>'TX.QUEUE_DEPTH','STATION.GET_CONFIG'=>'STATION.CONFIG','MODE.GET_SPEED'=>'MODE.SPEED'],
                    'freq'=>['RIG.GET_FREQ'=>'RIG.FREQ'],
                    'speed'=>['MODE.GET_SPEED'=>'MODE.SPEED'],
                    'free'=>['RX.GET_FREE_OFFSETS'=>'RX.FREE_OFFSETS'],
                    'filter'=>['RX.GET_FILTER'=>'RX.FILTER'],
                    'groups'=>['STATION.GET_CONFIG'=>'STATION.CONFIG'],
                    'version'=>['STATION.VERSION'=>'STATION.VERSION'],
                    default=>[],
                };
                if ($reads !== []) {
                    $this->controlRequests($reads, 'read', $now);
                } else {
                    $this->controlRequests(['RIG.GET_PTT'=>'RIG.PTT_STATUS','TX.GET_QUEUE_DEPTH'=>'TX.QUEUE_DEPTH',
                        'TX.GET_TEXT'=>'TX.TEXT','STATION.GET_CONFIG'=>'STATION.CONFIG'], 'preflight', $now);
                }
            }
        }
        if ($this->controlJob === null) {
            return false;
        }
        if (!$endpointMatches && empty($this->controlJob['automatic'])) {
            $this->finishControl('Port changed; radio control cancelled', $now);
            return false;
        }
        $job = $this->controlJob;
        if (in_array($job['stage'], ['settle','settle_speed'], true)) {
            if ($now >= $job['deadline']) {
                $this->controlRequests($job['stage'] === 'settle' ? ['RIG.GET_FREQ'=>'RIG.FREQ'] : ['MODE.GET_SPEED'=>'MODE.SPEED'], 'verify', $now);
            }
            return true;
        }
        if (count($job['responses']) !== count($job['ids'])) {
            if ($now >= $job['deadline']) {
                $this->finishControl($this->driverName() . ' response timed out; operation not confirmed or unsupported', $now, true);
            }
            return $this->controlJob !== null;
        }
        $action = $job['command']['action'];
        $args = $job['command']['args'];
        $responses = $job['responses'];
        if ($job['stage'] === 'preflight') {
            // Revalidate permissions, endpoint, and settings immediately before a write.
            if (CM_FIDO_JS8_Radio_Control::authorize($job['request'], $this->number ?: (int) $this->port['portnum'], $saved, $now) !== $job['command']) {
                $this->finishControl('Authorization or settings changed; not sent', $now);
            } elseif ($this->modem?->pttMode() === 'vox' && $action === 'set_freq' && !isset($args['OFFSET'])) {
                $this->finishControl('JS8Modem external VOX has no CAT frequency control', $now);
            } elseif ($this->tuneUntil > 0 || $this->tuneStopPending) {
                $this->finishControl('Radio tuning active', $now);
            } elseif (($reason = $this->busyReason($responses, $now)) !== '') {
                $this->finishControl($this->driverName() . ' ' . $reason . ', command withheld', $now);
            } elseif ($action === 'resume') {
                if (!$this->saveRadioHold(false, false)) {
                    $this->finishControl('Could not persist release of transmit hold', $now);
                    return false;
                }
                $this->radioHold = false;
                $this->nextSend = max($this->nextSend, $now + 5);
                $this->finishControl('BBS transmit hold released; normal readiness checks still apply', $now);
            } elseif ($action === 'tune_on') {
                $config = $responses['STATION.CONFIG']['params'] ?? [];
                if ($this->listenOnly || $this->radioHold || $this->rxProtection->active($now) || $now < $this->nextSend
                    || ($config['TX_ENABLED'] ?? false) !== true || ($config['HB_TIMER_ACTIVE'] ?? true) !== false
                    || ($config['HBACK'] ?? true) !== false || ($config['AUTO_REPLY'] ?? true) !== false) {
                    $this->finishControl('TUNE blocked by transmit hold, receive protection, cooldown, Listen only or native automatic controls', $now);
                } else {
                    if (!$this->saveRadioHold(true, true, 'tuning', $now)) {
                        $this->finishControl('Cannot persist TUNE stop intent; not sent', $now);
                        return false;
                    }
                    $this->radioHold = true;
                    $this->cancelForHold($now);
                    $this->tuneUntil = $now + max(5, min(30, (int) ($saved['js8_tune_seconds'] ?? 20)));
                    $this->controlMutation('RIG.SET_TUNE', 'true', [], 'RIG.SET_TUNE', $now);
                }
            } elseif ($action === 'set_freq') {
                // SET_FREQ does not reliably return a correlated ACK. Verify with GET_FREQ after a short CAT settle.
                $this->controlJob['stage'] = 'settle';
                $this->controlJob['deadline'] = $now + 1;
                $this->write(self::command('RIG.SET_FREQ', '', ++$this->requestId, $args), $now);
                $this->dialPoll = $now + 2;
            } elseif ($action === 'set_speed' && $this->modem !== null) {
                // JS8Modem's mode mask belongs to RX. Keep it intact; the BBS
                // chooses the speed separately in each TX.SEND request.
                if ($this->modem->setTransmitSpeed($args['SPEED'])) {
                    $this->modeSpeed=$this->modem->transmitSpeed();
                    $this->modeTime=$now;
                    $this->finishControl('BBS TX speed selected: ' . [0=>'Normal (A)',1=>'Fast (B)',4=>'Slow (E)'][$this->modeSpeed]
                        . ' | RX modes: ' . implode(', ', $this->modem->receiveModes()), $now);
                } else {
                    $this->finishControl('TX speed not changed: JS8Modem unavailable or busy', $now);
                }
            } elseif ($action === 'set_speed') {
                // Some API versions return STATION.STATUS instead of MODE.SET_SPEED; verify separately.
                $this->controlJob['stage'] = 'settle_speed';
                $this->controlJob['deadline'] = $now + 1;
                $this->write(self::command('MODE.SET_SPEED', '', ++$this->requestId, $args), $now);
            } elseif ($action === 'set_filter') {
                $this->controlMutation('RX.SET_FILTER', '', $args, 'RX.FILTER', $now);
            } elseif ($action === 'filter_enabled') {
                $this->controlMutation('RX.SET_FILTER_ENABLED', $args['ENABLED'] ? 'true' : 'false', [], 'RX.SET_FILTER_ENABLED', $now);
            } elseif ($action === 'set_groups' || $action === 'add_group') {
                if ($action === 'add_group') {
                    $existing = CM_FIDO_JS8_Groups::subscriptions($responses['STATION.CONFIG']['params']['MY_GROUPS'] ?? null);
                    if ($existing === null) {
                        $this->finishControl('Cannot read current group subscriptions; no changes made', $now);
                        return false;
                    }
                    if (in_array($args['GROUP'], $existing, true)) {
                        $this->subscriptions = $existing;
                        $this->groupsTime = $now;
                        $this->finishControl('Already subscribed to ' . $args['GROUP'], $now);
                        return false;
                    }
                    if (count($existing) >= 16) {
                        $this->finishControl('Group limit reached; no changes made', $now);
                        return false;
                    }
                    $args = ['GROUPS'=>array_merge($existing, [$args['GROUP']])];
                    $this->controlJob['expectedGroups'] = $args['GROUPS'];
                }
                $this->subscriptions = null;
                $this->groupsTime = 0;
                $this->groupsPollId = 0;
                $this->groupsPoll = $now + 5;
                $this->controlMutation('STATION.SET_GROUPS', '', $args, 'STATION.SET_GROUPS', $now);
            }
            return true;
        }
        foreach ($responses as $response) {
            if (isset($response['params']['ERROR'])) {
                $this->finishControl('Modem refused: ' . self::monitorText($response['params']['ERROR'], 200), $now, true);
                return false;
            }
        }
        if ($action === 'tune_off') {
            $off = ($responses['RIG.SET_TUNE']['params']['value'] ?? null) === false;
            $this->tuneStopPending = !$off;
            if ($off) {
                $this->saveRadioHold(true, false);
                $this->nextSend = max($this->nextSend, $now + 30);
            }
            $this->finishControl($off ? 'TUNE OFF confirmed; BBS transmit hold remains until RIG RESUME' : 'TUNE OFF unconfirmed; stop will retry', $now);
            return false;
        }
        if ($action === 'tune_on') {
            $on = ($responses['RIG.SET_TUNE']['params']['value'] ?? null) === true;
            $this->finishControl($on ? 'TUNE ON confirmed; automatic stop in ' . max(0, $this->tuneUntil - $now)
                . ' seconds; BBS transmit hold active' : 'TUNE ON unconfirmed; timed stop remains armed', $now);
            return false;
        }
        if ($action === 'halt') {
            $this->finishControl('HALT API responded; BBS transmit hold active until RIG RESUME', $now);
            return false;
        }
        $details = [];
        if ($action === 'status') {
            $rig = $responses['RIG.PTT_STATUS']['params'] ?? [];
            if ($this->modem?->healthCapable()) {
                $sample = $this->modem->health();
                // A missing optional reply must not mask a newer offline or keyed observation.
                if (!$sample || ($sample['sampled_at'] ?? 0) < ($job['healthRequested'] ?? 0)) {
                    $details[] = $this->rigDescription($rig);
                    $details[] = 'Rig health refresh unavailable';
                } else {
                    if ($sample['online'] !== ($rig['ONLINE'] ?? null) || $sample['ptt'] !== ($rig['PTT'] ?? null)) {
                        $sample['ptt_confirmed'] = false;
                        $details[] = 'Rig readings differ or unconfirmed';
                    }
                    $details[] = CM_FIDO_JS8_Rig_Health::describe($sample, $now);
                }
            } else {
                $details[] = $this->rigDescription($rig);
                if ($this->modem !== null) $details[] = 'RIG.GET_HEALTH not advertised';
            }
            if (($policyBlock = $this->voxPolicyBlock()) !== '') $details[] = $policyBlock;
            $modem = $responses['STATION.CALLSIGN']['value'] ?? '';
            $config = $responses['STATION.CONFIG']['params'] ?? [];
            $details[] = CM_FIDO_JS8_Response_Ownership::status($saved, $this->localCall,
                is_string($modem) ? $modem : '', is_array($config) ? $config : []);
            $policy = $saved['js8_relay'] ?? [];
            $details[] = 'Group mail ' . (!empty($saved['js8_group_mail']['enabled']) && !empty($saved['js8_mail']) ? 'ON' : 'OFF')
                . ' | blog redistribution ' . ($saved['js8_repost']['mode'] ?? 'off');
            $details[] = 'Cross-callsign origination ' . (!empty($saved['js8_origin']['enabled']) ? 'ON' : 'OFF');
            $details[] = 'Relay via ' . (!empty($policy['via']) ? 'ON' : 'OFF')
                . ' | inbound ' . (!empty($policy['forward']) ? 'FORWARD' : (!empty($policy['from']) ? 'OBSERVE' : 'OFF'))
                . ' | SEND ' . (!empty($policy['automatic']) ? 'AUTO' : 'OFF')
                . ' | queue mail ' . (!empty($policy['store']) ? 'ON' : 'OFF')
                . ' | hold inbound mail ' . (!empty($policy['delayed']) ? 'ON' : 'OFF')
                . ' | return ACK ' . (!empty($policy['return_ack']) ? 'ON' : 'OFF');
            $details[] = 'Queue hold ' . ($this->queueHeld ? 'ON' : 'OFF') . ' | BBS hold ' . ($this->radioHold ? 'ON (' . $this->holdDescription() . ')' : 'OFF') . ' | RX protection ' . $this->rxProtection->status($now);
        }
        $mismatch = false;
        if (in_array($action, ['set_groups','add_group'], true)) {
            $expected = $job['expectedGroups'] ?? $args['GROUPS'] ?? [];
            $actual = CM_FIDO_JS8_Groups::subscriptions($responses['STATION.SET_GROUPS']['params']['GROUPS'] ?? null);
            $match = $actual !== null && count($actual) === count($expected) && !array_diff($expected,$actual);
            $this->subscriptions = $actual;
            $this->groupsTime = $now;
            $this->finishControl($match ? 'STATION.SET_GROUPS subscriptions confirmed: ' . implode(' ', $actual)
                : 'STATION.SET_GROUPS subscriptions unconfirmed or differ; refresh GROUPS', $now, !$match);
            return false;
        }
        if ($this->modem === null && isset($responses['STATION.CONFIG'])) {
            $this->subscriptions = CM_FIDO_JS8_Groups::subscriptions($responses['STATION.CONFIG']['params']['MY_GROUPS'] ?? null);
            $this->groupsTime = $now;
        }
        foreach ($responses as $type=>$response) {
            $params = $response['params'] ?? [];
            unset($params['_ID'], $params['MESSAGE']);
            if ($action === 'status' && $this->modem?->healthCapable() && in_array($type, ['RIG.FREQ','RIG.PTT_STATUS'], true)) {
                // The legacy status response cannot distinguish pending release from confirmed off.
                unset($params['PTT']);
            }
            if ($type === 'RIG.FREQ' && is_int($params['DIAL'] ?? null) && $params['DIAL'] > 0) {
                if ($this->dial !== $params['DIAL']) { $this->heartbeatOffsets = []; }
                $this->dial = $params['DIAL'];
                $this->offset = is_int($params['OFFSET'] ?? null) ? $params['OFFSET'] : null;
                $this->dialTime = $now;
                $details[] = CM_FIDO_JS8_Received::band($this->dial) . ' ' . sprintf('%.6f MHz', $this->dial / 1000000)
                    . ' offset ' . ($this->offset ?? '?') . ' Hz';
            }
            if ($action === 'set_freq' || $action === 'set_speed' || $action === 'set_filter' || $action === 'filter_enabled' || $action === 'set_groups') {
                foreach ($args as $key=>$value) {
                    if (($params[$key] ?? null) !== $value) {
                        $details[] = $key . ' differs from requested value';
                        $mismatch = true;
                    }
                }
            }
            $details[] = $type . ' ' . wp_json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $this->finishControl(implode(' | ', $details), $now, $mismatch);
        return false;
    }

    /** Keep one heartbeat due until it is submitted, cancelled or expires. Never catch up in bursts. */
    private function finishHeartbeat(int $now): void
    {
        if ($this->interval > 0 && (($this->pendingHeartbeat['kind'] ?? '') === 'scheduled'
            || $now >= $this->nextHeartbeat)) {
            $this->nextHeartbeat = $now + $this->interval * 60;
        }
        $this->pendingHeartbeat = null;
    }

    private function deferHeartbeat(string $reason, int $now, int $retryAt = 0): void
    {
        if ($this->pendingHeartbeat === null) {
            return;
        }
        if ($this->pendingHeartbeat['reason'] !== $reason) {
            $this->record('TX skipped: heartbeat ' . $reason . '; will retry', $now);
            $this->pendingHeartbeat['reason'] = $reason;
        }
        $this->pendingHeartbeat['retry_at'] = max($now + self::HB_RETRY_SECONDS, $retryAt);
    }

    private function cancelHeartbeat(string $reason, int $now): void
    {
        $this->record('TX skipped: heartbeat ' . $reason . '; not retrying', $now);
        $this->finishHeartbeat($now);
    }

    public function heartbeatTick(int $now, array $saved, bool $manual, ?array $radioCommand = null, bool $settingsValid = true): void
    {
        $this->observeHeartbeatTx('', [], $now);
        CM_FIDO_JS8_Relay_Ledger::sweep($now);
        $this->rxProtection->configure($saved);
        $this->logRxProtection($now);
        $endpointMatches = ($saved['driver'] ?? '') === ($this->port['driver'] ?? 'js8') && !empty($saved['enabled'])
            && ($saved['host'] ?? null) === $this->port['host'] && ($saved['tcpport'] ?? null) === $this->port['tcpport']
            && ($saved['channel'] ?? 0) === ($this->port['channel'] ?? 0);
        $this->endpointEnabled = $settingsValid && $endpointMatches;
        if (!$this->endpointEnabled) {
            $this->cancelConnect();
            if (is_resource($this->socket)) { $this->disconnect($now); }
        }
        // Readiness is transient. Only confirmed administrative changes revoke relay work.
        $endpointMatches = $this->endpointEnabled && ($this->modem === null || $this->modem->ready());
        if ($this->modem !== null) {
            $this->subscriptions = $endpointMatches ? CM_FIDO_JS8_Groups::subscriptions($saved['js8_modem_groups'] ?? []) : null;
            if ($this->subscriptions !== null && count($this->subscriptions) > 16) { $this->subscriptions = null; }
            $this->groupsTime = $this->subscriptions === null ? 0 : $now;
        }
        $this->archive->configure($endpointMatches ? $saved : [], $now, $this->localCall);
        if ($endpointMatches) { $this->port['js8_history_hours'] = $saved['js8_history_hours'] ?? 24; }
        if ($endpointMatches && is_resource($this->socket) && $now >= $this->dialPoll) {
            $this->dialPoll = $now + 15;
            $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
            $this->dialPollId = ++$this->requestId;
            $this->write(self::command('RIG.GET_FREQ', '', $this->dialPollId), $now);
            $this->modePollId = ++$this->requestId;
            $this->write(self::command('MODE.GET_SPEED', '', $this->modePollId), $now);
        }
        if ($endpointMatches && is_resource($this->socket) && $this->controlJob === null && $now >= $this->groupsPoll) {
            $this->groupsPoll = $now + 30;
            $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
            $this->groupsPollId = ++$this->requestId;
            $poll = self::command('STATION.GET_CONFIG', '', $this->groupsPollId);
            // Keep station data available even on listen-only ports, independently of TX preflight.
            $this->stationPollIds = $this->stationFields = [];
            foreach (['CALLSIGN', 'GRID', 'INFO', 'STATUS'] as $field) {
                $this->stationPollIds['STATION.' . $field] = ++$this->requestId;
                $poll .= self::command('STATION.GET_' . $field, '', $this->requestId);
            }
            $this->write($poll, $now);
        }
        $this->listenOnly = !$endpointMatches || (bool) ($saved['listen_only'] ?? true) || !$this->supportsTransmit();
        $this->microblogGroup = $endpointMatches && !empty($saved['microblog_area_enabled']) && !empty($saved['js8_microblog_receive'])
            && is_string($saved['js8_microblog_group'] ?? CM_FIDO_JS8_Microblog::GROUP)
            ? CM_FIDO_JS8_Microblog::group($saved['js8_microblog_group'] ?? CM_FIDO_JS8_Microblog::GROUP) : null;
        $prior = $this->serviceCard['js8_relay'] ?? $this->port['js8_relay'] ?? [];
        if ($settingsValid && !empty($prior['forward']) && (!$this->endpointEnabled || !empty($saved['listen_only']) || empty($saved['js8_relay']['forward']))) {
            CM_FIDO_JS8_Relay_Ledger::discard($this->number, false, $now);
        } elseif ($settingsValid && !empty($prior['return_ack']) && empty($saved['js8_relay']['return_ack'])) {
            CM_FIDO_JS8_Relay_Ledger::discard($this->number, true, $now);
        }
        $this->serviceCard = $endpointMatches ? $saved : [];
        $auto = CM_FIDO_JS8_Allcall::enabled($saved);
        $readyAllcall = $this->readyAllcall($this->serviceCard, $now);
        if (!$auto) {
            $this->reply = $this->query = $this->blogQuery = $this->mailQuery = $this->pickup = $this->pendingRepost = null;
            if (($this->pendingHeartbeat['kind'] ?? '') === 'scheduled') $this->pendingHeartbeat = null;
            if ($this->job && self::automaticJob($this->job)) {
                if (!empty($this->job['allcall'])) $this->allcallLog('suppressed', 'AUTO disabled', $now);
                $this->job = null;
            }
        }
        $mailEnabled = $endpointMatches && !empty($saved['js8_mail'])
            && ($saved['station_query_callsign'] ?? '') === $this->localCall;
        $this->mailEnabled = $mailEnabled;
        $this->guestDays = max(1, min(30, (int) ($saved['js8_guest_days'] ?? 7)));
        $this->guestLimit = max(1, min(100, (int) ($saved['js8_guest_limit'] ?? 20)));
        // Keep receiving mail regardless of who answers. Never queue a native-owned ACK.
        $mode = CM_FIDO_JS8_Response_Ownership::mode($saved);
        $this->mailAck = $auto && $mailEnabled && !empty($saved['js8_mail_ack']) && !$this->listenOnly
            && ($mode === 'conservative' || ($mode === 'bbs' && CM_FIDO_JS8_Response_Ownership::confirmed($saved)));
        if (!$mailEnabled || $this->listenOnly || ($this->mailQuery['expires'] ?? 0) < $now) {
            $this->mailQuery = null;
        }
        if ($mailEnabled && is_resource($this->socket) && $now >= $this->mailPoll) {
            $this->mailPoll = $now + 15;
            $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
            $this->mailPollId = ++$this->requestId;
            $this->write(self::command('STATION.GET_CALLSIGN', '', $this->mailPollId), $now);
        }
        $this->autoQueries = $auto && !$this->listenOnly && !empty($saved['js8_auto_query_reply']);
        $this->autoWeather = $auto && !$this->listenOnly && !empty($saved['js8_weather_reply']);
        $this->autoPickup = $auto && !$this->listenOnly && !empty($saved['js8_auto_pickup'])
            && ($saved['station_query_callsign'] ?? '') === $this->localCall;
        if (!$this->autoPickup || ($this->pickup['expires'] ?? 0) < $now) {
            $this->pickup = null;
        }
        if ($this->pickupAwaiting !== null && $now - $this->pickupAwaiting['observed_at'] > 180) {
            $this->pickupAwaiting = null;
        }
        $queryAllowed = match ($this->query['command'] ?? '') {
            'WX?' => $this->autoWeather,
            'BULL' => !$this->listenOnly,
            'GAME' => $this->autoQueries && CM_FIDO_Fleet::radioEnabled(),
            default => $this->autoQueries,
        };
        if (isset($this->query['group']) && !$this->modemGroupQueryAllowed(
            $this->query['group'], $this->query['command'], $now)) { $queryAllowed = false; }
        if (!$queryAllowed || ($this->query['expires'] ?? 0) < $now) {
            $this->query = null;
        }
        if ($this->pendingRepost && ($this->listenOnly || $this->radioHold || $this->pendingRepost['expires'] < $now
            || ($saved['js8_repost']['mode'] ?? '') !== 'auto' || $this->microblogGroup !== $this->pendingRepost['destination']
            || CM_FIDO_JS8_Microblog::held($this->number))) {
            $this->pendingRepost = null;
        }
        if ($this->blogQuery !== null && ($this->listenOnly || ($this->blogQuery['expires'] ?? 0) < $now
            || !CM_FIDO_JS8_Microblog::replyAllowed($saved, $this->number, $this->blogQuery, $this->localCall))) {
            $this->blogQuery = null;
        }
        if ($this->outboundQuery !== null && !$this->listenOnly && $this->rxProtection->active($now)) {
            $this->deferCaller($this->outboundQuery, $now);
        }
        if ($this->outboundQuery !== null && ($this->listenOnly || !is_resource($this->socket)
            || $this->outboundQuery['endpoint'] !== CM_FIDO_RF_Beacon::endpoint($saved)
            || $this->outboundQuery['expires'] < $now)) {
            CM_FIDO_JS8_Queries::observe($this->outboundQuery, 'skipped', $now, 'expired_or_port_unavailable');
            $this->outboundQuery = null;
            $this->record('TX skipped: caller station query expired or port unavailable', $now);
        }
        $interval = !$auto || $this->listenOnly ? 0 : max(0, min(1440, (int) ($saved['js8_heartbeat_interval'] ?? 0)));
        if ($interval !== $this->interval) {
            // Changing or disabling the schedule invalidates an old scheduled request.
            if (($this->pendingHeartbeat['kind'] ?? '') === 'scheduled') {
                $this->cancelHeartbeat('schedule changed', $now);
                if (($this->job['kind'] ?? '') === 'scheduled') {
                    $this->job = null;
                }
            }
            $this->interval = $interval;
            $this->nextHeartbeat = $now + $interval * 60;
        }
        $this->queueHeld = CM_FIDO_JS8_Tx_Queue::held($this->number);
        $controlBusy = $this->radioControlTick($now, $saved, $endpointMatches, $radioCommand);
        $this->recoveryTick($now, $saved, $endpointMatches);
        $this->reportRecoveryStatus($now);
        if (!empty($this->reply['retries']) && $this->reply['expires'] < $now) {
            $this->record('TX skipped: ' . $this->driverName() . ' heartbeat reply expired', $now);
        }
        if ($this->listenOnly || empty($saved['js8_auto_reply']) || ($this->reply['expires'] ?? 0) < $now) {
            $this->reply = null;
        }
        if ($this->listenOnly) {
            CM_FIDO_JS8_Queries::observe($this->job ?? [], 'skipped', $now);
            $this->job = $this->reply = null;
            if ($manual || $this->pendingHeartbeat !== null) {
                $this->cancelHeartbeat('port disabled, changed or listen only', $now);
            }
            return;
        }

        // Hold both heartbeat kinds until every active direct ACK window closes.
        $ackDeadline = 0;
        $heartbeatDue = $this->pendingHeartbeat !== null || $this->reply !== null || ($this->job['kind'] ?? '') === 'reply'
            || $manual || ($interval > 0 && $now >= $this->nextHeartbeat);
        if ($heartbeatDue) {
            $ackDeadline = CM_FIDO_JS8_Relay_Outbox::pendingAckDeadline(
                $this->number, CM_FIDO_RF_Beacon::endpoint($this->port + ['channel'=>0]), $now);
            if ($this->pendingHeartbeat !== null && ($ackDeadline === null || $ackDeadline > $now)) {
                $this->pendingHeartbeat['expires'] = max($this->pendingHeartbeat['expires'],
                    ($ackDeadline ?? $now) + self::HB_RETRY_WINDOW);
            }
            if ($this->reply !== null && empty($this->reply['retries']) && ($ackDeadline === null || $ackDeadline > $now)) {
                $this->reply['expires'] = max($this->reply['expires'], ($ackDeadline ?? $now) + 20);
            }
        }
        if ($this->pendingHeartbeat !== null && $now >= $this->pendingHeartbeat['expires']) {
            $this->cancelHeartbeat('retry window expired', $now);
            if (in_array($this->job['kind'] ?? '', ['manual', 'scheduled'], true)) {
                $this->job = null;
            }
        }
        $scheduled = $interval > 0 && $now >= $this->nextHeartbeat;
        if (($manual || $scheduled) && $this->pendingHeartbeat === null) {
            $this->pendingHeartbeat = ['kind' => $manual ? 'manual' : 'scheduled',
                'queued'=>$now, 'expires' => $now + self::HB_RETRY_WINDOW, 'retry_at' => $now, 'reason' => ''];
        }
        if (!is_resource($this->socket)) {
            CM_FIDO_JS8_Queries::observe($this->job ?? [], 'skipped', $now);
            $this->job = $this->reply = null;
            $this->deferHeartbeat($this->driverName() . ' disconnected', $now);
            return;
        }

        // Discard any stale preflight responses. Resume always starts fresh.
        if ($this->queueHeld) {
            if ($this->job !== null) {
                $this->returnToQueue($this->job, $now, true);
                $this->job = null;
            }
            return;
        }
        if ($controlBusy || $this->radioHold || $this->tuneUntil > 0 || $this->tuneStopPending) {
            if ($this->pendingHeartbeat !== null && $now >= $this->pendingHeartbeat['retry_at']) {
                $this->deferHeartbeat($this->radioHold ? 'transmit hold: ' . $this->holdDescription() : 'radio control in progress', $now);
            }
            return;
        }

        if ($this->job !== null) {
            if (in_array($this->job['kind'] ?? '', ['manual','scheduled','reply'], true)
                && ($ackDeadline === null || $ackDeadline > $now)) {
                if ($this->job['kind'] === 'reply') {
                    if (empty($this->job['retries'])) $this->job['expires'] = max($this->job['expires'], ($ackDeadline ?? $now) + 20);
                    unset($this->job['kind']);
                    $this->reply ??= $this->job;
                    $this->job = null;
                    return;
                }
                $this->deferHeartbeat($ackDeadline === null ? 'ACK tracking unavailable' : 'ACK observation active', $now);
                $this->job = null;
                return;
            }
            // The RX guard must be rechecked after the preflight has begun.
            if (!$this->rxJobAllowed($this->job, $now)) {
                $this->returnToQueue($this->job, $now);
                $this->job = null;
                return;
            }
            if (count($this->checks) === count($this->preflightIds)) {
                $this->completeHeartbeat($now, $saved);
            } elseif ($now >= $this->deadline) {
                $missing = array_diff(array_keys($this->preflightIds), array_keys($this->checks));
                if (!empty($this->job['allcall'])) $this->allcallLog('suppressed', $this->job['call'] . ' preflight timeout', $now);
                CM_FIDO_JS8_Queries::observe($this->job, 'skipped', $now, 'preflight_timeout');
                $reason = $this->driverName() . ' readiness check timed out waiting for ' . implode(', ', $missing);
                if (in_array($this->job['kind'], ['manual', 'scheduled'], true)) {
                    $this->deferHeartbeat($reason, $now);
                } elseif ($this->job['kind'] === 'reply') {
                    $this->retryReply($this->job, $reason, $now);
                } else {
                    $this->record('TX skipped: ' . $reason, $now);
                }
                $this->job = null;
            }
            return;
        }

        $heartbeat = $this->pendingHeartbeat !== null && $now >= $this->pendingHeartbeat['retry_at'];
        if ($heartbeat && ($ackDeadline === null || $ackDeadline > $now)) {
            $this->deferHeartbeat($ackDeadline === null ? 'ACK tracking unavailable' : 'ACK observation active', $now);
            $heartbeat = false;
        }
        $protected = $this->rxProtection->active($now);
        $peer = $this->rxProtection->replyPeer($now);
        if ($protected && $heartbeat) {
            $this->deferHeartbeat('directed receive protection active', $now);
            $heartbeat = false;
        }
        $ack = (!$protected || $peer !== '') && $this->mailAck && $now >= $this->ackRecheck && $this->mailCall === $this->localCall && !$this->busy && $now >= $this->nextSend
            ? CM_FIDO_JS8_Mail::pendingAck($this->number, $this->localCall, $now, $protected ? $peer : '') : 0;
        if ($this->busy || ($this->modem!==null && $this->modem->busy()) || $now < $this->nextSend) {
            if ($heartbeat) {
                if ($this->busy || $this->modem?->busy()) {
                    $this->deferHeartbeat($this->modem ? 'JS8Modem transmission active or pending' : 'JS8Call busy (PTT active)', $now);
                } else {
                    $this->deferHeartbeat('recent TX request (cooldown)', $now, $this->nextSend);
                }
            }
            return;
        }
        $readyBlogQuery = ($this->blogQuery['not_before'] ?? 0) <= $now ? $this->blogQuery : null;
        $readyQuery = $this->query ?? $readyBlogQuery;
        if ($protected) {
            // During protection only a response to the sole, fully decoded peer is eligible.
            $candidate = $peer !== '' && ($this->mailQuery['from'] ?? '') === $peer
                ? ['kind' => 'mail-query', 'mail' => $this->mailQuery]
                : ($ack > 0 ? ['kind' => 'mail-ack', 'id' => $ack, 'call' => $peer]
                    : ($peer !== '' && ($this->query['call'] ?? '') === $peer ? $this->query
                        : ($peer !== '' && ($readyBlogQuery['call'] ?? '') === $peer ? $readyBlogQuery : null)));
            if ($candidate === null) {
                return;
            }
            ++$this->foregroundTurns;
        } else {
            // Reserve a turn for due forwarding work even during continuous caller activity.
            $candidate = $this->foregroundTurns >= 3 ? $this->backgroundJob($saved, $now) : null;
            if ($candidate === null) {
                $candidate = $this->mailQuery !== null ? ['kind'=>'mail-query', 'mail'=>$this->mailQuery]
                    : ($ack ? ['kind'=>'mail-ack', 'id'=>$ack] : $this->pickup);
                $candidate ??= $this->outboundQuery ?? $readyQuery ?? $readyAllcall
                    ?? ($this->reply !== null && ($this->reply['retry_at'] ?? 0) <= $now && $ackDeadline !== null && $ackDeadline <= $now ? ['kind'=>'reply'] + $this->reply : null);
                if ($candidate !== null) {
                    ++$this->foregroundTurns;
                } else {
                    $candidate = $this->backgroundJob($saved, $now);
                }
            }
            if ($candidate === null && $heartbeat) {
                $candidate = ['kind'=>$this->pendingHeartbeat['kind']];
            }
            if ($candidate === null) {
                return;
            }
        }
        $this->job = $candidate;
        if (!empty($this->job['allcall'])) {
            unset($this->allcallQueue[$this->job['call']]);
        } elseif ($this->job['kind'] === 'mail-query') {
            $this->mailQuery = null;
        } elseif ($this->job['kind'] === 'reply') {
            $this->reply = null;
        } elseif ($this->job['kind'] === 'station-query' && empty($this->job['automatic'])) {
            $this->outboundQuery = null;
        } elseif ($this->job['kind'] === 'auto-pickup') {
            $this->pickup = null;
        } elseif ($this->job['kind'] === 'query') {
            if ($this->job['command'] === 'BLOG') {
                $this->blogQuery = null;
            } else {
                $this->query = null;
            }
        }
        $this->checks = [];
        $this->preflightIds = [];
        $this->requestId = max($this->requestId, (int) (microtime(true) * 1000));
        $this->deadline = $now + 5;
        $commands = '';
        $preflight = self::PREFLIGHT + $this->voxProbe();
        if (!empty($this->job['allcall']) || !empty($this->job['cross']) || !empty($this->job['automatic']) || $this->job['kind'] === 'relay' || ($this->job['kind'] === 'station-query' && str_starts_with($this->job['command'], '>'))) {
            $preflight['RIG.GET_FREQ'] = 'RIG.FREQ';
        }
        if ($this->job['kind'] === 'query') {
            $preflight += match ($this->job['command']) {
                'INFO?' => ['STATION.GET_INFO' => 'STATION.INFO'],
                'STATUS?' => ['STATION.GET_STATUS' => 'STATION.STATUS'],
                default => [],
            };
        }
        foreach ($preflight as $command => $response) {
            // JS8Call removes the pending TCP request when its first response is sent.
            $this->preflightIds[$response] = ++$this->requestId;
            $commands .= self::command($command, '', $this->requestId);
        }
        $this->write($commands, $now);
    }

    private static function automaticJob(array $job): bool
    {
        return !in_array($job['kind'], ['manual','station-query'], true) || !empty($job['automatic']);
    }

    private function backgroundJob(array $saved, int $now): ?array
    {
        $policy = $saved['js8_relay'] ?? [];
        if (!CM_FIDO_JS8_Allcall::enabled($saved)) return null;
        for ($i = 0; $i < 3; ++$i) {
            $lane = ($this->nextBackground + $i) % 3;
            $candidate = null;
            if ($lane === 0 && $now >= $this->relayPoll && !empty($policy['forward'])) {
                $this->relayPoll = $now + 3;
                $candidate = CM_FIDO_JS8_Relay_Ledger::next($this->number, $now);
                if (!empty($candidate['record']['stored']) && $candidate['record']['stage'] === 'waiting') {
                    $candidate += ['delayed'=>true, 'retry_delay'=>60 * $policy['retry_minutes'],
                        'max_attempts'=>$policy['attempts'], 'return_seconds'=>3600 * $policy['returns'],
                        'duplicate_seconds'=>3600 * $policy['duplicates'], 'message_seconds'=>60 * $policy['text_minutes']];
                }
            } elseif ($lane === 1 && $now >= $this->routingPoll && !empty($policy['automatic'])) {
                $this->routingPoll = $now + 5;
                $candidate = CM_FIDO_JS8_Relay_Outbox::next($this->number, $now);
                if ($candidate) {
                    $candidate['max_attempts'] = $policy['attempts'];
                    $candidate['retry_delay'] = $candidate['stored'] ? 60 * $policy['retry_minutes'] : 15;
                }
            } elseif ($lane === 2 && $this->pendingRepost && $this->pendingRepost['due'] <= $now) {
                $candidate = $this->pendingRepost;
                $this->pendingRepost = null;
            }
            if ($candidate !== null) {
                $this->nextBackground = ($lane + 1) % 3;
                $this->foregroundTurns = 0;
                return $candidate;
            }
        }
        return null;
    }

    private function logRxProtection(int $now): void
    {
        $active = $this->rxProtection->active($now);
        $status = $this->rxProtection->status($now);
        // Only log start/end or changed peers (not the countdown each tick).
        $peers = explode(' (', $status, 2)[0];
        if ($active !== $this->rxWasActive || ($active && $peers !== $this->rxStatus)) {
            $this->record($active ? 'RX protection ' . ($this->rxWasActive ? 'updated: ' : 'started: ') . $status
                : 'RX protection ended', $now);
        }
        $this->rxWasActive = $active;
        $this->rxStatus = $peers;
    }

    private function deferCaller(array &$job, int $now): void
    {
        if (($job['expires'] ?? 0) < $now) {
            return;
        }
        if (!isset($job['rx_deadline'])) {
            $job['rx_deadline'] = $job['expires'] + 600;
            $this->record('TX deferred: caller transmission, directed receive protection active', $now);
            CM_FIDO_JS8_Queries::observe($job, 'deferred', $now, 'directed_receive_protection');
        }
        $job['expires'] = min($job['rx_deadline'], max($job['expires'], $now + 45));
        if (isset($job['relay_number']) && empty($job['relay_extended'])) {
            $job['relay_extended'] = true;
            CM_FIDO_JS8_Relay_Outbox::update($job['id'], 'WAITING_RADIO', $now, 'receive_protection', $job['rx_deadline']);
        }
    }

    private function rxJobAllowed(array $job, int $now): bool
    {
        if (!$this->rxProtection->active($now)) {
            return true;
        }
        if (!empty($job['allcall'])) return false;
        $peer = $this->rxProtection->replyPeer($now);
        return $peer !== '' && match ($job['kind'] ?? '') {
            'query', 'mail-ack' => ($job['call'] ?? '') === $peer,
            'mail-query' => ($job['mail']['from'] ?? '') === $peer,
            default => false,
        };
    }

    private function returnToQueue(array $job, int $now, bool $hold = false): void
    {
        if (!empty($job['allcall'])) {
            $this->allcallQueue[$job['call']] = $job;
            return;
        }
        switch ($job['kind']) {
            case 'manual':
            case 'scheduled':
                if (!$hold) {
                    $this->deferHeartbeat('directed receive protection active', $now);
                }
                break;
            case 'blog-repost':
                $this->pendingRepost ??= $job;
                break;
            case 'station-query':
                if (!empty($job['automatic'])) {
                    break; // Still durable and unclaimed.
                }
                if (!$hold) {
                    $this->deferCaller($job, $now);
                }
                $this->outboundQuery = $job;
                break;
            case 'query':
                if ($job['command'] === 'BLOG') {
                    $this->blogQuery ??= $job;
                } else {
                    $this->query ??= $job;
                }
                break;
            case 'reply':
                $this->reply ??= $job;
                break;
            case 'auto-pickup':
                $this->pickup ??= $job;
                break;
            case 'mail-query':
                $this->mailQuery ??= $job['mail'];
                break;
            // ACK is still unclaimed in the database.
        }
    }

    private function routingLinks(array $card, int $dial, int $now): array
    {
        return CM_FIDO_JS8_Routing::links($this->localCall, $dial, $now - CM_FIDO_JS8_Routing::age($card), $now,
            $this->hearing, array_merge($this->receivedStations, $this->activityHistory), CM_FIDO_JS8_Routing::cached($this->localCall));
    }

    private function completeHeartbeat(int $now, array $saved): void
    {
        $job = $this->job;
        $this->job = null;
        if (!$this->rxJobAllowed($job, $now)) {
            $this->returnToQueue($job, $now);
            return;
        }
        if (self::automaticJob($job) && !CM_FIDO_JS8_Allcall::enabled($saved)) {
            $this->record('TX skipped: AUTO off', $now);
            return;
        }
        if (!empty($job['allcall'])) {
            $dial = $this->checks['RIG.FREQ']['params']['DIAL'] ?? null;
            $why = $this->allcallBlock($job, $saved, $now);
            if ($why || !is_int($dial) || CM_FIDO_JS8_Received::band($dial) !== $job['band']) {
                $this->allcallLog('suppressed', $job['call'] . ' ' . ($why ?: 'band changed or unknown'), $now);
                return;
            }
        }
        $config = $this->checks['STATION.CONFIG']['params'] ?? [];
        $call = $this->checks['STATION.CALLSIGN']['value'] ?? '';
        $grid = $this->checks['STATION.GRID']['value'] ?? '';
        $heartbeat = in_array($job['kind'], ['manual', 'scheduled'], true);
        $isQuery = $job['kind'] === 'query';
        if ($isQuery && isset($job['group'])) {
            $groups = CM_FIDO_JS8_Groups::subscriptions($saved['js8_modem_groups'] ?? null);
            if (!$this->modemGroupQueryAllowed($job['group'], $job['command'], $now)
                || $groups === null || count($groups) > 16 || !in_array($job['group'], $groups, true)) {
                $this->record('TX skipped: JS8Modem group subscription changed', $now);
                return;
            }
        }
        $callerQuery = $job['kind'] === 'station-query';
        $autoRepost = $job['kind'] === 'blog-repost';
        $isPickup = $job['kind'] === 'auto-pickup';
        $mail = in_array($job['kind'], ['mail-query', 'mail-ack'], true);
        $heartbeatOfferId = 0;
        // Re-evaluate the latest saved policy against the correlated modem response.
        // WX and BULL are BBS extensions. A plain heartbeat reply remains independent.
        $relay = $job['kind'] === 'relay';
        $overlap = $relay || ($isQuery && !in_array($job['command'] ?? '', ['WX?', 'BULL'], true));
        $block = '';
        if ($mail || $overlap || $job['kind'] === 'reply') {
            $block = CM_FIDO_JS8_Response_Ownership::blockReason($saved, $this->localCall,
                is_string($call) ? $call : '', is_array($config) ? $config : []);
        }
        if ($mail && !$this->mailEnabled) {
            $block = 'JS8 mail disabled or configured station changed';
        }
        if (($mail || $overlap) && $block !== '') {
            if ($relay) {
                CM_FIDO_JS8_Relay_Ledger::claim($job, $now, false);
            }
            if ($mail) {
                CM_FIDO_JS8_Message_Log::job($this->number, $job, 'mail.skipped', $now, $block);
                if ($job['kind'] === 'mail-ack') {
                    // Leave the ACK unclaimed without monopolizing every preflight.
                    $this->ackRecheck = $now + 15;
                }
            }
            if (!empty($job['allcall'])) $this->allcallLog('suppressed', $job['call'] . ' ' . $block, $now);
            $this->record('TX skipped: ' . $block, $now);
            return;
        }
        if ($callerQuery && (!is_string($call) || $call !== $this->localCall
            || $call !== ($saved['station_query_callsign'] ?? '')
            || $job['endpoint'] !== CM_FIDO_RF_Beacon::endpoint($saved)
            || !CM_FIDO_JS8_Queries::authorized($job, $call, $now, $saved)
            || (!empty($job['blog_number']) && empty($job['repost']) && !CM_FIDO_JS8_Microblog::announcementAllowed($saved, $this->number,
                (int)$job['blog_number'], $call, $job['destination'], $job['command'])))) {
            CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, 'authorization_or_endpoint_changed');
            $this->record('TX skipped: caller transmission expired or authorization changed', $now);
            return;
        }
        if ($isPickup) {
            $owner = CM_FIDO_JS8_Mail::owner($this->localCall);
            if (!$this->autoPickup || $owner === 0 || $call !== $this->localCall || $job['expires'] < $now
                || get_transient($job['pickup_key']) !== false) {
                $this->record('TX skipped: automatic pickup unavailable or already requested', $now);
                return;
            }
            $job['user'] = $owner;
        }
        $canReply = !empty($job['allcall']) || match ($job['command'] ?? '') {
            'WX?' => $this->autoWeather,
            'BULL' => !$this->listenOnly,
            'GAME' => $this->autoQueries && !$this->listenOnly && CM_FIDO_Fleet::radioEnabled()
                && ($saved['station_query_callsign'] ?? '') === $this->localCall,
            'BLOG' => CM_FIDO_JS8_Microblog::replyAllowed($saved, $this->number, $job, $this->localCall),
            default => $this->autoQueries,
        };
        if ($isQuery && (!$canReply || $job['expires'] < $now || $call !== $this->localCall)) {
            $this->record('TX skipped: JS8 query disabled, expired or station callsign differs', $now);
            return;
        }
        if ($heartbeat) {
            if (($config['HB_TIMER_ACTIVE'] ?? true) !== false || ($config['HBACK'] ?? true) !== false) {
                $this->cancelHeartbeat($this->driverName() . ' native HB or HBACK controls enabled or unknown', $now);
                return;
            }
            if (($config['TX_ENABLED'] ?? false) !== true || ($config['CAN_HB'] ?? false) !== true) {
                $this->cancelHeartbeat($this->driverName() . (($config['TX_ENABLED'] ?? null) === true
                    ? ' heartbeat unavailable' : ' TX disabled or unavailable'), $now);
                return;
            }
            if (!is_string($call) || !preg_match('~\A[A-Z0-9]+(?:/[A-Z0-9]+){0,2}\z~D', $call)
                || !is_string($grid) || !preg_match('/\A[A-R]{2}[0-9]{2}/iD', $grid)) {
                $this->cancelHeartbeat($this->driverName() . ' callsign or grid invalid', $now);
                return;
            }
        }
        $reason = match (true) {
            ($config['HB_TIMER_ACTIVE'] ?? null) !== false => 'native heartbeat timer enabled or unknown',
            ($config['HBACK'] ?? null) !== false => 'native heartbeat acknowledgments enabled or unknown',
            ($config['TX_ENABLED'] ?? null) !== true => 'TX disabled or unavailable',
            ($heartbeat || $job['kind'] === 'reply') && ($config['CAN_HB'] ?? null) !== true => 'heartbeat unavailable',
            $this->voxPolicyBlock() !== '' => $this->voxPolicyBlock(),
            !is_string($call) || !preg_match('~\A[A-Z0-9]+(?:/[A-Z0-9]+){0,2}\z~D', $call) => 'invalid station callsign',
            default => '',
        };
        $transient = $reason === '';
        if ($transient) $reason = $this->busyReason($this->checks, $now);
        if ($reason !== '') {
            $description = $this->driverName() . ' ' . $reason;
            if ($heartbeat && !$transient) {
                $this->cancelHeartbeat($description, $now);
            } elseif ($heartbeat) {
                $this->deferHeartbeat($description, $now);
            } elseif ($job['kind'] === 'reply' && $transient && !empty($saved['js8_auto_reply'])
                && $job['call'] !== $call) {
                $this->retryReply($job, $description, $now);
            } else {
                if (!empty($job['allcall'])) $this->allcallLog('suppressed', $job['call'] . ' ' . $description, $now);
                CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, 'modem_busy_or_tx_unavailable');
                $this->record('TX skipped: ' . $description, $now);
            }
            return;
        }
        if ($heartbeat && $now < $this->nextSend) {
            $this->deferHeartbeat('recent TX request (cooldown)', $now, $this->nextSend);
            return;
        }
        if ($callerQuery && (!empty($job['web_direct']) || !empty($job['direct_request'])) && !CM_FIDO_JS8_Relay_Outbox::update(
            $job['id'], 'SUBMITTING', $now, '', $now + 180)) {
            CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, 'cancelled_or_tracking_unavailable');
            return;
        }
        if ($mail) {
            if ($job['kind'] === 'mail-ack') {
                $value = $this->mailAck ? CM_FIDO_JS8_Mail::claimAck($job['id'], $this->number, $call, $now) : '';
            } else {
                $value = $job['mail']['expires'] >= $now ? CM_FIDO_JS8_Mail::query($job['mail'], $now, $this->number) : '';
            }
            if ($value === '') {
                CM_FIDO_JS8_Message_Log::write($this->number, 'TX', 'mail.skipped', $now,
                    ['trace_id'=>$job['mail']['trace_id'] ?? '', 'mail_id'=>$job['id'] ?? '',
                     'origin'=>$job['kind'], 'reason'=>'ack_unavailable_or_query_expired']);
                return;
            }
            $type = 'TX.SEND_MESSAGE';
            $label = $value;
        } elseif ($job['kind'] === 'reply') {
            if (CM_FIDO_JS8_Response_Ownership::mode($saved) === 'bbs'
                && ($call !== $this->localCall || ($saved['station_query_callsign'] ?? '') !== $call)) {
                $this->record('TX skipped: heartbeat station callsign mismatch', $now);
                return;
            }
            if (empty($saved['js8_auto_reply']) || $job['expires'] < $now || $job['call'] === $call) {
                return;
            }
            $type = 'TX.SEND_MESSAGE';
            $value = sprintf('%s HEARTBEAT SNR %+03d', $job['call'], $job['snr']);
            // Preserve the ordinary HB reply if pickup is disabled, unavailable or fails.
            if ($this->mailEnabled && !empty($saved['js8_mail']) && $call === $this->localCall
                && ($saved['station_query_callsign'] ?? '') === $call && $block === '') {
                try {
                    $heartbeatOfferId = CM_FIDO_JS8_Mail::heartbeatOfferId($job['call'], $now, $this->number);
                } catch (Throwable $error) {
                    CM_FIDO_JS8_Message_Log::write($this->number, 'TX', 'hb.offer_lookup_failed', $now,
                        ['local'=>$call, 'to'=>$job['call'], 'reason'=>'mail_lookup_failed']);
                }
                if ($heartbeatOfferId > 0) {
                    $value .= ' MSG ID ' . $heartbeatOfferId;
                }
            }
            $label = $value;
            $this->nextReply = $now + 60;
            $this->reply = null;
        } elseif ($relay) {
            $type = 'TX.SEND_MESSAGE';
            $row = $job['record'];
            $dial = $this->checks['RIG.FREQ']['params']['DIAL'] ?? null;
            $band = CM_FIDO_JS8_Received::band(is_int($dial) ? $dial : null);
            $reason = CM_FIDO_JS8_Relay::denied($saved, $row, 'from', !empty($job['delayed']) ? $row['band'] : $band);
            $returning = $row['stage'] === 'return_waiting';
            $valid = $reason === '' && !empty($saved['js8_relay']['forward'])
                && (!$returning || !empty($saved['js8_relay']['return_ack']))
                && $row['station'] === $call && $row['endpoint'] === CM_FIDO_RF_Beacon::endpoint($saved)
                && (!empty($job['delayed']) || $row['band'] === $band) && $row['port'] === $this->number
                && CM_FIDO_JS8_Relay::validPending($row);
            if ($valid && !empty($job['delayed'])) {
                $policy = $saved['js8_relay'];
                $valid = CM_FIDO_JS8_Routing::canStore($policy, $row)
                    && $row['time'] + $policy['store_hours'] * 3600 > $now && $row['attempts'] < $policy['attempts'];
                if ($valid && ($row['band'] !== $band || !isset($this->routingLinks($saved, $dial, $now)[$call][$job['destination']])
                    || CM_FIDO_JS8_Relay_Ledger::delayedLimit($saved, $now))) {
                    CM_FIDO_JS8_Relay_Ledger::delay($job, $now, false);
                    $this->record('JS8 stored relay waiting for band, two-way evidence or rate limit', $now);
                    return;
                }
            }
            if (!CM_FIDO_JS8_Relay_Ledger::claim($job, $now, $valid) || !$valid) {
                $this->record('TX skipped: JS8 relay ' . ($reason ?: 'stale, disabled or path changed'), $now);
                return;
            }
            $value = $row['pending'];
            $label = $call . ': ' . $value;
        } elseif ($autoRepost || $callerQuery || $isPickup) {
            if (($autoRepost || !empty($job['repost'])) && ($call !== $this->localCall
                || !CM_FIDO_JS8_Repost::claim($saved, $job, $call, $now))) {
                $this->record('TX skipped: microblog repost permission, identity, age, hold, duplicate or limit', $now);
                CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, 'repost_denied');
                return;
            }
            $type = 'TX.SEND_MESSAGE';
            $value = $job['destination'] . (str_starts_with($job['command'], '>') ? '' : ' ') . $job['command'];
            $label = $call . ': ' . $value;
        } elseif ($isQuery) {
            $type = 'TX.SEND_MESSAGE';
            $value = $this->queryResponse($job, $now, $saved);
            if ($value === '') {
                if (!empty($job['allcall'])) {
                    $reason = $job['command'] === 'QUERY MSGS' ? 'no eligible mail' : 'hearing expired';
                    $this->allcallLog('suppressed', $job['call'] . ' ' . $reason, $now);
                }
                return;
            }
            $label = $value;
        } else {
            if (($job['kind'] === 'scheduled' && $this->interval === 0) || !is_string($grid)
                || !preg_match('/\A[A-R]{2}[0-9]{2}/iD', $grid)) {
                $this->cancelHeartbeat('requires a ' . $this->driverName() . ' grid and an enabled schedule', $now);
                return;
            }
            $type = 'STATION.SEND_HB';
            $value = '';
            $label = $call . ': @HB HEARTBEAT ' . strtoupper(substr($grid, 0, 4));
        }
        if ($callerQuery && !empty($job['automatic'])) {
            $dial = $this->checks['RIG.FREQ']['params']['DIAL'] ?? null;
            $band = CM_FIDO_JS8_Received::band(is_int($dial) ? $dial : null);
            $policy = $saved['js8_relay'] ?? [];
            $direct = CM_FIDO_JS8_Relay::parse($call, $job['destination'], '>' . $job['command'], false);
            $reason = CM_FIDO_JS8_Relay::denied($saved, $direct, 'automatic', $band);
            if ($reason !== '' || $job['attempts'] >= $policy['attempts']
                || ($job['stored'] && (empty($policy['store']) || $now >= $job['queued'] + 3600 * $policy['queue_hours']))) {
                CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, $reason ?: 'routing_policy_changed');
                return;
            }
            if (!empty($job['cross'])) {
                $saved['js8_relay']['exclude_operator'] = CM_FIDO_JS8_Relay::base($job['operator']);
            }
            $choices = $band === 'unknown' ? [] : CM_FIDO_JS8_Routing::ranked($saved,
                $this->routingLinks($saved, $dial, $now), $call, $job['destination'], $job['command'], $band, $job['stored']);
            if (!$choices) {
                CM_FIDO_JS8_Relay_Outbox::defer($job, $now, 'no_eligible_two_way_path', false);
                return;
            }
            $route = $choices[0]['route'];
            if (CM_FIDO_JS8_Relay_Ledger::reserve($saved, $route, 'via', $band, $now, $job, true) === 'rate_limit') {
                CM_FIDO_JS8_Relay_Outbox::defer($job, $now, 'rate_limit', false);
                return;
            }
            $job['destination'] = $route['peer'];
            $job['command'] = $choices[0]['command'];
            $value = $job['destination'] . ($choices[0]['hops'] ? '' : ' ') . $job['command'];
            $label = $call . ': ' . $value;
        }
        if ($callerQuery && (!empty($job['cross']) || !empty($job['automatic']) || str_starts_with($job['command'], '>'))) {
            $dial = $this->checks['RIG.FREQ']['params']['DIAL'] ?? null;
            $band = CM_FIDO_JS8_Received::band(is_int($dial) ? $dial : null);
            if (empty($job['automatic'])) {
                $manual = str_starts_with($job['command'], '>');
                $route = CM_FIDO_JS8_Relay::parse($call, $job['destination'], $manual ? $job['command'] : '>' . $job['command'], false);
                $reason = $manual ? CM_FIDO_JS8_Relay::denied($saved, $route, 'via', $band) : '';
                if (!$route || $band === 'unknown') {
                    $reason = 'invalid_path_or_band';
                }
            }
            if (!empty($job['cross']) && (in_array($job['operator'], $route['path'] ?? [], true)
                || strlen($value) > 512)) {
                $reason = 'originator_loop_or_length';
            }
            $minutes = $saved['js8_relay'][in_array($route['kind'] ?? '', ['query','pickup'], true) ? 'query_minutes' : 'text_minutes'] ?? 0;
            if ($reason === '' && (!isset($job['relay_number']) || !CM_FIDO_JS8_Relay_Outbox::update(
                $job['id'], 'SUBMITTING', $now, '', $now + $minutes * 60, $route['path']))) {
                $reason = 'cancelled_or_tracking_unavailable';
            }
            if ($reason === '') {
                $reason = CM_FIDO_JS8_Relay_Ledger::reserve($saved, $route, 'via', $band, $now, $job);
            }
            if ($reason !== '') {
                CM_FIDO_JS8_Queries::observe($job, 'skipped', $now, $reason);
                $this->record('TX skipped: JS8 relay ' . $reason, $now);
                return;
            }
        }
        $id = ++$this->requestId;
        $archive = ['local' => $call, 'from' => $call, 'to' => $job['destination'] ?? $job['call'] ?? ($type === 'STATION.SEND_HB' ? '@HB' : ''),
            'mode' => 'JS8', 'text' => $type === 'STATION.SEND_HB' ? $label : $value,
            'origin' => $job['kind'], 'operator' => $job['operator'] ?? '', 'request_id' => $id,
            'status' => 'requested_unconfirmed'];
        if ($callerQuery && isset($job['relay_number'])) {
            $archive['transaction_id'] = $job['relay_number'];
            $archive['route'] = implode('>', $route['path'] ?? [$call, $job['destination']]);
            $archive['trace_id'] = $job['id'];
        }
        if ($this->dial !== null && $now - $this->dialTime <= 45) {
            $archive['dial'] = $this->dial;
            $archive['dial_source'] = 'recent_correlated_poll';
        }
        // Another BBS submission invalidates any unresolved HB attribution.
        if ($this->observedHeartbeat !== null) {
            $this->record('HB observation superseded (RF unconfirmed): ' . $this->observedHeartbeat['label'], $now);
            $this->observedHeartbeat = null;
        }
        // A write failure can be partial: never automatically repeat an attempted RF submission.
        if ($heartbeat) {
            $this->finishHeartbeat($now);
        }
        $this->finishMessageLogTx('tx.superseded', $now);
        $txParams = [];
        if ($this->modem !== null && ($heartbeat || $job['kind'] === 'reply')) {
            $selection = $this->heartbeatOffset($now);
            $txParams['HEARTBEAT_OFFSET'] = $selection['offset'];
            $archive['offset'] = $selection['offset'];
            $this->record('JS8Modem heartbeat offset ' . $selection['offset'] . ' Hz (' . $selection['reason'] . '; decoded activity only)', $now);
        }
        $sent = $this->write(self::command($type, $value, $id, $txParams), $now);
        $this->rfHistory($sent?'submitted':'uncertain',$sent?'api-request-written':'api-write-interrupted',(string)$id,$now);
        if ($type === 'TX.SEND_MESSAGE' && (isset($archive['transaction_id']) || $heartbeatOfferId > 0 || in_array($job['kind'], ['mail-query','mail-ack','auto-pickup'], true)
            || CM_FIDO_JS8_Message_Log::isMailCommand((string)($job['command'] ?? '')))) {
            $destination = $job['destination'] ?? explode(' ', $value, 2)[0];
            $trace = (string)($job['id'] ?? $job['mail']['trace_id'] ?? 'api-' . $id);
            $meta = ['trace_id'=>$trace, 'request_id'=>$id, 'from'=>$call, 'to'=>$destination, 'local'=>$call,
                'origin'=>$job['kind'], 'operator'=>$job['operator'] ?? '', 'text'=>$value, 'status'=>$sent ? 'api_submitted_rf_unconfirmed' : 'api_write_failed_rf_unknown'];
            if (isset($archive['transaction_id'])) {
                $meta['transaction_id'] = $archive['transaction_id'];
                $meta['route'] = $archive['route'];
                if (!CM_FIDO_JS8_Message_Log::isMailCommand((string) $job['command'])) {
                    // Routing diagnostics must not opt ordinary text into message-content logging.
                    unset($meta['text']);
                }
            }
            if ($job['kind'] === 'mail-ack') { $meta['mail_id'] = $job['id']; }
            if ($heartbeatOfferId > 0) {
                $meta['mail_id'] = $heartbeatOfferId;
                $meta['origin'] = 'heartbeat-mail-offer';
            }
            CM_FIDO_JS8_Message_Log::write($this->number, 'TX', $sent ? 'tx.submitted' : 'tx.write_failed', $now, $meta);
            if ($sent && isset($meta['text'])) { $this->messageLogTx = ['data'=>$meta, 'stage'=>'submitted', 'time'=>$now]; }
        }
        if ($relay) {
            CM_FIDO_JS8_Relay_Ledger::stage($job, $sent ? 'submitted' : 'interrupted', $now);
        }
        if (!empty($job['allcall'])) {
            if ($sent) {
                set_transient($this->allcallKey($job['call']), $now, 86400);
            }
            $this->allcallLog($sent ? 'submitted' : 'suppressed', $job['call'] . ' ' . $job['command'], $now);
        }
        if (!$sent) { $archive['status'] = 'api_write_failed'; }
        $this->archive->event('TX', $type, $now, $archive);
        if ($sent) {
            if ($type === 'STATION.SEND_HB') {
                $this->observedHeartbeat = ['id' => $id, 'label' => $label, 'kind' => $job['kind'],
                    'time' => $now, 'ack' => false, 'started' => false, 'frames' => 0];
            }
            if ($relay && !$returning) {
                $this->rxProtection->outgoing($job['destination'], $now - $this->modeTime <= 45 ? $this->modeSpeed : null, $now);
                $this->logRxProtection($now);
            }
            if (($callerQuery || $isPickup) && (str_contains($job['command'], '?')
                || preg_match('/\A(?:MSG|QUERY)(?: |$)/iD', $job['command']))) {
                $this->rxProtection->outgoing($job['destination'], $now - $this->modeTime <= 45 ? $this->modeSpeed : null, $now);
                $this->logRxProtection($now);
            }
            if ($callerQuery) {
                $job['ack_station'] = $call;
                $job['ack_window_seconds'] = max(1, min(60, (int) ($saved['js8_ack_window_minutes'] ?? 3))) * 60;
            }
            $this->observedTx = ($callerQuery || $isPickup) ? $job + ['stage' => 'submitted', 'observed_at' => $now] : null;
            if ($callerQuery) {
                if ($this->modem===null) { CM_FIDO_JS8_Queries::observe($job, 'submitted', $now); }
            } elseif ($isPickup) {
                set_transient($job['pickup_key'], 1, 10 * MINUTE_IN_SECONDS);
            }
            $kind = $callerQuery && (!empty($job['from_console']) || !empty($job['storage_message'])) ? 'station-message' : $job['kind'];
            $this->record('TX requested (' . $kind . ')' . ($label === '' ? '' : ' ' . $label), $now);
            $this->nextSend = $now + 30;
            if ($callerQuery) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Record the authenticated operator in the worker journal.
                fwrite(STDOUT, 'JS8 caller transmission submitted to API ' . wp_json_encode([
                    'port' => $job['port'], 'station' => $call, 'operator' => $job['operator'], 'user' => $job['user'], 'packet' => $job['packet'],
                    'destination' => $job['destination'], 'command' => $kind === 'station-message' ? 'console' : $job['command'],
                ]) . "\n");
            }
            if ($isQuery && empty($job['allcall']) && !in_array($job['command'], ['WX?', 'BULL', 'AGN?', 'BLOG'], true)) {
                $this->lastQueryReply = ['call' => $job['call'], 'value' => $value, 'expires' => $now + 300];
            }
        } elseif ($callerQuery) {
            CM_FIDO_JS8_Queries::observe($job, 'interrupted', $now, 'api_write_failed');
        } elseif ($type === 'STATION.SEND_HB') {
            $this->record('HB API write failed (RF unconfirmed): ' . $label, $now);
        }
    }

    /** Remember a decoded station for HEARING? without authorizing a reply. */
    private function rememberHeard(string $call, array $params, int $now): bool
    {
        $snr = $params['SNR'] ?? null;
        if ($call === $this->localCall || !preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $call)
            || !is_int($snr) || $snr < -60 || $snr > 60) {
            return false;
        }
        $band = CM_FIDO_JS8_Received::band(is_int($params['DIAL'] ?? null) ? $params['DIAL'] : null);
        $key = $call . ':' . $band;
        unset($this->heard[$key]);
        $this->heard[$key] = ['call' => $call, 'band' => $band, 'time' => $now, 'snr' => $snr];
        if (count($this->heard) > 256) { array_shift($this->heard); }
        return true;
    }

    private array $allcallQueue = [];
    private array $allcallStats = ['received'=>0, 'queued'=>0, 'submitted'=>0, 'suppressed'=>0, 'incomplete'=>0];

    private function allcallLog(string $outcome, string $detail, int $now): void
    {
        ++$this->allcallStats[$outcome];
        $this->record('ALLCALL ' . $outcome . ' ' . self::monitorText($detail, 150), $now);
    }

    private function allcallKey(string $call): string
    {
        return 'cm_fido_js8_ac_' . $this->number . '_' . md5($this->localCall . ':' . $call);
    }

    private function allcallBlock(array $job, array $card, int $now, bool $checkCooldown = true): string
    {
        if ($this->listenOnly || !$this->endpointEnabled || !$card || ($card['station_query_callsign'] ?? '') !== $this->localCall
            || !CM_FIDO_JS8_Allcall::allows($card, $job['command'])) return 'port or automatic response disabled';
        if (CM_FIDO_JS8_Response_Ownership::mode($card) === 'native') return 'native JS8Call owns replies';
        if ($job['expires'] <= $now) return 'expired';
        // Pending jobs are unique per requester. Avoid a database lookup per tick.
        if (!$checkCooldown) return '';
        $last = get_transient($this->allcallKey($job['call']));
        if ($last !== false && $now < (int)$last + 60 * CM_FIDO_JS8_Allcall::minutes($card, 'js8_allcall_cooldown')) {
            return 'requester cooldown';
        }
        return '';
    }

    private function receiveAllcall(array $event, int $now): void
    {
        ++$this->allcallStats['received'];
        $p = $event['params'];
        $job = CM_FIDO_JS8_Allcall::parse($event['type'], $p, $now);
        if (!$job || $job['call'] === $this->localCall) {
            $this->allcallLog('suppressed', 'unsupported, self, invalid or stale request', $now);
            return;
        }
        $call = $job['call'];
        $slot = CM_FIDO_JS8_RX_Protection::seconds($p['SPEED'] ?? null);
        $job += ['kind'=>'query', 'allcall'=>true, 'queued'=>$now, 'expires'=>$now + 5*$slot + 30,
            'not_before'=>$now + random_int(1, 3)*$slot,
            'band'=>CM_FIDO_JS8_Received::band(is_int($p['DIAL'] ?? null) ? $p['DIAL'] : null)];
        $why = $this->allcallBlock($job, $this->serviceCard, $now);
        if (!$why && (isset($this->allcallQueue[$call]) || (!empty($this->job['allcall']) && $this->job['call'] === $call))) {
            $why = 'duplicate pending request';
        }
        if (!$why && count($this->allcallQueue) >= 16) $why = 'queue full';
        if (!$why && $job['band'] === 'unknown') $why = 'unknown band';
        // Mail lookup can promote guest mail. Defer it until ownership and
        // station identity have passed the correlated modem checks.
        if (!$why && $job['command'] === 'QUERY CALL' && $this->queryResponse($job, $now, $this->serviceCard) === '') {
            $why = 'no recent hearing on this band';
        }
        $detail = $call . ' ' . $job['command'] . ' ' . ($job['text'] ?? '');
        if ($why) {
            $this->allcallLog('suppressed', $detail . ' ' . $why, $now);
            return;
        }
        $this->allcallQueue[$call] = $job;
        $this->allcallLog('queued', $detail, $now);
    }

    private function readyAllcall(array $saved, int $now): ?array
    {
        $ready = null;
        foreach ($this->allcallQueue as $call => $job) {
            $why = $this->allcallBlock($job, $saved, $now, false);
            if ($why) {
                unset($this->allcallQueue[$call]);
                $this->allcallLog('suppressed', $call . ' ' . $why, $now);
            } elseif ($job['not_before'] <= $now) {
                $ready ??= $job;
            }
        }
        return $ready;
    }

    private function receiveQuery(array $message, array $params, int $now): void
    {
        $call = strtoupper(self::monitorText($params['FROM'] ?? '', 30));
        if ($call === '' && ($message['type'] ?? '') === 'RX.ACTIVITY'
            && preg_match('~^([A-Z0-9/]+):~i', self::monitorText($message['value'] ?? '', 300), $match)) {
            $call = strtoupper($match[1]);
        }
        $snr = $params['SNR'] ?? null;
        if (!$this->rememberHeard($call, $params, $now)) {
            return;
        }
        $band = CM_FIDO_JS8_Received::band(is_int($params['DIAL'] ?? null) ? $params['DIAL'] : null);
        if (!$this->listenOnly && $this->microblogGroup !== null) {
            $blog = CM_FIDO_JS8_Microblog::queryEvent($message, $this->microblogGroup, $this->localCall);
            if ($blog !== null) {
                if ($this->blogQuery === null && $now >= $this->nextBlogReply
                    && CM_FIDO_JS8_Microblog::replyAllowed($this->serviceCard, $this->number, $blog, $this->localCall)) {
                    $delay = $blog['group_query'] ? random_int(1, 3) * CM_FIDO_JS8_RX_Protection::seconds($params['SPEED'] ?? null) : 0;
                    $this->blogQuery = $blog + ['kind'=>'query', 'command'=>'BLOG', 'not_before'=>$now + $delay, 'queued'=>$now, 'expires'=>$now + 240];
                    $this->nextBlogReply = $now + 120;
                    $this->record('Microblog POST? reply pending for ' . $blog['call'], $now);
                }
                return;
            }
        }
        $destination = $params['TO'] ?? '';
        $decodedCommand = $params['CMD'] ?? '';
        $groupQuery = ($message['type'] ?? '') === 'JS8MODEM.COMMAND'
            && is_string($destination) && is_string($decodedCommand)
            && $this->modemGroupQueryAllowed($destination, $decodedCommand, $now);
        if ($this->listenOnly || !in_array($message['type'] ?? '', ['RX.DIRECTED','JS8MODEM.COMMAND','JS8MODEM.COMPLETE_TEXT'], true)
            || ($destination !== $this->localCall && !$groupQuery)) {
            return;
        }
        $command = trim(self::monitorText($params['CMD'] ?? '', 30));
        $text = $params['TEXT'] ?? null;
        $target = preg_quote($this->localCall, '~');
        if ($command === '' && is_string($text)
            && preg_match('~\A' . $target . ' +(BULL[^♢]*) +♢ *\z~uD', $text, $bulletin)) {
            $query = CM_FIDO_JS8_Bulletins::query($bulletin[1]);
            if (isset($query['id'])) {
                $area = CM_FIDO_JS8_Bulletins::requestArea($query['id']);
                if ($area > 0) {
                    CM_FIDO_Packet_Report::recordJs8Request($area, $now);
                }
            }
            if ($query !== null && $this->query === null) {
                $this->query = ['kind' => 'query', 'command' => 'BULL', 'call' => $call, 'bulletin' => $query, 'queued'=>$now, 'expires' => $now + 45];
            }
            return;
        }
        if ($this->autoWeather && in_array($command, ['', 'WX?'], true) && is_string($text)
            && preg_match('~\A' . $target . ' +WX\? +♢ *\z~uD', $text)) {
            CM_FIDO_Packet_Report::recordJs8Request(0, $now);
            if ($this->query === null) {
                $this->query = ['kind' => 'query', 'command' => 'WX?', 'call' => $call, 'queued'=>$now, 'expires' => $now + 45];
            }
            return;
        }
        if ($command === 'QUERY CALL' && is_string($text)) {
            // JS8Call and the verified JS8Modem adapter supply destination and
            // command in TEXT; keep only the explicitly validated target.
            $prefix = '~\A' . $target . ' +QUERY CALL +([A-Z0-9/]+)\?? +♢ *\z~uD';
            if (preg_match($prefix, $text, $match) && CM_FIDO_JS8_Received::hearingCall($match[1])) {
                $params['TEXT'] = $match[1];
            } elseif (!CM_FIDO_JS8_Received::hearingCall(rtrim($text, '? '))) {
                return;
            }
        }
        if ($this->query === null && $this->autoQueries && in_array($command, ['SNR?', 'INFO?', 'GRID?', 'STATUS?', 'HEARING?', 'QUERY CALL', 'AGN?'], true)) {
            $this->query = ['kind' => 'query', 'command' => $command, 'call' => $call, 'snr' => $snr,
                'text' => strtoupper(self::monitorText($params['TEXT'] ?? '', 30)), 'band' => $band, 'queued'=>$now, 'expires' => $now + 45];
            if ($groupQuery) { $this->query['group'] = $destination; }
        }
    }

    private function queryResponse(array $job, int $now, array $saved): string
    {
        if ($job['command'] === 'GAME') {
            return CM_FIDO_Fleet_Commands::radioReply($job, $now);
        }
        if (!empty($job['allcall']) && $job['command'] === 'QUERY MSGS') {
            $offer = CM_FIDO_JS8_Mail::query(['kind'=>'list', 'from'=>$job['call']], $now, $this->number);
            return str_starts_with($offer, $job['call'] . ' YES MSG ID ') ? $offer : '';
        }
        return self::formatQuery($job, $now, $saved, $this->localCall, $this->heard, $this->checks, $this->lastQueryReply);
    }

    /** Format the same payload for the worker and the private sysop console. Never queue TX here. */
    public static function formatQuery(array $job, int $now, array $saved, string $localCall,
        array $observations, array $checks, ?array $lastQueryReply): string
    {
        $call = $job['call'];
        $command = $job['command'];
        if ($command === 'BLOG') {
            return CM_FIDO_JS8_Microblog::reply($job, $localCall);
        }
        if ($command === 'BULL') {
            return CM_FIDO_JS8_Bulletins::reply($call, $job['bulletin']);
        }
        if ($command === 'WX?') {
            $weather = new CM_FIDO_APRS_Weather($localCall, $saved['weather_settings'] ?? [], []);
            $report = $weather->js8Report($now, (string) ($saved['js8_weather_location'] ?? ''));
            return $report === null ? '' : $call . ' ' . $report;
        }
        if ($command === 'AGN?') {
            $last = $lastQueryReply;
            return $last !== null && $last['call'] === $call && $last['expires'] >= $now ? $last['value'] : '';
        }
        if ($command === 'SNR?') {
            return sprintf('%s SNR %+03d', $call, $job['snr']);
        }
        if ($command === 'HEARING?' || $command === 'QUERY CALL') {
            $heard = [];
            $age = !empty($job['allcall']) ? 60 * CM_FIDO_JS8_Allcall::minutes($saved, 'js8_allcall_age') : 1800;
            foreach (array_reverse($observations, true) as $entry) {
                if ($entry['time'] <= $now && $entry['time'] >= $now - $age && $entry['band'] === ($job['band'] ?? 'unknown')) {
                    $heard[$entry['call']] = $entry;
                }
            }
            if ($command === 'HEARING?') {
                unset($heard[$call]);
                $calls = array_slice(array_keys($heard), 0, 4);
                return $call . ' HEARING' . ($calls === [] ? '' : ' ' . implode(' ', $calls));
            }
            $target = rtrim($job['text'], '? ');
            foreach ($heard as $station => $entry) {
                if ($station === $target || in_array($target, explode('/', $station), true)) {
                    return sprintf('%s YES %+03d (%dM)', $call, $entry['snr'], intdiv($now - $entry['time'], 60));
                }
            }
            return '';
        }
        $label = rtrim($command, '?');
        $configured = $label === 'INFO' || $label === 'STATUS'
            ? self::monitorText($saved['js8_station_' . strtolower($label)] ?? '', 120) : '';
        $value = strtoupper($configured !== '' ? $configured
            : self::monitorText($checks['STATION.' . $label]['value'] ?? '', 120));
        if ($value === '' && ($saved['driver'] ?? '') === 'js8modem') {
            $value = $label === 'INFO' ? 'ANYTHING GOES BBS' : ($label === 'STATUS' ? 'ONLINE' : '');
        }
        if ($label === 'GRID' && !preg_match('/\A[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?\z/D', $value)) {
            return '';
        }
        return $value === '' ? '' : $call . ' ' . $label . ' ' . $value;
    }

    /** JS8Call-style heartbeat slots; absence of a decode does not prove a clear channel. */
    private function heartbeatOffset(int $now): array
    {
        $freshDial = $this->dial !== null && $this->dialTime > 0 && $now - $this->dialTime <= 45;
        $this->heartbeatOffsets = array_values(array_filter($this->heartbeatOffsets,
            fn(array $row): bool => $freshDial && $row['dial'] === $this->dial
                && $row['time'] <= $now && $row['time'] > $now - 30));
        $candidates = range(500, 950, 50);
        shuffle($candidates);
        foreach ($candidates as $candidate) {
            $occupied = false;
            foreach ($this->heartbeatOffsets as $row) {
                if (abs($row['offset'] - $candidate) < 50) { $occupied = true; break; }
            }
            if (!$occupied) {
                return ['offset'=>$candidate, 'reason'=>$freshDial ? 'no recent decoded conflict' : 'dial activity unavailable'];
            }
        }
        return ['offset'=>500, 'reason'=>'500 Hz fallback; all candidate slots occupied'];
    }

    private static function command(string $type, string $value, int $id, array $params = []): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve strict JSON_THROW_ON_ERROR for the live modem protocol.
        return json_encode(['type' => $type, 'value' => $value, 'params' => ['_ID' => $id] + $params], JSON_THROW_ON_ERROR) . "\n";
    }

    private function rfHistory(string $state,string $event,string $reference,int $now): void
    {
        if (class_exists('CM_FIDO_RF_History')) {
            CM_FIDO_RF_History::record('js8',$this->number,$this->modem===null?'js8':'js8modem',$state,$event,$reference,$now);
        }
    }

    private function write(string $bytes, int $now): bool
    {
        if ($this->modem!==null) {
            if (!is_resource($this->socket) || !$this->modem->ready()) { return false; }
            try { $bytes=$this->modem->encode($bytes); }
            catch (RuntimeException $e) { $this->disconnect($now); return false; }
            if ($bytes==='') { return false; }
        }
        return $this->rawWrite($bytes,$now);
    }

    private function rawWrite(string $bytes,int $now): bool
    {
        if (!is_resource($this->socket)) { return false; }
        $sent = @fwrite($this->socket, $bytes); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the live JS8Call API socket.
        if ($sent !== strlen($bytes)) {
            $this->record('TX request interrupted: modem API connection lost', $now);
            $this->disconnect($now);
            return false;
        }
        return true;
    }

    /** Export only operational metadata. Message content stays in its original store. */
    private function queueStatus(int $now): array
    {
        $wait = match (true) {
            !$this->endpointEnabled => 'endpoint disabled, changed or settings unavailable',
            $this->connecting !== null => 'connecting',
            $this->modem !== null && !$this->modem->ready() => 'waiting for modem readiness',
            $this->listenOnly => 'listen only',
            !is_resource($this->socket) => 'disconnected',
            $this->radioHold => 'radio hold',
            $this->tuneUntil > 0 || $this->tuneStopPending || $this->controlJob !== null => 'radio control',
            $this->busy => $this->modem ? 'modem transmitting' : 'PTT active or unknown',
            $this->rigOnline === false && $this->modem?->pttMode() === 'hamlib' => 'JS8Modem rig offline',
            $this->nextSend > $now => 'cooldown ' . ($this->nextSend - $now) . 's',
            $this->rxProtection->active($now) => 'RX protection (peer exception)',
            $this->job !== null => 'preflight ' . $this->job['kind'],
            default => 'awaiting selection',
        };
        $rows = $buffers = [];
        $slots = ['mail-query'=>$this->mailQuery, 'auto-pickup'=>$this->pickup, 'heartbeat reply'=>$this->reply,
            'query'=>$this->query, 'blog reply'=>$this->blogQuery, 'blog-repost'=>$this->pendingRepost,
            'heartbeat'=>$this->pendingHeartbeat];
        foreach ($this->allcallQueue as $requester => $request) {
            $slots['@ALLCALL ' . $request['command'] . ' ' . $requester] = $request;
        }
        $job = $this->job;
        if ($job && in_array($job['kind'], ['mail-query','auto-pickup','reply','query','blog-repost'], true)) {
            $slots['preflight ' . $job['kind']] = $job['mail'] ?? $job;
        }
        foreach ($slots as $type => $item) {
            if (!$item) {
                continue;
            }
            $rows[] = ['type'=>$type === 'heartbeat' ? $item['kind'] . ' heartbeat' : $type,
                'time'=>$item['queued'] ?? $now, 'expires'=>$item['expires'],
                'due'=>$item['retry_at'] ?? $item['not_before'] ?? $item['due'] ?? 0,
                'reason'=>$item['reason'] ?? ''];
        }
        foreach ($this->activityBuffers as $key => $part) {
            if ($part['last'] >= $now - 60) {
                $buffers[] = [$key, $part['call'], $part['started'] ?? $part['last'], $part['last'], strlen($part['text'])];
            }
        }
        foreach ($this->modemBuffers as $key => $part) {
            if ($part['last'] >= $now - 120) {
                $buffers[] = [$key, $part['call'] ?: '?', $part['started'], $part['last'], $part['frames'], 'frames observed'];
            }
        }
        $staged = $this->outboundQuery ?? $job;
        return ['wait'=>$wait, 'rows'=>$rows, 'buffers'=>$buffers, 'rx'=>$this->rxProtection->status($now),
            'staged'=>$staged['relay_number'] ?? '', 'deadline'=>$staged['expires'] ?? 0,
            'peer'=>$this->rxProtection->replyPeer($now), 'ptt'=>$this->busy, 'ack'=>$this->mailAck,
            'ack_retry'=>$this->ackRecheck, 'active'=>$job['relay_number'] ?? '', 'held'=>$this->queueHeld];
    }

    public function status(): array
    {
        $fields = ($this->stationFields['STATION.CALLSIGN']['value'] ?? '') === $this->localCall
            ? $this->stationFields : [];
        return [
            'allcall' => $this->allcallStats + ['pending'=>count($this->allcallQueue)],
            'local_query' => ['station' => $this->localCall, 'checks' => $fields, 'heard' => array_values($this->heard)],
            'port' => $this->port['portnum'], 'driver' => $this->port['driver'] ?? 'js8', 'host' => $this->port['host'],
            'tcpport' => $this->port['tcpport'], 'channel' => $this->port['channel'], 'listen_only' => $this->listenOnly,
            'beacon_types' => $this->listenOnly || !$this->supportsTransmit() ? [] : ['heartbeat'],
            'connection_state' => is_resource($this->socket) && ($this->modem===null || $this->modem->ready()) ? 'connected' : 'waiting',
            'endpoint_enabled' => $this->endpointEnabled, 'connecting' => $this->connecting !== null,
            'rig_status'=>$this->rigStatus, 'rig_time'=>$this->rigTime,
            'last_error'=>$this->connectError ?: $this->modemError,
            'last_decode' => $this->lastDecode, 'dial' => $this->dial, 'dial_time' => $this->dialTime,
            'received_frames' => $this->receivedFrames,
            'tx_queue' => $this->queueStatus(time()),
            'radio_archive' => $this->archive->status(), 'offset' => $this->offset,
            'groups' => $this->subscriptions, 'groups_time' => $this->groupsTime,
            'radio_control' => $this->controlResult, 'radio_hold' => $this->radioHold,
            'radio_hold_reason' => $this->radioHold ? $this->holdDescription() : '', 'tune_until' => $this->tuneUntil,
        ] + ($this->modem === null ? [] : ['tx_speed'=>$this->modem->transmitSpeed(), 'rx_modes'=>$this->modem->receiveModes(),
            'rig_health_supported'=>$this->modem->healthCapable(), 'rig_health'=>$this->modem->health()]);
    }

    private function remoteSnr(array $params, string $value): ?int
    {
        $to = strtoupper(trim(is_string($params['TO'] ?? null) ? $params['TO'] : ''));
        $from = strtoupper(trim(is_string($params['FROM'] ?? null) ? $params['FROM'] : ''));
        $command = strtoupper(trim(is_string($params['CMD'] ?? null) ? $params['CMD'] : ''));
        if ($this->localCall === '' || $to !== $this->localCall || $from === $to
            || !in_array($command, ['HEARTBEAT SNR', 'SNR'], true)) {
            return null;
        }
        $extra = $params['EXTRA'] ?? '';
        $report = is_string($extra) || is_int($extra) ? trim((string) $extra) : '';
        if (!preg_match('/\A[+-]?\d{1,2}\z/D', $report)) {
            // The monitor text has already separated the trusted FROM and TO fields from the body.
            $prefix = preg_quote($from . ' > ' . $to . ': ' . $command, '~');
            if (!preg_match('~\A' . $prefix . '\s+([+-]?\d{1,2})(?:\s|\z)~iD', $value, $match)) {
                return null;
            }
            $report = $match[1];
        }
        $snr = (int) $report;
        return $snr >= -60 && $snr <= 60 ? $snr : null;
    }

    public function monitor(): array
    {
        return ['generation' => $this->generation, 'latest' => $this->sequence, 'events' => $this->events];
    }
}
