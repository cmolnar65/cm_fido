<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** begin() must durably record an intent before returning; never store payloads. */
interface CM_FIDO_FBB_Send_Intent_Store
{
    public function begin(string $peer, string $session, int $sequence, array $outstanding): void;
}

/** A nonblocking intent service; null means a requested outcome is pending. */
interface CM_FIDO_FBB_Async_Send_Intent_Store
{
    public function request(string $peer, string $session, int $sequence, array $outstanding): bool;
    public function result(string $peer, string $session, int $sequence): ?bool;
    public function tick(float $now): void;
    public function stopPeer(string $peer, float $now): void;
}

/** Per-peer conservative send-intent records in a private local directory. */
final class CM_FIDO_FBB_File_Send_Intent_Store implements CM_FIDO_FBB_Send_Intent_Store
{
    public const MAX_PEER_ACTIONS = 4096;
    private string $directory;

    public function __construct(string $directory)
    {
        $resolved = realpath($directory);
        if (!function_exists('fsync') || $resolved === false || is_link($directory)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
            || !is_dir($resolved) || !is_writable($resolved) || (($permissions = @fileperms($resolved)) === false)
            || ($permissions & 0077) !== 0) {
            throw new RuntimeException('A writable private FBB journal directory and PHP fsync support are required.');
        }
        $this->directory = rtrim($resolved, '/') ?: '/';
    }

