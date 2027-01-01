<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/**
 * Interpret message art on a private canvas. Never replay sender-supplied
 * escapes. Only the output adapters may emit markup or terminal controls.
 */
final class CM_FIDO_ANSI
{
    private const MAX_BYTES = 131072;
    private const MAX_CELLS = 65536;
    private const MAX_ROWS = 2048;
    private const MAX_COLUMNS = 1024;
    private const MAX_RUNS = 8192;

    /** Store the exact FTN body plus its decoded visible portion, without exposing kludges to the reader. */
    public static function source(string $raw, string $visible): ?string
    {
        if (!self::controls($visible) && !str_contains($raw, "\x1b")) {
            // Distinguish new literal ANSI examples from old rows that lost ESC.
            return self::legacyCandidate($visible) ? '' : null;
        }
        return base64_encode($raw) . '.' . base64_encode($visible);
    }

    /** Keep ordinary messages byte-compatible, flatten new art for quotes and NNTP. */
    public static function storageText(string $body, ?string $source): string
    {
        if ($source === null) return $body;
        return self::render($body, $source)['plain'] ?? $body;
    }

    /** Never reconstruct ambiguous bracket syntax for transport or quotes. */
    public static function plain(string $body): string
    {
        if (!self::controls($body)) return self::clean($body);
        return self::render($body)['plain'] ?? self::clean($body);
    }

    private static function legacyCandidate(string $text): bool
    {
        return strlen($text) <= self::MAX_BYTES &&
            preg_match('/\[(?:[01];)?(?:[349]|10)[0-7]m/', $text) &&
            preg_match('/\[(?:0?m|\d{1,3}[CDGH]|\d{1,3};\d{1,3}[Hf])/', $text);
    }

    private static function controls(string $text): bool
    {
        return (bool) preg_match('/[\x08\x0c\x1b]|\xc2[\x80-\x9f]/', $text);
    }

    /** Plain fallback for oversized or malformed art. Never copy C0/C1 bytes. */
    public static function clean(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\xc2[\x80-\x9f]/', '', $text) ?? '';
    }

    /**
     * Each line is a list of [UTF-8 text, foreground, background, underline].
     * Null denotes ordinary text. Original is the decoded display text only.
     */
    public static function render(string $body, ?string $source = null): ?array
    {
        $original = $body;
        if ($source !== null && $source !== '') {
            $separator = strpos($source, '.');
            if ($separator === false) return null;
            $original = base64_decode(substr($source, $separator + 1), true);
            if ($original === false) return null;
        }
        $legacy = !self::controls($original);
        if ($legacy && ($source !== null || !self::legacyCandidate($original))) return null;
        $text = str_replace(["\r\n", "\r"], "\n", $original);
        if (strlen($text) <= self::MAX_BYTES && preg_match('//u', $text)) {
            if ($legacy) {
                $text = preg_replace('/\[(?=[0-9;]{1,32}[mABCDGHfJK])/', "\x1b[", $text);
            }
            $result = self::canvas($text);
            if ($result !== null) return $result + ['original'=>$original];
        }
        // Bound allocations even if a single message has millions of line breaks.
        $text = preg_replace('/(?:\x1b[\]PX^_]|\xc2[\x90\x98\x9d-\x9f]).*?(?:\x07|\x1b\\\\|\xc2\x9c|\z)/s', '', $text) ?? $text;
        $plain = self::clean(preg_replace('/(?:\x1b\[|\xc2\x9b)[0-?]*[ -\/]*[@-~]/', '', $text) ?? $text);
        return ['original'=>$original, 'plain'=>$plain, 'lines'=>[], 'limited'=>true];
    }

