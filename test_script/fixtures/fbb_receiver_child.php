<?php
declare(strict_types=1);

// Offline fixture: real receiver with a minimal database stub and temporary spool.
require __DIR__ . '/fbb_wp_stub.php';
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-child-runtime.php';
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-child-receiver.php';
if (PHP_SAPI !== 'cli' || $argc !== 4) exit(2);
try {
    if (!CM_FIDO_FBB_Recovery_DB::acquireOwner($argv[2])) throw new RuntimeException('Fixture owner unavailable');
    $bridge = new CM_FIDO_FBB_Child_Receiver($argv[2], 'KO4YAW-7', $argv[1], static function (array $event): void {}, $argv[3]);
    $runtime = new CM_FIDO_FBB_Child_Runtime($argv[2], $argv[3], [$bridge, 'receive'],
        [$bridge, 'nextTransmission'], [$bridge, 'transmissionQueued']);
    while (true) {
        do {
            $processed = $runtime->pump();
            while (($bytes = $runtime->output(8192)) !== '') {
                $written = fwrite(STDOUT, $bytes);
                if ($written === false || $written === 0) exit(1);
                $runtime->consumeOutput($written);
            }
            fflush(STDOUT);
        } while ($processed > 0);
        if ($runtime->finished()) exit(0);
        $limit = min(8192, $runtime->availableInput());
        if ($limit <= 0) exit(1);
        $bytes = fread(STDIN, $limit);
        if ($bytes === false) exit(1);
        if ($bytes === '' && feof(STDIN)) $runtime->endInput();
        elseif ($bytes !== '') $runtime->append($bytes);
    }
} catch (Throwable $error) {
    // Do not log message contents or exception chains.
    exit(1);
}

