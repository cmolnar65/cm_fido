<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/../includes/class-cm-fido-radio-archive.php';
require_once __DIR__ . '/class-cm-fido-js8-rf-backend.php';
require_once __DIR__ . '/class-cm-fido-js8-rx-protection.php';
require_once __DIR__ . '/class-cm-fido-js8net-receive.php';

/** Receive-only JS8Net WebSocket connection for the radio-port worker. */
final class CM_FIDO_JS8Net_Port implements CM_FIDO_JS8_RF_Backend
{
    use CM_FIDO_JS8_Passive_Receive;

    public function supportsTransmit(): bool { return false; }
    private CM_FIDO_JS8Net_Receive $receiver;
    private CM_FIDO_JS8_RX_Protection $rxProtection;
    private ?int $dial = null;
    private int $dialTime = 0;
    private ?bool $ptt = null;
    private string $grid = "";
    private string $lastError = "";
    private string $rxStatus = "";
    private const MAX_MESSAGE = 262144;
    private CM_FIDO_Radio_Archive $archive;
    private $socket = null;
    private string $buffer = '';
    private ?string $upgradeKey = null;
    private ?string $fragment = null;
    private float $retryAt = 0;
    private float $handshakeDeadline = 0;
    private float $lastRead = 0;
    private bool $enabled = true;
    private ?string $stationCall = null;
    private bool $rigOnline = false;
    private ?string $lastDecode = null;
    /** Live normalized frames since this worker instance started. */
    private int $receivedFrames = 0;
    private string $generation;
    private int $sequence = 0;
    private array $events = [];

    public function __construct(private array $port, private array $receivedStations = [],
        private array $activityHistory = [], private string $localCall = '', private array $hearing = [], private array $groups = [])
    {
        $this->receiver = new CM_FIDO_JS8Net_Receive();
        $this->rxProtection = new CM_FIDO_JS8_RX_Protection();
        $this->rxProtection->configure($port);
        $this->receivedStations = CM_FIDO_JS8_Received::normalizeObservations($this->receivedStations);
        $this->hearing = CM_FIDO_JS8_Received::normalizeObservations($this->hearing);
        $this->archive = new CM_FIDO_Radio_Archive((int) ($port['portnum'] ?? 0), 'js8net', $port);
        $this->archive->event('EVENT', 'worker.start', time());
        $this->generation = bin2hex(random_bytes(12));
    }

    public function checkSettings(array $saved, float $now): void
    {
        $this->enabled = ($saved['driver'] ?? '') === 'js8net' && !empty($saved['enabled'])
            && ($saved['host'] ?? null) === $this->port['host'] && ($saved['tcpport'] ?? null) === $this->port['tcpport']
            && ($saved['channel'] ?? 0) === ($this->port['channel'] ?? 0);
        if ($this->enabled) {
            $this->port = $saved;
            $this->rxProtection->configure($saved);
        } else {
            $this->cancelConnect();
            $this->receiver->clear();
            $this->rxProtection->clear();
        }
        $this->archive->configure($this->enabled ? $saved : [], (int) $now, $this->stationCall ?? '');
        if (!$this->enabled && is_resource($this->socket)) {
            $this->disconnect($now);
        }
    }

