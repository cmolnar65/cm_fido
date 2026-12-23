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
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Doors must be launched by the terminal worker.');
        }
        $root = CM_FIDO_Door_Settings::INSTALL;
        $program = $root . '/' . $door['program'];
        $resolved = realpath($program);
        if ($resolved === false || $resolved !== $program || !self::trustedProgram($resolved, $root)) {
            throw new RuntimeException('The door executable must be installed in a root-owned doors directory.');
        }
        $parent = CM_FIDO_Door_Settings::STATE;
        $state = $parent . '/' . $id;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The CLI worker creates private local state with an explicit mode and checks for concurrent creation.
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
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The CLI worker must verify its own access to the local door state directory.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This private, per-call directory is created locally with mode 0700.
            if (!@mkdir($directory, 0700)) {
                throw new RuntimeException('Could not prepare the door session.');
            }
            $this->sessionDir = $directory;
            $this->dropFile = $directory . '/door32.sys';
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive local creation prevents overwriting an existing drop file.
            $drop = @fopen($this->dropFile, 'xb');
            if ($drop === false) {
                throw new RuntimeException('Could not prepare the door session.');
            }
            $contents = self::dropContents($identity, $ansi, $minutes, $slot);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write the drop file on its exclusive local stream and check for a short write.
            $written = fwrite($drop, $contents);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusive local stream before starting the door.
            fclose($drop);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set mode 0600 on the private drop file created by the CLI worker.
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
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- The CLI worker starts an administrator-registered, root-owned executable using an argument vector without a shell.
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
        return implode("\r\n", [0, 0, 0, 'Anything Goes BBS', $identity[0], $identity[1], $identity[1],
            10, $minutes, (int) $ansi, $slot]) . "\r\n";
    }

    private function lock(string $path): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Advisory locking requires a local file handle shared with other workers.
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            return false;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local handle when a lock cannot be acquired.
            fclose($lock);
            return false;
        }
        $this->locks[] = $lock;
        return true;
    }

    public function input(string $bytes): void
    {
        if ($this->finished) {
            return;
        }
        foreach (str_split($bytes) as $byte) {
            // Never pass interrupt, EOF, suspend, quit, flow-control or other
            // non-game C0 codes to a door, even in pasted or converted input.
            // Retain ordinary typing, editing and ANSI navigation sequences.
            if (ord($byte) < 32 && !in_array($byte, ["\x08", "\t", "\n", "\r", "\x1b"], true)) {
                continue;
            }
            $afterCr = $this->afterCr;
            $this->afterCr = $byte === "\r";
            if ($afterCr && $byte === "\n") {
                continue;
            }
            if (strlen($this->input) >= 8192) {
                $this->notice = 'Door input limit reached.';
                $this->close();
                return;
            }
            $this->input .= $byte === "\r" ? "\n" : $byte;
        }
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The CLI worker sends input on the child's process pipe.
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
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The CLI worker reads output from the child's process pipe.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the child process pipe during session cleanup.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the exact per-call path created by this worker; this is private process state.
            @unlink($this->dropFile);
            $this->dropFile = '';
        }
        if ($this->sessionDir !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the empty per-call directory created by this worker.
            @rmdir($this->sessionDir);
            $this->sessionDir = '';
        }
        foreach ($this->locks as $lock) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing this local handle releases the advisory lock.
            fclose($lock);
        }
        $this->locks = [];
    }
}
