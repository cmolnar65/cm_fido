<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Delivery counts and paginated records across transports. */
final class CM_FIDO_Delivery_Overview
{
    public const GROUPS = ['pending'=>'Pending','active'=>'Active','deferred'=>'Deferred','failed'=>'Failed','completed'=>'Completed','other'=>'Other'];

    public static function group(string $state): string
    {
        $state = strtolower(trim($state));
        if (in_array($state,['sending','active','in_progress','submitting','submitted','connecting','claimed','transmitting','in_transfer','remote_ack'],true)) return 'active';
        if (in_array($state,['failed','error','rejected','expired','blocked'],true)) return 'failed';
        if (in_array($state,['sent','delivered','complete','completed','acknowledged','confirmed','relay_ack','cancelled','accepted','replied','sent_local','resolved','stored','acked','forwarded'],true)) return 'completed';
        if (in_array($state,['pending','queued','ready','ready_route','route_selected','waiting_radio','waiting_route','queued_route','pending_toss','pending_mapping','ready_local'],true)) return 'pending';
        if (str_starts_with($state,'awaiting_') || str_starts_with($state,'waiting_') || in_array($state,['deferred','retry','retry_backoff','held','unconfirmed','waiting','uncertain','retry_wait','pending_link','awaiting_ack','pending_review'],true)) return 'deferred';
        return 'other';
    }

    public static function aggregate(array $states): array
    {
        $totals = array_fill_keys(array_keys(self::GROUPS),0);
        foreach ($states as $state=>$count) $totals[self::group((string)$state)] += max(0,(int)$count);
        return $totals;
    }

    public static function sources(): array
    {
        global $wpdb;
        $sources = [
            'Packet (RF/AX/IP)'=>[CM_FIDO_Packet_Bulletins::outgoing_table(),'state','cm-fido-packet-forwarding','', 'updated_at', false, 'route_peer'],
            'Packet bulletin peers'=>[CM_FIDO_Packet_Bulletins::bulletin_deliveries_table(),'state','cm-fido-packet-forwarding','', 'updated_at', false, 'route_peer','outgoing_id'],
            'FTN netmail'=>[$wpdb->prefix.'cm_fido_outbox','status','cm-fido-fidonet-report','', 'updated_at', false, 'remote_address'],
            'Echomail'=>[$wpdb->prefix.'cm_fido_echo_deliveries','status','cm-fido-fidonet-report','', 'updated_at', false, 'peer_address'],
            'APRS'=>[CM_FIDO_APRS_Messages::table(),'state','cm-fido-aprs',"kind='outbound'", 'created_at', true, 'target_call'],
        ];
        if (get_option('cm_fido_isp_version')==='3') $sources['Internet']=[CM_FIDO_ISP_Mail::table(),'state','cm-fido-packet-mail-settings#cm-fido-isp-mail','', 'created_at', true, 'recipient'];
        if (get_option('cm_fido_winlink_schema')==='3') $sources['Winlink']=[$wpdb->prefix.'cm_fido_winlink_outbox','state','cm-fido-packet-mail-settings#bbs-winlink','', 'created_at', false, 'mid'];
        if (get_option('cm_fido_fbb_recovery_schema')==='1') {
            $sources['FBB journal'] = [$wpdb->prefix.'cm_fido_fbb_recovery','state','cm-fido-fbb-recovery','',
                'updated_at',false,'peer','record_id'];
        }
        if (class_exists('CM_FIDO_File_Hatch') && CM_FIDO_File_Hatch::ready()) {
            $sources['File distribution']=[CM_FIDO_File_Hatch::table(),'state','cm-fido-files#bbs-hatch','',
                'wire_time',true,'peer'];
        }
        return $sources;
    }

