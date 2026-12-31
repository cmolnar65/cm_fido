<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__ || $argc !== 3) exit(1);

// Only the email address and one-time code cross the private pipe. Never log either.
require_once __DIR__.'/cm-fido-telnet-worker.php';
try {
    $reply = fopen('php://fd/3','wb');
    if (!$reply) exit(1);
    [$address,$code] = json_decode(stream_get_contents(STDIN,1024),true,4,JSON_THROW_ON_ERROR);
    if (!is_string($address) || !is_string($code) || !preg_match('/^[A-F0-9]{20}$/D',$code)) exit(1);
    cm_fido_telnet_load_wordpress($argv[1],$argv[2]);
    if (!is_email($address) || !CM_FIDO_Accounts::deliverCode($address,$code)) exit(1);
    fwrite($reply,'sent');
    fclose($reply);
} catch (Throwable $error) {
    exit(1);
}
