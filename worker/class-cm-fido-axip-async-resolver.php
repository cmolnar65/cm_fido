<?php
declare(strict_types=1);

/** Resolve each MAP outside the AX/IP receive and timer loop. */
final class CM_FIDO_AXIP_Async_Resolver
{
    private array $jobs = [];
    private $log;
    private array $retry = [];

    private function failed(string $call, float $now): void
    {
        $delay = min(300, 2 * ($this->retry[$call]['delay'] ?? 5));
        $this->retry[$call] = ['delay'=>$delay, 'at'=>$now+$delay];
    }

    public function health(array $peers): array
    {
        $result = [];
        foreach ($peers as $call => $map) {
            $result[$call] = ['state'=>isset($this->retry[$call]) ? (empty($map['resolved']) ? 'unavailable' : 'stale')
                : (isset($this->jobs[$call]) ? 'resolving' : (empty($map['resolved']) ? 'pending' : 'ready')),
                'retry_at'=>(int) ($this->retry[$call]['at'] ?? 0)];
        }
        return $result;
    }
    private const TIMEOUT = 15.0;
    private const CHILD = <<<'PHP'
$host = (string) ($argv[1] ?? '');
$ipv6 = ($argv[2] ?? '') === '1';
$addresses = [];
if (function_exists('dns_get_record')) {
    $records = @dns_get_record($host, DNS_A | ($ipv6 ? DNS_AAAA : 0));
    foreach (is_array($records) ? $records : [] as $record) {
        $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($address !== '' && filter_var($address, FILTER_VALIDATE_IP, $ipv6 ? 0 : FILTER_FLAG_IPV4)) {
            $addresses[] = $address;
        }
    }
}
if ($addresses === []) {
    $address = gethostbyname($host);
    if ($address !== $host && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $addresses[] = $address;
    }
}
echo json_encode(array_values(array_unique($addresses)));
PHP;

    public function __construct(callable $log)
    {
        $this->log = $log;
    }

    /** Schedule one independent resolver per peer. Return peers that could not start. */
    public function schedule(array &$peers, float $now, ?array $only = null): array
    {
        $failed = [];
        foreach ($peers as $call => &$peer) {
            if ($only !== null && !isset($only[$call])) continue;
            $host = trim((string) ($peer['host'] ?? ''), " \t\n\r\0\x0B[]");
            $ipv6 = !empty($peer['ipv6']);
            if ($host === '' || isset($this->jobs[$call])) {
                continue;
            }
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || ($ipv6 && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))) {
                unset($this->retry[$call]);
                self::apply($peer, $host, $ipv6, [$host], (int) $now);
                continue;
            }
            $pipes = [];
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Launch a bounded DNS helper without a shell to keep radio timers responsive.
            $process = function_exists('proc_open') ? @proc_open(
                [PHP_BINARY, '-r', self::CHILD, $host, $ipv6 ? '1' : '0'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
                $pipes
            ) : false;
            if (!is_resource($process) || !isset($pipes[1])) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
                $this->failed((string) $call, $now);
                $failed[] = (string) $call;
                ($this->log)(['event' => 'map_resolver_start_failed', 'peer' => (string) $call]);
                continue;
            }
            stream_set_blocking($pipes[1], false);
            $this->jobs[$call] = ['process' => $process, 'output' => $pipes[1], 'bytes' => '',
                'host' => $host, 'ipv6' => $ipv6, 'started' => $now, 'timed_out' => false];
        }
        unset($peer);
        return $failed;
    }

    /** Poll every child without waiting for a different peer. */
    public function tick(array &$peers, float $now): void
    {
        foreach ($this->jobs as $call => &$job) {
            $part = stream_get_contents($job['output'], max(1, 16385 - strlen($job['bytes'])));
            if (is_string($part)) {
                $job['bytes'] .= $part;
            }
            if (!$job['timed_out'] && ($now - $job['started'] >= self::TIMEOUT || strlen($job['bytes']) > 16384)) {
                $job['timed_out'] = true;
                proc_terminate($job['process']);
                ($this->log)(['event' => 'map_resolve_timeout', 'peer' => (string) $call]);
            }
            $status = proc_get_status($job['process']);
            if (is_array($status) && !empty($status['running'])) {
                if ($job['timed_out'] && $now - $job['started'] >= self::TIMEOUT + 2) {
                    proc_terminate($job['process'], 9);
                }
                continue;
            }
            $part = stream_get_contents($job['output'], max(1, 16385 - strlen($job['bytes'])));
            if (is_string($part)) {
                $job['bytes'] .= $part;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the resolver pipe to avoid blocking AX/IP timers on DNS.
            fclose($job['output']);
            proc_close($job['process']);
            $addresses = strlen($job['bytes']) <= 16384 ? json_decode($job['bytes'], true) : null;
            if (isset($peers[$call])) {
                if (!$job['timed_out'] && is_array($addresses)
                    && self::apply($peers[$call], $job['host'], $job['ipv6'], $addresses, (int) $now)) {
                    unset($this->retry[$call]);
                } else {
                    $this->failed((string) $call, $now);
                    if (!$job['timed_out']) ($this->log)(['event'=>'map_resolve_failed','peer'=>(string) $call]);
                }
            }
            unset($this->jobs[$call]);
        }
        unset($job);
        $this->retry = array_intersect_key($this->retry, $peers);
        $due = array_filter($this->retry, static fn($item) => $item['at'] <= $now);
        if ($due) $this->schedule($peers, $now, $due);
    }

    public static function apply(array &$peer, string $host, bool $ipv6, array $addresses, int $now): bool
    {
        if (trim((string) ($peer['host'] ?? ''), " \t\n\r\0\x0B[]") !== $host
            || (!empty($peer['ipv6'])) !== $ipv6) {
            return false;
        }
        $valid = [];
        foreach ($addresses as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, $ipv6 ? 0 : FILTER_FLAG_IPV4)) {
                $valid[] = $address;
            }
        }
        $valid = array_values(array_unique($valid));
        if ($valid === []) {
            return false;
        }
        $peer['resolved'] = $valid;
        $seen = (int) ($peer['last_seen'] ?? 0);
        $current = (string) ($peer['endpoint']['address'] ?? '');
        if (empty($peer['learned_endpoint']) || ($seen > 0 && $now - $seen >= 900 && !in_array($current, $valid, true))) {
            $peer['endpoint'] = ['address' => $valid[0], 'port' => (int) $peer['port']];
            $peer['learned_endpoint'] = false;
        }
        return true;
    }

    public function close(): void
    {
        foreach ($this->jobs as $job) {
            proc_terminate($job['process'], 9);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the resolver pipe to avoid blocking AX/IP timers on DNS.
            fclose($job['output']);
            proc_close($job['process']);
        }
        $this->jobs = [];
    }
}
