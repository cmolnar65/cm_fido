<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__.'/class-cm-fido-axip-inventory.php';

/** Historical analysis never feeds bytes back through a live link. */
final class CM_FIDO_AXIP_History
{
    private static function record(string $root,array $row): array
    {
        $path=$root.'/'.$row['id'].'.json';
        $bytes=is_link($path) ? false : @file_get_contents($path,false,null,0,65537);
        if (!$bytes || hash('sha256',$bytes)!==$row['digest']) throw new RuntimeException('Frame changed.');
        return json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
    }

    /** Require one unambiguous B1 or B2 transfer with no restart, omitted bytes or trailing commands. */
    private static function decode(string $wire): ?array
    {
        $b2=preg_match('/^(FC EM ([A-Z0-9_-]{1,12}) ([0-9]{1,7}) ([0-9]{1,7}) 0\r)F> ([A-Fa-f0-9]{2})\r/',$wire,$m);
        if (!$b2 && !preg_match('/^(FA ([BPT]) ([A-Z0-9]{1,6}) ([A-Z0-9.#-]{1,40}) ([A-Z0-9]{1,6}) ([A-Z0-9_-]{1,12}) ([0-9]{1,7})\r)F> ([A-Fa-f0-9]{2})\r/',$wire,$m)) return null;
        $bid=$b2 ? $m[2] : $m[6];
        if ($bid==='-' || (!$b2 && $m[5]==='WP') || ((array_sum(unpack('C*',$m[1]))+hexdec(end($m)))&255)) return null;
        $pos=strlen($m[0]);
        if (substr($wire,$pos,1)!=="\x01" || !isset($wire[$pos+1])) return null;
        $size=ord($wire[$pos+1]) ?: 256;
        if (!preg_match('/^([ -~]{1,248})\x00 *0{1,6}\x00$/D',substr($wire,$pos+2,$size),$title)) return null;
        $pos+=2+$size;
        $encoded='';
        $sum=0;
        while (isset($wire[$pos+1]) && $wire[$pos]==="\x02") {
            $n=ord($wire[$pos+1]) ?: 256;
            $chunk=substr($wire,$pos+2,$n);
            if (strlen($chunk)!==$n) return null;
            $sum=($sum+array_sum(unpack('C*',$chunk)))&255;
            $encoded.=$chunk;
            $pos+=2+$n;
        }
        if (!$encoded || substr($wire,$pos)!=="\x04".chr((-$sum)&255)) return null;
        try { $body=(new CM_FIDO_FBB_Decoder())->decode($encoded,true,true,1048576); }
        catch (Throwable $error) { return null; }
        if ($body==='' || strlen($body)!==(int)($b2 ? $m[3] : $m[7])) return null;
        if ($b2) {
            if (!in_array((int)$m[4],[strlen($encoded),strlen($encoded)-6],true)) return null;
            try {
                $proposal=CM_FIDO_AX25_FBB_Receiver::decodeB2Envelope($body,['format'=>'FC','bid_key'=>$bid,'size'=>strlen($body)]);
            } catch (Throwable $error) { return null; }
            $seen=[];
            foreach (preg_split('/\r?\n/',$proposal['raw_headers']) as $line) {
                if (!preg_match('/^(MID|Date|Type|From|To|Subject|Body|Mbo): *([ -~]+)$/iD',$line,$header)) return null;
                $key=strtoupper($header[1]);
                if (isset($seen[$key])) return null;
                $seen[$key]=trim($header[2]);
            }
            if ($seen['MID']!==$bid || !in_array(strtoupper($seen['TYPE']),['BULLETIN','TRAFFIC','PRIVATE'],true)
                || !preg_match('/^[A-Z0-9-]{1,12}(?:@[A-Z0-9.#-]{1,40})?$/D',$seen['FROM'] ?? '')
                || !preg_match('/^[A-Z0-9-]{1,12}(?:@[A-Z0-9.#-]{1,40})?$/D',$seen['TO'] ?? '')
                || explode('@',$seen['TO'])[0]==='WP' || empty($seen['SUBJECT']) || strlen($seen['SUBJECT'])>255) return null;
            return [$proposal,$body];
        }
        return [['format'=>'FA','type'=>$m[2],'from'=>$m[3],'at'=>$m[4],'to'=>$m[5],
            'bid_key'=>$m[6],'size'=>(int)$m[7],'binary_subject'=>trim($title[1])],$body];
    }

