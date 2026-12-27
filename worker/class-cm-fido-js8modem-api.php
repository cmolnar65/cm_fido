<?php
declare(strict_types=1);
defined('ABSPATH') || exit;
require_once __DIR__ . '/../includes/class-cm-fido-js8-rig-health.php';

/**
 * JS8Modem v1 wire adapter. The existing JS8 port owns all application policy,
 * queues, observation and tracking; this class never accesses BBS mail.
 */
final class CM_FIDO_JS8Modem_API
{
    private const EVENTS = ['RX.FRAME','RX.DIRECTED','RX.INCOMPLETE','RX.BUFFER',
        'TX.QUEUED','TX.START','TX.FRAME','TX.END','TX.CANCEL','TX.ERROR'];
    private array $pending = [];
    private array $capabilities = [];
    private string $phase = 'disconnected';
    private int $deadline = 0;
    private string $session = '';
    private ?string $active = null;
    private ?string $uncertain = null;
    private string $stage = '';
    private string $grid = '';
    // v1 supports three decoder modes. This list is independent of our TX choice.
    private const RECEIVE_MODES = ['A','B','E'];
    private const TX_MODES = [0=>'A',1=>'B',4=>'E'];
    private array $speeds = [];
    private int $transmitSpeed = 0;
    private ?int $offset = null;
    private int $lastResponse = 0;
    private int $nextPing = 0;
    private int $nextHealth = 0;
    private array $health = [];
    private ?string $healthId = null;

    public function healthCapable(): bool
    {
        return $this->ready() && in_array('RIG.GET_HEALTH', (array) ($this->capabilities['requests'] ?? []), true);
    }

    public function health(): array { return $this->ready() ? $this->health : []; }

    /** Optional probes never join a control job or its required response set. */
    public function healthProbe(int $now, bool $refresh = false): string
    {
        if (!$this->healthCapable()) return '';
        if ($this->healthId !== null) {
            $sent = $this->pending[$this->healthId]['at'] ?? 0;
            if ($now - $sent < 5) return '';
            unset($this->pending[$this->healthId]);
            $this->healthId = null;
        }
        if ((!$refresh && $now < $this->nextHealth) || count($this->pending) >= 110) return '';
        $this->nextHealth = $now + 10;
        $this->healthId = 'health-' . bin2hex(random_bytes(8));
        $wire = $this->request('RIG.GET_HEALTH', $this->healthId, []);
        $this->pending[$this->healthId]['at'] = $now;
        return $wire;
    }

    private function resetHealth(): void
    {
        $this->healthId = null;
        $this->health = [];
        $this->nextHealth = 0;
    }

    public static function token(int $port): string
    {
        $tokens = defined('CM_FIDO_JS8MODEM_API_TOKENS') ? constant('CM_FIDO_JS8MODEM_API_TOKENS') : [];
        $token = is_array($tokens) ? ($tokens[$port] ?? '') : '';
        return is_string($token) && strlen($token) >= 16 && strlen($token) <= 4096 ? $token : '';
    }

    private function allReceiveModes(mixed $speeds): bool
    {
        if (!is_array($speeds) || count($speeds) !== count(self::RECEIVE_MODES)) { return false; }
        foreach (self::RECEIVE_MODES as $mode) { if (!in_array($mode,$speeds,true)) { return false; } }
        return true;
    }

    public function transmitSpeed(): int { return $this->transmitSpeed; }
    public function receiveModes(): array { return $this->ready() ? $this->speeds : []; }

    /** Local BBS preference; never narrow the modem decoder mask. */
    public function setTransmitSpeed(int $speed): bool
    {
        if (!$this->ready() || $this->busy() || !isset(self::TX_MODES[$speed])) { return false; }
        $this->transmitSpeed=$speed;
        return true;
    }

    public function ready(): bool { return $this->phase === 'ready'; }
    public function txAvailable(): bool { return $this->ready() && ($this->capabilities['transmission'] ?? false) === true; }
    public function pttMode(): string
    {
        // Older API v1 servers predate VOX and only support Hamlib.
        $mode = array_key_exists('tx_ptt_mode', $this->capabilities) ? $this->capabilities['tx_ptt_mode'] : 'hamlib';
        return in_array($mode, ['hamlib','vox'], true) ? $mode : 'unknown';
    }

    private static function voxIdle(array $p): bool
    {
        return ($p['tx_ptt_mode'] ?? null) === 'vox' && ($p['idle'] ?? null) === true
            && ($p['state'] ?? null) === 'idle' && ($p['engine_running'] ?? null) === true
            && ($p['tx_enabled'] ?? null) === true && ($p['stopping'] ?? null) === false
            && ($p['core_transmitting'] ?? null) === false && ($p['queued_request_ids'] ?? null) === []
            && array_key_exists('active',$p) && $p['active'] === null
            && array_key_exists('physical_ptt',$p) && $p['physical_ptt'] === null;
    }

