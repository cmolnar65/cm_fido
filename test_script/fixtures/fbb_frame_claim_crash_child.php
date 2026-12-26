<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/worker/class-cm-fido-fbb-frame-claim-store.php';
if (PHP_SAPI !== 'cli' || $argc !== 5) exit(2);
try {
    (new CM_FIDO_FBB_File_Frame_Claim_Store($argv[1]))->claim($argv[2], $argv[3], $argv[4]);
    if (function_exists('posix_kill')) posix_kill(getmypid(), 9);
    exit(77);
} catch (Throwable $error) { exit(1); }
