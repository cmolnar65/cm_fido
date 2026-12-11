<?php
declare(strict_types=1);

/** One native BBS door process and its per-call drop file. */
final class CM_FIDO_Terminal_Door
{
    private const SLOTS = 26;
    private $process = null;
    private array $pipes = [];
    private array $locks = [];
    private string $dropFile = '';
    private string $sessionDir = '';
    private string $input = '';
    private float $deadline;
    private bool $finished = false;
    private bool $afterCr = false;
    private string $notice = '';

    public static function start(string $id, array $door, int $userId, int $packetId, bool $ansi): self
    {
        $root = CM_FIDO_Door_Settings::INSTALL;
        $program = $root . '/' . $door['program'];
        $resolved = realpath($program);
        if ($resolved === false || $resolved !== $program || !self::trustedProgram($resolved, $root)) {
            throw new RuntimeException('The door executable must be installed in a root-owned doors directory.');
        }
        $parent = CM_FIDO_Door_Settings::STATE;
        $state = $parent . '/' . $id;
        if (realpath($parent) !== $parent || (!is_dir($state) && !@mkdir($state, 0700) && !is_dir($state))
            || realpath($state) !== $state) {
            throw new RuntimeException('The door state directory is unavailable. Contact the sysop.');
        }
        return new self($userId, $packetId, $ansi, $door, $program, $state);
    }

    private static function trustedProgram(string $path, string $root): bool
    {
        if (!str_starts_with($path, $root . '/') || !is_file($path) || !is_executable($path)) {
            return false;
        }
        while ($path !== '/') {
            $stat = @stat($path);
            if (!$stat || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
                return false;
            }
            $path = dirname($path);
        }
        return true;
    }

    private function __construct(int $userId, int $packetId, bool $ansi, array $door, string $binary, string $state)
    {
        if (!function_exists('proc_open') || !is_executable($binary) || !is_writable($state)) {
            throw new RuntimeException('This door is unavailable. Contact the sysop.');
        }
        $minutes = $door['minutes'];
        $identity = self::identity($userId, $packetId);
        try {
            if (!$this->lock($state . '/' . $identity[1] . '.lock')) {
                throw new RuntimeException('This account already has a door session.');
            }
            for ($slot = 1; $slot <= self::SLOTS; $slot++) {
                if ($this->lock($state . '/node-' . $slot . '.lock')) {
                    break;
                }
            }
            if ($slot > self::SLOTS) {
                throw new RuntimeException('All door slots are busy.');
            }
            $directory = $state . '/node-' . $slot . '-' . bin2hex(random_bytes(8));
            if (!@mkdir($directory, 0700)) {
                throw new RuntimeException('Could not prepare the door session.');
            }
            $this->sessionDir = $directory;
            $this->dropFile = $directory . '/door32.sys';
            $drop = @fopen($this->dropFile, 'xb');
            if ($drop === false) {
                throw new RuntimeException('Could not prepare the door session.');
            }
            $contents = self::dropContents($identity, $ansi, $minutes, $slot);
            $written = fwrite($drop, $contents);
            fclose($drop);
            if ($written !== strlen($contents) || !chmod($this->dropFile, 0600)) {
                throw new RuntimeException('Could not prepare the door session.');
            }

            if ($door['driver'] === 'usurper') {
                $arguments = ['--door32', $this->dropFile, '--stdio', '--db', $state . '/usurper_online.db'];
                if (!$ansi) {
                    $arguments[] = '--screen-reader';
                }
            } else {
                $tokens = ['{dropfile}' => $this->dropFile, '{state}' => $state, '{mode}' => $ansi ? 'ansi' : 'text'];
                $arguments = array_map(static fn(string $arg): string => strtr($arg, $tokens), $door['arguments']);
            }
            $this->process = @proc_open(array_merge([$binary], $arguments),
                [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
                $this->pipes, dirname($binary), ['HOME' => $state, 'PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8']);
            if (!is_resource($this->process)) {
                throw new RuntimeException('Could not start the door.');
            }
            foreach ($this->pipes as $pipe) {
                stream_set_blocking($pipe, false);
            }
            $this->deadline = microtime(true) + $minutes * 60;
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private static function identity(int $userId, int $packetId): array
    {
        if ($userId > 0) {
            return [$userId * 2, 'wp-' . $userId];
        }
        if ($packetId > 0) {
            return [$packetId * 2 - 1, 'packet-' . $packetId];
        }
        throw new RuntimeException('Door access requires a BBS account.');
    }

    private static function dropContents(array $identity, bool $ansi, int $minutes, int $slot): string
    {
        return implode("\r\n", [0, 0, 0, 'Fido For WordPress', $identity[0], $identity[1], $identity[1],
            10, $minutes, (int) $ansi, $slot]) . "\r\n";
    }

    private function lock(string $path): bool
    {
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            return false;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return false;
        }
        $this->locks[] = $lock;
        return true;
    }

    public function input(string $byte): void
    {
        $afterCr = $this->afterCr;
        $this->afterCr = $byte === "\r";
        if ($afterCr && ($byte === "\n" || $byte === "\0")) {
            return;
        }
        if (strlen($this->input) >= 8192) {
            $this->notice = 'Door input limit reached.';
            $this->close();
            return;
        }
        $this->input .= $byte === "\r" ? "\n" : $byte;
    }

    public function tick(bool $canRead): string
    {
        if ($this->finished) {
            return '';
        }
        if (microtime(true) >= $this->deadline) {
            $this->notice = 'Door time limit reached.';
            $this->close();
            return '';
        }
        if ($this->input !== '') {
            $written = @fwrite($this->pipes[0], $this->input);
            if ($written === false) {
                $this->input = '';
            } elseif ($written > 0) {
                $this->input = substr($this->input, $written);
            }
        }
        if (!$canRead) {
            return '';
        }
        $output = fread($this->pipes[1], 8192);
        if (feof($this->pipes[1])) {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                if ($status['exitcode'] > 0 || $status['signaled']) {
                    $this->notice = 'The door exited unexpectedly. Contact the sysop.';
                }
                $this->close();
            }
        }
        return $output !== false ? $output : '';
    }

    public function finished(): bool
    {
        return $this->finished;
    }

    public function notice(): string
    {
        return $this->notice;
    }

    public function close(): void
    {
        $this->finished = true;
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $this->pipes = [];
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
            $this->process = null;
        }
        if ($this->dropFile !== '') {
            @unlink($this->dropFile);
            $this->dropFile = '';
        }
        if ($this->sessionDir !== '') {
            @rmdir($this->sessionDir);
            $this->sessionDir = '';
        }
        foreach ($this->locks as $lock) {
            fclose($lock);
        }
        $this->locks = [];
    }
}
