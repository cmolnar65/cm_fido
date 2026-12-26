<?php
declare(strict_types=1);

// Offline fixture: this callback simulates persistence; it is not an FBB receiver.
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-child-runtime.php';
if (PHP_SAPI !== 'cli' || $argc !== 3) exit(2);
try {
    $runtime = new CM_FIDO_FBB_Child_Runtime($argv[1], $argv[2],
        static fn(string $peer, string $bytes, string $id, ?string $mode): array => [$id]);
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
