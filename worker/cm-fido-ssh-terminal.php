<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((string) getenv('SSH_ORIGINAL_COMMAND') !== '') {
    fwrite(STDERR, "Open an interactive SSH session to use the packet terminal.\n");
    exit(1);
}

$socket = @stream_socket_client('unix:///run/cm-fido-terminal/terminal.sock', $errno, $error, 3);
if ($socket === false) {
    fwrite(STDERR, "The Port 2 terminal worker is unavailable.\n");
    exit(1);
}

foreach ([STDIN, STDOUT, $socket] as $stream) {
    stream_set_blocking($stream, false);
}
// Only the dedicated sshd's root-managed key options supply this mapping.
$identity = (string) getenv('CM_FIDO_PACKET_USER_ID');
$toWorker = (preg_match('/^[1-9][0-9]{0,17}$/D', $identity) ? $identity : '0') . "\n";
$toTerminal = '';
$terminalOpen = true;
$workerOpen = true;
$workerInputOpen = true;

while ($workerOpen || $toTerminal !== '') {
    if (!$terminalOpen && $toWorker === '' && $workerInputOpen && $workerOpen) {
        stream_socket_shutdown($socket, STREAM_SHUT_WR);
        $workerInputOpen = false;
    }
    $read = [];
    $write = [];
    if ($terminalOpen && $workerOpen && strlen($toWorker) < 8192) {
        $read[] = STDIN;
    }
    if ($workerOpen && strlen($toTerminal) < 8192) {
        $read[] = $socket;
    }
    if ($workerOpen && $toWorker !== '') {
        $write[] = $socket;
    }
    if ($toTerminal !== '') {
        $write[] = STDOUT;
    }
    $except = null;
    if (@stream_select($read, $write, $except, null) === false) {
        break;
    }

    foreach ($read as $input) {
        $bytes = @fread($input, 4096);
        if ($bytes === false || ($bytes === '' && feof($input))) {
            if ($input === STDIN) {
                $terminalOpen = false;
            } else {
                $workerOpen = false;
            }
        } elseif ($bytes !== '') {
            if ($input === STDIN) {
                $toWorker .= $bytes;
            } else {
                $toTerminal .= $bytes;
            }
        }
    }

    foreach ($write as $output) {
        if ($output === STDOUT) {
            $written = @fwrite(STDOUT, $toTerminal);
            if ($written === false) {
                break 2;
            }
            $toTerminal = substr($toTerminal, $written);
        } elseif ($workerOpen) {
            $written = @fwrite($socket, $toWorker);
            if ($written === false) {
                $terminalOpen = false;
                $workerInputOpen = false;
                $toWorker = '';
            } else {
                $toWorker = substr($toWorker, $written);
            }
        }
    }
}

fclose($socket);
