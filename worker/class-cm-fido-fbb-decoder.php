<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/**
 * Decoder for the FBB blocked-message payload used by B1 and B2 forwarding.
 * The implementation follows the LZHUF wire format and bounds output before
 * allocating the decoded message buffer.
 */
final class CM_FIDO_FBB_Decoder
{
    private const WINDOW = 2048;
    private const LOOKAHEAD = 60;
    private const THRESHOLD = 2;
    private const SYMBOLS = 256 - self::THRESHOLD + self::LOOKAHEAD;
    private const TREE_SIZE = self::SYMBOLS * 2 - 1;
    private const ROOT = self::TREE_SIZE - 1;
    private const MAX_FREQUENCY = 0x8000;

    private $input = '';
    private $inputOffset = 0;
    private $bitBuffer = 0;
    private $bitCount = 0;
    private $freq = [];
    private $son = [];
    private $parent = [];
    private $window = [];

    /** Decode size-prefixed LZHUF data, optionally with the B1 CRC prefix. */
    public function decode(string $encoded, bool $b1Crc, bool $compressed, int $maximumBytes): string
    {
        if ($b1Crc) {
            if (strlen($encoded) < 6) {
                throw new RuntimeException('B1 payload is shorter than its CRC and length fields.');
            }
            $receivedCrc = ord($encoded[0]) | (ord($encoded[1]) << 8);
            $crc = self::crc16(substr($encoded, 2));
            if ($crc !== $receivedCrc) {
                throw new RuntimeException('B1 payload CRC check failed.');
            }
            $encoded = substr($encoded, 2);
        }

        if (strlen($encoded) < 4) {
            throw new RuntimeException('FBB payload is missing its uncompressed size.');
        }
        $size = unpack('Vsize', substr($encoded, 0, 4));
        $size = is_array($size) ? (int) ($size['size'] ?? -1) : -1;
        if ($size < 1 || $size > $maximumBytes) {
            throw new RuntimeException('FBB decoded size is outside the configured receive limit.');
        }

        $data = substr($encoded, 4);
        if (!$compressed) {
            if (strlen($data) !== $size) {
                throw new RuntimeException('Uncompressed FBB size does not match its payload.');
            }
            return $data;
        }
        return $this->decodeLzhuf($data, $size);
    }

    private static function crc16(string $bytes): int
    {
        $crc = 0;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($bytes[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }
        return $crc;
    }

    private function decodeLzhuf(string $bytes, int $expectedSize): string
    {
        $this->input = $bytes;
        $this->inputOffset = 0;
        $this->bitBuffer = 0;
        $this->bitCount = 0;
        $this->startHuffmanTree();
        $this->window = array_fill(0, self::WINDOW, 0x20);

        $write = self::WINDOW - self::LOOKAHEAD;
        $output = '';
        while (strlen($output) < $expectedSize) {
            $symbol = $this->decodeSymbol();
            if ($symbol < 256) {
                $output .= chr($symbol);
                $this->window[$write] = $symbol;
                $write = ($write + 1) & (self::WINDOW - 1);
                continue;
            }

            $position = ($write - $this->decodePosition() - 1) & (self::WINDOW - 1);
            $run = $symbol - 255 + self::THRESHOLD;
            if ($run < 3 || $run > self::LOOKAHEAD || strlen($output) + $run > $expectedSize) {
                throw new RuntimeException('LZHUF match length exceeds the declared output size.');
            }
            for ($i = 0; $i < $run; $i++) {
                $value = $this->window[($position + $i) & (self::WINDOW - 1)];
                $output .= chr($value);
                $this->window[$write] = $value;
                $write = ($write + 1) & (self::WINDOW - 1);
            }
        }

        return $output;
    }

    private function startHuffmanTree(): void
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

    private function decodeSymbol(): int
    {
        $node = $this->son[self::ROOT];
        while ($node < self::TREE_SIZE) {
            $node += $this->readBit();
            $node = $this->son[$node];
        }
        $symbol = $node - self::TREE_SIZE;
        if ($symbol < 0 || $symbol >= self::SYMBOLS) {
            throw new RuntimeException('LZHUF symbol is outside the code tree.');
        }
        $this->updateTree($symbol);
        return $symbol;
    }

    private function decodePosition(): int
    {
        static $codeLength = [3,4,4,4,5,5,5,5,5,5,5,5,6,6,6,6,6,6,6,6,6,6,6,6,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,7,8,8,8,8,8,8,8,8,8,8,8,8,8,8,8,8];
        static $prefixCode = [0x00,0x20,0x30,0x40,0x50,0x58,0x60,0x68,0x70,0x78,0x80,0x88,0x90,0x94,0x98,0x9C,0xA0,0xA4,0xA8,0xAC,0xB0,0xB4,0xB8,0xBC,0xC0,0xC2,0xC4,0xC6,0xC8,0xCA,0xCC,0xCE,0xD0,0xD2,0xD4,0xD6,0xD8,0xDA,0xDC,0xDE,0xE0,0xE2,0xE4,0xE6,0xE8,0xEA,0xEC,0xEE,0xF0,0xF1,0xF2,0xF3,0xF4,0xF5,0xF6,0xF7,0xF8,0xF9,0xFA,0xFB,0xFC,0xFD,0xFE,0xFF];
        static $decodeCode = null;
        static $decodeLength = null;
        if ($decodeCode === null) {
            $decodeCode = $decodeLength = array_fill(0, 256, 0);
            foreach ($prefixCode as $index => $prefix) {
                $bits = $codeLength[$index];
                $first = $prefix;
                $last = $first + (1 << (8 - $bits)) - 1;
                for ($value = $first; $value <= $last; $value++) {
                    $decodeCode[$value] = $index;
                    $decodeLength[$value] = $bits;
                }
            }
        }

        $value = $this->readByte();
        $upper = $decodeCode[$value] << 6;
        $remainingBits = $decodeLength[$value] - 2;
        while ($remainingBits-- > 0) {
            $value = ($value << 1) | $this->readBit();
        }
        return $upper | ($value & 0x3F);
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
            if ($child >= self::TREE_SIZE) {
                $this->parent[$child] = $i;
            } else {
                $this->parent[$child] = $i;
                $this->parent[$child + 1] = $i;
            }
        }
    }

    private function readBit(): int
    {
        while ($this->bitCount <= 8) {
            $byte = $this->inputOffset < strlen($this->input) ? ord($this->input[$this->inputOffset++]) : 0;
            $this->bitBuffer |= $byte << (8 - $this->bitCount);
            $this->bitCount += 8;
        }
        $value = ($this->bitBuffer & 0x8000) >> 15;
        $this->bitBuffer = ($this->bitBuffer << 1) & 0xFFFF;
        $this->bitCount--;
        return $value;
    }

    private function readByte(): int
    {
        while ($this->bitCount <= 8) {
            $byte = $this->inputOffset < strlen($this->input) ? ord($this->input[$this->inputOffset++]) : 0;
            $this->bitBuffer |= $byte << (8 - $this->bitCount);
            $this->bitCount += 8;
        }
        $value = ($this->bitBuffer & 0xFF00) >> 8;
        $this->bitBuffer = ($this->bitBuffer << 8) & 0xFFFF;
        $this->bitCount -= 8;
        return $value;
    }
}
