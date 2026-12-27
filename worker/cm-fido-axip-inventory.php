<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
require_once __DIR__.'/cm-fido-axip-worker.php';
require_once dirname(__DIR__).'/includes/class-cm-fido-axip-inventory.php';

$options=getopt('',['wp-path:','spool:','server-name:','archive-candidates','actor:']);
cm_fido_axip_load_wordpress($options['wp-path'] ?? null,$options['server-name'] ?? 'localhost');
$root=realpath($options['spool'] ?? CM_FIDO_AXIP_Inventory::ROOT);
if (!$root || $root==='/') throw new RuntimeException('Invalid spool.');
$apply=isset($options['archive-candidates']);
$actor=(int)($options['actor'] ?? 0);
if ($apply && !user_can($actor,'manage_options')) throw new RuntimeException('Specify an administrator with --actor.');
$counts=[];
$failed=false;
foreach ((new CM_FIDO_AXIP_Inventory($root))->rows() as $row) {
    if ($apply && $row['status']==='archive candidate') {
        $row['status']=CM_FIDO_AXIP_Inventory::move($root,$row['id'],$row['digest'],false,$actor,true) ? 'archived' : 'skipped';
        $row['archived']=$row['status']==='archived';
    }
    unset($row['digest']);
    $status=$row['status'];
    $counts[$status]=($counts[$status] ?? 0)+1;
    if (in_array($status,['invalid or unavailable','skipped'],true)) $failed=true;
    echo json_encode($row,JSON_THROW_ON_ERROR)."\n";
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send diagnostics only to the CLI error stream.
fwrite(STDERR,json_encode(['dry_run'=>!$apply,'counts'=>$counts])."\n");
exit($failed ? 1 : 0);
