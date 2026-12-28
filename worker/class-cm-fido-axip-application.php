<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

/**
 * One application per pipe pair. Only one request may be in flight. A child
 * requesting a write must wait for its queue receipt before reporting success.
 * Neither raw socket descriptors nor WordPress connections are used as IPC.
 */
final class CM_FIDO_AXIP_Application
{
    public const LIMIT = 4194304;
    private static array $retiring = [];
    private static int $count = 0;
    private static int $busy = 0;
    private $process;
    private array $pipes = [];
    private string $input = '';
    private string $output = '';
    private ?float $deadline = null;
    private int $sequence = 0;
    private array $waiting = [];
    private string $current = '';

    public function __construct(array $environment, array $start)
    {
        self::reap();
        if (self::$count >= 64) throw new RuntimeException('AX/IP application limit.');
        [$root,$server] = $environment;
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Isolate application work in a supervised PHP child using an argument array.
        $this->process = @proc_open([PHP_BINARY,__DIR__.'/cm-fido-axip-application.php',$root,$server],
            [['pipe','r'],['pipe','w'],['file','/dev/null','a']],$this->pipes);
        if (!$this->process) throw new RuntimeException('Cannot start AX/IP application.');
        ++self::$count;
        foreach ($this->pipes as $pipe) stream_set_blocking($pipe,false);
        try {
            $this->submit(['op'=>'start']+$start);
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public static function busy(): bool { return self::$busy > 0; }
    public static function count(): int { return self::$count; }

    public function idle(): bool { return $this->deadline === null && !$this->waiting; }

    public function submit(array $message, string $frame = ''): void
    {
        if (!$this->process || count($this->waiting)>=256) throw new RuntimeException('Application input refused.');
        $this->waiting[] = [$message,$frame];
        $this->next();
    }

    private function next(): void
    {
        if ($this->waiting && $this->deadline === null) {
            [$message,$this->current] = array_shift($this->waiting);
            $this->output = self::encode(['seq'=>++$this->sequence]+$message);
            $this->deadline = hrtime(true)/1e9 + 15;
            ++self::$busy;
        }
    }

    public static function encode(array $message): string
    {
        $line = json_encode($message,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        if (strlen($line)>self::LIMIT) throw new RuntimeException('Oversized application message.');
        return $line;
    }

    /** Return only a complete response, paired with its parent-owned staged ID. */
    public function poll(?callable $send = null): ?array
    {
        if (!$this->process || ($this->deadline !== null && hrtime(true)/1e9 > $this->deadline)) {
            throw new RuntimeException('AX/IP application deadline.');
        }
        if ($this->output !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bound the child IPC exchange so the parent can continue servicing radio timers.
            $n = @fwrite($this->pipes[0],$this->output,131072);
            if ($n === false) throw new RuntimeException('Application pipe closed.');
            $this->output = substr($this->output,$n);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bound the child IPC exchange so the parent can continue servicing radio timers.
        $bytes = @fread($this->pipes[1],131072);
        if ($bytes === false || ($bytes === '' && feof($this->pipes[1]))) throw new RuntimeException('Application exited.');
        $this->input .= $bytes;
        if (strlen($this->input)>self::LIMIT) throw new RuntimeException('Application response overflow.');
        if (!str_contains($this->input,"\n")) return null;
        $result = json_decode($this->input,true,32,JSON_THROW_ON_ERROR);
        $this->input = '';
        if ($this->deadline === null || $this->output !== '' || ($result['seq'] ?? null) !== $this->sequence) {
            throw new RuntimeException('Unexpected application response.');
        }
        if (isset($result['send'])) {
            $data = base64_decode($result['send'],true);
            if (!$send || $data === false || $data === '' || strlen($data)>2097152) throw new RuntimeException('Invalid application write.');
            $accepted = $send($data) === true;
            $this->output = self::encode(['seq'=>$this->sequence,'accepted'=>$accepted]);
            return null;
        }
        $result['frame'] = $this->current;
        $this->deadline = null;
        --self::$busy;
        // The next frame may already belong to the receiver.
        if (($result['phase'] ?? '') === 'turn') {
            $result['waiting'] = $this->waiting;
            $this->waiting = [];
        } else {
            $this->next();
        }
        return $result;
    }

    public function close(): void
    {
        if (!$this->process) return;
        if ($this->deadline !== null) --self::$busy;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Bound the child IPC exchange so the parent can continue servicing radio timers.
        foreach ($this->pipes as $pipe) fclose($pipe);
        self::$retiring[] = [$this->process,hrtime(true)/1e9+2];
        $this->process = null;
        $this->waiting = [];
    }

    public function __destruct() { $this->close(); }

    public static function reap(bool $shutdown = false): void
    {
        foreach (self::$retiring as $index=>[$process,$deadline]) {
            if (proc_get_status($process)['running']) {
                if (!$shutdown && hrtime(true)/1e9<$deadline) continue;
                proc_terminate($process,9);
                if (!$shutdown) continue;
            }
            proc_close($process);
            unset(self::$retiring[$index]);
            --self::$count;
        }
    }
}

/** Keep terminal authentication, command execution and cleanup off the link loop. */
final class CM_FIDO_AXIP_Terminal
{
    public int $lastInput;
    public string $output = '';
    public bool $closing = false;
    private CM_FIDO_AXIP_Application $app;
    private float $nextTick = 0;
    private bool $yapp = false;

    public function __construct(array $environment,array $station,string $address,string $application,string $call)
    {
        $this->lastInput = time();
        $this->app = new CM_FIDO_AXIP_Application($environment,
            ['role'=>'terminal']+compact('station','address','application','call'));
    }

    public function receive(string $bytes): void
    {
        $this->lastInput = time();
        try {
            if (!$this->closing) $this->app->submit(['op'=>'input','data'=>base64_encode($bytes)]);
        } catch (Throwable $e) { $this->end(); }
    }

    public function tick(): void
    {
        if ($this->closing) return;
        try {
            $result = $this->app->poll();
            if ($result !== null) {
                $bytes = base64_decode($result['data'],true);
                if ($bytes === false || strlen($this->output)+strlen($bytes)>1048576) throw new RuntimeException();
                $this->output .= $bytes;
                $this->closing = $result['closing'];
                $this->yapp = !empty($result['yapp']);
            }
            $now = hrtime(true)/1e9;
            if (!$this->closing && $this->app->idle() && $now >= $this->nextTick
                && ($this->yapp ? $this->output === '' : strlen($this->output) < 65536)) {
                $this->app->submit(['op'=>'tick']);
                $this->nextTick = $now+0.25;
            }
        } catch (Throwable $e) { $this->end(); }
    }

    public function end(): void
    {
        $this->closing = true;
        $this->app->close();
    }
}