    public function recoveryCapable(): bool
    {
        return $this->ready() && in_array('TX.GET_STATUS', (array) ($this->capabilities['requests'] ?? []), true);
    }

    /** Read-only recovery probes share the authenticated connection and request correlation. */
    public function recoveryProbe(string $id, string $kind): string
    {
        if (!$this->recoveryCapable() || !in_array($kind, ['TX.GET_STATUS','RIG.GET_STATUS'], true)) { return ''; }
        return $this->request($kind, $id, [], 'JS8MODEM.RECOVERY.' . $kind);
    }

    /** Forget only the old correlation; this says nothing about its delivery. */
    public function clearRecoveredUncertainty(): bool
    {
        if (!$this->ready() || $this->active !== null) { return false; }
        $this->uncertain = null;
        return true;
    }

    public function requestId(): ?string { return $this->active ?? $this->uncertain; }
    public function busy(): bool { return $this->active !== null || $this->uncertain !== null; }
    public function failed(): bool { return in_array($this->phase,['authentication failed','incompatible API','subscription failed','receive modes unavailable','failed'],true); }
    public function state(): string { return $this->phase; }
    public function expired(int $now): bool
    {
        return ($this->phase !== 'ready' && $now >= $this->deadline)
            || ($this->phase === 'ready' && $now - $this->lastResponse > 30);
    }

