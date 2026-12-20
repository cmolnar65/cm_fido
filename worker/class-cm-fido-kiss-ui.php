<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Raw AX.25 UI transmission and explicit-path digipeating for KISS ports. */
final class CM_FIDO_KISS_UI
{
    private string $local;
    private int $paclen;
    private string $defaultPath;
    private $send;

    public function __construct(string $local, int $paclen, string $defaultPath, callable $send)
    {
        $this->local = $local;
        $this->paclen = $paclen;
        $this->defaultPath = $defaultPath;
        $this->send = $send;
    }

    public function path(string $requested): ?array
    {
        $calls = CM_FIDO_KISS_Port_Settings::parseUnproto($requested === '' ? $this->defaultPath : $requested);
        return $calls !== null && $calls !== [] ? $calls : null;
    }

    public function transmit(array $path, string $line): ?string
    {
        if ($line === '' || strlen($line) >= $this->paclen || preg_match('/[\x00-\x1f\x7f]/', $line)) {
            return 'ERR Enter one printable line of up to ' . ($this->paclen - 1) . ' bytes.';
        }
        $destination = array_shift($path);
        $frame = cm_fido_ax25_encode_address($destination, false, true)
            . cm_fido_ax25_encode_address($this->local, $path === []);
        foreach ($path as $index => $call) {
            $frame .= cm_fido_ax25_encode_address($call, $index === count($path) - 1);
        }
        $frame .= "\x03\xF0" . $line . "\r";
        return ($this->send)($frame) ? null : 'ERR KISS transmit unavailable. Message was not queued.';
    }

    /** Build a direct station ID UI frame using the conventional ID destination. */
    public static function stationIdFrame(string $local, string $message, int $paclen): ?string
    {
        $message = str_replace(["\r\n", "\n"], "\r", $message);
        $message = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $message));
        if ($message === '' || $paclen < 2) {
            return null;
        }
        $payload = rtrim(substr($message, 0, $paclen - 1), "\r") . "\r";
        return cm_fido_ax25_encode_address('ID', false, true)
            . cm_fido_ax25_encode_address($local, true)
            . "\x03\xF0" . $payload;
    }

    public static function repeat(array $frame, string $local, int $mode): ?string
    {
        $raw = $frame['frame'];
        $ui = ($frame['control'] & 0xef) === 0x03;
        if ($mode === 0 || ($mode === -1 && !$ui) || $frame['source'] === $local
            || ($ui && !isset($raw[$frame['address_count'] * 7 + 1]))) {
            return null;
        }
        $next = null;
        foreach ($frame['digipeaters'] as $index => $call) {
            $offset = ($index + 2) * 7 + 6;
            if ((ord($raw[$offset]) & 0x80) !== 0) {
                if ($call === $local || $next !== null) {
                    return null;
                }
            } elseif ($next === null) {
                if ($call !== $local) {
                    return null;
                }
                $next = $offset;
            } elseif ($call === $local) {
                return null;
            }
        }
        if ($next === null) {
            return null;
        }
        $raw[$next] = chr(ord($raw[$next]) | 0x80);
        return $raw;
    }
}
