<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/class-cm-fido-ansi.php';
require_once __DIR__ . '/../worker/class-cm-fido-nntp-session.php';

function ansi_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}

$example = "[11C[36m#[43C#[0m";
ansi_check(CM_FIDO_ANSI::render($example)['plain'] === str_repeat(' ',11).'#'.str_repeat(' ',43).'#', 'Legacy spacing');
ansi_check(CM_FIDO_ANSI::render($example, CM_FIDO_ANSI::source($example,$example)) === null, 'New literal brackets stay literal');
$art = "\e[11C\e[36m#\e[43C#\e[0m\n\e[11C#\e[5C\e[1;32mFamily BBS\e[0m";
$result = CM_FIDO_ANSI::render($art);
ansi_check($result['lines'][1][1] === ['Family BBS',10,0,false], 'BBS bright foreground and spacing');
ansi_check(CM_FIDO_ANSI::render("\e[11C#\e[43C#")['plain'] === CM_FIDO_ANSI::render($example)['plain'], 'Cursor-only original art');
ansi_check(CM_FIDO_ANSI::render("one\e[2J\e[Htwo\e[1D!\e[s\e[2;3H+\e[uX")['plain'] === "tw!X\n  +", 'Local clear, cursor overwrite, save and restore');
ansi_check(CM_FIDO_ANSI::render("\e[31;44;7;4mA\e[0mB")['lines'][0] === [['A',4,1,true],['B',7,0,false]], 'Reversal, underline and reset');
ansi_check(CM_FIDO_ANSI::render("\xc2\x9b31mA\xc2\x9b0m")['plain'] === 'A', 'UTF-8 CSI');
$blocked = "A\e]0;ignored\x07\ePignored\e\\\e[?25l\e[6n\e]8;;https://example.invalid\e\\B\e]8;;\e\\C";
$safe = CM_FIDO_ANSI::render($blocked);
ansi_check($safe['plain'] === 'ABC' && preg_replace('/\x1b\[[0-9;]*m/', '', CM_FIDO_ANSI::sgr($safe['lines'][0])) === 'ABC',
    'Control strings, private modes, queries and link metadata never reach output');
$nntp = new ReflectionMethod(CM_FIDO_NNTP_Session::class,'body');
if (PHP_VERSION_ID < 80100) $nntp->setAccessible(true);
ansi_check($nntp->invoke(null,(object)['body'=>$blocked."\nnext"]) === "ABC\r\nnext\r\n", 'NNTP plain body and CRLF');
foreach (["\e[9999999999999999C!",str_repeat("\e[2C",8200).'end',"\e[33m".str_repeat("X",131073), "\e[31m\xff"] as $bad) {
    $fallback = CM_FIDO_ANSI::render($bad);
    ansi_check(!empty($fallback['limited']) && !str_contains($fallback['plain'],"\e"),'Limited, malformed or oversized input falls back safely');
}
$large = str_repeat("\e[36m".str_repeat('█',75)."\e[0m\n",500);
$start = hrtime(true);
for ($i=0; $i<10; ++$i) {
    $rendered = CM_FIDO_ANSI::render($large);
    if (count($rendered['lines']) !== 500) throw new RuntimeException('Unexpected truncation');
    unset($rendered);
}
printf("Offline artwork test, 500 x 75 cells, %.1f ms/render, %.1f MiB process peak\n",(hrtime(true)-$start)/1e7,memory_get_peak_usage(true)/1048576);
