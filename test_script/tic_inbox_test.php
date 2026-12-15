<?php
/**
 * Self-contained local TIC fixtures. Run with php test_script/tic_inbox_test.php.
 * The catalog stub records the queue boundary without booting WordPress.
 */
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/class-cm-fido-tic.php';

final class CM_FIDO_Files
{
    public static string $root;
    public static array $queued = [];
    public static array $created_areas = [];

    public static function tic_storage(): string
    {
        return self::$root;
    }

    public static function queue_tic(array $tic, string $source, array $payload): array
    {
        expect(hash_file('sha256', $source) === $payload['sha'], 'staged bytes changed');
        if (!$tic['area']) {
            expect($tic['auto_create'], 'unmapped area passed without opt-in');
            $area_key = $payload['link'] . ':' . $tic['tag'];
            self::$created_areas[$area_key] ??= 10 + count(self::$created_areas);
            $tic['area'] = self::$created_areas[$area_key];
        }
        $key = $tic['area'] . ':' . strtolower($tic['name']);
        if (isset(self::$queued[$key])) {
            $entry = self::$queued[$key];
            return ['status' => $entry['sha'] === $payload['sha'] ? 'duplicate' : 'conflict', 'file_id' => $entry['id']];
        }
        $id = count(self::$queued) + 1;
        self::$queued[$key] = ['sha' => $payload['sha'], 'id' => $id];
        return ['status' => 'pending_review', 'file_id' => $id];
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function announcement(string $filename = 'TEST.BIN', string $bytes = '123456789', string $from = '1:104/126'): string
{
    return implode("\r\n", ['Area TESTFILES', 'Origin 1:104/126', 'From ' . $from, 'To 1:104/125',
        'File ' . $filename, 'Size ' . strlen($bytes), 'Crc ' . hash('crc32b', $bytes), 'Desc Fixture',
        'Path 1:104/126 1234567890', 'Seenby 1:104/126', 'Pw fixture-secret', '']);
}

$storage = sys_get_temp_dir() . '/cm-fido-tic-test-' . bin2hex(random_bytes(8));
mkdir($storage, 0700);
CM_FIDO_Files::$root = $storage;
$policy = ['link' => 'fixture', 'from' => ['1:104/126'], 'to' => ['1:104/125'], 'areas' => ['TESTFILES' => 1],
    'password' => 'fixture-secret'];
$tic = $storage . '/input.tic';
$payload = $storage . '/input.bin';

try {
    file_put_contents($tic, announcement());
    file_put_contents($payload, '123456789');
    expect(CM_FIDO_TIC::parse(announcement(), $policy)['crc'] === 'cbf43926', 'known CRC');
    expect(CM_FIDO_TIC::stage($policy, 'FIRST.TIC', $tic)['status'] === 'waiting_payload', 'TIC first');
    expect(CM_FIDO_TIC::stage(['link' => 'other'] + $policy, 'TEST.BIN', $payload)['status'] === 'waiting_tic',
        'cross-link pairing denied');
    expect(CM_FIDO_TIC::stage($policy, 'TEST.BIN', $payload)['status'] === 'paired', 'payload completes first pair');
    expect(CM_FIDO_TIC::stage($policy, 'FIRST.TIC', $tic)['duplicate_offer'], 'repeat offer recognized');
    expect(CM_FIDO_TIC::stage($policy, 'REPEAT.TIC', $tic)['status'] === 'duplicate', 'new TIC wire name deduplicated');

    file_put_contents($tic, announcement('SECOND.BIN'));
    expect(CM_FIDO_TIC::stage($policy, 'SECOND.BIN', $payload)['status'] === 'waiting_tic', 'payload first');
    expect(CM_FIDO_TIC::stage($policy, 'SECOND.TIC', $tic)['status'] === 'pending_review', 'TIC completes second pair');
    expect(count(CM_FIDO_Files::$queued) === 2, 'exactly two catalog queue requests committed');

    file_put_contents($tic, announcement('BAD.BIN'));
    file_put_contents($payload, '987654321');
    CM_FIDO_TIC::stage($policy, 'BAD.BIN', $payload);
    expect(CM_FIDO_TIC::stage($policy, 'BAD.TIC', $tic)['status'] === 'mismatch', 'CRC mismatch');
    file_put_contents($payload, '123456789');
    expect(CM_FIDO_TIC::stage($policy, 'BAD.BIN', $payload)['status'] === 'paired', 'later correct payload matched');

    file_put_contents($tic, announcement('SECOND.BIN', 'different'));
    file_put_contents($payload, 'different');
    CM_FIDO_TIC::stage($policy, 'SECOND.BIN', $payload);
    expect(CM_FIDO_TIC::stage($policy, 'CHANGE.TIC', $tic)['status'] === 'conflict', 'same-name catalog conflict');
    file_put_contents($tic, announcement('../evil'));
    expect(CM_FIDO_TIC::stage($policy, 'UNSAFE.TIC', $tic)['status'] === 'invalid', 'traversal rejected');
    file_put_contents($tic, announcement('TEST.BIN', '123456789', '1:104/999'));
    expect(CM_FIDO_TIC::stage($policy, 'FOREIGN.TIC', $tic)['status'] === 'invalid', 'wrong From rejected');
    file_put_contents($tic, announcement());
    expect(CM_FIDO_TIC::stage(['areas' => []] + $policy, 'UNKNOWN.TIC', $tic)['status'] === 'quarantined', 'unmapped area quarantined');
    expect(CM_FIDO_TIC::stage(['password' => 'wrong'] + $policy, 'PASSWORD.TIC', $tic)['status'] === 'invalid',
        'bad password rejected');
    $automatic = ['areas' => [], 'auto_create' => true] + $policy;
    file_put_contents($payload, '123456789');
    file_put_contents($tic, announcement('AUTO.BIN'));
    expect(CM_FIDO_TIC::stage($automatic, 'AUTO.TIC', $tic)['status'] === 'waiting_payload', 'auto area must wait for payload');
    expect(CM_FIDO_Files::$created_areas === [], 'created an area for unmatched TIC');
    expect(CM_FIDO_TIC::stage($automatic, 'AUTO.BIN', $payload)['status'] === 'paired', 'automatic area did not pair');
    expect(CM_FIDO_Files::$created_areas === ['fixture:TESTFILES' => 10], 'wrong tag or upstream for automatic area');
    expect(CM_FIDO_TIC::stage($automatic, 'AUTO2.TIC', $tic)['status'] === 'duplicate', 'auto area duplicate failed');
    expect(count(CM_FIDO_Files::$created_areas) === 1, 'duplicate created a second area');
    file_put_contents($tic, announcement('ALTER.BIN'));
    CM_FIDO_TIC::stage($automatic, 'ALTER.TIC', $tic);
    CM_FIDO_TIC::stage(['areas' => [], 'auto_create' => false] + $policy, 'ALTER.BIN', $payload);
    expect(CM_FIDO_TIC::stage($automatic, 'ALTER.TIC', $tic)['status'] === 'quarantined', 'disabled auto creation accepted a waiting TIC');
    expect(CM_FIDO_TIC::stage(['auto_create' => true] + $policy, 'MAPPED.TIC', $tic)['status'] === 'pending_review', 'manual mapping did not take precedence');
    expect(isset(CM_FIDO_Files::$queued['1:alter.bin']), 'mapped file used the wrong area');
    file_put_contents($tic, announcement());
    $orphan = CM_FIDO_TIC::stage($policy, 'MISSING.BIN', $payload);
    $manifest = $storage . '/tic-inbox/' . $orphan['id'] . '.json';
    $record = json_decode(file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR);
    $record['time'] = time() - 8 * 86400;
    file_put_contents($manifest, json_encode($record, JSON_THROW_ON_ERROR));
    CM_FIDO_TIC::stage($policy, 'FIRST.TIC', $tic);
    $receipts = CM_FIDO_TIC::review();
    expect($receipts[$orphan['id']]['status'] === 'expired', 'orphan expiration');
    expect(!is_file($storage . '/tic-inbox/' . $orphan['id'] . '.blob'), 'orphan bytes released');
    expect(!str_contains(json_encode($receipts, JSON_THROW_ON_ERROR), 'fixture-secret'), 'password leaked into receipts');
    echo "TIC inbox fixtures passed.\n";
} finally {
    foreach (glob($storage . '/tic-inbox/*') ?: [] as $path) {
        unlink($path);
    }
    if (is_dir($storage . '/tic-inbox')) {
        rmdir($storage . '/tic-inbox');
    }
    unlink($tic);
    unlink($payload);
    rmdir($storage);
}
