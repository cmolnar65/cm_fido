<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('ABSPATH')) exit;

/** One bounded WordPress mail process per request. No caller password leaves the session. */
final class CM_FIDO_Terminal_Mail_Job
{
    private static int $running = 0;
    private static array $background = [];

    public function detach(): void
    {
        self::$background[] = $this;
    }

    public static function reap(): void
    {
        foreach (self::$background as $key=>$job) {
            if ($job->poll() !== null) unset(self::$background[$key]);
        }
    }

    private $process;
    private $reply;
    private float $deadline;

    public function __construct(string $root, string $email, string $code)
    {
        if (self::$running >= 4 || !function_exists('proc_open') || !function_exists('proc_get_status')
            || !function_exists('proc_terminate') || !function_exists('proc_close')) {
            throw new RuntimeException('Mail worker unavailable');
        }
        $payload = json_encode([$email, $code], JSON_THROW_ON_ERROR);
        $command = [PHP_BINARY, __DIR__.'/cm-fido-terminal-mail.php', $root, $_SERVER['SERVER_NAME'] ?? 'localhost'];
        // Separate result pipe so incidental plugin output cannot be forwarded to a caller.
        $process = @proc_open($command, [
            0 => ['pipe','r'], 1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w'], 3 => ['pipe','w'],
        ], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start mail worker');
        $this->process = $process;
        $this->reply = $pipes[3];
        self::$running++;
        $this->deadline = hrtime(true)/1e9 + 30;
        $ok = stream_set_blocking($this->reply,false) && stream_set_blocking($pipes[0],false)
            && @fwrite($pipes[0],$payload) === strlen($payload);
        fclose($pipes[0]);
        if (!$ok) {
            $this->close();
            throw new RuntimeException('Mail worker pipe unavailable');
        }
    }

    public function poll(): ?bool
    {
        if (proc_get_status($this->process)['running']) {
            if (hrtime(true)/1e9 < $this->deadline) return null;
            error_log('Terminal verification mail timed out');
            $this->close();
            return false;
        }
        $sent = fread($this->reply, 8) === 'sent';
        $this->close();
        if (!$sent) error_log('Terminal verification mail delivery failed');
        return $sent;
    }

    public function close(): void
    {
        if (!is_resource($this->process)) return;
        if (proc_get_status($this->process)['running']) @proc_terminate($this->process,9);
        fclose($this->reply);
        proc_close($this->process);
        self::$running--;
    }

    public function __destruct()
    {
        $this->close();
    }
}
