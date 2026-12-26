<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || count($argv)!==3) exit(2);
require_once __DIR__.'/cm-fido-axip-worker.php';

function cm_fido_application_read(): ?array
{
    $line = fgets(STDIN,CM_FIDO_AXIP_Application::LIMIT+1);
    if ($line === false) return null;
    if (!str_ends_with($line,"\n")) throw new RuntimeException('Incomplete application input.');
    return json_decode($line,true,32,JSON_THROW_ON_ERROR);
}

function cm_fido_application_reply(array $result): void
{
    $line = CM_FIDO_AXIP_Application::encode($result);
    for ($offset=0;$offset<strlen($line);$offset+=$written) {
        $written = @fwrite(STDOUT,substr($line,$offset));
        if (!$written) throw new RuntimeException('Parent unavailable.');
    }
    fflush(STDOUT);
}

cm_fido_axip_load_wordpress($argv[1],$argv[2]);
$sequence = 0;
$terminal = $sender = null;
$events = [];
$send = static function (string $peer,string $bytes) use (&$sequence): bool {
    cm_fido_application_reply(['seq'=>$sequence,'send'=>base64_encode($bytes)]);
    $receipt = cm_fido_application_read();
    // Losing the pipe after writing is ambiguous. Never report a refusal.
    if (($receipt['seq'] ?? null)!==$sequence || !is_bool($receipt['accepted'] ?? null)) {
        throw new RuntimeException('Missing application receipt.');
    }
    return $receipt['accepted'];
};
try {
    while (($request = cm_fido_application_read()) !== null) {
        if (($request['seq'] ?? null)!==++$sequence) exit(2);
        $op = $request['op'];
        if ($sequence===1) {
            if ($op!=='start') exit(2);
            if ($request['role']==='beacon') {
                $local = CM_FIDO_Mail_For::forStation($request['recipients'],$request['node'],$request['bbs']);
                cm_fido_application_reply(['seq'=>$sequence,'local'=>$local]);
                break;
            }
            if ($request['role']==='terminal') {
                if ($request['application']==='RMS') require_once __DIR__.'/class-cm-fido-winlink-gateway.php';
                $terminal = $request['application']==='RMS' ? new CM_FIDO_Winlink_AX25($request['call'])
                    : new CM_FIDO_Packet_Terminal_Session($request['station'],false,$request['address'],true,false,$request['application']);
            } else {
                $peer = $request['peer'];
                $sender = new CM_FIDO_AX25_FBB_Forwarder($request['bbs'],$send,
                    static function (array $event) use (&$events) { if (count($events)<32) $events[]=$event; },
                    localAx25Call:$request['local'],journal:true);
            }
        }
        if ($terminal) {
            if ($op==='input') $terminal->receive(base64_decode($request['data'],true));
            $terminal->tick();
            cm_fido_application_reply(['seq'=>$sequence,'data'=>base64_encode($terminal->output),'closing'=>$terminal->closing]);
            $terminal->output = '';
        } else {
            $result = $sender->applicationStep($peer,$request);
            cm_fido_application_reply(['seq'=>$sequence,'events'=>$events]+$result);
            $events = [];
        }
    }
} finally {
    $terminal?->end();
}
