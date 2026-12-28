<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Bounded metadata journal. Diagnostics never decide whether a radio operation runs. */
final class CM_FIDO_RF_History
{
    private const LIMIT = 2097152;
    public const STATES = ['queued'=>'Queued','submitted'=>'Submitted','transmitting'=>'Transmitting',
        'completed'=>'Completed','failed'=>'Failed','uncertain'=>'Uncertain'];
    private const DRIVERS = ['kiss'=>'KISS','agw'=>'BPQtoAGW','vara'=>'VARA','js8'=>'JS8Call','js8modem'=>'JS8Modem','aprs'=>'APRS'];
    private static array $buffer = [];
    private static int $sequence = 0;
    private static array $dropped = [];

    public static function reference(): string
    {
        return getmypid().'-'.time().'-'.(++self::$sequence);
    }

    public static function record(string $source,int $port,string $driver,string $state,string $event,string $reference='',?int $now=null): void
    {
        if (!isset(self::STATES[$state],self::DRIVERS[$driver]) || $port<3 || $port>255
            || !preg_match('/^[a-z0-9_.-]{1,48}$/D',$event) || !preg_match('/^[a-z0-9_.-]{0,64}$/iD',$reference)) return;
        if (count(self::$buffer[$source] ?? [])>=1024) {
            self::$dropped[$source]=(self::$dropped[$source] ?? 0)+1;
            return;
        }
        self::$buffer[$source][]=['at'=>$now ?? time(),'port'=>$port,'driver'=>$driver,'state'=>$state,'event'=>$event,'reference'=>$reference];
    }

    private static function paths(): array
    {
        return ['packet'=>CM_FIDO_KISS_Port_Settings::stateDirectory().'/rf-transmissions.jsonl',
            'vara'=>CM_FIDO_KISS_Port_Settings::varaStateDirectory().'/rf-transmissions.jsonl',
            'js8'=>CM_FIDO_KISS_Port_Settings::js8StateDirectory().'/rf-transmissions.jsonl'];
    }

