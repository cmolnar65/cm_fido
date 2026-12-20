<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Build the LZHUF block format used by LinBPQ's FBB B1/B2 sender. */
final class CM_FIDO_FBB_Encoder
{
    private const WINDOW = 2048;
    private const LOOKAHEAD = 60;
    private const THRESHOLD = 2;
    private const SYMBOLS = 256 - self::THRESHOLD + self::LOOKAHEAD;
    private const TREE_SIZE = self::SYMBOLS * 2 - 1;
    private const ROOT = self::TREE_SIZE - 1;
    private const MAX_FREQUENCY = 0x8000;

    private array $freq = [];
    private array $son = [];
    private array $parent = [];
    private string $bits = '';

    /** Returns size-prefixed data, optionally with the B1 CRC prefix. */
    public function encode(string $message, bool $b1Crc, bool $compressed = true): string
    {
        $size = strlen($message);
        if ($size < 1 || $size > 1048576) {
            throw new RuntimeException('FBB message size is outside the supported range.');
        }
        $payload = pack('V', $size);
        if ($compressed) {
            $this->startTree();
            $this->bits = '';
            $this->encodeLzhuf($message);
            $body = '';
            $length = strlen($this->bits);
            for ($i = 0; $i < $length; $i += 8) {
                $chunk = substr($this->bits, $i, 8);
                $body .= chr(bindec(str_pad($chunk, 8, '0')));
            }
            $payload .= $body;
        } else {
            $payload .= $message;
        }
        return $b1Crc ? pack('v', self::crc16($payload)) . $payload : $payload;
    }

    private function encodeLzhuf(string $message): void
    {
        $length = strlen($message);
        $positions = ['   ' => [-1]];
        for ($offset = 0; $offset < $length;) {
            $bestLength = 0;
            $bestPosition = 0;
            if ($offset + self::THRESHOLD + 1 < $length) {
                $key = substr($message, $offset, 3);
                $candidates = $positions[$key] ?? [];
                $examined = 0;
                for ($candidateIndex = count($candidates) - 1; $candidateIndex >= 0 && $examined < 96; $candidateIndex--, $examined++) {
                    $candidate = $candidates[$candidateIndex];
                    $distance = $offset - $candidate;
                    if ($distance < 1 || $distance > self::WINDOW) {
                        continue;
                    }
                    $matched = 0;
                    $limit = min(self::LOOKAHEAD, $length - $offset);
                    while ($matched < $limit) {
                        $source = $candidate + $matched;
                        $sourceByte = $source < 0 ? ' ' : $message[$source];
                        if ($sourceByte !== $message[$offset + $matched]) {
                            break;
                        }
                        $matched++;
                    }
                    if ($matched > $bestLength) {
                        $bestLength = $matched;
                        $bestPosition = $distance - 1;
                        if ($matched === self::LOOKAHEAD) {
                            break;
                        }
                    }
                }
            }
            if ($bestLength <= self::THRESHOLD) {
                $bestLength = 1;
                $this->encodeSymbol(ord($message[$offset]));
            } else {
                $this->encodeSymbol(255 - self::THRESHOLD + $bestLength);
                $this->encodePosition($bestPosition);
            }
            for ($i = 0; $i < $bestLength; $i++) {
                $position = $offset + $i;
                if ($position + 2 < $length) {
                    $key = substr($message, $position, 3);
                    $positions[$key][] = $position;
                    $min = $position - self::WINDOW;
                    while (isset($positions[$key][0]) && $positions[$key][0] < $min) {
                        array_shift($positions[$key]);
                    }
                }
            }
            $offset += $bestLength;
        }
    }

    private function startTree(): void
    {
        $this->freq = array_fill(0, self::TREE_SIZE + 1, 0);
        $this->son = array_fill(0, self::TREE_SIZE + 1, 0);
        $this->parent = array_fill(0, self::TREE_SIZE + self::SYMBOLS + 1, 0);
        for ($i = 0; $i < self::SYMBOLS; $i++) {
            $this->freq[$i] = 1;
            $this->son[$i] = $i + self::TREE_SIZE;
            $this->parent[$i + self::TREE_SIZE] = $i;
        }
        $i = 0;
        for ($j = self::SYMBOLS; $j <= self::ROOT; $j++) {
            $this->freq[$j] = $this->freq[$i] + $this->freq[$i + 1];
            $this->son[$j] = $i;
            $this->parent[$i] = $j;
            $this->parent[$i + 1] = $j;
            $i += 2;
        }
        $this->freq[self::TREE_SIZE] = 0xFFFF;
        $this->parent[self::ROOT] = 0;
    }