    public function tick(float $now): void
    {
        if (!$this->enabled) {
            return;
        }
        if (!is_resource($this->socket)) {
            if ($now >= $this->retryAt) {
                $this->connect($now);
            }
            return;
        }

        $bytes = @fread($this->socket, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the WebSocket.
        if ($bytes === false || feof($this->socket)) {
            $this->disconnect($now);
            return;
        }
        if ($bytes !== '') {
            $this->lastRead = $now;
            $this->buffer .= $bytes;
        }
        if (($this->stationCall === null && $now >= $this->handshakeDeadline) || $now - $this->lastRead > 60) {
            $this->disconnect($now);
            return;
        }
        if ($this->upgradeKey !== null && !$this->upgrade($now)) {
            return;
        }
        while (is_resource($this->socket) && $this->readFrame($now)) {
            // Drain complete frames from this read.
        }
    }

    private function connect(float $now): void
    {
        $host = $this->port['host'];
        $endpoint = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $this->port['tcpport'];
        if (!$this->connectStep($now)) { return; }
        $this->upgradeKey = base64_encode(random_bytes(16));
        $this->lastRead = $now;
        $this->handshakeDeadline = $now + 5;
        $request = "GET /ws HTTP/1.1\r\nHost: " . $endpoint . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " . $this->upgradeKey . "\r\n\r\n";
        $this->write($request, $now);
    }

    private function upgrade(float $now): bool
    {
        $end = strpos($this->buffer, "\r\n\r\n");
        if (($end === false && strlen($this->buffer) > 8192) || ($end !== false && $end > 8192)) {
            $this->disconnect($now);
            return false;
        }
        if ($end === false) {
            return false;
        }
        $lines = explode("\r\n", substr($this->buffer, 0, $end));
        $status = array_shift($lines);
        $headers = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        $expected = base64_encode(sha1($this->upgradeKey . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/^HTTP\/1\.1 101(?: |$)/', $status)
            || strtolower($headers['upgrade'] ?? '') !== 'websocket'
            || !in_array('upgrade', array_map('trim', explode(',', strtolower($headers['connection'] ?? ''))), true)
            || ($headers['sec-websocket-accept'] ?? '') !== $expected) {
            $this->disconnect($now);
            return false;
        }
        $this->buffer = substr($this->buffer, $end + 4);
        $this->upgradeKey = null;
        return true;
    }

    private function readFrame(float $now): bool
    {
        if (strlen($this->buffer) < 2) {
            return false;
        }
        $first = ord($this->buffer[0]);
        $second = ord($this->buffer[1]);
        $opcode = $first & 15;
        $final = (bool) ($first & 128);
        $length = $second & 127;
        if (($first & 112) || ($second & 128) || !in_array($opcode, [0, 1, 8, 9, 10], true)
            || ($opcode >= 8 && (!$final || $length > 125))) {
            $this->disconnect($now);
            return false;
        }
        $header = match ($length) {126 => 4, 127 => 10, default => 2};
        if (strlen($this->buffer) < $header) {
            return false;
        }
        if ($header === 4) {
            $length = unpack('n', substr($this->buffer, 2, 2))[1];
        } elseif ($header === 10) {
            $length = substr($this->buffer, 2, 4) === "\0\0\0\0"
                ? unpack('N', substr($this->buffer, 6, 4))[1] : self::MAX_MESSAGE + 1;
        }
        if ($length > self::MAX_MESSAGE || ($opcode === 0 && strlen($this->fragment ?? '') + $length > self::MAX_MESSAGE)) {
            $this->disconnect($now);
            return false;
        }
        if (strlen($this->buffer) < $header + $length) {
            return false;
        }
        $payload = substr($this->buffer, $header, $length);
        $this->buffer = substr($this->buffer, $header + $length);
        if ($opcode === 8 || ($opcode === 0 && $this->fragment === null) || ($opcode === 1 && $this->fragment !== null)) {
            $this->disconnect($now);
            return false;
        }
        if ($opcode === 9) {
            $mask = random_bytes(4);
            $this->write("\x8a" . chr(128 | $length) . $mask . ($payload ^ str_repeat($mask, (int) ceil($length / 4))), $now);
        } elseif ($opcode < 8) {
            $message = ($this->fragment ?? '') . $payload;
            $this->fragment = $final ? null : $message;
            if ($final) {
                $this->receive($message, $now);
            }
        }
        return true;
    }

    private function receive(string $message, float $now): void
    {
        $event = json_decode($message, true, 16);
        if (!is_array($event)) {
            return;
        }
        $type = $event['type'] ?? '';
        if ($type === 'hello' && $this->stationCall === null && is_string($event['callsign'] ?? null)) {
            $call = strtoupper($event['callsign']);
            if (!CM_FIDO_JS8_Received::hearingCall($call)) {
                $this->lastError = 'Invalid JS8Net station identity';
                $this->disconnect($now);
                return;
            }
            $this->stationCall = $call;
            $grid = $event['grid'] ?? '';
            $this->grid = is_string($grid) && preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}[0-9]{2})?$/D', strtoupper($grid)) ? strtoupper($grid) : '';
            $this->lastError = '';
            // Hello's cached rig snapshot and decode history are not fresh RF evidence.
            $this->rigOnline = ($event['rig']['online'] ?? false) === true;
            $this->archive->event('EVENT', 'api.connected', (int)$now, ['local'=>$call]);
            $this->record('JS8Net connected: '.$call.' '.$this->grid, (int)$now);
        } elseif ($this->stationCall !== null && $type === 'rig_state') {
            $online = ($event['online'] ?? false) === true;
            $dial = $event['rx_frequency'] ?? null;
            $dial = $online && is_int($dial) && $dial > 0 && $dial <= 10000000000 ? $dial : null;
            $ptt = $online && is_bool($event['ptt'] ?? null) ? $event['ptt'] : null;
            if ($dial !== $this->dial || !$online) {
                $this->receiver->clear();
                $this->rxProtection->clear();
            }
            if ($online !== $this->rigOnline || $dial !== $this->dial || $ptt !== $this->ptt) {
                $this->record('JS8Net rig '.($online ? 'online' : 'offline').' dial='.($dial ?? 'unknown').' PTT='.($ptt === null ? 'unknown' : ($ptt ? 'ON' : 'OFF')), (int)$now);
                $this->archive->event('EVENT','rig.state',(int)$now,['local'=>$this->stationCall,'dial'=>$dial,'status'=>$online?'online':'offline']);
            }
            $this->rigOnline=$online; $this->dial=$dial; $this->dialTime=$dial===null?0:(int)$now; $this->ptt=$ptt;
        } elseif ($this->stationCall !== null && $type === 'decoded') {
            $frame = CM_FIDO_JS8Net_Receive::frame($event, $this->dialTime >= $now-45 ? $this->dial : null, (int)$now);
            if ($frame===null) { return; }
            $p=$frame['params']; $text=$frame['value'];
            $details=[];
            foreach (['SNR','DIAL','OFFSET','SPEED','BITS'] as $key) {
                if (isset($p[$key])) { $details[]=$key.'='.$p[$key]; }
            }
            $this->lastDecode=gmdate('c',(int)$now);
            $this->record('RX.ACTIVITY '.$text.' ['.implode(' ',$details).']', (int)$now);
            $this->archive->event('RX','decoded',(int)$now, ['local'=>$this->stationCall,'mode'=>'JS8',
                'status'=>'api_frame_observed','text'=>$text,'dial'=>$p['DIAL']??null,'frequency'=>$p['FREQ']??null,
                'offset'=>$p['OFFSET'],'speed'=>$p['SPEED'],'snr'=>$p['SNR']??null], true);
            // Only live slots can affect receive protection or passive observations.
            if (!isset($p['UTC'])) { return; }
            ++$this->receivedFrames;
            if (($p['BITS'] & 1) && !($p['BITS'] & 4)
                && preg_match('~\A([A-Z0-9/]+):? +([A-Z0-9/@]+)(?: +|$)~D', $text,$m)
                && CM_FIDO_JS8_Received::hearingCall($m[1])) {
                $frame['params']['FROM']=$m[1]; $frame['params']['TO']=$m[2];
                $frame['value']=$m[1].': '.ltrim(substr($text,strlen($m[1])+(isset($text[strlen($m[1])]) && $text[strlen($m[1])]===':' ? 1 : 0)));
            }
            if (is_string($frame['params']['FROM'] ?? null)) {
                $this->recordJs8Heard($frame['params']['FROM'], (int) $now);
            } elseif (($p['BITS'] & 1) && preg_match('~\\A([A-Z0-9/]+):(?:\\s|$)~D', $text, $source)) {
                $this->recordJs8Heard($source[1], (int) $now);
            }
            if ($this->stationCall === $this->localCall) {
                $this->rxProtection->receive($frame,$this->localCall,(int)$now);
                $rx = $this->rxProtection->status((int)$now);
                if ($rx !== $this->rxStatus) { $this->record('RX protection observed: '.$rx,(int)$now); $this->rxStatus=$rx; }
            }
            // Retain original frame text for assembly (not the normalized protection header).
            $frame['value']=$text;
            $message=$this->receiver->push($frame,(int)$now);
            if ($message===null) { return; }
            $params=$message['params'];
            $description='RX.ASSEMBLED (observation only) '.$message['value'];
            $this->record($description,(int)$now);
            $this->observePassive($message,(int)$now);
            $this->rememberActivity($params['FROM'],$description,(int)$now,null,$params);
            $this->archive->event('RX','RX.ASSEMBLED',(int)$now, [
                'local'=>$this->stationCall,'from'=>$params['FROM'],'to'=>$params['TO'],'text'=>$message['value'],
                'dial'=>$params['DIAL']??null,'frequency'=>$params['FREQ']??null,'offset'=>$params['OFFSET'],
                'speed'=>$params['SPEED'],'mode'=>'JS8','status'=>'locally_assembled_observation_only'], true);
        } elseif ($type === 'error' && is_string($event['message'] ?? null)) {
            $this->lastError=substr((string)preg_replace('/[\x00-\x1f\x7f]/',' ',$event['message']),0,240);
            $this->record('JS8Net error: '.$this->lastError,(int)$now);
            $this->archive->event('EVENT','engine.error',(int)$now,['status'=>'error','local'=>$this->stationCall??'']);
        }
    }