    // Flush with the worker's normal status publication. Never block on another process or retry any transmission.
    public static function flush(string $source): void
    {
        $rows=self::$buffer[$source] ?? [];
        unset(self::$buffer[$source]);
        $dropped=self::$dropped[$source] ?? 0;
        if (!$rows && !$dropped) return;
        $path=self::paths()[$source] ?? '';
        if ($path==='' || is_link($path) || is_link($path.'.1')) return;
        clearstatcache(true,$path);
        $size=is_file($path) ? @filesize($path) : 0;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rotate the local journal with a same-filesystem rename.
        if ($size>=self::LIMIT && !@rename($path,$path.'.1')) {
            self::$dropped[$source]=$dropped+count($rows);
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The standalone worker needs a local append descriptor for the nonblocking lock.
        $file=@fopen($path,'ab');
        if (!$file) {
            self::$dropped[$source]=$dropped+count($rows);
            return;
        }
        try {
            $payload=$dropped ? json_encode(['omitted'=>$dropped,'at'=>time()])."\n" : '';
            foreach ($rows as $row) $payload.=json_encode($row)."\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Append only while holding the nonblocking lock on this descriptor.
            if (flock($file,LOCK_EX|LOCK_NB) && @fwrite($file,$payload)===strlen($payload)) unset(self::$dropped[$source]);
            else self::$dropped[$source]=$dropped+count($rows);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the worker's journal descriptor and its lock.
            fclose($file);
        }
    }

    public static function read(string $path,int $port,string $driver,string $state): ?array
    {
        if (!is_file($path) || is_link($path)) return null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the local journal for bounded reads and seeking near its tail.
        $file=@fopen($path,'rb');
        if (!$file) return null;
        $rows=[];
        $omitted=0;
        try {
            $size=fstat($file)['size'];
            if ($size>self::LIMIT+262144) {
                fseek($file,$size-self::LIMIT);
                fgets($file,1024);
            }
            while (ftell($file)<$size && ($line=fgets($file,1024))!==false) {
                $row=json_decode($line,true,5);
                if (!is_array($row)) continue;
                if (isset($row['omitted'])) { $omitted+=(int)$row['omitted']; continue; }
                if (!isset(self::DRIVERS[$row['driver'] ?? ''],self::STATES[$row['state'] ?? ''])) continue;
                if (($port && $port!==$row['port']) || ($driver!=='' && $driver!==$row['driver']) || ($state!=='' && $state!==$row['state'])) continue;
                $rows[]=$row;
                if (count($rows)>200) array_shift($rows);
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the bounded journal reader on all exits.
            fclose($file);
        }
        return compact('rows','omitted');
    }

    /** APRS acknowledged messages and JS8 relay requests already have durable native records. */
    private static function native(int $port,string $driver,string $state): array
    {
        global $wpdb;
        $rows=[];
        if ($driver==='' || $driver==='aprs') {
            $table=CM_FIDO_APRS_Messages::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current availability of the optional APRS table before reading its live transmission history.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table) {
                $aprs=$wpdb->get_results($wpdb->prepare("SELECT id,port,state,created_at,next_attempt,attempts FROM %i
                    WHERE kind='outbound' AND port>=3 AND (%d=0 OR port=%d) ORDER BY id DESC LIMIT 200",$table,$port,$port),ARRAY_A);
                foreach ((array)$aprs as $row) {
                    $status=match ($row['state']) {
                        'awaiting_ack'=>'submitted', 'delivered'=>'completed', 'queued'=>'queued',
                        'expired'=>$row['attempts']>0?'uncertain':'failed', default=>'failed',
                    };
                    if ($state!=='' && $status!==$state) continue;
                    $rows[]=['at'=>(int)$row['created_at'],'port'=>(int)$row['port'],'driver'=>'aprs',
                        'state'=>$status,'event'=>'message-'.$row['state'],'reference'=>'aprs-'.$row['id']];
                }
            }
        }
        $cards=CM_FIDO_KISS_Port_Settings::ports();
        if ($driver==='' || in_array($driver,['kiss','agw','vara'],true)) {
            $numbers=[];
            foreach ($cards as $number=>$card) {
                $kind=$card['driver'] ?? 'kiss';
                if (in_array($kind,['kiss','agw','vara'],true) && ($driver==='' || $driver===$kind)
                    && (!$port || $port===(int)$number)) $numbers[]=(int)$number;
            }
            if ($numbers && CM_FIDO_Packet_Bulletins::mailboxPortColumn()) {
                $markers=implode(',',array_fill(0,count($numbers),'%d'));
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current RF queue history with one integer marker per configured port and a bound table name.
                $packets=$wpdb->get_results($wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This fragment contains only generated %d markers.
                    "SELECT id,mail_port,state,state_detail,updated_at FROM %i WHERE mail_port IN ($markers) ORDER BY id DESC LIMIT 200",
                    CM_FIDO_Packet_Bulletins::outgoing_table(),...$numbers),ARRAY_A);
                foreach ((array)$packets as $row) {
                    $status=match ($row['state']) {
                        'ready_route','route_selected','waiting_radio','awaiting_route'=>'queued',
                        'in_transfer'=>'submitted', 'sent'=>'completed', 'failed','expired','cancelled'=>'failed',
                        default=>'uncertain',
                    };
                    if ($state!=='' && $status!==$state) continue;
                    $number=(int)$row['mail_port'];
                    $detail=$row['state']==='sent' && $row['state_detail']==='remote_duplicate'?'remote-already-had-bid':$row['state'];
                    $rows[]=['at'=>(int)strtotime($row['updated_at'].' UTC'),'port'=>$number,'driver'=>$cards[$number]['driver'] ?? 'kiss',
                        'state'=>$status,'event'=>'packet-mail-'.$detail,'reference'=>'packet-'.$row['id']];
                }
            }
        }
        if ($driver==='' || in_array($driver,['js8','js8modem'],true)) {
            $requests=get_option('cm_fido_js8_relay_outbox','[]');
            $requests=is_string($requests) && strlen($requests)<=4194304 ? json_decode($requests,true,16) : [];
            foreach (array_slice((array)$requests,-200,null,true) as $id=>$row) {
                if (!is_array($row)) continue;
                $number=(int)($row['port'] ?? 0);
                $kind=$cards[$number]['driver'] ?? 'js8';
                if ($number<3 || ($port && $port!==$number) || !in_array($kind,['js8','js8modem'],true) || ($driver!=='' && $kind!==$driver)) continue;
                $raw=strtoupper((string)($row['state'] ?? ''));
                $status=match ($raw) {
                    'QUEUED','PENDING','DEFERRED','ROUTE_SELECTED','WAITING_ROUTE','WAITING_RADIO'=>'queued',
                    'SUBMITTED'=>'submitted', 'TX_START','TRANSMITTING'=>'transmitting',
                    'RELAY_ACK','DESTINATION_ACK','ACKNOWLEDGED','DELIVERED','REPLIED'=>'completed',
                    'FAILED','CANCELLED','EXPIRED'=>'failed', default=>'uncertain',
                };
                if ($state!=='' && $status!==$state) continue;
                $times=array_filter((array)($row['tx'] ?? []),'is_numeric');
                $rows[]=['at'=>$times ? max($times) : (int)($row['time'] ?? 0),'port'=>$number,'driver'=>$kind,'state'=>$status,
                    'event'=>'relay-'.strtolower($raw),'reference'=>(string)$id];
            }
        }
        return $rows;
    }

    public static function render(): void
    {
        echo '<h2 id="bbs-rf-history">RF transmission history</h2>';
        if (!current_user_can('manage_options')) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only transport filter.
        $driver=is_string($_GET['rf_driver'] ?? null)?sanitize_key(wp_unslash($_GET['rf_driver'])):'';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only stage filter.
        $state=is_string($_GET['rf_state'] ?? null)?sanitize_key(wp_unslash($_GET['rf_state'])):'';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only port filter.
        $port=isset($_GET['rf_port']) && is_scalar($_GET['rf_port']) ? min(255,absint($_GET['rf_port'])) : 0;
        if (!isset(self::DRIVERS[$driver])) $driver='';
        if (!isset(self::STATES[$state])) $state='';
        echo '<form method="get" action="'.esc_url(admin_url('admin.php').'#bbs-rf-history').'">'
            .'<input type="hidden" name="page" value="cm-fido-packet-report"><input type="hidden" name="rf_history" value="1">'
            .'<label>Port (0 for all) <input type="number" min="0" max="255" name="rf_port" value="'.esc_attr((string)$port).'"></label> ';
        foreach (['rf_driver'=>['Transport',$driver,self::DRIVERS],'rf_state'=>['Stage',$state,self::STATES]] as $field=>[$label,$value,$choices]) {
            echo '<label>'.esc_html($label).' <select name="'.esc_attr($field).'"><option value="">All</option>';
            foreach ($choices as $key=>$name) echo '<option value="'.esc_attr($key).'"'.selected($key,$value,false).'>'.esc_html($name).'</option>';
            echo '</select></label> ';
        }
        echo '<button class="button">Show history</button></form>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Run the read-only report only when requested.
        if (!is_string($_GET['rf_history'] ?? null) || sanitize_key(wp_unslash($_GET['rf_history']))!=='1') return;
        $rows=self::native($port,$driver,$state);
        $omitted=0;
        $available=[];
        foreach (self::paths() as $source=>$path) {
            foreach ([$path.'.1',$path] as $file) {
                $result=self::read($file,$port,$driver,$state);
                if ($result===null) continue;
                $available[$source]=true;
                array_push($rows,...$result['rows']);
                $omitted+=$result['omitted'];
            }
        }
        echo '<p>Most recent 200 retained observations and native requests. Submitted means handed to the modem or transport. Completed applies to the recorded operation, such as an observed transmit interval or an APRS acknowledgment. JS8 API events without a request ID remain unattributed.</p>';
        if (count($available)<3) echo '<p>Worker history unavailable: '.esc_html(implode(', ',array_diff(array_keys(self::paths()), array_keys($available)))).'.</p>';
        if ($omitted) echo '<p>Some worker observations were omitted because the diagnostic buffer or journal was unavailable.</p>';
        usort($rows,static fn(array $a,array $b): int => $b['at']<=>$a['at']);
        if (!$rows) { echo '<p>No retained observations match.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>UTC</th><th>Port</th><th>Transport</th><th>Stage</th><th>Evidence</th><th>Request</th></tr></thead><tbody>';
        foreach (array_slice($rows,0,200) as $row) {
            echo '<tr>';
            foreach ([gmdate('Y-m-d H:i:s',(int)$row['at']),$row['port'],self::DRIVERS[$row['driver']],self::STATES[$row['state']],$row['event'],$row['reference']] as $cell) echo '<td>'.esc_html((string)$cell).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}
