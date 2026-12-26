<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
ini_set('display_errors', '0');
require_once __DIR__ . '/class-cm-fido-fbb-ipc-codec.php';
require_once __DIR__ . '/class-cm-fido-fbb-send-intent-store.php';
require_once __DIR__ . '/class-cm-fido-fbb-frame-claim-store.php';

// Disk calls occur in this per-peer subprocess; stdout is framed IPC only.
try {
    if ($argc !== 4 || !str_starts_with($argv[1], '--directory=')) throw new InvalidArgumentException('Invalid journal child arguments.');
    $directory = substr($argv[1], strlen('--directory='));
    $peer = strtoupper(trim((string) $argv[2]));
    $codec = new CM_FIDO_FBB_IPC_Codec($peer, (string) $argv[3]);
    $store = new CM_FIDO_FBB_File_Send_Intent_Store($directory);
    $claims = new CM_FIDO_FBB_File_Frame_Claim_Store($directory);
    while (true) {
        $bytes = fread(STDIN, 8192);
        if ($bytes === false) throw new RuntimeException('Journal IPC read failed.');
        if ($bytes === '' && feof(STDIN)) { $codec->finishInput(); exit(0); }
        if ($bytes === '') continue;
        $codec->append($bytes);
        while (($event = $codec->next()) !== null) {
            $payload = $event['payload'];
            $data = is_string($payload) && strlen($payload) <= 16384 ? json_decode($payload, true, 4) : null;
            $intent = $event['type'] === 'intent_prepare' && is_array($data)
                && array_keys($data) === ['session','seq','outstanding'] && is_int($data['seq'] ?? null)
                && is_array($data['outstanding'] ?? null) && array_values($data['outstanding']) === $data['outstanding'];
            $claim = $event['type'] === 'claim_frame' && is_array($data)
                && array_keys($data) === ['session','id'] && is_string($data['id'] ?? null);
            if ((!$intent && !$claim) || json_encode($data, JSON_UNESCAPED_SLASHES) !== $payload
                || !is_string($data['session'] ?? null)) {
                throw new RuntimeException('Invalid journal request.');
            }
            try {
                if ($intent) $store->begin($peer, $data['session'], $data['seq'], $data['outstanding']);
                else $claims->claim($peer, $data['session'], $data['id']);
                $prepared = true;
            } catch (Throwable $error) { $prepared = false; }
            $reply = json_encode($intent
                ? ['session'=>$data['session'], 'seq'=>$data['seq'], 'prepared'=>$prepared]
                : ['session'=>$data['session'], 'id'=>$data['id'], 'prepared'=>$prepared], JSON_UNESCAPED_SLASHES);
            if (!is_string($reply)) throw new RuntimeException('Cannot encode journal response.');
            $wire = $codec->encode($intent ? 'intent_result' : 'claim_result', $reply);
            while ($wire !== '') {
                $written = fwrite(STDOUT, $wire);
                if ($written === false || $written === 0) throw new RuntimeException('Journal IPC write failed.');
                $wire = (string) substr($wire, $written);
            }
            if (!fflush(STDOUT)) throw new RuntimeException('Journal IPC flush failed.');
            if (!$prepared) exit(1);
        }
    }
} catch (Throwable $error) {
    // No payloads, paths, or exception details in logs.
    fwrite(STDERR, "FBB journal child stopped.\n");
    exit(1);
}

