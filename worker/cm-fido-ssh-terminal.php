<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

if (PHP_SAPI !== 'cli') {
    exit;
}
if ((string) getenv('SSH_ORIGINAL_COMMAND') !== '') {
    fprintf(STDERR, '%s', "Open an interactive SSH session to use the packet terminal.\n");
    exit(1);
}

$socket = @stream_socket_client('unix:///run/cm-fido-terminal/terminal.sock', $errno, $error, 3);
if ($socket === false) {
    fprintf(STDERR, '%s', "The Port 2 terminal worker is unavailable.\n");
    exit(1);
}

foreach ([STDIN, STDOUT, $socket] as $stream) {
    stream_set_blocking($stream, false);
}
// Only the dedicated sshd's root-managed key options supply this mapping.
$identity = (string) getenv('CM_FIDO_PACKET_USER_ID');
$identity = preg_match('/^[1-9][0-9]{0,17}$/D', $identity) ? $identity : '0';
$ttyMode = function_exists('shell_exec') && stream_isatty(STDIN) ? shell_exec('stty -g') : null;
$readSize = static function (): array {
    $size = trim((string) shell_exec('stty size'));
    return preg_match('/^([0-9]{1,5}) ([0-9]{1,5})$/D', $size, $match)
        ? [(int) $match[1], (int) $match[2]] : [0, 0];
};
$size = [0, 0];
$resize = false;
$resizeSignals = false;
$watchSize = is_string($ttyMode) && trim($ttyMode) !== '';
if ($watchSize) {
    register_shutdown_function(static function () use ($ttyMode): void {
        shell_exec('stty ' . escapeshellarg(trim($ttyMode)));
    });
    shell_exec('stty -icanon -echo min 1 time 0');
    $size = $readSize();
    if (function_exists('pcntl_signal') && defined('SIGWINCH')) {
        $resizeSignals = true;
        pcntl_async_signals(true);
        pcntl_signal(SIGWINCH, static function () use (&$resize): void { $resize = true; });
    }
}
$toWorker = sprintf("%s %d %d\n", $identity, $size[1], $size[0]);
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
    $selected = @stream_select($read, $write, $except, $watchSize ? 2 : null);
    if ($watchSize && ($resize || (!$resizeSignals && $selected === 0))) {
        $resize = false;
        $current = $readSize();
        if ($current !== $size) {
            $size = $current;
            $toWorker .= sprintf("\x1b[8;%d;%dt", $size[0], $size[1]);
        }
        if ($selected === false) {
            continue;
        }
    }
    if ($selected === false) {
        break;
    }

    foreach ($read as $input) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The SSH bridge uses native terminal and Unix socket streams.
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
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The SSH bridge uses native terminal and Unix socket streams.
            $written = @fwrite(STDOUT, $toTerminal);
            if ($written === false) {
                break 2;
            }
            $toTerminal = substr($toTerminal, $written);
        } elseif ($workerOpen) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The SSH bridge uses native terminal and Unix socket streams.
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

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The SSH bridge uses native terminal and Unix socket streams.
fclose($socket);