    /** Create once, sync file and containing directory, then allow the send. */
    public function begin(string $peer, string $session, int $sequence, array $outstanding): void
    {
        self::validateIdentity($peer, $session, $sequence);
        if (count($outstanding) > 256) throw new InvalidArgumentException('Too many FBB intent frame IDs.');
        $seen = [];
        foreach ($outstanding as $id) {
            if (!is_string($id) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id) || isset($seen[$id])) {
                throw new InvalidArgumentException('Invalid FBB intent frame ID.');
            }
            $seen[$id] = true;
        }
        $record = json_encode(['v'=>1, 'peer'=>$peer, 'session'=>$session, 'seq'=>$sequence,
            'outstanding'=>array_values($outstanding)], JSON_UNESCAPED_SLASHES);
        if (!is_string($record) || strlen($record) > 16384) throw new RuntimeException('Cannot encode FBB send intent.');
        $lock = $this->peerLock($peer);
        try {
            $paths = $this->paths($peer);
            if (count($paths) >= self::MAX_PEER_ACTIONS) throw new RuntimeException('FBB peer intent limit reached.');
            foreach ($paths as $path) {
                [$oldSession] = $this->identityFromPath($peer, $path);
                if ($oldSession !== $session) throw new RuntimeException('Unreconciled FBB send intent from an earlier session.');
            }
            $path = $this->path($peer, $session, $sequence);
            $oldMask = umask(0077);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
            try { $file = @fopen($path, 'x+b'); }
            finally { umask($oldMask); }
            if (!is_resource($file)) throw new RuntimeException('FBB send intent already exists or cannot be created.');
            try {
                $remaining = $record . "\n";
                while ($remaining !== '') {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
                    $written = @fwrite($file, $remaining);
                    if ($written === false || $written === 0) throw new RuntimeException('Cannot write FBB send intent.');
                    $remaining = (string) substr($remaining, $written);
                }
                if (!@fflush($file) || !@fsync($file)) throw new RuntimeException('Cannot sync FBB send intent.');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
            } finally { fclose($file); }
            $this->syncDirectory();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Corrupt or partial records are retained as uncertain, not discarded. */
    public function inspect(string $peer): array
    {
        self::validatePeer($peer);
        $lock = $this->peerLock($peer);
        try {
            $records = [];
            foreach ($this->paths($peer) as $path) {
                [$session, $sequence] = $this->identityFromPath($peer, $path);
                $raw = is_link($path) ? false : @file_get_contents($path, false, null, 0, 16385);
                $data = is_string($raw) ? json_decode($raw, true, 4) : null;
                $valid = is_string($raw) && strlen($raw) <= 16384 && is_array($data)
                    && json_encode($data, JSON_UNESCAPED_SLASHES) . "\n" === $raw
                    && array_keys($data) === ['v','peer','session','seq','outstanding']
                    && ($data['v'] ?? null) === 1 && ($data['peer'] ?? null) === $peer
                    && ($data['session'] ?? null) === $session && ($data['seq'] ?? null) === $sequence
                    && is_array($data['outstanding'] ?? null) && count($data['outstanding']) <= 256
                    && array_values($data['outstanding']) === $data['outstanding'];
                if ($valid) {
                    $seen = [];
                    foreach ($data['outstanding'] as $id) {
                        if (!is_string($id) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id) || isset($seen[$id])) { $valid = false; break; }
                        $seen[$id] = true;
                    }
                }
                $records[] = ['peer'=>$peer, 'session'=>$session, 'seq'=>$sequence, 'state'=>'uncertain',
                    'valid'=>(bool) $valid, 'outstanding'=>$valid ? $data['outstanding'] : []];
            }
            return $records;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Only after the child is reaped and this outcome is independently reconciled. */
    public function resolve(string $peer, string $session, int $sequence): void
    {
        self::validateIdentity($peer, $session, $sequence);
        $lock = $this->peerLock($peer);
        try {
            $path = $this->path($peer, $session, $sequence);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
            if (is_link($path) || !is_file($path) || !@unlink($path)) throw new RuntimeException('Cannot resolve FBB send intent.');
            $this->syncDirectory();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function paths(string $peer): array
    {
        $paths = glob($this->directory . '/fbb-' . $peer . '--*.json');
        if ($paths === false || count($paths) > self::MAX_PEER_ACTIONS) throw new RuntimeException('Cannot inspect FBB send intents.');
        sort($paths, SORT_STRING);
        return $paths;
    }
    private function identityFromPath(string $peer, string $path): array
    {
        if (!preg_match('/\Afbb-' . preg_quote($peer, '/') . '--([a-f0-9]{32})-([0-9]{10})\.json\z/D', basename($path), $match)) {
            throw new RuntimeException('Invalid FBB send intent name.');
        }
        $sequence = (int) $match[2];
        self::validateIdentity($peer, $match[1], $sequence);
        return [$match[1], $sequence];
    }
    private function path(string $peer, string $session, int $sequence): string
    {
        return $this->directory . '/fbb-' . $peer . '--' . $session . '-' . sprintf('%010d', $sequence) . '.json';
    }
    private function peerLock(string $peer)
    {
        $path = $this->directory . '/.fbb-' . $peer . '.lock';
        if (is_link($path)) throw new RuntimeException('Invalid FBB peer journal lock.');
        $oldMask = umask(0077);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        try { $lock = @fopen($path, 'c+b'); }
        finally { umask($oldMask); }
        if (!is_resource($lock)) throw new RuntimeException('Cannot open FBB peer journal lock.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        if (!@flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); throw new RuntimeException('FBB peer journal is busy.'); }
        return $lock;
    }
    private function syncDirectory(): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        $dir = @fopen($this->directory, 'r');
        if (!is_resource($dir)) throw new RuntimeException('Cannot open FBB journal directory for sync.');
        try { if (!@fsync($dir)) throw new RuntimeException('Cannot sync FBB journal directory.'); }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Preserve exclusive creation and atomic intent publication before transmitting an FBB frame.
        finally { fclose($dir); }
    }
    private static function validatePeer(string $peer): void
    {
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)) throw new InvalidArgumentException('Invalid FBB intent peer.');
    }
    private static function validateIdentity(string $peer, string $session, int $sequence): void
    {
        self::validatePeer($peer);
        if (!preg_match('/\A[a-f0-9]{32}\z/D', $session) || $sequence < 1 || $sequence > 2147483647) {
            throw new InvalidArgumentException('Invalid FBB intent identity.');
        }
    }
}

