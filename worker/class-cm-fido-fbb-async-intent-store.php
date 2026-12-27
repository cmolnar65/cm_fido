<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__ . '/class-cm-fido-fbb-send-intent-store.php';
require_once __DIR__ . '/class-cm-fido-fbb-frame-claim-store.php';
require_once __DIR__ . '/class-cm-fido-fbb-child-supervisor.php';

/** Nonblocking parent-side service; each peer owns a separate journal child. */
final class CM_FIDO_FBB_Process_Intent_Store implements CM_FIDO_FBB_Async_Send_Intent_Store, CM_FIDO_FBB_Async_Frame_Claim_Store
{
    public const REQUEST_TIMEOUT_SECONDS = 30.0;
    private CM_FIDO_FBB_Child_Supervisor $supervisor;
    private array $workers = [];
    private array $requests = [];

    public function __construct(CM_FIDO_FBB_Child_Supervisor $supervisor) { $this->supervisor = $supervisor; }

    /** Configure an argv-only launcher without touching the filesystem here. */
    public static function native(string $wpRoot): self
    {
        if ($wpRoot === '' || strlen($wpRoot) > 4096 || str_contains($wpRoot, "\0")) {
            throw new InvalidArgumentException('A WordPress root is required for the PHP 8.0 FBB journal helper.');
        }
        return new self(new CM_FIDO_FBB_Child_Supervisor(
            static function (string $peer, string $channel) use ($wpRoot): CM_FIDO_FBB_Child_Transport {
                return CM_FIDO_FBB_Native_Child::launch([PHP_BINARY, __DIR__ . '/cm-fido-fbb-journal-child.php',
                    '--wp-path=' . $wpRoot], $peer, $channel);
            }
        ));
    }

