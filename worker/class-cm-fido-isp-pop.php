<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** POP3S client for one dedicated inbound provider mailbox. */
final class CM_FIDO_ISP_POP
{
    private $stream;

    public function __construct(string $host, int $port)
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $this->stream = @stream_socket_client("tls://{$host}:{$port}", $code, $error, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$this->stream) {
            throw new RuntimeException('Provider POP3S connection failed.');
        }
        stream_set_timeout($this->stream, 15);
        if (!$this->ok($this->line())) {
            throw new RuntimeException('Provider POP3S greeting rejected.');
        }
    }

    private function line(): string
    {
        $line = fgets($this->stream, 4098);
        if ($line === false || !str_ends_with($line, "\r\n")) {
            throw new RuntimeException('Provider POP3S returned an incomplete line.');
        }
        return substr($line, 0, -2);
    }

    private function ok(string $line): bool
    {
        return $line === '+OK' || str_starts_with($line, '+OK ');
    }

    private function command(string $command): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $command)) {
            throw new RuntimeException('Invalid POP3S command data.');
        }
        $wire = $command . "\r\n";
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve the complete-write check on the live POP3S stream.
        if (@fwrite($this->stream, $wire) !== strlen($wire)) {
            throw new RuntimeException('Provider POP3S write failed.');
        }
        return $this->line();
    }

    public function login(string $name, string $password): void
    {
        if (!$this->ok($this->command('USER ' . $name)) || !$this->ok($this->command('PASS ' . $password))) {
            throw new RuntimeException('Provider POP3S authentication rejected.');
        }
    }

    public function uidls(): array
    {
        if (!$this->ok($this->command('UIDL'))) {
            throw new RuntimeException('Provider mailbox requires UIDL support.');
        }
        $entries = [];
        while (($line = $this->line()) !== '.') {
            if (!preg_match('/^([1-9]\d{0,8}) ([!-~]{1,70})$/D', $line, $m) || count($entries) >= 20000) {
                throw new RuntimeException('Provider returned an invalid or oversized UIDL list.');
            }
            $entries[(int) $m[1]] = $m[2];
        }
        return $entries;
    }

    public function size(int $number): ?int
    {
        $line = $this->command('LIST ' . $number);
        return preg_match('/^\+OK ' . $number . ' (\d{1,10})(?: |$)/D', $line, $m) ? (int) $m[1] : null;
    }

    public function retrieve(int $number, int $max): ?string
    {
        if (!$this->ok($this->command('RETR ' . $number))) {
            return null;
        }
        $data = '';
        while (($line = $this->line()) !== '.') {
            $data .= (str_starts_with($line, '..') ? substr($line, 1) : $line) . "\r\n";
            if (strlen($data) > $max) {
                throw new RuntimeException('Provider POP3S message exceeded its size limit.');
            }
        }
        return $data;
    }

    public function delete(int $number): bool
    {
        return $this->ok($this->command('DELE ' . $number));
    }

    public function quit(): void
    {
        if (!$this->ok($this->command('QUIT'))) {
            throw new RuntimeException('Provider POP3S QUIT did not confirm completion.');
        }
    }
}
