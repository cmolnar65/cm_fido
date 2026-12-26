<?php
declare(strict_types=1);
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') exit;

interface CM_FIDO_FBB_Async_Frame_Claim_Store
{
    public function requestClaim(string $peer, string $session, string $id): bool;
    public function claimResult(string $peer, string $session, string $id): ?bool;
}

/** Durable exclusive ownership markers. Call in an isolated helper process. */
final class CM_FIDO_FBB_File_Frame_Claim_Store
{
    private string $directory;
    public function __construct(string $directory)
    {
        $resolved = realpath($directory);
        if (!function_exists('fsync') || $resolved === false || is_link($directory) || !is_dir($resolved)
            || !is_writable($resolved) || (($permissions = @fileperms($resolved)) === false) || ($permissions & 0077) !== 0) {
            throw new RuntimeException('A private writable FBB claim directory and fsync support are required.');
        }
        $this->directory = rtrim($resolved, '/') ?: '/';
    }

    /** A pre-existing or partial marker always blocks a new owner. */
    public function claim(string $peer, string $session, string $id): void
    {
        self::validate($peer, $session, $id);
        $record = json_encode(['v'=>1,'peer'=>$peer,'session'=>$session,'id'=>$id], JSON_UNESCAPED_SLASHES);
        if (!is_string($record)) throw new RuntimeException('Cannot encode FBB claim.');
        $lock = $this->lock($id);
        try {
            $oldMask = umask(0077);
            try { $file = @fopen($this->path($id), 'x+b'); }
            finally { umask($oldMask); }
            if (!is_resource($file)) throw new RuntimeException('FBB frame already claimed or claim cannot be created.');
            try {
                $remaining = $record . "\n";
                while ($remaining !== '') {
                    $written = @fwrite($file, $remaining);
                    if ($written === false || $written === 0) throw new RuntimeException('Cannot write FBB claim.');
                    $remaining = (string) substr($remaining, $written);
                }
                if (!@fflush($file) || !@fsync($file)) throw new RuntimeException('Cannot sync FBB claim.');
            } finally { fclose($file); }
            $this->syncDirectory();
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Returns null when absent; invalid markers remain blockers. */
    public function inspect(string $id): ?array
    {
        self::validateId($id);
        $lock = $this->lock($id);
        try { return $this->read($id); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    /** Explicit reconciliation only, after the prior owner has been reaped. */
    public function release(string $peer, string $session, string $id): void
    {
        self::validate($peer, $session, $id);
        $lock = $this->lock($id);
        try {
            $record = $this->read($id);
            if ($record === null || !$record['valid'] || $record['peer'] !== $peer || $record['session'] !== $session
                || is_link($this->path($id)) || !@unlink($this->path($id))) {
                throw new RuntimeException('Cannot release FBB frame claim.');
            }
            $this->syncDirectory();
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function read(string $id): ?array
    {
        $path = $this->path($id);
        if (!file_exists($path) && !is_link($path)) return null;
        $raw = is_link($path) ? false : @file_get_contents($path, false, null, 0, 1025);
        $data = is_string($raw) ? json_decode($raw, true, 3) : null;
        $valid = is_string($raw) && strlen($raw) <= 1024 && is_array($data)
            && json_encode($data, JSON_UNESCAPED_SLASHES) . "\n" === $raw
            && array_keys($data) === ['v','peer','session','id'] && ($data['v'] ?? null) === 1
            && ($data['id'] ?? null) === $id && is_string($data['peer'] ?? null)
            && preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $data['peer'])
            && is_string($data['session'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D', $data['session']);
        return ['id'=>$id, 'valid'=>(bool) $valid, 'peer'=>$valid ? $data['peer'] : null,
            'session'=>$valid ? $data['session'] : null];
    }
    private function path(string $id): string { return $this->directory . '/claim-' . $id . '.json'; }
    private function lock(string $id)
    {
        $path = $this->directory . '/.claim-' . $id . '.lock';
        if (is_link($path)) throw new RuntimeException('Invalid FBB claim lock.');
        $mask = umask(0077);
        try { $lock = @fopen($path, 'c+b'); } finally { umask($mask); }
        if (!is_resource($lock)) throw new RuntimeException('Cannot open FBB claim lock.');
        if (!@flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); throw new RuntimeException('FBB frame claim is busy.'); }
        return $lock;
    }
    private function syncDirectory(): void
    {
        $dir = @fopen($this->directory, 'r');
        if (!is_resource($dir)) throw new RuntimeException('Cannot open FBB claim directory.');
        try { if (!@fsync($dir)) throw new RuntimeException('Cannot sync FBB claim directory.'); }
        finally { fclose($dir); }
    }
    private static function validateId(string $id): void
    {
        if (!preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id)) throw new InvalidArgumentException('Invalid FBB claim ID.');
    }
    private static function validate(string $peer, string $session, string $id): void
    {
        self::validateId($id);
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session)) throw new InvalidArgumentException('Invalid FBB claim identity.');
    }
}