    public function request(string $peer, string $session, int $sequence, array $outstanding): bool
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session) || $sequence < 1 || $sequence > 2147483647
            || count($outstanding) > 256) throw new InvalidArgumentException('Invalid asynchronous FBB intent.');
        $seen = [];
        foreach ($outstanding as $id) {
            if (!is_string($id) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id) || isset($seen[$id])) {
                throw new InvalidArgumentException('Invalid asynchronous FBB intent frame.');
            }
            $seen[$id] = true;
        }
        if (isset($this->requests[$peer])) {
            $request = $this->requests[$peer];
            if ($request['kind'] !== 'intent') return false;
            if ($request['session'] !== $session || $request['seq'] !== $sequence
                || $request['outstanding'] !== array_values($outstanding)) throw new RuntimeException('Another FBB intent is pending.');
            return true;
        }
        if (isset($this->workers[$peer]) && !empty($this->workers[$peer]['stopping'])) return false;
        if (!isset($this->workers[$peer])) {
            if (count($this->workers) >= CM_FIDO_FBB_Child_Supervisor::MAX_CHILDREN) return false;
            $this->workers[$peer] = ['channel'=>$this->supervisor->start($peer), 'stopping'=>false];
        }
        $payload = json_encode(['session'=>$session, 'seq'=>$sequence, 'outstanding'=>array_values($outstanding)], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload) || strlen($payload) > 16384) throw new RuntimeException('Cannot encode FBB intent request.');
        if (!$this->supervisor->enqueue($peer, 'intent_prepare', $payload)) return false;
        $this->requests[$peer] = ['kind'=>'intent', 'session'=>$session, 'seq'=>$sequence, 'outstanding'=>array_values($outstanding), 'result'=>null, 'started'=>null];
        return true;
    }

    public function result(string $peer, string $session, int $sequence): ?bool
    {
        $peer = strtoupper(trim($peer));
        $request = $this->requests[$peer] ?? null;
        if ($request === null || $request['kind'] !== 'intent' || $request['session'] !== $session || $request['seq'] !== $sequence) {
            throw new RuntimeException('Unknown FBB intent request.');
        }
        if ($request['result'] === null) return null;
        unset($this->requests[$peer]);
        return $request['result'];
    }

    public function requestClaim(string $peer, string $session, string $id): bool
    {
        $peer = strtoupper(trim($peer));
        if (!preg_match('/\A[A-Z0-9]{1,6}(?:-[0-9]{1,2})?\z/D', $peer)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $session) || !preg_match('/\A[0-9]{14}-[a-f0-9]{16}\z/D', $id)) {
            throw new InvalidArgumentException('Invalid asynchronous FBB frame claim.');
        }
        if (isset($this->requests[$peer])) {
            $request = $this->requests[$peer];
            if ($request['kind'] !== 'claim') return false;
            if ($request['session'] !== $session || $request['id'] !== $id) throw new RuntimeException('Another FBB claim is pending.');
            return true;
        }
        if (isset($this->workers[$peer]) && !empty($this->workers[$peer]['stopping'])) return false;
        if (!isset($this->workers[$peer])) {
            if (count($this->workers) >= CM_FIDO_FBB_Child_Supervisor::MAX_CHILDREN) return false;
            $this->workers[$peer] = ['channel'=>$this->supervisor->start($peer), 'stopping'=>false];
        }
        $payload = json_encode(['session'=>$session, 'id'=>$id], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) throw new RuntimeException('Cannot encode FBB claim.');
        if (!$this->supervisor->enqueue($peer, 'claim_frame', $payload)) return false;
        $this->requests[$peer] = ['kind'=>'claim', 'session'=>$session, 'id'=>$id, 'result'=>null, 'started'=>null];
        return true;
    }

    public function claimResult(string $peer, string $session, string $id): ?bool
    {
        $peer = strtoupper(trim($peer));
        $request = $this->requests[$peer] ?? null;
        if ($request === null || $request['kind'] !== 'claim' || $request['session'] !== $session || $request['id'] !== $id) {
            throw new RuntimeException('Unknown FBB frame claim.');
        }
        if ($request['result'] === null) return null;
        unset($this->requests[$peer]);
        return $request['result'];
    }

    public function tick(float $now): void
    {
        foreach ($this->supervisor->tick($now) as $event) {
            $peer = (string) ($event['peer'] ?? '');
            if (!isset($this->workers[$peer]) || ($event['session'] ?? '') !== $this->workers[$peer]['channel']) continue;
            $kind = $event['event'] ?? '';
            if ($kind === 'child_exited') {
                if (isset($this->requests[$peer]) && $this->requests[$peer]['result'] === null) $this->requests[$peer]['result'] = false;
                unset($this->workers[$peer]);
            } elseif ($kind === 'message' && empty($this->workers[$peer]['stopping'])) {
                $data = is_string($event['payload'] ?? null) ? json_decode($event['payload'], true, 3) : null;
                $request = $this->requests[$peer] ?? null;
                $intent = $request !== null && $request['kind'] === 'intent' && ($event['type'] ?? '') === 'intent_result'
                    && is_array($data) && array_keys($data) === ['session','seq','prepared'] && ($data['seq'] ?? null) === $request['seq'];
                $claim = $request !== null && $request['kind'] === 'claim' && ($event['type'] ?? '') === 'claim_result'
                    && is_array($data) && array_keys($data) === ['session','id','prepared'] && ($data['id'] ?? null) === $request['id'];
                if ((!$intent && !$claim) || json_encode($data, JSON_UNESCAPED_SLASHES) !== ($event['payload'] ?? null)
                    || $request['result'] !== null || ($data['session'] ?? null) !== $request['session'] || !is_bool($data['prepared'] ?? null)) {
                    $this->fail($peer, $now);
                } else {
                    $this->requests[$peer]['result'] = $data['prepared'];
                    if (!$data['prepared']) $this->fail($peer, $now);
                }
            } elseif (in_array($kind, ['protocol_error','transport_error','input_backpressure_error','read_error','write_error'], true)) {
                $this->fail($peer, $now);
            }
        }
        foreach (array_keys($this->requests) as $peer) {
            if ($this->requests[$peer]['result'] !== null) continue;
            if ($this->requests[$peer]['started'] === null) $this->requests[$peer]['started'] = $now;
            elseif ($now - $this->requests[$peer]['started'] >= self::REQUEST_TIMEOUT_SECONDS) $this->fail($peer, $now);
        }
    }

    public function stopPeer(string $peer, float $now): void
    {
        $peer = strtoupper(trim($peer));
        if (isset($this->workers[$peer]) && $this->supervisor->hasPeer($peer)) {
            $this->supervisor->stop($peer, $now);
            $this->workers[$peer]['stopping'] = true;
        }
        unset($this->requests[$peer]);
    }

    /** Continue ticking until stopped children no longer occupy a slot. */
    public function hasPeer(string $peer): bool { return $this->supervisor->hasPeer(strtoupper(trim($peer))); }

    private function fail(string $peer, float $now): void
    {
        if (isset($this->requests[$peer])) $this->requests[$peer]['result'] = false;
        if (isset($this->workers[$peer]) && empty($this->workers[$peer]['stopping'])) {
            $this->supervisor->stop($peer, $now);
            $this->workers[$peer]['stopping'] = true;
        }
    }
}

