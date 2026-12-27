<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

/** One bounded, disposable reader. Never pass a WordPress connection across processes. */
final class CM_FIDO_AXIP_Refresh
{
    private $process = null;
    private $output;
    private $input;
    private string $writing = '';
    private string $pending = '';
    private string $bytes = '';
    private float $started = 0;
    private float $next = 0;
    private bool $aborted = false;
    private const LIMIT = 4194304;

    public function __construct(private array $command, private bool $selection = false,
        private bool $publisher = false) {}

    public function publish(array $snapshot): bool
    {
        $bytes = json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!$this->publisher || !$bytes || strlen($bytes)>self::LIMIT) return false;
        $this->pending = $bytes;
        return true;
    }

    public function tick(float $now): ?array
    {
        if (!$this->process) {
            if ($now < $this->next) return null;
            $this->next = $now + ($this->publisher ? 2 : 10);
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Isolate blocking database refreshes in a PHP subprocess with nonblocking parent pipes.
            $this->process = function_exists('proc_open') ? @proc_open($this->command,
                [0=>$this->publisher ? ['pipe','r'] : ['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','a']], $pipes) : false;
            if (!$this->process) return ['error'=>'reader_unavailable'];
            if ($this->publisher) {
                $this->input = $pipes[0];
                stream_set_blocking($this->input,false);
                $this->writing = $this->pending;
                $this->pending = '';
            }
            $this->output = $pipes[1];
            stream_set_blocking($this->output, false);
            $this->started = $now;
            $this->aborted = false;
            $this->bytes = '';
            return null;
        }
        if (is_resource($this->input)) {
            if ($this->writing !== '') {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Service local pipes and sockets outside the link loop without blocking other ports.
                $written = @fwrite($this->input,$this->writing,131072);
                if ($written === false) $this->aborted = true;
                else $this->writing = substr($this->writing,$written);
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
            if ($this->aborted || $this->writing === '') fclose($this->input);
        }
        $this->bytes .= (string) stream_get_contents($this->output, 131072);
        if ($now - $this->started > 15 || strlen($this->bytes) > self::LIMIT) {
            $this->aborted = true;
            proc_terminate($this->process, 9);
        }
        $status = proc_get_status($this->process);
        if ($status['running']) return null;
        $this->bytes .= (string) stream_get_contents($this->output, 131072);
        $this->close();
        if ($this->aborted || strlen($this->bytes) > self::LIMIT) return ['error'=>'reader_limit'];
        if ($status['exitcode'] !== 0) return ['error'=>'reader_failed'];
        $value = json_decode($this->bytes, true);
        if ($this->publisher) return is_bool($value['requested'] ?? null) ? $value : ['error'=>'publisher_failed'];
        if ($this->selection) return is_array($value) ? $value : ['error'=>'selection_failed'];
        if (!is_array($value) || !isset($value['config'],$value['routes'],$value['startup'])
            || !is_array($value['config']) || !is_array($value['routes']) || !is_array($value['pending'] ?? null)
            || !is_bool($value['config']['enabled'] ?? null) || !isset($value['space'])
            || !array_key_exists('queued',$value) || ($value['queued'] !== null && !is_array($value['queued']))) return ['error'=>'refresh_failed'];
        return $value;
    }

    public function close(): void
    {
        if (!$this->process) return;
        if (proc_get_status($this->process)['running']) proc_terminate($this->process, 9);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
        if (is_resource($this->input)) fclose($this->input);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
        fclose($this->output);
        proc_close($this->process);
        $this->process = null;
    }

    /** Include login, chat, beacon and gateway settings copied at startup. */
    public static function startup(): string
    {
        $mail = (array) get_option('cm_fido_packet_mail_config', []);
        $gateway = (array) get_option('cm_fido_settings', []);
        return hash('sha256', serialize([
            CM_FIDO_Packet_Chat::enabled(),
            array_intersect_key(CM_FIDO_Winlink::settings(), ['gateway'=>1,'rms_call'=>1]),
            array_intersect_key($mail, array_flip(['ctext','infomsg','bbs_appl_call','chat_appl_call','chat_link_alias',
                'chat_link_enabled','chat_link_peers','beacon_mail_port1','beacon_mail_interval'])),
            array_intersect_key($mail['port1'] ?? [], ['port_id'=>1,'mheard'=>1]),
            array_intersect_key($mail['port2'] ?? [], ['port_id'=>1,'mheard'=>1]),
            array_intersect_key($gateway, array_flip(['ip_gateway_enabled','ip_gateway_address','ip_gateway_neighbors'])),
        ]));
    }

    /** Compare only saved fields, never DNS/NAT state or traffic counters. */
    private static function map(array $map): array
    {
        return array_diff_key($map, array_flip(['resolved','endpoint','learned_endpoint','last_seen',
            'accepted_frames_received','last_keepalive']));
    }

    /** Open all new sockets before releasing any old socket, including on partial bind failure. */
    public static function rebind(array &$sockets, array $listeners): void
    {
        $keep = $old = $add = [];
        foreach ($sockets as $socket) {
            if (isset($socket['raw_socket'])) $keep[] = $socket;
            else $old[$socket['port'] . ':' . (int) $socket['ipv6']] = $socket;
        }
        foreach ($listeners as $listener) {
            $key = $listener['port'] . ':' . (int) $listener['ipv6'];
            if (!isset($old[$key])) $add[] = $listener;
            else {
                $keep[] = $old[$key];
                unset($old[$key]);
            }
        }
        $opened = cm_fido_axip_open_sockets($add);
        $sockets = array_merge($keep, $opened);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
        foreach ($old as $socket) fclose($socket['socket']);
    }

    /** Only unreserved, disconnected UDP endpoints can be replaced in place. */
    public static function apply(array &$config, array &$peers, array &$sockets, array $next, array $reserved,
        array $chat, bool $startupChanged, bool $restartEnabled, callable $disconnected, callable $changed): string
    {
        if (!is_bool($next['enabled'] ?? null) || ($next['enabled'] &&
            (!is_array($next['peers'] ?? null) || !is_array($next['listeners'] ?? null)
             || empty($next['nodecall'])))) return 'invalid_config';
        if (empty($next['enabled'])) return $reserved ? 'disabled_pending_stop' : 'disabled';
        $global = array_flip(['peers','listeners']);
        $restart = $startupChanged || array_diff_key($config,$global) !== array_diff_key($next,$global);
        $changes = [];
        foreach ($config['peers'] + $next['peers'] as $call => $_) {
            $old = self::map($config['peers'][$call] ?? []);
            $new = self::map($next['peers'][$call] ?? []);
            if ($old === $new) continue;
            $policy = array_flip(['persistent_link','keepalive','diagnostics']);
            $local = array_diff_key($old,$policy) === array_diff_key($new,$policy);
            if (!$local && (isset($chat[$call]) || !empty($old['raw']) || !empty($new['raw'])
                || !empty($old['tcp_mode']) || !empty($new['tcp_mode'])
                || !empty($old['allow_transit']) || !empty($new['allow_transit']))) $restart = true;
            $changes[$call] = $local;
        }
        if ($restart) {
            if (!$restartEnabled) return 'restart_required';
            if ($reserved) return 'draining';
            // Check new listeners before requesting a service replacement.
            $ports = [];
            try {
                $added = array_filter($next['listeners'], static fn($v) => !in_array($v, $config['listeners'], true));
                $ports = cm_fido_axip_open_sockets($added);
                if (in_array(true, array_column($next['peers'],'raw'), true)
                    && !in_array(true, array_column($config['peers'],'raw'), true)) {
                    $ports[] = cm_fido_axip_open_raw_socket();
                }
                $oldTcp = array_column(array_filter($config['peers'], static fn($p) => $p['tcp_mode'] === 'slave'), 'port');
                foreach ($next['peers'] as $map) {
                    if ($map['tcp_mode'] !== 'slave' || in_array($map['port'],$oldTcp,true)) continue;
                    $socket = @stream_socket_server('tcp://0.0.0.0:' . $map['port']);
                    if (!$socket) return 'bind_failed';
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
                    fclose($socket);
                }
            } catch (Throwable $error) { return 'bind_failed'; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Service local pipes and sockets outside the link loop without blocking other ports.
            finally { foreach ($ports as $port) fclose($port['socket']); }
            return 'restart_ready';
        }
        $listeners = $next['listeners'] !== $config['listeners'];
        if ($listeners) {
            if ($reserved) return 'draining';
            $idle = true;
            foreach ($peers as $call => $_) if (!$disconnected($call)) $idle = false;
            if (!$idle) return 'draining';
            try { self::rebind($sockets, $next['listeners']); }
            catch (Throwable $error) { return 'bind_failed'; }
            $config['listeners'] = $next['listeners'];
        }
        $pending = false;
        foreach ($changes as $call => $local) {
            if (!$local && (isset($reserved[$call]) || isset($reserved['login']) || !$disconnected($call))) {
                $pending = true;
                continue;
            }
            if (!isset($next['peers'][$call])) {
                unset($config['peers'][$call],$peers[$call]);
            } else {
                $config['peers'][$call] = $next['peers'][$call];
                $peers[$call] = $local ? self::map($next['peers'][$call]) + $peers[$call] : $next['peers'][$call];
            }
            if (!$local) $changed($call);
        }
        return $pending ? 'pending_peer' : 'applied';
    }
}
