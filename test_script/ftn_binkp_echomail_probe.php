#!/usr/bin/env php
<?php
/**
 * Send ten synthetic LOCAL echomail messages to a BinkP node.
 *
 * This wrapper uses the receive-path probe's packet builder and BinkP client,
 * while fixing the test area and message count for the LOCAL test group.
 */

declare(strict_types=1);

$argv[] = '--echo-area=LOCAL';
$argv[] = '--count=10';
require __DIR__ . '/ftn_binkp_payload_probe.php';