    private function encodeSymbol(int $symbol): void
    {
        $path = [];
        $node = $this->parent[$symbol + self::TREE_SIZE];
        while ($node !== self::ROOT) {
            $parent = $this->parent[$node];
            $path[] = $node === $this->son[$parent] ? '0' : '1';
            $node = $parent;
        }
        $this->bits .= implode('', array_reverse($path));
        $this->updateTree($symbol);
    }

    private function encodePosition(int $position): void
    {
        static $lengths = [3,4,4,4,5,5,5,5,5,5,5,5,6,6,6,6,6,6,6,6,6,6,6,6,7,7,7,7,7,7,7,7];
        static $codes = [0x00,0x20,0x30,0x40,0x50,0x58,0x60,0x68,0x70,0x78,0x80,0x88,0x90,0x94,0x98,0x9C,0xA0,0xA4,0xA8,0xAC,0xB0,0xB4,0xB8,0xBC,0xC0,0xC2,0xC4,0xC6,0xC8,0xCA,0xCC,0xCE];
        $index = ($position >> 6) & 31;
        $this->bits .= str_pad(decbin($codes[$index] >> (8 - $lengths[$index])), $lengths[$index], '0', STR_PAD_LEFT);
        $this->bits .= str_pad(decbin($position & 63), 6, '0', STR_PAD_LEFT);
    }

    private function updateTree(int $symbol): void
    {
        if ($this->freq[self::ROOT] === self::MAX_FREQUENCY) {
            $this->reconstructTree();
        }
        $node = $this->parent[$symbol + self::TREE_SIZE];
        do {
            $frequency = ++$this->freq[$node];
            $next = $node + 1;
            if ($frequency > $this->freq[$next]) {
                while ($frequency > $this->freq[++$next]) {
                    if ($next >= self::TREE_SIZE) {
                        throw new RuntimeException('LZHUF frequency tree is inconsistent.');
                    }
                }
                $next--;
                $this->freq[$node] = $this->freq[$next];
                $this->freq[$next] = $frequency;
                $left = $this->son[$node];
                $this->parent[$left] = $next;
                if ($left < self::TREE_SIZE) {
                    $this->parent[$left + 1] = $next;
                }
                $right = $this->son[$next];
                $this->son[$next] = $left;
                $this->parent[$right] = $node;
                if ($right < self::TREE_SIZE) {
                    $this->parent[$right + 1] = $node;
                }
                $this->son[$node] = $right;
                $node = $next;
            }
            $node = $this->parent[$node];
        } while ($node !== 0);
    }

    private function reconstructTree(): void
    {
        $leafCount = 0;
        for ($i = 0; $i < self::TREE_SIZE; $i++) {
            if ($this->son[$i] >= self::TREE_SIZE) {
                $this->freq[$leafCount] = intdiv($this->freq[$i] + 1, 2);
                $this->son[$leafCount] = $this->son[$i];
                $leafCount++;
            }
        }
        $i = 0;
        for ($j = self::SYMBOLS; $j < self::TREE_SIZE; $i += 2, $j++) {
            $frequency = $this->freq[$i] + $this->freq[$i + 1];
            $position = $j - 1;
            while ($position >= 0 && $frequency < $this->freq[$position]) {
                $position--;
            }
            $position++;
            for ($move = $j; $move > $position; $move--) {
                $this->freq[$move] = $this->freq[$move - 1];
                $this->son[$move] = $this->son[$move - 1];
            }
            $this->freq[$position] = $frequency;
            $this->son[$position] = $i;
        }
        for ($i = 0; $i < self::TREE_SIZE; $i++) {
            $child = $this->son[$i];
            $this->parent[$child] = $i;
            if ($child < self::TREE_SIZE) {
                $this->parent[$child + 1] = $i;
            }
        }
    }

    private static function crc16(string $bytes): int
    {
        $crc = 0;
        for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
            $crc ^= ord($bytes[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }
        return $crc;
    }
}