    private function record(string $description, int $now): void
    {
        $this->events[]=['seq'=>++$this->sequence,'time'=>$now,'js8'=>substr($description,0,2300)];
        if (count($this->events)>100) { array_shift($this->events); }
    }

    private function write(string $bytes, float $now): void
    {
        if (@fwrite($this->socket, $bytes) !== strlen($bytes)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the WebSocket.
            $this->disconnect($now);
        }
    }

    private function disconnect(float $now): void
    {
        $this->archive->event('EVENT', 'api.disconnected', (int) $now, ['local' => $this->stationCall ?? '']);
        if (is_resource($this->socket)) { fclose($this->socket); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the WebSocket.
        $this->socket = null;
        $this->buffer = '';
        $this->upgradeKey = $this->fragment = $this->stationCall = null;
        $this->rigOnline = false;
        $this->dial = null; $this->dialTime = 0; $this->ptt = null;
        $this->receiver->clear(); $this->rxProtection->clear();
        $this->retryAt = $now + 5;
    }

    public function archiveStop(int $now): void
    {
        $this->cancelConnect();
        $this->archive->event('EVENT', 'worker.stop', $now, ['local' => $this->stationCall ?? '']);
    }

    public function status(): array
    {
        return [
            'port' => $this->port['portnum'], 'driver' => 'js8net', 'host' => $this->port['host'],
            'tcpport' => $this->port['tcpport'], 'channel' => $this->port['channel'], 'listen_only' => true,
            'endpoint_enabled' => $this->enabled, 'connecting' => $this->connecting !== null,
            'connection_state' => !$this->enabled ? 'waiting' : ($this->stationCall !== null ? 'connected' : (is_resource($this->socket) ? 'connecting' : 'waiting')),
            'station_call' => $this->stationCall, 'station_grid' => $this->grid, 'rig_online' => $this->rigOnline,
            'dial'=>$this->dialTime >= time()-45 ? $this->dial : null,'dial_time'=>$this->dialTime,'ptt'=>$this->dialTime >= time()-45 ? $this->ptt : null,'last_error'=>$this->connectError ?: $this->lastError,
            'rx_protection'=>$this->rxProtection->status(time()),'rx_buffers'=>$this->receiver->count(time()),
            'received_frames'=>$this->receivedFrames,
            'beacon_types'=>[], 'groups'=>null, 'groups_time'=>0, 'last_decode' => $this->lastDecode, 'radio_archive' => $this->archive->status(),
        ];
    }

    public function monitor(): array
    {
        return ['generation' => $this->generation, 'latest' => $this->sequence, 'events' => $this->events];
    }
}