    private function request(string $type, string $id, array $payload, string $legacy = ''): string
    {
        if (count($this->pending) >= 128) { throw new RuntimeException('JS8Modem pending request limit'); }
        $this->pending[$id] = ['type'=>$type,'legacy'=>$legacy,'at'=>time(),'request_id'=>$payload['request_id'] ?? null];
        return json_encode(['version'=>1,'type'=>$type,'id'=>$id,'payload'=>(object)$payload],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    public function begin(string $token, int $now): string
    {
        $this->resetHealth();
        $this->pending = $this->capabilities = $this->speeds = [];
        $this->grid = ''; $this->offset = null;
        $this->session = bin2hex(random_bytes(12));
        $this->phase = 'authenticating'; $this->deadline = $now + 5;
        $this->lastResponse = $now; $this->nextPing = $now + 10;
        return $this->request('AUTH', 'auth', ['token'=>$token]);
    }

    public function disconnected(): void
    {
        // No replay after an attempted write. An old request can still be active
        // at the modem; keep its ID for an explicit recovery cancellation.
        if ($this->active !== null) { $this->uncertain = $this->active; }
        $this->active = null; $this->stage = '';
        $this->resetHealth();
        $this->phase = 'disconnected'; $this->pending = []; $this->speeds=[];
    }

    public function ping(int $now): string
    {
        foreach ($this->pending as $id=>$p) {
            if ($now - $p['at'] > 15) {
                // A timed-out mutation or queue result is uncertain, not retryable.
                if (in_array($p['type'], ['TX.SEND','TX.CANCEL','MODE.GET_SPEED','MODE.SET_SPEED'], true)) {
                    $this->phase = 'failed';
                    return '';
                }
                unset($this->pending[$id]);
            }
        }
        if (!$this->ready() || $now < $this->nextPing) { return ''; }
        $this->nextPing = $now + 10;
        return $this->request('PING', 'ping-' . $now, []);
    }

    public function cancel(int $id): string
    {
        $target = $this->active ?? $this->uncertain;
        return $this->ready() && $target !== null
            ? $this->request('TX.CANCEL', (string)$id, ['request_id'=>$target], 'RIG.TX_HALT') : '';
    }

    /** Convert the scheduler's internal command vocabulary to actual v1 requests. */
    public function encode(string $lines): string
    {
        if (!$this->ready()) { return ''; }
        $wire = '';
        foreach (explode("\n", trim($lines)) as $line) {
            $m = json_decode($line, true);
            $type = $m['type'] ?? ''; $p = $m['params'] ?? [];
            $id = (string)($p['_ID'] ?? '');
            if ($id === '') { continue; }
            $payload = []; $target = $type;
            switch ($type) {
                case 'STATION.GET_CONFIG': case 'TX.GET_QUEUE_DEPTH': case 'TX.GET_TEXT':
                case 'STATION.GET_INFO': case 'STATION.GET_STATUS': case 'STATION.VERSION':
                    $target = 'MODEM.GET_STATUS'; break;
                case 'TX.GET_STATUS':
                    if ($this->pttMode() !== 'vox' || !$this->recoveryCapable()) return '';
                    break;
                case 'RIG.GET_PTT': case 'RIG.GET_FREQ':
                    $target = 'RIG.GET_STATUS'; break;
                case 'RIG.SET_FREQ':
                    if (isset($p['OFFSET'])) {
                        $target = 'MODEM.SET_OFFSET'; $payload = ['audio_frequency_hz'=>$p['OFFSET']];
                    } else { $payload = ['frequency_hz'=>$p['DIAL'] ?? 0]; }
                    break;
                case 'MODE.SET_SPEED':
                    // The shared worker handles local TX speed selection explicitly.
                    // Never translate a legacy speed selection into a decoder mutation.
                    return '';
                case 'RIG.TX_HALT':
                    $wire .= $this->cancel((int)$id); continue 2;
                case 'TX.SEND_MESSAGE': case 'STATION.SEND_HB':
                    if (!$this->txAvailable() || $this->busy() || !$this->allReceiveModes($this->speeds)) { return ''; }
                    $text = $type === 'STATION.SEND_HB' ? '@HB HEARTBEAT ' . substr($this->grid, 0, 4) : ($m['value'] ?? '');
                    if (!is_string($text) || trim($text) === '') { return ''; }
                    $this->active = 'bbs-' . $this->session . '-' . $id;
                    $this->stage = 'submitted';
                    $target = 'TX.SEND';
                    $payload = ['request_id'=>$this->active,'text'=>$text,'mode'=>self::TX_MODES[$this->transmitSpeed]];
                    if (isset($p['HEARTBEAT_OFFSET'])) {
                        if (!is_int($p['HEARTBEAT_OFFSET']) || $p['HEARTBEAT_OFFSET'] < 500 || $p['HEARTBEAT_OFFSET'] > 1000) {
                            $this->active = null; $this->stage = ''; return '';
                        }
                        $payload['audio_frequency_hz'] = $p['HEARTBEAT_OFFSET'];
                    }
                    break;
                case 'STATION.GET_CALLSIGN': case 'STATION.GET_GRID': case 'MODE.GET_SPEED': break;
                default: continue 2; // Unsupported native controls are rejected at the BBS boundary.
            }
            $wire .= $this->request($target, $id, $payload, $type);
        }
        return $wire;
    }

    private static function utc(mixed $value, int $now): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/D',$value)) { return null; }
        $at=strtotime($value);
        return $at!==false && $at>=$now-120 && $at<=$now+5 ? $at*1000 : null;
    }

    private static function event(string $type, string $value, array $params = []): array
    {
        return ['type'=>$type,'value'=>$value,'params'=>$params];
    }

    /** Returns normalized events, and never reflects remote error text or credentials. */
    public function accept(string $line, int $now, ?int $dial): array
    {
        $m = json_decode($line, true, 64);
        if (!is_array($m) || ($m['version'] ?? null) !== 1 || !is_array($m['payload'] ?? null)) { return ['',[]]; }
        $p=$m['payload']; $type=$m['type'] ?? ''; $id=$m['id'] ?? null;
        if ($type === 'RESPONSE' || $type === 'ERROR') {
            if (!is_string($id) && !is_int($id)) { return ['',[]]; }
            $id=(string)$id; $pending=$this->pending[$id] ?? null; unset($this->pending[$id]);
            if ($pending === null) { return ['',[]]; }
            if ($pending['type'] === 'RIG.GET_HEALTH') {
                if ($id !== $this->healthId) return ['',[]];
                $this->healthId = null;
                if ($now - $pending['at'] < 5) {
                    $this->health = $type === 'RESPONSE'
                        ? CM_FIDO_JS8_Rig_Health::sample($p, $pending['at'], $this->pttMode()) : [];
                }
                return ['',[]];
            }
            $this->lastResponse=$now;
            if ($id === 'auth') {
                if ($type !== 'RESPONSE' || ($p['authenticated'] ?? null) !== true) {
                    $this->phase='authentication failed'; return ['',[]];
                }
                $this->phase='discovering'; $this->deadline=$now+5;
                return [$this->request('MODEM.GET_CAPABILITIES','capabilities',[]),[]];
            }
            if ($id === 'capabilities') {
                if ($type !== 'RESPONSE' || !in_array(1,(array)($p['api_versions'] ?? []),true)
                    || ($p['directed_assembly'] ?? false) !== true || array_diff(self::EVENTS,(array)($p['events'] ?? []))) {
                    $this->phase='incompatible API'; return ['',[]];
                }
                $this->capabilities=$p;
                // Capability mode_speeds is the enabled decoder mask, not a list
                // of independent TX preferences. Restore all supported modes
                // after authentication if the upstream configuration narrowed it.
                if (!$this->allReceiveModes($p['mode_speeds'] ?? null)) {
                    $this->phase='enabling receive modes'; $this->deadline=$now+5;
                    return [$this->request('MODE.SET_SPEED','receive-modes',['speeds'=>self::RECEIVE_MODES]),[]];
                }
                $this->phase='checking receive modes'; $this->deadline=$now+5;
                return [$this->request('MODE.GET_SPEED','check-receive-modes',[]),[]];
            }
            if ($id === 'receive-modes') {
                if ($type !== 'RESPONSE' || !$this->allReceiveModes($p['speeds'] ?? null)) {
                    $this->phase='receive modes unavailable'; return ['',[]];
                }
                $this->phase='checking receive modes'; $this->deadline=$now+5;
                return [$this->request('MODE.GET_SPEED','check-receive-modes',[]),[]];
            }
            if ($id === 'check-receive-modes') {
                if ($type !== 'RESPONSE' || !$this->allReceiveModes($p['speeds'] ?? null)) {
                    $this->phase='receive modes unavailable'; return ['',[]];
                }
                $this->speeds=self::RECEIVE_MODES;
                $this->phase='subscribing'; $this->deadline=$now+5;
                return [$this->request('SUBSCRIBE','subscribe',['events'=>self::EVENTS]),[]];
            }
            if ($id === 'subscribe') {
                if ($type !== 'RESPONSE' || array_diff(self::EVENTS,(array)($p['events'] ?? []))) {
                    $this->phase='subscription failed'; return ['',[]];
                }
                $this->phase='ready'; return ['',[]];
            }
            if (!$this->ready()) { return ['',[]]; }
            $legacy=$pending['legacy']; $params=['_ID'=>(int)$id]; $value='';
            $response=match($legacy) {
                'STATION.GET_CONFIG'=>'STATION.CONFIG','TX.GET_QUEUE_DEPTH'=>'TX.QUEUE_DEPTH',
                'TX.GET_TEXT'=>'TX.TEXT','RIG.GET_PTT'=>'RIG.PTT_STATUS','RIG.GET_FREQ'=>'RIG.FREQ',
                'STATION.GET_CALLSIGN'=>'STATION.CALLSIGN','STATION.GET_GRID'=>'STATION.GRID',
                'STATION.GET_INFO'=>'STATION.INFO','STATION.GET_STATUS'=>'STATION.STATUS',
                'MODE.GET_SPEED'=>'MODE.SPEED',default=>$legacy
            };
            if (str_starts_with($legacy, 'JS8MODEM.RECOVERY.')) {
                // Pass only the small, non-sensitive status fields to the policy owner.
                $fields = $pending['type'] === 'TX.GET_STATUS'
                    ? ['instance_id','generation','state','idle','active','queued_request_ids','engine_running','core_transmitting','tx_enabled','stopping']
                    : ['online','ptt'];
                $status = [];
                if ($type === 'RESPONSE') {
                    foreach ($fields as $field) { if (array_key_exists($field, $p)) { $status[$field] = $p[$field]; } }
                }
                return ['', [self::event('JS8MODEM.RECOVERY_STATUS', '', ['id'=>$id, 'kind'=>$pending['type'], 'status'=>$status])]];
            }
            if ($pending['type'] === 'TX.SEND') {
                if ($this->active === null || $pending['request_id'] !== $this->active) { return ['',[]]; }
                if ($type === 'RESPONSE' && ($p['request_id'] ?? '') !== $this->active && $this->active !== null) { $this->phase='failed'; return ['',[]]; }
                if ($type === 'ERROR' || ($p['accepted'] ?? false) !== true) {
                    // A terminal event may have raced ahead of the response.
                    if ($this->active === null) { return ['',[]]; }
                    if ($this->stage !== 'submitted') { $this->phase='failed'; return ['',[]]; }
                    $requestId=$this->active;
                    $this->active=null; $this->stage='';
                    // Only expose a known, non-sensitive error code, never modem text.
                    $reason = ($p['code'] ?? '') === 'unsupported_character'
                        ? 'unsupported_character' : 'modem_queue_rejected';
                    return ['', [self::event('TX.ERROR','',['REQUEST_ID'=>$requestId,'REASON'=>$reason])]];
                }
                if ($this->stage === 'submitted') {
                    $this->stage='queued';
                    return ['', [self::event('TX.QUEUED','',['REQUEST_ID'=>$this->active])]];
                }
                return ['',[]];
            }
            if ($pending['type'] === 'TX.CANCEL' && $type === 'ERROR') {
                if (($p['code'] ?? '') === 'unknown_request_id' && $this->uncertain !== null && $this->active === null
                    && $pending['request_id'] === $this->uncertain) {
                    $this->uncertain=null;
                    return ['', [self::event('JS8MODEM.RECOVERY','Previous request no longer queued or active; delivery unknown, hold remains until sysop resumes')]];
                }
                return ['', [self::event('JS8MODEM.CANCEL_FAILED','Cancellation unconfirmed; transmit hold remains')]];
            }
            if ($pending['type'] === 'MODE.GET_SPEED' && ($type !== 'RESPONSE' || !$this->allReceiveModes($p['speeds'] ?? null))) {
                // A competing client may have changed the receive mask. Stop
                // processing on this connection and restore it on reconnect.
                $this->speeds=[]; $this->phase='receive modes unavailable'; return ['',[]];
            }
            if ($type === 'ERROR') {
                $params['ERROR']='JS8Modem request refused';
                return ['', $response === '' ? [] : [self::event($response,'',$params)]];
            }
            if ($pending['type'] === 'TX.GET_STATUS') {
                // Supply readiness only to the matching request. Do not expose request IDs or workload details.
                $params['IDLE'] = self::voxIdle($p);
                $params['CAPTURE_READY'] = ($p['capture_ready'] ?? null) === true;
            } elseif ($pending['type'] === 'MODEM.GET_STATUS') {
                if (!$this->allReceiveModes($p['mode_speeds'] ?? null)) {
                    $this->speeds=[]; $this->phase='receive modes unavailable'; return ['',[]];
                }
                if (is_numeric($p['tx_audio_frequency_hz'] ?? null)) { $this->offset=(int)$p['tx_audio_frequency_hz']; }
                $mode=$this->pttMode();
                $consistent=($mode==='hamlib' && ($p['rig_enabled'] ?? null)===true
                        && (!array_key_exists('tx_ptt_mode',$p) || $p['tx_ptt_mode']==='hamlib'))
                    || ($mode==='vox' && ($p['tx_ptt_mode'] ?? null)==='vox' && ($p['rig_enabled'] ?? null)===false);
                $enabled=$consistent && $this->txAvailable() && ($p['tx_enabled'] ?? false) === true
                    && ($p['engine_running'] ?? false) === true && ($p['audio_enabled'] ?? false) === true;
                $depth=is_int($p['tx_queued'] ?? null) ? $p['tx_queued'] : -1;
                if ($this->busy()) { $depth=max(1,$depth); }
                if ($legacy === 'STATION.GET_CONFIG') {
                    // These are adapter facts: this API has no native automatic service.
                    $params += ['PTT_MODE'=>$mode,'TX_ENABLED'=>$enabled,'CAN_HB'=>$enabled,'AUTO_REPLY'=>false,'HB_TIMER_ACTIVE'=>false,'HBACK'=>false];
                } elseif ($legacy === 'TX.GET_QUEUE_DEPTH') { $params['DEPTH']=$depth; }
                elseif ($legacy === 'TX.GET_TEXT') { $value=$depth===0 ? '' : 'busy or unknown'; }
                elseif ($legacy === 'STATION.VERSION') { $params['API_VERSION']=1; }
            } elseif ($pending['type'] === 'RIG.GET_STATUS') {
                $online=is_bool($p['online'] ?? null) ? $p['online'] : null;
                $mode=$this->pttMode();
                $params['PTT_MODE']=$mode;
                $params['ONLINE']=$online;
                $params['PTT']=$online === true && is_bool($p['ptt'] ?? null) ? $p['ptt'] : null;
                if ($mode==='vox') {
                    $params['EXTERNAL_VOX']=$online===false && array_key_exists('ptt',$p) && $p['ptt']===null
                        && ($p['ptt_source'] ?? null)==='unavailable';
                }
                if ($mode==='hamlib' && $online===true && is_int($p['rx_frequency_hz'] ?? null)) { $params['DIAL']=$p['rx_frequency_hz']; }
                $params['OFFSET']=$this->offset;
            } elseif ($legacy === 'STATION.GET_CALLSIGN') { $value=is_string($p['callsign'] ?? null) ? $p['callsign'] : ''; }
            elseif ($legacy === 'STATION.GET_GRID') { $value=$this->grid=is_string($p['grid'] ?? null) ? $p['grid'] : ''; }
            elseif ($legacy === 'MODE.GET_SPEED') {
                $this->speeds=self::RECEIVE_MODES;
                $params['SPEED']=$this->transmitSpeed;
                $params['TX_MODE']=self::TX_MODES[$this->transmitSpeed];
                $params['RX_MODES']=$this->speeds;
            } elseif ($pending['type'] === 'MODEM.SET_OFFSET' && is_numeric($p['audio_frequency_hz'] ?? null)) {
                $this->offset=(int)$p['audio_frequency_hz'];
            }
            return ['', $response === '' ? [] : [self::event($response,$value,$params)]];
        }
        if (!$this->ready() || $id !== null) { return ['',[]]; }
        if (is_string($type) && str_starts_with($type,'TX.')) {
            if (!in_array($type,self::EVENTS,true)) { return ['',[]]; }
            $rid=$p['request_id'] ?? null;
            if (!is_string($rid)) { return ['',[]]; }
            if ($rid === $this->uncertain && in_array($type,['TX.END','TX.CANCEL','TX.ERROR'],true)) {
                $this->uncertain=null; return ['', [self::event('JS8MODEM.RECOVERY','Previous request terminal event observed')]];
            }
            if ($rid !== $this->active) { return ['',[]]; }
            if ($type === 'TX.QUEUED') {
                if ($this->stage !== 'submitted') { return ['',[]]; }
                $this->stage='queued';
            }
            $priorEvents=[];
            if ($type === 'TX.START') {
                if ($this->stage === 'started') { return ['',[]]; }
                if ($this->stage==='submitted') { $priorEvents[]=self::event('TX.QUEUED','',['REQUEST_ID'=>$rid]); }
                $this->stage='started';
            }
            if ($type === 'TX.FRAME' && $this->stage !== 'started') { return ['',[]]; }
            if ($type === 'TX.END' && $this->stage !== 'started') { $type='TX.ERROR'; }
            if (in_array($type,['TX.END','TX.CANCEL','TX.ERROR'],true)) {
                $this->active=null; $this->stage='';
            }
            // The modem's reason is arbitrary input: expose only a known code.
            $reason = $type === 'TX.ERROR'
                ? (($p['reason'] ?? '') === 'message_cannot_be_encoded_losslessly'
                    ? 'message_cannot_be_encoded_losslessly' : 'modem_error')
                : ($type === 'TX.CANCEL' ? 'modem_cancelled' : '');
            return ['', array_merge($priorEvents,[self::event($type,'',['REQUEST_ID'=>$rid,'FRAME_INDEX'=>is_int($p['index'] ?? null)?$p['index']:null,'REASON'=>$reason])])];
        }
        if (!in_array($type,self::EVENTS,true)) { return ['',[]]; }
        $from=is_string($p['source'] ?? null) ? $p['source'] : '';
        $to=is_string($p['destination'] ?? null) ? $p['destination'] : '';
        $cmd=is_string($p['command'] ?? null) ? trim($p['command']) : '';
        $body=is_string($p['text'] ?? null) ? $p['text'] : (is_string($p['content'] ?? null)?$p['content']:'');
        $params=['FROM'=>$from,'TO'=>$to,'CMD'=>$cmd,'GRID'=>is_string($p['grid'] ?? null)?$p['grid']:''];
        $header=$p['frames'][0] ?? $p;
        if (is_int($header['snr_db'] ?? null)) { $params['SNR']=$header['snr_db']; }
        if (is_numeric($p['offset_hz'] ?? null)) { $params['OFFSET']=(int)round($p['offset_hz']); }
        if (is_int($p['mode'] ?? null)) { $params['SPEED']=$p['mode']; }
        if (is_int($p['type_bits'] ?? null)) { $params['BITS']=$p['type_bits']; }
        if ($dial !== null) { $params['DIAL']=$dial; if (isset($params['OFFSET'])) { $params['FREQ']=$dial+$params['OFFSET']; } }
        if ($type === 'RX.DIRECTED' && ($p['integrity']['verified'] ?? null) === true
            && ($p['structurally_complete'] ?? false) === true && ($p['integrity']['status'] ?? '') === 'verified' && in_array($p['integrity']['checksum_bits'] ?? null,[16,32],true)
            && CM_FIDO_JS8_Received::hearingCall($from)
            && (CM_FIDO_JS8_Received::hearingCall($to) || CM_FIDO_JS8_Groups::validAddress($to))
            && ($to !== '@ALLCALL' || !in_array($cmd, ['QUERY CALL','QUERY MSGS','QUERY MSGS?'], true)
                || (($p['command_id'] ?? null) === ($cmd === 'QUERY CALL' ? 13 : 12) && $p['integrity']['checksum_bits'] === 16))
            && $cmd !== '' && strlen($cmd)<=32 && strlen($body)<=4096 && !preg_match('/\p{C}/u',$body.$cmd)
            && ($utc=self::utc($p['last_slot_utc'] ?? null,$now))!==null) {
            // Existing application parsers use the JS8Call completed-message EOT
            // convention. Only a checksum-verified envelope authorizes this normalization.
            $params['UTC']=$utc;
            $params['TEXT']=$to . ($cmd==='>'?'':' ') . $cmd . ($body===''?'':' '.$body) . ' ♢';
            return ['', [self::event('RX.DIRECTED',$from.': '.$params['TEXT'],$params)]];
        }
        $params['CALL']=$from;
        $params['TEXT']=$to.' '.$cmd.' '.$body;
        $params['OBS_TYPE']=$type;
        if ($type === 'RX.BUFFER' && is_int($p['frame_count'] ?? null)) {
            $params['BUFFER_FRAMES'] = max(0, min(32, $p['frame_count']));
        }
        // Keep the raw boundary for partial HEARING reports; never reconstruct missing data.
        $params['STRUCTURALLY_COMPLETE']=($p['structurally_complete'] ?? false) === true;
        // Show only bounded, machine-readable modem reasons; never echo arbitrary remote text.
        if ($type === 'RX.INCOMPLETE') {
            $reason = $p['reason'] ?? null;
            $params['MODEM_REASON'] = is_string($reason) && preg_match('/\\A[a-z][a-z0-9_]{0,47}\\z/D', $reason)
                ? $reason : 'unknown';
        }
        $completeUnverified = $type === 'RX.INCOMPLETE'
            && ($p['structurally_complete'] ?? false) === true
            && ($p['reason'] ?? '') === 'integrity_not_available'
            && ($p['integrity']['status'] ?? '') === 'unverified'
            && ($p['integrity']['verified'] ?? null) === false;
        if (in_array($p['assembly_detail'] ?? null, ['header_only','partial_body','complete_without_crc','missing_crc','bad_crc','bare_query_msgs'], true)) {
            $params['ASSEMBLY_DETAIL'] = $p['assembly_detail'];
        }
        $params['REASON']=$completeUnverified ? 'complete, unverified'
            : ($type==='RX.INCOMPLETE'?'incomplete or unverified':'frame observation');
        if ($completeUnverified && ($observedUtc = self::utc($p['last_slot_utc'] ?? null, $now)) !== null) {
            $params['OBSERVED_UTC'] = $observedUtc;
        }
        $display = $from . ': ' . $params['TEXT'];
        $heartbeatFrame = $type === 'RX.FRAME' && ($p['classification'] ?? '') === 'heartbeat';
        $subtype = $p['subtype'] ?? null;
        if ($heartbeatFrame && CM_FIDO_JS8_Received::hearingCall($from)) {
            $grid = is_string($p['grid'] ?? null) && preg_match('/\\A[A-R]{2}[0-9]{2}(?:[A-X]{2})?\\z/iD', $p['grid'])
                ? ' ' . strtoupper($p['grid']) : '';
            $label = $subtype === 'normal' ? 'HEARTBEAT' : ($subtype === 'alternate' ? 'CQ' : 'HB/CQ');
            $display = $from . ': ' . $label . ' frame' . $grid;
        }
        $events = [self::event('JS8MODEM.OBSERVATION',$display,$params)];
        // This single-frame exception authorizes only BBS heartbeat reply handling.
        // It is never normalized to RX.DIRECTED or message-level verified traffic.
        $observed = self::utc($p['observed_at'] ?? null, $now);
        if ($heartbeatFrame && $subtype === 'normal'
            && CM_FIDO_JS8_Received::hearingCall($from)
            && ($p['first'] ?? null) === true && ($p['last'] ?? null) === true
            && is_int($p['type_bits'] ?? null) && ($p['type_bits'] & 7) === 3
            && is_int($p['mode'] ?? null) && in_array($p['mode'], [0,1,4], true)
            && is_int($p['snr_db'] ?? null) && $p['snr_db'] >= -60 && $p['snr_db'] <= 60
            && is_string($p['packed'] ?? null) && strlen($p['packed']) > 0 && strlen($p['packed']) <= 128
            && is_int($p['core_utc'] ?? null)
            && $observed !== null && $observed >= ($now - 20) * 1000 && $observed <= ($now + 5) * 1000) {
            $events[] = self::event('JS8MODEM.HEARTBEAT', '', [
                'FROM'=>$from, 'SNR'=>$p['snr_db'], 'OBSERVED'=>intdiv($observed, 1000),
                'FRAME_ID'=>hash('sha256', $p['mode'] . ':' . $p['core_utc'] . ':' . $p['packed']),
            ]);
        }
        // Checksum-less commands are a distinct, narrowly allowlisted event.
        // They never become verified RX.DIRECTED messages.
        $commandIds = ['SNR?'=>0, 'HEARING?'=>3, 'GRID?'=>4, 'STATUS?'=>6,
            'INFO?'=>16, 'AGN?'=>30, 'ACK'=>14, 'SNR'=>25, 'HEARTBEAT SNR'=>29,
            'QUERY MSGS'=>12, 'QUERY MSGS?'=>12, 'YES'=>27, 'NO'=>26];
        $frames = $p['frames'] ?? null;
        $utc = self::utc($p['last_slot_utc'] ?? null, $now);
        $firstUtc = self::utc($p['first_slot_utc'] ?? null, $now);
        $directedHeader = null;
        if (is_array($frames) && array_values($frames) === $frames && count($frames) > 0 && count($frames) <= 32) {
            foreach ($frames as $frame) {
                if (is_array($frame) && in_array($frame['classification'] ?? '', ['directed','compound_directed'], true)) {
                    if ($directedHeader !== null) { $directedHeader = false; break; }
                    $directedHeader = $frame;
                }
            }
        }
        $bareQuery = $type === 'RX.INCOMPLETE' && ($p['reason'] ?? '') === 'missing_checksum'
            && ($p['command_form'] ?? '') === 'bare_query_msgs'
            && ($p['structurally_complete'] ?? null) === true
            && ($p['integrity']['status'] ?? '') === 'unverified'
            && ($p['integrity']['verified'] ?? null) === false
            && in_array($cmd, ['QUERY MSGS','QUERY MSGS?'], true)
            && ($p['command_id'] ?? null) === 12 && ($p['text'] ?? null) === ''
            && is_array($frames) && $frames !== [] && is_array($directedHeader)
            && end($frames) === $directedHeader
            && count(array_filter($frames, static fn($frame): bool => !is_array($frame)
                || !in_array($frame['classification'] ?? '', ['compound','directed','compound_directed'], true))) === 0;
        $commandBody = trim($body);
        $bodyValid = in_array($cmd, ['SNR','HEARTBEAT SNR'], true)
            ? (is_int($p['reported_snr_db'] ?? null) && $p['reported_snr_db'] >= -30 && $p['reported_snr_db'] <= 32
                && preg_match('/\A([+-][0-9]{2})(?: +MSG(?: +ID +[1-9][0-9]{0,18}(?: +\+[0-9]+\)?)?)?)?\z/D', $commandBody, $snrBody)
                && (int) $snrBody[1] === $p['reported_snr_db'])
            : ($cmd === 'YES' ? (bool) preg_match('/\AMSG(?: ID [1-9][0-9]{0,18}(?: \+[0-9]+)?)?\z/D', $commandBody)
                : $commandBody === '');
        if (($bareQuery || ($completeUnverified && !in_array($cmd, ['QUERY MSGS','QUERY MSGS?'], true)))
            && isset($commandIds[$cmd]) && ($p['command_id'] ?? null) === $commandIds[$cmd]
            && CM_FIDO_JS8_Received::hearingCall($from)
            && (CM_FIDO_JS8_Received::hearingCall($to)
                || ($bareQuery && $to === '@ALLCALL')
                || (in_array($cmd, ['SNR?','INFO?','GRID?','STATUS?','HEARING?'], true)
                    && CM_FIDO_JS8_Groups::subscribable($to)))
            && $from !== $to && $bodyValid && is_array($directedHeader)
            && is_int($directedHeader['snr_db'] ?? null)
            && $directedHeader['snr_db'] >= -60 && $directedHeader['snr_db'] <= 60
            && is_int($p['mode'] ?? null) && in_array($p['mode'], [0,1,4], true)
            && ($p['frame_count'] ?? null) === count($frames)
            && ($frames[0]['first'] ?? null) === true && ($frames[count($frames)-1]['last'] ?? null) === true
            && $utc !== null && $firstUtc !== null && $firstUtc <= $utc && $utc >= ($now - 45) * 1000
            && is_string($directedHeader['packed'] ?? null) && strlen($directedHeader['packed']) > 0
            && strlen($directedHeader['packed']) <= 128) {
            $params['UTC'] = $utc;
            $params['SNR'] = $directedHeader['snr_db'];
            $params['TEXT'] = $to . ' ' . $cmd . ($commandBody === '' ? '' : ' ' . $commandBody);
            $params['FRAME_ID'] = hash('sha256', $from . ':' . $to . ':' . $cmd . ':' . $p['mode'] . ':' . $utc . ':' . $directedHeader['packed']);
            if (in_array($cmd, ['SNR','HEARTBEAT SNR'], true)) { $params['REPORTED_SNR'] = $p['reported_snr_db']; }
            if ($bareQuery) {
                $params['COMMAND_FORM'] = 'bare_query_msgs';
                $events[0]['params']['REASON'] = 'bare query, unverified';
            }
            $events[] = self::event('JS8MODEM.COMMAND', $from . ': ' . $params['TEXT'], $params);
        }
        // Complete checksum-less free text is usable only by the explicitly
        // selected BBS weather, bulletin and microblog handlers.
        if ($completeUnverified && $cmd === '' && ($p['command_id'] ?? null) === 31
            && ($p['command_form'] ?? '') === 'checksumless_command'
            && CM_FIDO_JS8_Received::hearingCall($from)
            && (CM_FIDO_JS8_Received::hearingCall($to) || CM_FIDO_JS8_Groups::validAddress($to))
            && $from !== $to && $commandBody !== '' && strlen($commandBody) <= 512
            && !preg_match('/[^\x20-\x7e]/D', $commandBody)
            && preg_match('/\A(?:WX\?|BULL[ A-Z0-9?]*|POST\?(?: +[A-Z0-9\/]+)?|POST +[ -~]+)\z/D', $commandBody)
            && is_array($directedHeader) && is_int($directedHeader['snr_db'] ?? null)
            && $directedHeader['snr_db'] >= -60 && $directedHeader['snr_db'] <= 60
            && is_int($p['mode'] ?? null) && in_array($p['mode'], [0,1,4], true)
            && ($p['frame_count'] ?? null) === count($frames)
            && ($frames[0]['first'] ?? null) === true && ($frames[count($frames)-1]['last'] ?? null) === true
            && $utc !== null && $firstUtc !== null && $firstUtc <= $utc && $utc >= ($now - 45) * 1000
            && is_string($directedHeader['packed'] ?? null) && strlen($directedHeader['packed']) > 0
            && strlen($directedHeader['packed']) <= 128) {
            $p2 = $params;
            $p2['UTC'] = $utc;
            $p2['SNR'] = $directedHeader['snr_db'];
            $p2['TEXT'] = $to . ' ' . $commandBody . ' ♢';
            $p2['FRAME_ID'] = hash('sha256', $from . ':' . $to . ':text:' . $p['mode'] . ':' . $utc . ':' . $directedHeader['packed']);
            $events[] = self::event('JS8MODEM.COMPLETE_TEXT', $from . ': ' . $p2['TEXT'], $p2);
        }
        return ['', $events];
    }
}