    private static function canvas(string $text): ?array
    {
        $x = $y = $ops = $cells = 0;
        $saved = [0,0];
        $fg = 7;
        $bg = 0;
        $bright = $reverse = $under = false;
        $grid = [];
        $widths = [];
        $length = strlen($text);
        for ($i = 0; $i < $length;) {
            $c = $text[$i++];
            // UTF-8 C1 controls use the same semantics as their ESC equivalents.
            $c1 = $c === "\xc2" && $i < $length && ord($text[$i]) < 160;
            if ($c === "\x1b" || $c1) {
                if (++$ops > self::MAX_RUNS) return null;
                // Never consume the first byte of a UTF-8 character as an ESC command.
                if (!$c1 && isset($text[$i]) && ord($text[$i]) >= 128) continue;
                $intro = $c1 ? chr(ord($text[$i++])-64) : ($text[$i++] ?? '');
                // Discard OSC, DCS, SOS, PM and APC strings including their payload.
                if (in_array($intro, [']','P','X','^','_'], true)) {
                    while ($i < $length) {
                        if ($text[$i] === "\x07") { ++$i; break; }
                        if ($text[$i] === "\x1b" && ($text[$i+1] ?? '') === "\\"
                            || $text[$i] === "\xc2" && ($text[$i+1] ?? '') === "\x9c") {
                            $i += 2;
                            break;
                        }
                        ++$i;
                    }
                    continue;
                }
                if ($intro === '7') $saved = [$x,$y];
                if ($intro === '8') [$x,$y] = $saved;
                if ($intro !== '[') continue;
                if (!preg_match('/\G([0-?]*)([ -\/]*)([@-~])/', $text, $m, 0, $i)) continue;
                $i += strlen($m[0]);
                if (strlen($m[1]) > 48 || $m[2] !== '' || preg_match('/[^0-9;]/', $m[1])) continue;
                $args = array_map('intval', explode(';',$m[1]));
                $n = min(self::MAX_ROWS + 1, max(1,$args[0]));
                switch ($m[3]) {
                    case 'm':
                        foreach ($args as $v) {
                            if ($v === 0) { $fg = 7; $bg = 0; $bright = $reverse = $under = false; }
                            elseif ($v === 1 || $v === 22) $bright = $v === 1;
                            elseif ($v === 4 || $v === 24) $under = $v === 4;
                            elseif ($v === 7 || $v === 27) $reverse = $v === 7;
                            elseif ($v === 39) $fg = 7;
                            elseif ($v === 49) $bg = 0;
                            elseif ($v >= 30 && $v <= 37) $fg = $v - 30;
                            elseif ($v >= 40 && $v <= 47) $bg = $v - 40;
                            elseif ($v >= 90 && $v <= 97) $fg = $v - 82;
                            elseif ($v >= 100 && $v <= 107) $bg = $v - 92;
                            elseif ($v === 38 || $v === 48) break;
                        }
                        break;
                    case 'A': $y = max(0,$y-$n); break;
                    case 'B': $y += $n; break;
                    case 'C': $x += $n; break;
                    case 'D': $x = max(0,$x-$n); break;
                    case 'E': $x = 0; $y += $n; break;
                    case 'F': $x = 0; $y = max(0,$y-$n); break;
                    case 'G': $x = $n-1; break;
                    case 'd': $y = $n-1; break;
                    case 'H': case 'f': $y = $n-1; $x = max(1,$args[1] ?? 1)-1; break;
                    case 's': $saved = [$x,$y]; break;
                    case 'u': [$x,$y] = $saved; break;
                    case 'J':
                        if ($args[0] === 2) { $grid = $widths = []; $x = $y = 0; }
                        break;
                    case 'K':
                        if ($args[0] === 2) unset($grid[$y],$widths[$y]);
                        elseif ($args[0] === 0 && ($widths[$y] ?? 0) > $x) {
                            for ($k=$x; $k<$widths[$y]; ++$k) unset($grid[$y][$k]);
                            $widths[$y] = $x;
                        }
                        break;
                }
            } elseif ($c === "\n") { $x = 0; ++$y; }
            elseif ($c === "\t") $x += 8 - $x % 8;
            elseif ($c === "\x08") $x = max(0,$x-1);
            elseif ($c === "\x0c") { $x = $y = 0; $grid = $widths = []; }
            elseif (ord($c) >= 32 && $c !== "\x7f") {
                if (ord($c) >= 192) {
                    $size = ord($c) < 224 ? 2 : (ord($c) < 240 ? 3 : 4);
                    $c = substr($text,$i-1,$size);
                    $i += $size-1;
                }
                $front = $bright && $fg < 8 ? $fg+8 : $fg;
                $style = ($reverse ? $bg + 16*$front : $front + 16*$bg) + ($under ? 256 : 0);
                // Pack the style prefix to keep the canvas small even for alternating colors.
                $grid[$y][$x++] = pack('v',$style) . $c;
                $widths[$y] = max($widths[$y] ?? 0,$x);
                if (++$cells > self::MAX_CELLS) return null;
            }
            if ($x > self::MAX_COLUMNS || $y >= self::MAX_ROWS) return null;
        }
        if (!$widths || array_sum($widths) > self::MAX_CELLS) return null;
        $lines = $plain = [];
        $runs = 0;
        $last = max(array_keys($widths));
        for ($y=0; $y<=$last; ++$y) {
            $line = [];
            $previous = -1;
            for ($x=0; $x<($widths[$y] ?? 0); ++$x) {
                $cell = $grid[$y][$x] ?? "\x07\x00 ";
                $style = ord($cell[0]) + 256*ord($cell[1]);
                if ($style !== $previous) {
                    if (++$runs > self::MAX_RUNS) return null;
                    $line[] = ['', $style & 15, ($style >> 4) & 15, (bool)($style & 256)];
                    $previous = $style;
                }
                $line[count($line)-1][0] .= substr($cell,2);
            }
            $lines[] = $line;
            $plain[] = implode('',array_column($line,0));
        }
        return ['lines'=>$lines, 'plain'=>implode("\n",$plain)];
    }

    /** Generate SGR only, resetting before and after each line. */
    public static function sgr(array $runs): string
    {
        $result = '';
        foreach ($runs as [$text,$fg,$bg,$underline]) {
            $front = ($fg < 8 ? 30 : 90) + ($fg & 7);
            $back = ($bg < 8 ? 40 : 100) + ($bg & 7);
            $result .= "\x1b[0;" . ($underline ? '4;' : '') . $front . ';' . $back . 'm' . self::clean($text);
        }
        return $result . "\x1b[0m";
    }
}
