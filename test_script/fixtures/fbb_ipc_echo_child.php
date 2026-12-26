<?php
declare(strict_types=1);

/** Offline subprocess fixture: echo framed payloads for the supervisor test. */
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-ipc-codec.php';
if (PHP_SAPI !== 'cli') exit(2);
if ($argc === 4 && $argv[1] === 'stall') {
    // Finite fallback if a test is interrupted before the supervisor stops it.
    usleep(8000000);
    exit(0);
}
if ($argc !== 3) exit(2);
try {
    $codec = new CM_FIDO_FBB_IPC_Codec((string) $argv[1], (string) $argv[2]);
    while (!feof(STDIN)) {
        $bytes = fread(STDIN, 8192);
        if ($bytes === false) exit(1);
        if ($bytes === '') continue;
        $codec->append($bytes);
        while (($event = $codec->next()) !== null) {
            $frame = $codec->encode('result', $event['payload']);
            while ($frame !== '') {
                $written = fwrite(STDOUT, $frame);
                if ($written === false || $written === 0) exit(1);
                $frame = (string) substr($frame, $written);
            }
            fflush(STDOUT);
        }
    }
    $codec->finishInput();
} catch (Throwable $error) {
    exit(1);
}
