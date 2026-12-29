<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    return; // Never start a CLI worker from a WordPress web request.
}
if (count($argv)!==3) exit(2);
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
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bound the child IPC exchange so the parent can continue servicing radio timers.
        $written = @fwrite(STDOUT,substr($line,$offset));
        if (!$written) throw new RuntimeException('Parent unavailable.');
    }
    fflush(STDOUT);
}

cm_fido_axip_load_wordpress($argv[1],$argv[2]);
$sequence = 0;
$terminal = $sender = $rfReceiver = null;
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
            if ($request['role']==='kiss-receiver') {
                $peer = $request['peer'];
                $spool = $request['spool'];
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Bound the child IPC exchange so the parent can continue servicing radio timers.
                $lock = fopen($spool.'/.receiver.lock','c');
                if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('RF receiver busy');
                $rfReceiver = new CM_FIDO_AX25_FBB_Receiver($request['local'],$spool,
                    static function(string $peer,string $bytes) use ($send): bool {
                        if (!$send($peer,$bytes)) throw new RuntimeException('RF reply refused');
                        return true;
                    },
                    static function(array $event) use (&$events): void {
                        if (count($events)<32) $events[]=$event;
                        if (str_contains($event['event'],'persist_failed')) throw new RuntimeException('RF checkpoint failed');
                    }, 'kiss-pickup:', mailPort:(int)($request['port']??0));
                $rfReceiver->onLinkConnected($peer);
                $rfReceiver->beginFbbConversation($peer);
            } elseif ($request['role']==='terminal') {
                if ($request['application']==='RMS') require_once __DIR__.'/class-cm-fido-winlink-gateway.php';
                $terminal = $request['application']==='RMS' ? new CM_FIDO_Winlink_AX25($request['call'])
                    : new CM_FIDO_Packet_Terminal_Session($request['station'],false,$request['address'],true,false,$request['application']);
            } else {
                $peer = $request['peer'];
                $sender = new CM_FIDO_AX25_FBB_Forwarder($request['bbs'],$send,
                    static function (array $event) use (&$events) { if (count($events)<32) $events[]=$event; },
                    localAx25Call:$request['local'],transportPort:$request['port'] ?? 1,
                    transport:$request['transport'] ?? 'ax25',journal:true);
            }
        }
        if ($rfReceiver) {
            $safe = [];
            if ($op==='input') {
                $bytes = base64_decode($request['data'],true);
                if ($bytes===false || $bytes==='') throw new RuntimeException('Invalid RF input');
                $safe = $rfReceiver->handleInformation($peer,$bytes,$request['id'],$request['mode']);
            }
            cm_fido_application_reply(['seq'=>$sequence,'safe'=>$safe,'events'=>$events]);
            $events = [];
        } elseif ($terminal) {
            if ($op==='input') $terminal->receive(base64_decode($request['data'],true));
            // The parent requests a YAPP tick after it has queued preceding text.
            $yapp = $terminal instanceof CM_FIDO_Packet_Terminal_Session && $terminal->sendingYapp();
            if ($op !== 'input' || !$yapp) {
                $terminal->tick();
            }
            cm_fido_application_reply(['seq'=>$sequence,'data'=>base64_encode($terminal->output),'closing'=>$terminal->closing,
                'yapp'=>$terminal instanceof CM_FIDO_Packet_Terminal_Session && $terminal->sendingYapp()]);
            $terminal->output = '';
        } else {
            $result = $sender->applicationStep($peer,$request);
            cm_fido_application_reply(['seq'=>$sequence,'events'=>$events]+$result);
            $events = [];
        }
    }
} finally {
    if ($sender !== null) $sender->closeApplication($peer);
    $terminal?->end();
}
