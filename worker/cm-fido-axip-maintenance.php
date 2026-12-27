<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
require_once __DIR__.'/cm-fido-axip-worker.php';
$options=getopt('',['wp-path:','spool:','server-name:']);
cm_fido_axip_load_wordpress($options['wp-path'] ?? null,$options['server-name'] ?? 'localhost');
$queue=new CM_FIDO_AXIP_Maintenance($options['spool'] ?? CM_FIDO_AXIP_Inventory::ROOT);
do {
    $job=$queue->tick();
    echo json_encode($job,JSON_THROW_ON_ERROR)."\n";
} while ($job['state']==='approved');
exit($job['state']==='failed' ? 1 : 0);
