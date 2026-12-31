<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Browser actions share the Console queue, permissions, tracking and worker preflight. */
final class CM_FIDO_JS8_Web
{
    public static function ports(int $user, int $packet = 0): array
    {
        if (class_exists(CM_FIDO_Services::class) && !CM_FIDO_Services::allows('js8',$user,$packet)) return [];
        $call = CM_FIDO_JS8_Queries::operator($user, $packet);
        $station = CM_FIDO_JS8_Queries::station();
        if (($user < 1 && $packet < 1) || !$call || !$station) {
            return [];
        }
        $ports = CM_FIDO_JS8_Queries::ports();
        if ($call !== $station) {
            foreach ($ports as $number => &$card) {
                if (!CM_FIDO_JS8_Origin::eligible($card['js8_origin'] ?? [], $user, $call, $packet)) {
                    unset($ports[$number]);
                    continue;
                }
                $card['js8_relay']['exclude_operator'] = CM_FIDO_JS8_Relay::base($call);
            }
            unset($card);
        }
        return $ports;
    }

    /** Return a tracking notice or an error. Never fall through to a different transport. */
    public static function queue(int $user, int $port, string $target, string $mode, string $body, string $recipient, string $method, string $via, bool $personal = false, int $packet = 0)
    {
        $card = self::ports($user, $packet)[$port] ?? [];
        $target = strtoupper(trim($target));
        $via = strtoupper(trim($via));
        $recipient = strtoupper(trim($recipient));
        $station = CM_FIDO_JS8_Queries::station();
        if (!$card || !in_array($method, ['direct','automatic','relay'], true)
            || !CM_FIDO_JS8_Received::hearingCall($target) || trim($body) === ''
            || preg_match('/[^ -~]/', $body) || str_contains($body, '>')
            || ($method !== 'relay' && $via !== '')
            || ($method === 'relay' && !CM_FIDO_JS8_Received::hearingCall($via))
            || ($mode === 'msg_to' && !CM_FIDO_JS8_Received::hearingCall($recipient))) {
            return new WP_Error('js8_fields', __('Check port, delivery method, individual callsigns and single-line text.', 'anything-goes-bbs'));
        }
        $body = trim($body);
        $command = match ($mode) {
            'query' => CM_FIDO_JS8_Queries::command($body),
            'directed' => $body,
            'msg' => 'MSG ' . $body,
            'msg_to' => 'MSG TO:' . $recipient . ' ' . $body,
            default => null,
        };
        $route = $command !== null ? CM_FIDO_JS8_Relay::parse($station, $target, '>' . $command, false) : null;
        if (!$route || count($route['path']) !== 2 || strlen($target . ' ' . $command) > 512
            || ($mode === 'msg' && $route['recipient'] !== '')
            || ($mode === 'directed' && preg_match('/^(?:MSG|HB|HEARTBEAT|ACK|QUERY)\b/i', $body))
            || (in_array($mode, ['msg','msg_to'], true) && strlen($body) > 160)) {
            return new WP_Error('js8_syntax', __('Invalid JS8 format, length or loop. Use the dedicated message type and relay fields.', 'anything-goes-bbs'));
        }
        if ($method === 'automatic') {
            $result = CM_FIDO_JS8_Queries::send($user, $packet, $port, $target, $command, $personal);
            return str_starts_with($result, 'SEND #') ? $result : new WP_Error('js8_send', $result);
        }
        if ($method === 'relay') {
            $command = '>' . $target . '>' . $command;
            $target = $via;
        }
        $error = CM_FIDO_JS8_Queries::request($user, $packet, $port, $target, $command, true,
            relayNumber: $number, web: !$packet, personal: $personal);
        if ($error !== null) {
            return new WP_Error('js8_queue', $error);
        }
        /* translators: %s is the JS8 Outbox tracking number. */
        return sprintf(__('JS8 request #%s queued. Check JS8 Outbox for progress.', 'anything-goes-bbs'), $number);
    }

