<?php
declare(strict_types=1);

// Test the host helper as data only. Never invoke systemd or write a real marker.
define('ABSPATH', __DIR__ . '/');
define('CM_FIDO_DIR', sys_get_temp_dir() . '/worker-status-' . bin2hex(random_bytes(8)));
define('CM_FIDO_VERSION', 'fixture');
require dirname(__DIR__) . '/includes/class-cm-fido-worker-report.php';

function __(string $text): string { return $text; }
function update_option(string $name, $value): void { $GLOBALS['options'][$name] = $value; }
function get_option(string $name, $default) { return $GLOBALS['options'][$name] ?? $default; }
function verifyWorker(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}

$source = dirname(__DIR__) . '/scripts/fido-worker-update-restart.sh';
$script = file_get_contents($source);
$build = ['id'=>str_repeat('b',64), 'revision'=>'123456789abc', 'restart_helper_sha256'=>hash('sha256',$script)];
$helper = CM_FIDO_DIR . '/helper';
$worker = CM_FIDO_DIR . '/worker/cm-fido-convers-worker.php';
$unit = 'cm-fido-convers.service';
$info = CM_FIDO_DIR . '/build-info.json';
$method = new ReflectionMethod(CM_FIDO_Worker_Report::class, 'helperState');
$method->setAccessible(true);
$state = static fn(array $metadata): string => $method->invoke(null, $helper, $metadata, CM_FIDO_DIR);
mkdir(dirname($worker), 0700, true);
try {
    verifyWorker($state($build) === 'missing', 'missing host helper');
    file_put_contents($helper, $script);
    chmod($helper, 0755);
    verifyWorker($state($build) === 'current', 'matching helper in packaged installation');
    verifyWorker($state([]) === 'unknown', 'no packaged checksum or checkout');
    verifyWorker($method->invoke(null, $helper, [], dirname(__DIR__)) === 'current', 'checkout fallback');
    file_put_contents($helper, str_replace(' cm-fido-convers.service', '', $script));
    verifyWorker($state($build) === 'mismatch', 'older helper omitting Convers flagged');
    chmod($helper, 0644);
    clearstatcache();
    verifyWorker($state($build) === 'not_executable', 'non-executable helper flagged');

    file_put_contents($info, json_encode($build, JSON_THROW_ON_ERROR));
    touch($worker);
    $_SERVER['argv'][0] = $worker;
    putenv('INVOCATION_ID=' . str_repeat('a',32));
    CM_FIDO_Worker_Report::recordStartup();
    $running = ['ActiveState'=>'active', 'MainPID'=>(string)getmypid(), 'InvocationID'=>getenv('INVOCATION_ID')];
    [$label, $match] = CM_FIDO_Worker_Report::buildColumns($unit, $running);
    verifyWorker($match === 'Yes' && str_contains($label, $build['revision']), 'Convers records matching build at startup');
    verifyWorker(CM_FIDO_Worker_Report::buildColumns($unit, ['MainPID'=>'0'] + $running)[1] === 'Unknown',
        'stale startup ignored');
    $GLOBALS['options']['cm_fido_worker_build_' . $unit]['build']['id'] = str_repeat('f',64);
    verifyWorker(CM_FIDO_Worker_Report::buildColumns($unit, $running)[1] === 'No', 'old running build flagged');
    verifyWorker(CM_FIDO_Worker_Report::restartable($unit, $running)
        && !CM_FIDO_Worker_Report::restartable($unit, ['ActiveState'=>'inactive'])
        && !CM_FIDO_Worker_Report::restartable('cm-fido-other.service', $running), 'only active allowed workers selectable');
    preg_match_all('/cm-fido-[a-z0-9-]+\.service/', $script, $matches);
    $allowed = (new ReflectionClass(CM_FIDO_Worker_Report::class))->getConstant('UNITS');
    $units = array_unique($matches[0]);
    sort($units);
    sort($allowed);
    verifyWorker($allowed === $units, 'WordPress and systemd helper worker lists agree');
} finally {
    foreach ([$helper,$worker,$info] as $file) if (is_file($file)) unlink($file);
    rmdir(dirname($worker));
    rmdir(CM_FIDO_DIR);
}
