<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-winlink-b2.php';

/** Relay a client session after the upstream gateway transport sign-on. */
final class CM_FIDO_Winlink_Gateway
{
    private $stream;
    private string $upstream = '';
    private string $opening = '';
    private string $forward = '';
    private int $lastActivity;
    private bool $ready = false;
    private bool $callsignSent = false;
    private bool $passwordSent = false;

    public function __construct($stream, private string $client, private string $gateway, private string $secret, private bool $relay)
    {
        $this->stream = $stream;
        stream_set_blocking($stream, false);
        $this->lastActivity = time();
    }

    public function input(string $bytes): void
    {
        $this->forward .= $bytes;
        if (strlen($this->forward) > 65536) {
            throw new RuntimeException('Winlink gateway client queue is full.');
        }
    }

    public function tick(bool $canRead): string
    {
        if (time() - $this->lastActivity >= ($this->ready ? 120 : 20)) {
            throw new RuntimeException('Winlink gateway timed out.');
        }
        if ($this->upstream !== '') {
            $this->flush($this->upstream);
        }
        if ($this->ready && $this->upstream === '' && $this->forward !== '') {
            $this->flush($this->forward);
        }
        if (!$canRead) {
            return '';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Use the live Winlink socket and retain partial-write handling.
        $bytes = @fread($this->stream, 4096);
        if ($bytes === false || ($bytes === '' && feof($this->stream))) {
            throw new RuntimeException('Winlink gateway disconnected.');
        }
        if ($bytes !== '') {
            $this->lastActivity = time();
        }
        if ($this->ready) {
            return $bytes;
        }
        $this->opening .= $bytes;
        return $this->signon();
    }

    private function signon(): string
    {
        while ($this->opening !== '') {
            $end = strcspn($this->opening, "\r\n");
            $line = substr($this->opening, 0, $end);
            $prompt = preg_match('/^(Callsign|Password) *: *$/iD', $line, $match);
            if (!$prompt && $end === strlen($this->opening)) {
                break;
            }
            $this->opening = ltrim(substr($this->opening, $end), "\r\n");
            if ($prompt) {
                if (strcasecmp($match[1], 'Callsign') === 0 && !$this->callsignSent) {
                    $this->callsignSent = true;
                    $this->upstream .= $this->client . ($this->relay ? '' : ' ' . $this->gateway) . "\r";
                } elseif (strcasecmp($match[1], 'Password') === 0 && !$this->passwordSent && $this->relay) {
                    $this->passwordSent = true;
                    $this->upstream .= "CMSTELNET\r";
                } else {
                    throw new RuntimeException('Unexpected Winlink gateway login prompt.');
                }
                continue;
            }
            if (!$this->relay && $this->callsignSent && preg_match('/^;SQ: ([!-~]{1,64})$/D', $line, $challenge)) {
                $this->upstream .= ';SR: ' . CM_FIDO_Winlink_B2::response($challenge[1], $this->secret) . " 0 0\r";
                $this->ready = true;
                $output = $this->opening;
                $this->opening = '';
                return $output;
            }
            if ($this->relay && $this->callsignSent && preg_match('/^\[.*\]$/D', $line)) {
                $this->ready = true;
                $output = $line . "\r" . $this->opening;
                $this->opening = '';
                return $output;
            }
        }
        if (strlen($this->opening) > 4096) {
            throw new RuntimeException('Winlink transport login exceeded its buffer.');
        }
        return '';
    }

    private function flush(string &$queue): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use the live Winlink socket and retain partial-write handling.
        $n = @fwrite($this->stream, substr($queue, 0, 4096));
        if ($n === false) {
            throw new RuntimeException('Winlink gateway write failed.');
        }
        if ($n > 0) {
            $this->lastActivity = time();
            $queue = substr($queue, $n);
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the live Winlink socket and retain partial-write handling.
            fclose($this->stream);
        }
    }
}

/** Binary application circuit for a MAP-bound AX.25 caller. */
final class CM_FIDO_Winlink_AX25
{
    public string $output = '';
    public bool $closing = false;
    public int $lastInput;
    private ?CM_FIDO_Winlink_Gateway $gateway = null;

    public function __construct(string $call)
    {
        $this->lastInput = time();
        try {
            $this->gateway = CM_FIDO_Winlink::gateway(explode('-', $call, 2)[0]);
        } catch (RuntimeException $error) {
            $this->output = "RMS unavailable\r";
            $this->closing = true;
        }
    }

    public function receive(string $bytes): void
    {
        if ($this->closing) {
            return;
        }
        $this->lastInput = time();
        try {
            $this->gateway->input($bytes);
        } catch (RuntimeException $error) {
            $this->closing = true;
        }
    }

    public function tick(): void
    {
        if ($this->closing) {
            return;
        }
        try {
            $this->output .= $this->gateway->tick(strlen($this->output) < 32768);
        } catch (RuntimeException $error) {
            $this->closing = true;
        }
    }

    public function end(): void
    {
        $this->gateway?->close();
    }
}
