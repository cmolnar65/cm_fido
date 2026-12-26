<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

require_once __DIR__ . '/class-cm-fido-radio-tcp.php';

/** Reuse the radio worker's asynchronous DNS, address fallback and TCP deadlines.
 * JS8 owns all protocol traffic after the connection is established. */
final class CM_FIDO_JS8_Connector extends CM_FIDO_Radio_TCP
{
    public function poll(float $now)
    {
        $this->tick($now, static function (): void {});
        return $this->detachConnectedStream();
    }

    protected function onConnect(float $now): void {}
    protected function resetDecoder(): void {}
    protected function decode(string $bytes, callable $receive): bool { return false; }
    protected function encodeFrame(int $channel, string $frame): string { throw new LogicException('JS8 owns protocol writes'); }
}

/** Shared worker contract. Transmit eligibility is separate from modem capabilities. */
interface CM_FIDO_JS8_RF_Backend
{
    public function supportsTransmit(): bool;
    public function tick(float $now): void;
    public function archiveStop(int $now): void;
    public function status(): array;
    public function monitor(): array;
    public function activity(int $cutoff): array;
    public function hearing(int $cutoff): array;
    public function groups(int $cutoff, int $now): array;
    public function stations(): array;
}

/** Common passive observations; no mailbox, radio control or transmit side effects. */
trait CM_FIDO_JS8_Passive_Receive
{
    private ?CM_FIDO_JS8_Connector $connecting = null;
    private string $connectError = '';

    private function cancelConnect(): void
    {
        $this->connecting?->close();
        $this->connecting = null;
        $this->connectError = '';
    }

    private function connectStep(float $now): bool
    {
        $this->connecting ??= new CM_FIDO_JS8_Connector($this->port['host'], (int) $this->port['tcpport'], []);
        $stream = $this->connecting->poll($now);
        if (is_resource($stream)) {
            $this->socket = $stream;
            $this->cancelConnect();
            return true;
        }
        $status = $this->connecting->status($now);
        if ($status['connection_state'] === 'waiting') {
            $this->cancelConnect();
            $this->connectError = $status['last_error'] ?? 'Connection failed';
            $this->retryAt = $now + 5 + (($this->port['portnum'] ?? 0) % 17) * 0.07;
        }
        return false;
    }

    private array $js8HeardLog = [];
    private bool $js8HeardLogError = false;

