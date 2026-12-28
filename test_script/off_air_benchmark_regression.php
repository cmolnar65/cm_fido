<?php
declare(strict_types=1);
$script=dirname(__DIR__).'/scripts/benchmark-off-air.php';
$process=proc_open([PHP_BINARY,$script,'--iterations=20'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
if (!is_resource($process)) throw new RuntimeException('Could not start the off-air fixture.');
$raw=stream_get_contents($pipes[1]);
$error=stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($process)!==0) throw new RuntimeException($error.$raw);
$report=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
if (count($report['paths'])!==5 || $report['spool_backlog']!==0 || !str_starts_with($report['mode'],'off-air')) {
    throw new RuntimeException('Unexpected off-air benchmark result.');
}
echo "PASS: Off-air benchmark completes five production-code paths and leaves no spool backlog\n";