    private static function reconcile(array $proposal,string $body,string $peer): string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Correlate current BID and message storage state across independently running receivers.
        $bid=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE bid_key=%s',
            CM_FIDO_Packet_Bulletins::bids_table(),$proposal['bid_key']),ARRAY_A);
        if ($wpdb->last_error!=='') return 'lookup failed';
        if (!$bid) return 'recoverable';
        if ($bid['source_map_peer']!==$peer || $bid['message_type']!==$proposal['type']) return 'BID conflict';
        $table=match ($bid['storage_type'].'/'.$bid['state']) {
            'bulletin/stored'=>CM_FIDO_Packet_Bulletins::bulletins_table(),
            'deferred/deferred'=>CM_FIDO_Packet_Bulletins::deferred_table(),
            'incoming/pending_toss'=>CM_FIDO_Packet_Bulletins::incoming_table(),
            default=>null
        };
        if (!$table) return 'unverified BID';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Correlate current BID and message storage state across independently running receivers.
        $stored=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',$table,$bid['storage_id']),ARRAY_A);
        if (!$stored || $wpdb->last_error!=='' || $stored['bid_key']!==$proposal['bid_key']
            || $stored['source_map_peer']!==$peer || $stored['message_type']!==$proposal['type']
            || $stored['from_field']!==$proposal['from'] || $stored['at_route']!==$proposal['at']
            || ($stored['to_field'] ?? $stored['to_area'])!==$proposal['to']
            || $stored['subject']!==($proposal['binary_subject'] ?? $proposal['subject']) || $stored['raw_message']!==$body) return 'storage conflict';
        if ($bid['storage_type']==='bulletin') return 'published duplicate';
        if ($bid['storage_type']==='deferred' && in_array($stored['state'],['delivered_local','delivered'],true)) return 'delivered duplicate';
        return 'stored duplicate';
    }

    private static function transfer(string $root,array $rows): ?array
    {
        $first=reset($rows);
        $config=get_option('cm_fido_packet_mail_config',[]);
        if ($first['kind']!=='SABM' || !$first['protocol'] || $first['source']!==$first['peer']
            || !in_array($first['destination'],[$config['bbs_appl_call'] ?? '',$config['nodecall'] ?? ''],true)) return null;
        $wire='';
        $ns=-1;
        $last=0;
        foreach ($rows as $row) {
            if (!$row['eligible'] || $row['time']<=$last || ($last && $row['time']-$last>120)) return null;
            $last=$row['time'];
            $record=self::record($root,$row);
            if ($record['digipeaters']) return null;
            if ($ns===-1) { $ns=0; continue; }
            $raw=base64_decode($record['frame_base64'],true);
            if (($record['control']&15)!==2*($ns++%8) || substr($raw,15,1)!=="\xf0") return null;
            $wire.=substr($raw,16);
            if (strlen($wire)>1200000) return null;
        }
        return self::decode($wire);
    }

    /** Random ID suffixes are never treated as ordering evidence. */
    public static function scan(string $root,bool $archive=false,?callable $progress=null): array
    {
        // The compatibility receiver child loads a different implementation of this class.
        if (!class_exists('CM_FIDO_AX25_FBB_Receiver',false)) require_once dirname(__DIR__).'/worker/class-cm-fido-ax25-fbb-receiver.php';
        if (!method_exists('CM_FIDO_AX25_FBB_Receiver','recoverHistorical')) throw new RuntimeException('Maintenance needs a dedicated process.');
        $rows=$links=[];
        foreach ((new CM_FIDO_AXIP_Inventory($root))->rows($archive) as $row) {
            $id=$row['id'];
            $row['session']=$id;
            $row['decision']='protected';
            $row['reason']=$row['block'] ?: 'unresolved';
            $row['time']=0;
            if (isset($row['digest'])) {
                $dir=$root.($archive ? '/.quarantine' : '');
                $record=self::record($dir,$row);
                $time=strtotime($record['received_at'] ?? '') ?: 0;
                $row['time']=$time;
                if (!$row['block'] && $archive) {
                    $row['decision']='restore';
                    $row['reason']='archived';
                }
                elseif (!$archive && $time && gmdate('YmdHis',$time)===substr($id,0,14)) {
                    if ($row['protocol']) {
                        $row['decision']='archive';
                        $row['reason']=$row['protocol'];
                    } elseif (!$row['block']) $row['reason']=$row['stored'] ? 'BID reference only' : 'review';
                    $key=json_encode([$row['peer'],$row['source'],$row['destination'],$record['digipeaters'],
                        $record['transport'] ?? '',$record['listener_port'] ?? '',$record['remote_address'] ?? '',$record['remote_port'] ?? '']);
                    $links[$key][]=$id;
                }
            }
            $rows[$id]=$row;
            if ($progress && count($rows)%100===0) $progress(count($rows));
        }
        $offers=[];
        foreach ($links as $ids) {
            $times=[];
            $sessions=[];
            $last=0;
            foreach ($ids as $id) {
                $time=$rows[$id]['time'];
                $times[$time]=($times[$time] ?? 0)+1;
                if (!$last || $time-$last>120 || $rows[$id]['kind']==='SABM') $session=$id;
                $rows[$id]['session']=$session;
                $sessions[$session][$id]=$rows[$id];
                $last=$time;
            }
            foreach ($sessions as $session=>$group) {
                $ambiguous=false;
                $mail=false;
                foreach ($group as $row) {
                    if ($times[$row['time']]>1) $ambiguous=true;
                    if (str_starts_with($row['kind'],'FBB') || $row['kind']==='Binary or incomplete') $mail=true;
                }
                if (!$mail) continue;
                $message=$ambiguous ? null : self::transfer($root,$group);
                $reason=$message ? self::reconcile($message[0],$message[1],$group[$session]['peer'])
                    : ($ambiguous ? 'ambiguous order' : 'incomplete or unsupported');
                if ($reason==='recoverable') {
                    $bid=$message[0]['bid_key'];
                    if (isset($offers[$bid])) {
                        $reason='multiple offers for BID';
                        foreach ($offers[$bid] as $other) {
                            $rows[$other]['decision']='protected';
                            $rows[$other]['reason']=$reason;
                        }
                    } else $offers[$bid]=array_keys($group);
                }
                foreach ($group as $id=>$row) {
                    $rows[$id]['decision']=$reason==='recoverable' ? 'recover' : 'protected';
                    $rows[$id]['reason']=$row['block'] ?: $reason;
                }
            }
        }
        return $rows;
    }

    /** Caller has exclusive offline ownership. Recheck the full session before reserving a BID. */
    public static function recover(string $root,array $group): bool
    {
        $first=reset($group);
        $peer=$first['peer'];
        $current=array_filter(self::scan($root),static fn($row)=>$row['session']===$first['session']);
        if (array_column($current,'digest','id')!==array_column($group,'digest','id')
            || array_unique(array_column($current,'decision'))!==['recover']
            || !CM_FIDO_FBB_Recovery_DB::acquireMaintenance($peer)) return false;
        try {
            $inventory=new CM_FIDO_AXIP_Inventory($root);
            foreach ($current as $row) {
                $fresh=$inventory->inspect($row['id'],false,true);
                if (!$fresh['eligible'] || $fresh['digest']!==$row['digest']) return false;
            }
            $message=self::transfer($root,$current);
            if (!$message || self::reconcile($message[0],$message[1],$peer)!=='recoverable') return false;
            $receiver=new CM_FIDO_AX25_FBB_Receiver(reset($current)['destination'],$root,static fn()=>false,static fn()=>null,maintenanceOnly:true);
            return $receiver->recoverHistorical($message[0],$message[1],$peer);
        } finally { CM_FIDO_FBB_Recovery_DB::releaseOwner($peer); }
    }
}