    /** File distribution stores a claim and two acknowledgments instead of a state column. */
    private static function tableSql(string $label): string
    {
        if ($label!=='File distribution') return '%i';
        return "(SELECT id,peer,wire_time,
            CASE WHEN cancelled<>0 THEN 'cancelled'
                 WHEN payload_sent<>0 AND tic_sent<>0 THEN 'delivered'
                 WHEN claim_until>UNIX_TIMESTAMP() THEN 'sending'
                 WHEN retry_after>UNIX_TIMESTAMP() THEN 'retry'
                 ELSE 'queued' END AS state FROM %i) AS hatch";
    }

    public static function snapshot(): array
    {
        global $wpdb;
        $result = [];
        foreach (self::sources() as $label=>[$table,$column,$target,$where]) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Skip optional transports that have no installed table.
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)));
            if ($exists !== $table) {
                $result[$label] = ['groups'=>[], 'states'=>[], 'unavailable'=>true, 'target'=>$target];
                continue;
            }
            $started=CM_FIDO_DB_Diagnostics::begin();
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Read live status from prepared column and table identifiers and the fixed predicates in sources().
            $rows = $wpdb->get_results($wpdb->prepare('SELECT %i AS queue_state, COUNT(*) AS total FROM '.self::tableSql($label).' '.($where?'WHERE '.$where.' ':'').'GROUP BY %i',$column,$table,$column));
            CM_FIDO_DB_Diagnostics::finish('delivery-count',$started,$wpdb->last_error!=='');
            if ($wpdb->last_error) {
                $result[$label] = ['groups'=>[], 'states'=>[], 'unavailable'=>true, 'target'=>$target];
                continue;
            }
            $states = [];
            foreach ($rows as $row) $states[(string)$row->queue_state] = (int)$row->total;
            $result[$label] = ['groups'=>self::aggregate($states), 'states'=>$states, 'unavailable'=>false, 'target'=>$target];
        }
        $result['FBB recovery'] = self::fbbRow((array)get_option('cm_fido_packet_forwarding_status',[]),time());
        $records = self::relayRecords();
        $states = array_count_values(array_column($records ?? [], 'state'));
        $result['JS8 relay'] = ['groups'=>self::aggregate($states), 'states'=>$states, 'unavailable'=>$records===null,
            'target'=>'cm-fido-packet-ports#bbs-radio'];
        $qwk = CM_FIDO_QWKNet::deliveryRecords();
        if ($qwk) {
            $states = ['queued'=>count($qwk)];
            $result['QWKnet exchange'] = ['groups'=>self::aggregate($states),'states'=>$states,'unavailable'=>false,
                'target'=>'cm-fido-qwknet-exchange'];
        }
        return $result;
    }

    public static function fbbRow(array $status, int $now): array
    {
        $at = (int)($status['published_at'] ?? 0);
        $fresh = $at > 0 && $now-$at >= 0 && $now-$at <= 45;
        $pending = (array)($status['axip']['pending'] ?? []);
        $states = $fresh ? ['awaiting_review'=>max(0,(int)($pending['claim'] ?? 0))
            +max(0,(int)($pending['intent'] ?? 0))] : [];
        return ['groups'=>self::aggregate($states),'states'=>$states,'unavailable'=>!$fresh,
            'target'=>'cm-fido-fbb-recovery'];
    }

    public static function totals(array $snapshot): array
    {
        $totals = ['pending'=>0,'failed'=>0,'unknown'=>false];
        foreach ($snapshot as $label=>$row) {
            if ($label==='Packet bulletin peers' || ($label==='FBB recovery' && isset($snapshot['FBB journal']))) continue;
            if ($row['unavailable']) { $totals['unknown']=true; continue; }
            $totals['pending'] += ($row['groups']['pending'] ?? 0)+($row['groups']['active'] ?? 0)+($row['groups']['deferred'] ?? 0);
            $totals['failed'] += $row['groups']['failed'] ?? 0;
        }
        return $totals;
    }

    private static function relayRecords(): ?array
    {
        $raw = get_option('cm_fido_js8_relay_outbox', '[]');
        $decoded = is_string($raw) && strlen($raw)<=4194304 ? json_decode($raw,true,16) : null;
        if (!is_array($decoded)) return null;
        $records = [];
        foreach ($decoded as $id=>$row) {
            if (!is_array($row) || !is_string($row['state'] ?? null)) continue;
            $records[] = ['id'=>(string)$id, 'state'=>$row['state'], 'peer'=>'Port '.(int)($row['port'] ?? 0),
                'port'=>(int)($row['port'] ?? 0), 'stamp'=>gmdate('Y-m-d H:i:s',(int)($row['tx']['FAILED'] ?? $row['time'] ?? 0)), 'transport'=>'JS8 relay'];
        }
        return $records;
    }

    /** Count distinct recent failed deliveries per transport using the available failure/update timestamp. */
    public static function recentFailures(array $snapshot,int $since): array
    {
        global $wpdb;
        $counts = [];
        foreach (self::sources() as $label=>$source) {
            if ($label==='FBB journal' || ($snapshot[$label]['unavailable'] ?? true)) continue;
            [$table,$column,,$where,$date,$epoch] = $source;
            $failed = array_values(array_filter(array_keys($snapshot[$label]['states']),
                static fn($state)=>self::group((string)$state)==='failed'));
            if (!$failed) continue;
            $predicate = '%i IN ('.implode(',',array_fill(0,count($failed),'%s')).')';
            $sql = 'SELECT COUNT(*) FROM '.self::tableSql($label).' WHERE %i >= %s AND '.$predicate.($where?' AND '.$where:'');
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind the table, date, state column and one value per generated state marker to count current failures.
            $counts[$label] = (int)$wpdb->get_var($wpdb->prepare($sql,$table,$date,
                $epoch?(string)$since:gmdate('Y-m-d H:i:s',$since),$column,...$failed));
        }
        $counts['JS8 relay'] = 0;
        foreach (self::relayRecords() ?? [] as $record) {
            if (self::group($record['state'])==='failed' && strtotime($record['stamp'].' UTC') >= $since) {
                ++$counts['JS8 relay'];
            }
        }
        return $counts;
    }

    public static function records(array $snapshot, string $transport, string $group, int $page): array
    {
        global $wpdb;
        $size = 25;
        $offset = (max(1,min(10000,$page))-1)*$size;
        $queries = [];
        foreach (self::sources() as $label=>$source) {
            [$table,$column,$target,$where,$date,$epoch,$peer] = $source;
            $idColumn = $source[7] ?? 'id';
            if (($transport!=='' && $transport!==$label) || ($snapshot[$label]['unavailable'] ?? true)) continue;
            $states = array_keys($snapshot[$label]['states']);
            if ($group!=='') {
                $states = array_values(array_filter($states,static fn($state)=>self::group((string)$state)===$group));
                if (!$states) continue;
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generate exactly one string marker per state and bind all states after the column identifier.
                $filter = $wpdb->prepare('%i IN ('.implode(',',array_fill(0,count($states),'%s')).')',$column,...$states);
                $where = $where ? $where.' AND '.$filter : $filter;
            }
            $stamp = $epoch ? 'DATE_ADD(%s, INTERVAL %i SECOND)' : '%i';
            $args = $epoch ? ['1970-01-01 00:00:00',$date] : [$date];
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Build the projection from fixed templates and the already prepared state predicate.
            $queries[] = $wpdb->prepare("SELECT CAST(%i AS CHAR) AS id, %i AS state, %i AS peer, $stamp AS stamp, %s AS transport FROM ".self::tableSql($label)
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bind the internal column identifiers, timestamp inputs, transport label and table to the projection above.
                .($where?' WHERE '.$where:''),$idColumn,$column,$peer,...array_merge($args,[$label,$table]));
        }
        // Indexed and option-backed transports share the same filters and columns.
        if (in_array($transport,['JS8 relay','QWKnet exchange'],true)) {
            $records = $transport==='JS8 relay' ? self::relayRecords() ?? [] : CM_FIDO_QWKNet::deliveryRecords();
            $rows = array_values(array_filter($records,static fn($row)=>$group==='' || self::group($row['state'])===$group));
            usort($rows,static fn($a,$b)=>[$b['stamp'],$b['id']]<=>[$a['stamp'],$a['id']]);
            return array_slice($rows,$offset,$size+1);
        }
        if (!$queries) return [];
        $started=CM_FIDO_DB_Diagnostics::begin();
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Combine only prepared source queries and bound paging values for current delivery records.
        $rows = (array)$wpdb->get_results(implode(' UNION ALL ',$queries)
            .$wpdb->prepare(' ORDER BY stamp DESC,transport DESC,id DESC,peer DESC LIMIT %d OFFSET %d',$size+1,$offset),ARRAY_A);
        CM_FIDO_DB_Diagnostics::finish('delivery-list',$started,$wpdb->last_error!=='');
        return $rows;
    }

    private static function renderRecords(array $snapshot,string $transport,string $group): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
        $page = max(1,min(10000,absint($_GET['queue_page'] ?? 1)));
        $rows = self::records($snapshot,$transport,$group,$page);
        echo '<h3>Delivery records</h3>';
        if ($transport==='') {
            foreach (['JS8 relay','QWKnet exchange'] as $label) {
                if (!isset($snapshot[$label])) continue;
                $url = add_query_arg(['page'=>'cm-fido-admin-mail','queue_transport'=>$label,'queue_group'=>$group],
                    admin_url('admin.php')).'#bbs-delivery-queues';
                echo '<p><a href="'.esc_url($url).'">'.esc_html('View '.$label.' records').'</a></p>';
            }
        }
        if (!$rows) echo '<p>No matching records in the available queues.</p>';
        else echo '<table class="widefat striped"><thead><tr><th>Transport</th><th>Record</th><th>Peer or destination</th><th>State</th><th>UTC</th><th>Action</th></tr></thead><tbody>';
        foreach (array_slice($rows,0,25) as $row) {
            $label = $row['transport'];
            $target = explode('#',$snapshot[$label]['target'],2);
            $args = ['page'=>$target[0]];
            if ($label==='FBB journal') $args['peer']=$row['peer'];
            $url = add_query_arg($args,admin_url('admin.php')).(isset($target[1])?'#'.$target[1]:'');
            echo '<tr>';
            foreach ([$label,$row['id'],$row['peer'],$row['state'],$row['stamp']] as $value) {
                echo '<td>'.esc_html((string)$value).'</td>';
            }
            echo '<td><a href="'.esc_url($url).'">Open controls</a>';
            if ($label==='FTN netmail' && $row['state']==='failed') {
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                    .'<input type="hidden" name="action" value="cm_fido_retry_netmail">'
                    .'<input type="hidden" name="return_to_queues" value="1">'
                    .'<input type="hidden" name="message_id" value="'.(int)$row['id'].'">';
                wp_nonce_field('cm_fido_retry_netmail');
                echo '<button class="button">Retry netmail</button></form>';
            }
            if ($label==='File distribution' && in_array($row['state'],['queued','retry'],true)) {
                echo '<form method="post" action="'.esc_url($url).'">'
                    .'<input type="hidden" name="operation" value="cancel_hatch">'
                    .'<input type="hidden" name="id" value="'.(int)$row['id'].'">';
                wp_nonce_field('cm_fido_files_admin');
                echo '<button class="button">Cancel remaining file delivery</button></form>';
            }
            if ($label==='JS8 relay' && $row['port']>=3 && ctype_digit($row['id'])
                && strlen($row['id'])===7 && self::group($row['state'])==='pending') {
                $port = $row['port'];
                echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
                    .'<input type="hidden" name="action" value="cm_fido_js8_tx_queue">'
                    .'<input type="hidden" name="queue_port" value="'.esc_attr((string)$port).'">'
                    .'<input type="hidden" name="queue_action" value="CANCEL '.esc_attr($row['id']).'">';
                wp_nonce_field('cm_fido_js8_tx_queue_'.$port,'_js8_queue_nonce_'.$port);
                echo '<button class="button">Cancel queued JS8 request</button></form>';
            }
            echo '</td></tr>';
        }
        if ($rows) echo '</tbody></table>';
        foreach ([-1=>'Previous records',1=>'Next records'] as $step=>$label) {
            if (($step<0 && $page===1) || ($step>0 && (count($rows)<=25 || $page===10000))) continue;
            $url = add_query_arg(['page'=>'cm-fido-admin-mail','queue_transport'=>$transport,'queue_group'=>$group,
                'queue_page'=>$page+$step],admin_url('admin.php')).'#bbs-delivery-queues';
            echo '<a class="button" href="'.esc_url($url).'">'.esc_html($label).'</a> ';
        }
    }

    public static function render(): void
    {
        $snapshot = self::snapshot();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message for a completed action.
        $retry = is_string($_GET['netmail_retry'] ?? null) ? sanitize_key(wp_unslash($_GET['netmail_retry'])) : '';
        if ($retry==='queued' || $retry==='unavailable') {
            echo '<p role="status">'.($retry==='queued'?'Netmail queued for another delivery attempt.':'The failed message could not be queued.').'</p>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
        $transport = is_string($_GET['queue_transport'] ?? null) ? sanitize_text_field(wp_unslash($_GET['queue_transport'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
        $group = is_string($_GET['queue_group'] ?? null) ? sanitize_key(wp_unslash($_GET['queue_group'])) : '';
        if (!isset($snapshot[$transport])) $transport = '';
        if (!isset(self::GROUPS[$group])) $group = '';
        echo '<h2 id="bbs-delivery-queues">Delivery and forwarding queues</h2><p>Counts reflect stored transport states at page load. Filter the delivery records or open transport controls for recovery.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="cm-fido-admin-mail"><label>Transport <select name="queue_transport"><option value="">All</option>';
        foreach ($snapshot as $name=>$row) echo '<option value="'.esc_attr($name).'" '.selected($transport,$name,false).'>'.esc_html($name).'</option>';
        echo '</select></label> <label>State <select name="queue_group"><option value="">All</option>';
        foreach (self::GROUPS as $key=>$title) echo '<option value="'.esc_attr($key).'" '.selected($group,$key,false).'>'.esc_html($title).'</option>';
        echo '</select></label> <button class="button">Filter</button></form>';
        echo '<table class="widefat striped"><thead><tr><th>Transport</th><th>State</th><th>Records</th><th>Controls</th></tr></thead><tbody>';
        foreach ($snapshot as $name=>$row) {
            if ($transport!=='' && $transport!==$name) continue;
            $target = explode('#',$row['target'],2);
            $url = admin_url('admin.php?page='.$target[0]).(isset($target[1])?'#'.$target[1]:'');
            if ($row['unavailable']) {
                echo '<tr><th scope="row">'.esc_html($name).'</th><td>Unavailable</td><td>—</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
                continue;
            }
            $shown = false;
            foreach ($row['groups'] as $key=>$count) {
                if (!$count || ($group!=='' && $group!==$key)) continue;
                $shown = true;
                echo '<tr><th scope="row">'.esc_html($name).'</th><td>'.esc_html(self::GROUPS[$key]).'</td><td>'.(int)$count.'</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
            }
            if (!$shown) echo '<tr><th scope="row">'.esc_html($name).'</th><td>No matching records</td><td>0</td><td><a href="'.esc_url($url).'">Open controls</a></td></tr>';
        }
        echo '</tbody></table>';
        self::renderRecords($snapshot,$transport,$group);
    }
}
