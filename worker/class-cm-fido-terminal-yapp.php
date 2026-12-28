<?php
declare(strict_types=1);

/** A single-file YAPP sender following WA7MBL YAPP 1.1 and its YAPP-C extension. */
final class CM_FIDO_Terminal_Yapp
{
    private string $state = 'start';
    private string $input = '';
    private string $output = '';
    private ?bool $result = null;
    private bool $checksum = false;
    private int $offset = 0;
    private float $deadline;
    private float $stopAt;
    private string $header;

    public function __construct(private $stream, string $name, private int $size, private int $block, float $now)
    {
        if (!is_resource($stream) || !preg_match('/^[A-Za-z0-9_.-]{1,96}$/D', $name) || $size < 0 || $block < 1 || $block > 250) {
            throw new InvalidArgumentException('Invalid YAPP file.');
        }
        $stamp = max(315532800, min(4354819199, (int) (fstat($stream)['mtime'] ?? time())));
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', explode(' ', gmdate('Y n j G i s', $stamp)));
        $dosDate = (($year - 1980) << 9) | ($month << 5) | $day;
        $dosTime = ($hour << 11) | ($minute << 5) | intdiv($second, 2);
        $this->header = $name . "\0" . $size . "\0" . sprintf('%04X%04X', $dosDate, $dosTime) . "\0";
        $this->deadline = $now + 120;
        $this->stopAt = $now + 900;
    }

    public function tick(float $now): void
    {
        if ($this->result !== null) {
            return;
        }
        if ($now >= $this->deadline || $now >= $this->stopAt) {
            if ($this->state === 'cancel' || $this->state === 'start') {
                $this->finish(false);
            } else {
                $this->cancel($now, 'Timed out');
            }
            return;
        }
        if ($this->state === 'start') {
            $this->output = "\x05\x01";
            $this->state = 'ready';
        } elseif ($this->state === 'data' && $this->output === '') {
            for ($i = 0; $i < 2 && $this->offset < $this->size; $i++) {
                $length = min($this->block, $this->size - $this->offset);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read just one bounded protocol block from the owned descriptor.
                $bytes = fread($this->stream, $length);
                if ($bytes === false || strlen($bytes) !== $length) {
                    $this->cancel($now, 'File read failed');
                    return;
                }
                $this->output .= "\x02" . chr($length) . $bytes;
                if ($this->checksum) {
                    $this->output .= chr(array_sum(unpack('C*', $bytes)) & 255);
                }
                $this->offset += $length;
            }
            $this->deadline = $now + 120;
            if ($this->offset === $this->size) {
                $this->output .= "\x03\x01";
                $this->state = 'eof';
            }
        }
    }

    public function input(string $byte, float $now): void
    {
        if ($this->result !== null || $this->state === 'start') {
            return;
        }
        $this->input .= $byte;
        if (strlen($this->input) < 2) {
            return;
        }
        if ($this->state === 'cancel') {
            if ($this->input === "\x06\x05") {
                $this->finish(false);
            }
            $this->input = substr($this->input, -1);
            return;
        }
        $type = ord($this->input[0]);
        $code = ord($this->input[1]);
        if (in_array($type, [0x15, 0x18], true) && strlen($this->input) < $code + 2) {
            return;
        }
        $body = substr($this->input, 2);
        $this->input = '';
        if ($type === 0x18) {
            $this->output = "\x06\x05";
            $this->finish(false);
            return;
        }
        if ($this->state === 'file' && $type === 0x15 && preg_match('/^R\x00([0-9]{1,9})\x00(C\x00)?$/D', $body, $resume)) {
            $offset = (int) $resume[1];
            if ($offset <= $this->size && fseek($this->stream, $offset) === 0) {
                $this->offset = $offset;
                $this->checksum = isset($resume[2]);
                $this->state = 'data';
                $this->deadline = $now + 120;
                return;
            }
            $this->cancel($now, 'Invalid resume offset');
            return;
        }
        if ($type === 0x15) {
            $this->finish(false);
            return;
        }
        if ($type !== 0x06) {
            $this->cancel($now, 'Unexpected YAPP response');
            return;
        }
        $this->deadline = $now + 120;
        if ($this->state === 'ready' && $code === 1) {
            $this->output = "\x01" . chr(strlen($this->header)) . $this->header;
            $this->state = 'file';
        } elseif ($this->state === 'file' && in_array($code, [2, 6], true)) {
            $this->checksum = $code === 6;
            $this->state = 'data';
        } elseif ($this->state === 'eof' && $code === 3) {
            $this->output = "\x04\x01";
            $this->state = 'eot';
        } elseif ($this->state === 'eot' && $code === 4) {
            $this->finish(true);
        } else {
            $this->cancel($now, 'Unexpected YAPP response');
        }
    }

    private function cancel(float $now, string $reason): void
    {
        $this->state = 'cancel';
        $this->deadline = $now + 30;
        $this->stopAt = $this->deadline;
        $this->input = '';
        $this->output = "\x18" . chr(strlen($reason)) . $reason;
    }

    private function finish(bool $success): void
    {
        $this->result = $success;
        $this->close();
    }

    public function result(): ?bool
    {
        return $this->result;
    }

    public function output(): string
    {
        $bytes = $this->output;
        $this->output = '';
        return $bytes;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the transfer descriptor owned by this YAPP session.
            fclose($this->stream);
        }
    }
}
