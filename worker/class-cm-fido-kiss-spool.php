<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}

/** The worker lock is the single writer. Only a matching conversation can retire a frame. */
final class CM_FIDO_KISS_Spool
{
    private array $index = [];
    private array $sessions = [];
    private array $receipts = [];
    private int $sequence = 0;
    private int $nextScan = 0;
    private array $archived = [];
    private array $checkpoints = [];
    private ?array $summary = null;
    private array $interrupted = [];
    private array $duplicates = [];
    private bool $unsafe = false;
    private const ID = '/^\d{14}-[a-f0-9]{16}$/D';

    public function __construct(private string $directory, private int $port)
    {
        $this->scan();
    }

    public function begin(string $peer): void
    {
        $this->summary = null;
        $this->receipts[$peer] = [];
        $this->sessions[$peer] = bin2hex(random_bytes(16));
    }

    public function end(string $peer): void
    {
        $this->summary = null;
        unset($this->sessions[$peer],$this->receipts[$peer]);
        // The final child receipt may have changed the checkpoint on disk.
        if ($this->index) $this->nextScan = 0;
    }

    public function stage(string $peer, string $bytes, string $phase): string
    {
        if (count($this->index) >= 10000) throw new RuntimeException('RF mail spool is full.');
        if (!isset($this->sessions[$peer])) $this->begin($peer);
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(8));
        $path = $this->directory . '/' . $id . '.json';
        $row = ['port'=>$this->port,'peer_callsign'=>$peer,'received_at'=>gmdate('c'),
            'session'=>$this->sessions[$peer],'sequence'=>++$this->sequence,'phase'=>$phase,
            'information_base64'=>base64_encode($bytes)];
        $data = json_encode($row, JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        $file = @fopen($path . '.tmp', 'xb');
        if (!$file) throw new RuntimeException('Cannot create RF frame.');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        $ok = fwrite($file,$data) === strlen($data) && fflush($file)
            && (!function_exists('fsync') || fsync($file));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        fclose($file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        if (!$ok || !rename($path . '.tmp', $path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
            @unlink($path . '.tmp');
            throw new RuntimeException('Cannot stage RF frame.');
        }
        $this->summary = null;
        $this->index[$id] = [$peer,$row['session'],time(),hash('sha256',$data)];
        $this->receipts[$peer][$id] = $this->index[$id][3];
        return $id;
    }

    public function retire(string $peer, string $id): void
    {
        $entry = $this->index[$id] ?? null;
        if (!$entry || !isset($this->sessions[$peer]) || $entry[0] !== $peer || ($this->sessions[$peer] ?? null) !== $entry[1]) return;
        $path = $this->directory . '/' . $id . '.json';
        $digest = $this->receipts[$peer][$id] ?? null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        if (!$digest || ($this->read($path)[3] ?? null) !== $digest || !@unlink($path)) {
            throw new RuntimeException('RF frame changed or retirement failed.');
        }
        $this->summary = null;
        unset($this->index[$id],$this->receipts[$peer][$id]);
    }

    private function read(string $path): array
    {
        if (is_link($path) || !is_file($path)) return ['?',null,0];
        $data = (string) @file_get_contents($path,false,null,0,16385);
        if (strlen($data)>16384) return ['?',null,0];
        $row = json_decode($data,true);
        $peer = $row['peer_callsign'] ?? '';
        if (!is_string($peer) || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D',$peer)
            || ($row['port'] ?? $this->port) !== $this->port || !is_string($row['information_base64'] ?? null)
            || base64_decode($row['information_base64'],true) === false) return ['?',null,0];
        return [$peer,$row['session'] ?? null,(int)filemtime($path),
            isset($row['session'],$row['sequence']) ? hash('sha256',$data) : null];
    }

    /** Rebuild ownership on startup and periodically detect external changes. */
    public function scan(): void
    {
        $this->summary = null;
        $this->duplicates = $this->interrupted = [];
        $this->unsafe = true;
        if (!is_dir($this->directory) || !is_readable($this->directory)) return;
        $this->unsafe = false;
        $this->nextScan = time()+300;
        $this->checkpoints = [];
        $found = [];
        foreach (new DirectoryIterator($this->directory) as $item) {
            if ($item->getExtension() !== 'json') continue;
            $id = $item->getBasename('.json');
            $found[$id] = preg_match(self::ID,$id)
                ? $this->read($item->getPathname()) : ['?',null,0];
        }
        // Only byte-for-byte copies of the same sequenced record qualify.
        $seen = [];
        foreach ($found as $id=>$entry) {
            if (empty($entry[3])) continue;
            if (isset($seen[$entry[3]])) $this->duplicates[$id] = true;
            $seen[$entry[3]] = true;
        }
        $this->index = $found;
        $this->archived = [];
        $archive = $this->directory . '/archive';
        if (is_dir($archive) && !is_link($archive) && is_readable($archive)) {
            foreach (new DirectoryIterator($archive) as $item) {
                $id = $item->getBasename('.json');
                if ($item->getExtension()==='json' && preg_match(self::ID,$id)) {
                    $this->archived[$id] = $this->read($item->getPathname());
                }
            }
        }
        $sessionDir = $this->directory.'/.fbb-sessions';
        if (is_link($sessionDir) || (is_dir($sessionDir) && !is_readable($sessionDir))) {
            $this->unsafe = true;
            return;
        }
        foreach (glob($sessionDir.'/*.json') ?: [] as $file) {
            if (is_link($file) || !is_file($file) || filesize($file)>4194304) {
                $this->unsafe = true;
                continue;
            }
            $state = json_decode((string)@file_get_contents($file),true);
            $peer = $state['peer'] ?? '';
            if (!is_string($peer) || !preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D',$peer)
                || basename($file)!==hash('sha256','kiss-pickup:'.$peer).'.json') {
                $this->unsafe = true;
                continue;
            }
            if (!empty($state['active']) || !empty($state['pending_queue_ids']) || !empty($state['proposals'])) {
                $this->interrupted[$peer] = true;
            }
            foreach ((array)($state['pending_queue_ids'] ?? []) as $id) {
                if (is_string($id) && ($found[$id][0] ?? null)===$peer) $this->checkpoints[$id]=true;
            }
        }
    }

    /** Preserve eligible B1 restart prefixes and clear abandoned BID reservations before connecting. */
    public function startup(CM_FIDO_AX25_FBB_Receiver $receiver): void
    {
        if (!$this->interrupted || $this->unsafe) return;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        $lock = @fopen($this->directory.'/.receiver.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
        try {
            foreach ($this->interrupted as $peer=>$_) $receiver->onLinkConnected((string)$peer);
            $this->scan();
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
            fclose($lock);
        }
    }

    /** Never re-inject old stream bytes into a new RF link. Restore for inspection only. */
    public function move(string $peer, bool $restore): int
    {
        if (isset($this->sessions[$peer]) || $peer==='?') return 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        $lock = @fopen($this->directory.'/.receiver.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return 0;
        $this->scan();
        if ($this->unsafe || isset($this->interrupted[$peer])) return 0;
        $archive = $this->directory . '/archive';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
        if (is_link($archive) || (!is_dir($archive) && !@mkdir($archive,0700))) return 0;
        $count = 0;
        foreach (($restore ? $this->archived : $this->index) as $id=>$entry) {
            if ($entry[0] !== $peer || isset($this->checkpoints[$id])) continue;
            $from = $this->directory . '/' . $id . '.json';
            $to = $archive . '/' . $id . '.json';
            if ($restore) {
                if (count($this->index)+$count >= 10000) break;
                [$from,$to] = [$to,$from];
            }
            if (is_link($from) || file_exists($to) || is_link($to) || $this->read($from)[0] !== $peer) continue;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep spool ownership and atomic frame transitions synchronized with the KISS receiver.
            if (@rename($from,$to)) ++$count;
            if ($count >= 100) break;
        }
        $this->scan();
        return $count;
    }

    public function status(): array
    {
        if (time() >= $this->nextScan) $this->scan();
        if ($this->summary !== null) return $this->summary;
        $peers = [];
        $oldest = 0;
        foreach ($this->index as $id=>[$peer,$session,$at]) {
            $kind = $peer==='?' ? 'invalid' : (isset($this->sessions[$peer]) && $this->sessions[$peer]===$session
                ? 'active' : (isset($this->checkpoints[$id]) ? 'checkpoint' : (isset($this->duplicates[$id]) ? 'duplicate' : 'review')));
            $peers[$peer][$kind] = ($peers[$peer][$kind] ?? 0)+1;
            if ($at && (!$oldest || $at<$oldest)) $oldest=$at;
        }
        foreach ($this->archived as [$peer]) $peers[$peer]['archived']=($peers[$peer]['archived'] ?? 0)+1;
        $restart = glob($this->directory.'/.fbb-sessions/*.json.restart') ?: [];
        return $this->summary = ['restart_prefixes'=>count($restart),'archive_blocked'=>$this->unsafe,'pending'=>count($this->index),'oldest'=>$oldest,'archived'=>count($this->archived),
            'peers'=>array_slice($peers,0,20,true)];
    }
}