    /** Record an observed source only; no RF content or inferred identities. */
    private function recordJs8Heard(string $call, int $now): void
    {
        $call = strtoupper(trim($call));
        $port = (int) ($this->port['portnum'] ?? 0);
        $driver = (string) ($this->port['driver'] ?? '');
        if ($port < 3 || $port > 255 || !in_array($driver, ['js8','js8net','js8modem'], true)
            || !CM_FIDO_JS8_Received::hearingCall($call) || $call === strtoupper($this->localCall)
            || ($this->js8HeardLog[$call] ?? 0) === $now
            || !method_exists('CM_FIDO_KISS_Port_Settings', 'js8StateDirectory')) { return; }
        $this->js8HeardLog[$call] = $now;
        if (count($this->js8HeardLog) > 1024) { array_shift($this->js8HeardLog); }
        $file = CM_FIDO_KISS_Port_Settings::js8StateDirectory() . '/mheard-port-' . $port . '.jsonl';
        if (!class_exists('CM_FIDO_File_Retention', false)) { require_once __DIR__ . '/class-cm-fido-file-retention.php'; }
        if (!method_exists('CM_FIDO_File_Retention', 'append')) { return; }
        $line = json_encode(['port'=>$port, 'source'=>$call, 'received_at'=>gmdate('c', $now),
            'transport'=>$driver], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n";
        $ok = !is_link($file) && CM_FIDO_File_Retention::append($file, $line);
        if (!$ok && !$this->js8HeardLogError) {
            $this->record('JS8 MHEARD log unavailable', $now);
        }
        $this->js8HeardLogError = !$ok;
    }

    private function observePassive(array $message, int $now): ?array
    {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $type = $message['type'] ?? '';
        if (in_array($type, ['RX.DIRECTED','RX.ACTIVITY','RX.SPOT'], true)) {
            $call = is_string($params['FROM'] ?? null) ? $params['FROM'] : '';
            if ($call === '' && $type === 'RX.SPOT' && is_string($params['CALL'] ?? null)) { $call = $params['CALL']; }
            if ($call === '' && $type === 'RX.ACTIVITY' && is_string($message['value'] ?? null)
                && preg_match('~\A([A-Z0-9/]+):~i', $message['value'], $m)) { $call = $m[1]; }
            $this->recordJs8Heard($call, $now);
        }
        $group = CM_FIDO_JS8_Groups::observation($message, $now, $this->localCall);
        if ($group !== null) {
            $known = false;
            $cutoff = CM_FIDO_JS8_Received::activityCutoff($this->port, $now);
            foreach ($this->groups as $existing) {
                if ($existing['group'] === $group['group'] && $existing['time'] >= $cutoff) {
                    $known = true;
                    break;
                }
            }
            $key = CM_FIDO_JS8_Groups::key($group);
            if (($this->groups[$key]['time'] ?? 0) >= $cutoff) {
                $group['first'] = $this->groups[$key]['first'];
            }
            unset($this->groups[$key]);
            $this->groups[$key] = $group;
            if (count($this->groups) > CM_FIDO_JS8_Groups::MAX_ROWS) { array_shift($this->groups); }
            if (!$known) {
                $this->record('New group discovered: ' . $group['group'] . ' from ' . $group['call'], $now);
            }
        }
        $report = CM_FIDO_JS8_Received::hearingReport($message, $now);
        if ($report !== null) {
            $key = CM_FIDO_JS8_Received::observationKey($report);
            unset($this->hearing[$key]);
            $this->hearing[$key] = $report;
            if (count($this->hearing) > CM_FIDO_JS8_Received::MAX_STATIONS) {
                array_shift($this->hearing);
            }
        }
        $spot = CM_FIDO_JS8_Received::spot($message, $now);
        if ($spot !== null) {
            $key = CM_FIDO_JS8_Received::observationKey($spot);
            unset($this->receivedStations[$key]);
            $this->receivedStations[$key] = $spot;
            if (count($this->receivedStations) > CM_FIDO_JS8_Received::MAX_STATIONS) {
                array_shift($this->receivedStations);
            }
        }
        return $spot;
    }

    private function rememberActivity(string $call, string $text, int $now, ?int $remoteSnr = null, array $params = []): void
    {
        $call = strtoupper($call);
        if (!preg_match('~\A[A-Z0-9]{1,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $call)) {
            return;
        }
        $entry = ['call' => $call, 'time' => $now, 'text' => substr($text, 0, 600),
            'dial' => is_int($params['DIAL'] ?? null) ? $params['DIAL'] : null,
            'frequency' => is_int($params['FREQ'] ?? null) ? $params['FREQ'] : null];
        if ($remoteSnr !== null) {
            $entry['remote_snr'] = $remoteSnr;
        }
        $this->activityHistory[] = $entry;
        if (count($this->activityHistory) > CM_FIDO_JS8_Received::MAX_ACTIVITY) {
            array_shift($this->activityHistory);
        }
    }

    public function activity(int $cutoff): array
    {
        $this->activityHistory = array_values(array_filter($this->activityHistory,
            static fn(array $row): bool => $row['time'] >= $cutoff));
        return $this->activityHistory;
    }

    public function hearing(int $cutoff): array
    {
        return array_filter($this->hearing, static fn(array $row): bool => $row['time'] >= $cutoff);
    }

    public function groups(int $cutoff, int $now): array
    {
        $this->groups = CM_FIDO_JS8_Groups::normalize($this->groups, $cutoff, $now);
        return ['endpoint'=>CM_FIDO_JS8_Groups::endpoint($this->port), 'rows'=>$this->groups];
    }

    public function stations(): array
    {
        return $this->receivedStations;
    }

}