    public static function personal(int $user, string $to, string $route, string $body, bool $pickup, array $fields, int $packet = 0)
    {
        if (class_exists('CM_FIDO_Mail_Policy') && !CM_FIDO_Mail_Policy::allows('send',$user,'JS8',(int)($fields['js8_port']??0),null,$packet)) return new WP_Error('mail_policy','JS8 sending disabled.');
        $sender = $user ? CM_FIDO_Packet_Users::approved_sender_for_user($user) : CM_FIDO_Terminal_Callers::packetSender($packet);
        $mode = $fields['js8_delivery'] ?? '';
        if (!$sender || !(class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('js8',$user,$packet,!empty($sender['profile']->permit_email)) : !empty($sender['profile']->permit_email)) || $sender['callsign'] !== CM_FIDO_JS8_Queries::operator($user, $packet)
            || $pickup || trim($route) !== '' || str_contains($to, '@')
            || !in_array($mode, ['direct','automatic','relay','remote'], true)) {
            return new WP_Error('js8_delivery', __('Use an approved profile with JS8 transmit permission. For RF delivery clear pickup, @JS8 and Home BBS.', 'anything-goes-bbs'));
        }
        $remote = $mode === 'remote';
        return self::queue($user, (int) ($fields['js8_port'] ?? 0), $remote ? ($fields['mailbox'] ?? '') : $to,
            $remote ? 'msg_to' : 'msg', $body, $remote ? $to : '', $remote ? 'direct' : $mode, $mode === 'relay' ? ($fields['via'] ?? '') : '', true, $packet);
    }

