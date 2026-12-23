<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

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
    private function observePassive(array $message, int $now): ?array
    {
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
