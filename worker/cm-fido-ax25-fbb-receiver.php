<?php
declare(strict_types=1);

// Keep the historical include path used by the live AX/IP worker and tests,
// but load the recovery-enabled receiver implementation.
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/class-cm-fido-ax25-fbb-receiver.php';