    public static function methods(array $ports, bool $personal = false): void
    {
        $auto = $via = false;
        foreach ($ports as $card) {
            $auto = $auto || !empty($card['js8_relay']['automatic']);
            $via = $via || !empty($card['js8_relay']['via']);
        }
        $modes = $personal ? ['normal'=>__('Normal delivery', 'anything-goes-bbs')] : [];
        $modes['direct'] = __('Send Direct', 'anything-goes-bbs');
        if ($auto) {
            $modes['automatic'] = __('Automatic Route', 'anything-goes-bbs');
        }
        if ($via) {
            $modes['relay'] = __('Send via Relay', 'anything-goes-bbs');
        }
        if ($personal) {
            $modes['remote'] = __('Deposit at Remote JS8 Mailbox', 'anything-goes-bbs');
        }
        echo '<p><label>' . esc_html__('JS8 delivery', 'anything-goes-bbs') . ' <select name="js8_delivery">';
        foreach ($modes as $value => $label) {
            echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label></p>';
        if ($via) {
            echo '<label>' . esc_html__('Preferred relay (required for Send via Relay only)', 'anything-goes-bbs')
                . ' <input name="via" maxlength="26" autocomplete="off"></label>';
        }
    }

    public static function compose(int $user): void
    {
        $ports = self::ports($user);
        if (!$ports) {
            return;
        }
        echo '<fieldset><legend>' . esc_html__('Optional JS8 radio delivery', 'anything-goes-bbs') . '</legend>';
        self::methods($ports, true);
        echo '<label>' . esc_html__('JS8 port', 'anything-goes-bbs') . ' <select name="js8_port">';
        foreach (array_keys($ports) as $number) {
            echo '<option>' . (int) $number . '</option>';
        }
        echo '</select></label><label>' . esc_html__('Remote mailbox station (remote deposit only)', 'anything-goes-bbs')
            . ' <input name="mailbox" maxlength="26"></label><p>'
            . esc_html__('RF messages are public. Only the body goes on air as MSG or MSG TO:. One line, 160 characters including any caller attribution. Leave Home BBS blank. For local pickup keep Normal delivery.', 'anything-goes-bbs')
            . '</p></fieldset>';
    }

    public static function outbox(int $user): void
    {
        if ($user < 1 || !($operator = CM_FIDO_JS8_Queries::operator($user, 0))) {
            return;
        }
        self::renderOutbox(CM_FIDO_JS8_Relay_Outbox::summary($user, $operator));
    }

    private static function renderOutbox(array $rows): void
    {
        echo '<details id="js8-outbox"><summary>' . esc_html__('JS8 Outbox', 'anything-goes-bbs') . ' (' . count($rows) . ')</summary><p>'
            . esc_html__('Refresh for status. ACKs do not prove mailbox delivery. Cancel only before submission.', 'anything-goes-bbs') . '</p>';
        if ($rows) {
            $columns = [__('ID', 'anything-goes-bbs'), __('Port / operator', 'anything-goes-bbs'),
                __('Route', 'anything-goes-bbs'), __('Queued (UTC)', 'anything-goes-bbs'),
                __('Status', 'anything-goes-bbs'), __('Actions', 'anything-goes-bbs')];
            CM_FIDO_Page_Layout::open_list(__('JS8 Outbox', 'anything-goes-bbs'), 'js8-outbox', $columns);
            foreach ($rows as $id => $row) {
                CM_FIDO_Page_Layout::list_row($columns, [
                    '#' . $id, $row['port'] . ' · ' . $row['operator'],
                    static function () use ($row): void {
                        echo esc_html(implode(' > ', $row['path'])) . '<small class="mailbox-detail">' . esc_html($row['kind']) . '</small>';
                    },
                    gmdate('Y-m-d H:i:s', $row['time']),
                    static function () use ($row): void {
                        echo '<span class="mailbox-state' . ($row['cancel'] ? ' waiting' : '') . '">' . esc_html($row['state']) . '</span>';
                        $detail = self::status_details($row);
                        if ($detail !== '') echo '<small class="mailbox-detail">' . esc_html($detail) . '</small>';
                    },
                    static function () use ($row, $id): void {
                        if (!$row['cancel']) {
                            echo '—';
                            return;
                        }
                        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                            . '<input type="hidden" name="action" value="cm_fido_js8_query">'
                            . '<input type="hidden" name="port" value="' . (int) $row['port'] . '">';
                        wp_nonce_field('cm_fido_js8_query', '_wpnonce', false);
                        echo '<button class="cm-fido-mail-button" type="submit" name="cancel" value="' . (int) $id . '">' . esc_html__('Cancel', 'anything-goes-bbs') . ' #' . (int) $id . '</button></form>';
                    },
                ]);
            }
            CM_FIDO_Page_Layout::close_list();
        }
        echo '</details>';
    }

    private static function line(int $id, array $row): string
    {
        $details = self::status_details($row);
        return '#' . $id . ' · ' . gmdate('m-d H:i:s', $row['time']) . ' UTC · Port ' . $row['port']
            . ' · ' . $row['operator'] . ' · ' . implode(' > ', $row['path']) . ' · ' . $row['kind'] . ' · ' . $row['state']
            . ($details !== '' ? ' · ' . $details : '');
    }

    private static function status_details(array $row): string
    {
        $details = [];
        if (!empty($row['reason'])) $details[] = $row['reason'];
        if (isset($row['attempts'])) $details[] = 'attempts ' . $row['attempts'];
        if ($row['cancel']) {
            if (isset($row['due'])) $details[] = 'next ' . gmdate('m-d H:i', $row['due']) . ' UTC';
            $details[] = 'expires ' . gmdate('m-d H:i', $row['expires']) . ' UTC';
        }
        if (isset($row['reply'])) $details[] = 'Personal Mail #' . $row['reply'];
        return implode(' · ', $details);
    }

    /** Read only fresh reciprocal links at the current dial. Never retune or request a report. */
    private static function links(array $card, array $radio, string $station, int $now): array
    {
        $port = $card['portnum'];
        return CM_FIDO_JS8_Routing::links($station, $radio['dial'], $now - CM_FIDO_JS8_Routing::age($card), $now,
            CM_FIDO_JS8_Received::readHearing($port),
            array_merge(CM_FIDO_JS8_Received::read($port), CM_FIDO_JS8_Received::readActivity($port)),
            CM_FIDO_JS8_Routing::cached($station));
    }

    public static function routes(string $target, string $station, array $ports, array $radios, int $now): void
    {
        $parts = preg_split('/ +/', trim($target), 2);
        $target = $parts[0];
        $filter = CM_FIDO_JS8_Received::bandArgument($parts[1] ?? 'all');
        if (!$filter || !$ports || !CM_FIDO_JS8_Received::hearingCall($target) || $target === $station) {
            return;
        }
        $user = get_current_user_id();
        $operator = CM_FIDO_JS8_Queries::operator($user, 0);
        if ($target === $operator) {
            return;
        }
        echo '<section id="js8-routes"><h2>' . esc_html__('Show Routes', 'anything-goes-bbs') . ' · ' . esc_html($target)
            . '</h2><p>' . esc_html__('Current automatic candidates. Estimates count one transmission per leg, excluding frames, retries and replies. The worker chooses again before sending. Green indicates direct, blue preferred relay and dashed orange alternate. Lines require visible grids for every hop.', 'anything-goes-bbs') . '</p>';
        $history = CM_FIDO_JS8_Relay_Outbox::summary($user, $operator);
        foreach ($ports as $port => $card) {
            if ($filter !== 'all' && ($radios[$port]['band'] ?? '') !== $filter) {
                continue;
            }
            echo '<h3>' . esc_html('Port ' . $port . ' · ' . ($radios[$port]['band'] ?? 'Offline')) . '</h3>';
            foreach ($history as $row) {
                if ($row['port'] === $port && end($row['path']) === $target && in_array($row['state'], ['DESTINATION_ACK','REPLIED'], true)) {
                    echo '<p>' . esc_html__('Last acknowledged or replied route', 'anything-goes-bbs') . ' · ' . esc_html(self::line($row['number'], $row)) . '</p>';
                    break;
                }
            }
            if (!isset($radios[$port]) || empty($card['js8_relay']['automatic'])) {
                echo '<p>' . esc_html__('Automatic routing disabled or no current radio frequency.', 'anything-goes-bbs') . '</p>';
                continue;
            }
            $links = self::links($card, $radios[$port], $station, $now);
            $band = $radios[$port]['band'];
            foreach (['text'=>'TEST','deposit'=>'MSG TEST','query'=>'SNR?'] as $type => $body) {
                if (empty($card['js8_relay'][$type])) {
                    continue;
                }
                $stored = $type === 'deposit' && !empty($card['js8_relay']['store']);
                $choices = CM_FIDO_JS8_Routing::ranked($card, $links, $station, $target, $body, $band, $stored);
                echo '<p><strong>' . esc_html(ucfirst($type)) . '</strong> ' . (!$choices ? esc_html__('No eligible path', 'anything-goes-bbs') : '') . '</p>';
                foreach ($choices as $i => $entry) {
                    $path = $entry['route']['path'];
                    $color = $i ? 'orange' : ($entry['hops'] ? 'blue' : 'green');
                    echo '<p data-js8-path="' . esc_attr(implode(' ', $path)) . '" data-band="' . esc_attr($band) . '" data-color="' . esc_attr($color) . '">'
                        . esc_html(($i ? 'Alternate' : 'Preferred') . ' · ' . implode(' > ', $path) . ' · estimated TX ' . ($entry['hops'] + 1)
                            . ' · oldest link ' . intdiv($now - $entry['time'], 60) . ' min') . '</p>';
                }
            }
        }
        echo '</section>';
    }

    public static function dashboard(): void
    {
        if (!current_user_can('manage_options') || !($ports = CM_FIDO_JS8_Received::ports())) {
            return;
        }
        $radios = CM_FIDO_JS8_Received::currentRadios();
        $station = CM_FIDO_JS8_Queries::station();
        $now = time();
        $sections = ['JS8 Relay Stations'=>[], 'Routing Table'=>[], 'Delivery History'=>[]];
        foreach ($ports as $port => $card) {
            $blocked = array_keys($card['js8_relay']['blocked'] ?? []);
            $sections['JS8 Relay Stations'][] = "Port $port · blocked stations · " . ($blocked ? implode(', ', $blocked) : 'none');
            if (!isset($radios[$port]) || empty($card['js8_relay']['automatic'])) {
                $sections['Routing Table'][] = "Port $port · automatic routing disabled or dial unavailable";
                continue;
            }
            $radio = $radios[$port];
            $links = self::links($card, $radio, $station, $now);
            foreach ($links as $from => $edges) {
                foreach ($edges as $to => $time) {
                    if (strcmp($from, $to) < 0) {
                        $sections['Routing Table'][] = "Port $port · " . $radio['band'] . " · $from ↔ $to · " . gmdate('H:i:s', $time) . ' UTC';
                    }
                }
            }
        }
        $outbox = CM_FIDO_JS8_Relay_Outbox::summary(0, '', true);
        $inbound = CM_FIDO_JS8_Tx_Queue::inbound();
        foreach ($outbox as $id => $row) {
            if (!$row['cancel'] && $row['state'] !== 'SUBMITTING') {
                $sections['Delivery History'][] = self::line($id, $row);
            }
        }
        foreach ($inbound as $row) {
            if (!$row['pending'] || $row['expires'] <= $now) {
                $sections['Delivery History'][] = 'Port ' . $row['port'] . ' · ' . $row['type'] . ' · ' . gmdate('m-d H:i:s', $row['time']) . ' UTC';
            }
        }
        echo '<h3>' . esc_html__('JS8 routing and delivery', 'anything-goes-bbs') . '</h3><p>'
            . esc_html__('Refresh for current snapshots. Edit permissions on each port. Reciprocal links are observations. Check Show Routes on the map for eligible paths. ACKs do not prove delivery.', 'anything-goes-bbs') . '</p>';
        $key = 'cm_fido_js8_queue_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (is_string($notice)) {
            delete_transient($key);
        }
        $live = CM_FIDO_KISS_Port_Settings::liveStatus();
        echo '<details id="js8-tx-queue"' . (is_string($notice) ? ' open' : '') . '><summary>'
            . esc_html__('Forwarding Queue', 'anything-goes-bbs') . '</summary>';
        if (is_string($notice)) {
            echo '<p>' . esc_html($notice) . '</p>';
        }
        echo '<p>' . esc_html__('Hold pauses BBS submissions on this port. Expiry continues. Native AUTO and submitted work are unaffected. Cancel is available only before submission. Use RX STATUS and RX BUFFERS in JS8 Console for receive diagnostics.', 'anything-goes-bbs') . '</p>';
        foreach ($ports as $port => $card) {
            [$summary, $held, $rows] = CM_FIDO_JS8_Tx_Queue::view($port, $live[$port] ?? [], $outbox, $inbound);
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="cm_fido_js8_tx_queue">'
                . '<input type="hidden" name="queue_port" value="' . (int)$port . '">';
            wp_nonce_field('cm_fido_js8_tx_queue_' . $port, '_js8_queue_nonce_' . $port, false);
            echo '<strong>' . esc_html($summary) . ' (' . count($rows) . ')</strong> '
                . '<button class="button" name="queue_action" value="' . ($held ? 'RESUME' : 'HOLD') . '">'
                . ($held ? esc_html__('Resume queue', 'anything-goes-bbs') : esc_html__('Hold queue', 'anything-goes-bbs')) . '</button><ul>';
            foreach ($rows as [$line, $id]) {
                echo '<li>' . esc_html($line);
                if ($id !== '') {
                    echo ' <button class="button" name="queue_action" value="CANCEL ' . esc_attr($id) . '">'
                        . esc_html__('Cancel', 'anything-goes-bbs') . '</button>';
                }
                echo '</li>';
            }
            echo '</ul></form>';
        }
        echo '</details>';
        foreach ($sections as $label => $lines) {
            echo '<details><summary>' . esc_html($label) . ' (' . count($lines) . ')</summary><ul>';
            foreach ($lines as $line) {
                echo '<li>' . esc_html($line) . '</li>';
            }
            echo '</ul></details>';
        }
    }
}
