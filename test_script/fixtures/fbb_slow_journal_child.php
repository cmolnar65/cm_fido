<?php
declare(strict_types=1);
// Offline fixture: one child's disk work stalls while other children run normally.
if ($argc !== 4) exit(2);
if ($argv[2] === 'K1ABC-1') { usleep(8000000); exit(1); }
require dirname(__DIR__, 2) . '/worker/cm-fido-fbb-journal-child.php';
