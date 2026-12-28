<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

require_once __DIR__ . '/class-cm-fido-kiss-mail-poll.php';
require_once __DIR__ . '/class-cm-fido-kiss-policy.php';
require_once __DIR__ . '/class-cm-fido-aprs-receiver.php';
require_once __DIR__ . '/class-cm-fido-aprs-weather.php';
require_once __DIR__ . '/class-cm-fido-aprs-messenger.php';
require_once __DIR__ . '/class-cm-fido-aprs-mail-notice.php';
require_once __DIR__ . '/class-cm-fido-aprs-igate.php';
require_once __DIR__ . '/class-cm-fido-kiss-tcp.php';
require_once __DIR__ . '/class-cm-fido-agw-tcp.php';
require_once __DIR__ . '/class-cm-fido-kiss-ui.php';
require_once __DIR__ . '/cm-fido-ax25-link-engine.php';
require_once __DIR__ . '/class-cm-fido-ax25-terminal-bridge.php';
require_once __DIR__ . '/class-cm-fido-axip-monitor.php';
require_once __DIR__ . '/class-cm-fido-kiss-netrom.php';
require_once __DIR__ . '/class-cm-fido-kiss-callers.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/class-cm-fido-file-retention.php';

function cm_fido_kiss_log(string $event, array $fields = []): void
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Retain the worker's existing CLI output path.
    fwrite(STDERR, json_encode(['time' => gmdate('c'), 'event' => $event] + $fields, JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}

function cm_fido_kiss_append(string $file, array $record): bool
{
    $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    $out = @fopen($file, 'c+b');
    if ($out === false) {
        return false;
    }
    // The worker lock ensures that no second worker is appending in this directory.
    if (fseek($out, 0, SEEK_END) !== 0 || ($end = ftell($out)) === false) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
        fclose($out);
        return false;
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    $ok = @fwrite($out, $line) === strlen($line) && @fflush($out);
    if (!$ok) {
        @ftruncate($out, $end);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    fclose($out);
    return $ok;
}

function cm_fido_kiss_last_heard(string $file, int $port): ?array
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    $in = @fopen($file, 'rb');
    if ($in === false) {
        return null;
    }
    $stat = fstat($in);
    $offset = max(0, ($stat['size'] ?? 0) - 8192);
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    $tail = fseek($in, $offset) === 0 ? fread($in, 8192) : false;
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    fclose($in);
    if (!is_string($tail)) {
        return null;
    }
    $lines = explode("\n", $tail);
    if ($offset > 0) {
        array_shift($lines);
    }
    foreach (array_reverse($lines) as $line) {
        $record = json_decode($line, true);
        if (is_array($record) && ($record['port'] ?? null) === $port
            && isset($record['source'], $record['received_at'])) {
            return $record;
        }
    }
    return null;
}

function cm_fido_kiss_receive(string $directory, array &$ports, int $port, string $bytes): ?array
{
    $state = &$ports[$port];
    try {
        // Dire Wolf presents AX.25 bytes without the RF FCS.
        $frame = cm_fido_ax25_inspect_frame($bytes);
    } catch (RuntimeException $error) {
        $state['rejected_frames']++;
        return null;
    }
    $state['received_frames']++;
    $record = $frame;
    $record['received_at'] = gmdate('c');
    $record['port'] = $port;
    $record['channel'] = $state['channel'];
    unset($record['frame']);
    $state['last_heard'] = $record;
    $error = cm_fido_kiss_append($directory . '/mheard-port-' . $port . '.jsonl', $record)
        ? null : 'Could not append to the MHEARD log.';
    if ($error !== null && $state['mheard_error'] === null) {
        cm_fido_kiss_log('mheard_write_failed', ['port' => $port, 'error' => $error]);
    }
    $state['mheard_error'] = $error;
    return $frame;
}

function cm_fido_kiss_run(array $options): void
{
    require_once __DIR__ . '/wordpress-bootstrap-guard.php';
    $root = cm_fido_worker_wp_root((string) ($options['wp-path'] ?? (getenv('WP_ROOT') ?: '')));
    if ($root === null) {
        throw new RuntimeException('Set WP_ROOT or --wp-path to the directory containing wp-load.php.');
    }
    $server = $options['server-name'] ?? (getenv('WP_SERVER_NAME') ?: 'localhost');
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = $server;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTPS'] = 'on';
    $finishBootstrap = cm_fido_guard_wordpress_bootstrap();
    try {
        require_once $root . '/wp-load.php';
    } finally {
        $finishBootstrap();
    }

    if (!class_exists('CM_FIDO_KISS_Port_Settings')) {
        throw new RuntimeException('Activate Anything Goes BBS before starting the KISS worker.');
    }
    $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
    if (empty($system['enable_packet_mail'])) {
        cm_fido_kiss_log('packet_mail_disabled');
        return;
    }
    $configured = CM_FIDO_KISS_Port_Settings::ports();
    $directory = realpath($options['state-dir'] ?? CM_FIDO_KISS_Port_Settings::stateDirectory());
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    if ($directory === false || !is_dir($directory) || !is_writable($directory)
        || $directory === $root || strpos($directory, $root . DIRECTORY_SEPARATOR) === 0) {
        throw new RuntimeException('The KISS state directory must exist, be writable, and be outside WordPress.');
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
    $lock = @fopen($directory . '/worker.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not lock the KISS state directory. Check for another worker.');
    }

    // Repair only durable remote acknowledgements, under the shared attempt lock.
    if (!CM_FIDO_FBB_Recovery_DB::install()) throw new RuntimeException('FBB journal unavailable.');
    $recovered = CM_FIDO_AXIP_Outbound::recover();
    if ($recovered) cm_fido_kiss_log('outbound_receipts_recovered', ['count'=>$recovered]);

    $groups = $ports = $monitors = [];
    foreach ($configured as $port) {
        if (!is_array($port) || empty($port['enabled']) || !in_array($port['driver'] ?? 'kiss', ['kiss', 'agw'], true)) {
            continue;
        }
        $number = $port['portnum'];
        $port['driver'] = $port['driver'] ?? 'kiss';
        if (!in_array($port['driver'], ['kiss', 'agw'], true)) {
            throw new RuntimeException('Unsupported driver for radio port ' . (int) $number . '.');
        }
        $endpoint = $port['driver'] . '/' . $port['host'] . '/' . $port['tcpport'];
        $channel = $port['channel'];
        if (isset($groups[$endpoint][$channel])) {
            throw new RuntimeException('Duplicate radio driver, endpoint, and channel in stored configuration.');
        }
        $groups[$endpoint][$channel] = $port;
        $monitors[$number] = new CM_FIDO_AXIP_Monitor(CM_FIDO_KISS_Port_Status::monitorPath($number, $directory));
        $ports[$number] = [
            'port' => $number,
            'id' => $port['id'],
            'driver' => $port['driver'],
            'channel' => $channel,
            'listen_only' => !empty($port['listen_only']),
            'received_frames' => 0, 'queued_frames'=>0, 'written_frames'=>0, 'refused_frames'=>0,
            'rejected_frames' => 0,
            'digipeated_frames' => 0,
            'last_heard' => cm_fido_kiss_last_heard($directory . '/mheard-port-' . $number . '.jsonl', $number),
            'mheard_error' => null,
        ];
    }
    $connections = [];
    $groupStatus = [];
    foreach ($groups as $endpoint => $channels) {
        $first = reset($channels);
        $connections[$endpoint] = $first['driver'] === 'agw'
            ? new CM_FIDO_AGW_TCP($first['host'], $first['tcpport'], $channels)
            : new CM_FIDO_KISS_TCP($first['host'], $first['tcpport'], $channels);
    }

    $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
    $local = preg_replace('/-0$/D', '', strtoupper(trim((string) ($packet['nodecall'] ?? ''))));
    $validCall = preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $local) === 1;
    $socketDirectory = realpath(CM_FIDO_KISS_Port_Status::socketDirectory($directory));
    $circuits = $transmit = $digipeat = $mailForPorts = $weatherPorts = [];
    $aprsWeather = CM_FIDO_APRS_Weather::configured($local);
    $aprsTransmit = CM_FIDO_APRS_Transmit::configured($local);
    $aprsSettings = CM_FIDO_APRS::settings();
    $initialAprs = (array)get_option(CM_FIDO_APRS::OPTION_NAME,[]);
    $aprsCall = CM_FIDO_APRS_Transmit::call($aprsSettings['callsign'] ?: $local);
    $aprsGateway = new CM_FIDO_APRS_IGate($aprsSettings);
    $aprsNotice = new CM_FIDO_APRS_Mail_Notice($aprsCall);
    $aprsMessages = new CM_FIDO_APRS_Messenger();
    $mailForSource = trim((string) ($packet['bbs_appl_call'] ?? '')) ?: $local;
    $forwardingRoutes = [];
    $nextForwardingRefresh = 0;
    foreach ($groups as $endpoint => $channels) {
        foreach ($channels as $channel => $port) {
            $number = $port['portnum'];
            $ports[$number]['links'] = [];
            if (!empty($port['listen_only'])) {
                continue;
            }
            if ($validCall) {
                $connection = $connections[$endpoint];
                $transmit[$number] = static function (string $frame, string $mode = '', string $reference = '') use ($connection, $channel, $monitors, $number, $port, &$ports): bool {
                    $driver = $mode ?: ($port['driver'] ?? 'kiss');
                    $reference=$reference ?: CM_FIDO_RF_History::reference();
                    if ($ports[$number]['listen_only'] || !$connection->sendFrame($channel, $frame,
                        static function () use (&$ports,$number,$monitors,$frame,$driver,$reference): void {
                            ++$ports[$number]['written_frames'];
                            $monitors[$number]->record(cm_fido_ax25_inspect_frame($frame), true);
                            CM_FIDO_RF_History::record('packet',$number,$driver,'submitted','modem-socket-written',$reference);
                        }, static function () use ($number,$driver,$reference): void {
                            CM_FIDO_RF_History::record('packet',$number,$driver,'uncertain','modem-socket-interrupted',$reference);
                        })) {
                        ++$ports[$number]['refused_frames'];
                        CM_FIDO_RF_History::record('packet',$number,$driver,'failed','modem-queue-refused',$reference);
                        return false;
                    }
                    ++$ports[$number]['queued_frames'];
                    CM_FIDO_RF_History::record('packet',$number,$driver,'queued','modem-queue-accepted',$reference);
                    return true;
                };
                $weatherPorts[$number] = ['paclen' => (int) $port['paclen'], 'connection' => $connection];
                if (!empty($port['beacon_mail'])) {
                    $mailForPorts[$number] = ['paclen' => (int) $port['paclen'], 'connection' => $connection];
                }
                if (!empty($port['enable_digipeating']) && (int) $port['digiflag'] !== 0) {
                    $digipeat[$number] = [
                        'target' => (int) $port['digiport'] ?: $number,
                        'mode' => (int) $port['digiflag'],
                    ];
                }
            }
            if (!$validCall) {
                continue;
            }
            $path = null;
            $bridge = null;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
            if ($socketDirectory !== false && is_dir($socketDirectory) && is_writable($socketDirectory)
                && $socketDirectory !== $root && strpos($socketDirectory, $root . DIRECTORY_SEPARATOR) !== 0) {
                $path = $socketDirectory . '/port-' . $number . '.sock';
                try {
                    $timeout = (int) ceil($port['frack'] * ($port['retries'] + 1) / 1000) + 5;
                    $ui = !empty($port['enable_unproto']) ? new CM_FIDO_KISS_UI($local, (int) $port['paclen'],
                        (string) ($port['unproto'] ?? ''), $transmit[$number]) : null;
                    $bridge = new CM_FIDO_AX25_Terminal_Bridge($path, true, max(30, $timeout), $ui);
                } catch (RuntimeException $error) {
                    $path = null;
                    cm_fido_kiss_log('direct_link_unavailable', ['port' => $number, 'error' => $error->getMessage()]);
                }
            } else {
                cm_fido_kiss_log('direct_link_unavailable', ['port' => $number, 'error' => 'Set a writable socket directory outside WordPress.']);
            }
            $link = new CM_FIDO_AX25_Link_Engine($local, $number, '', false, false, '', 240, false,
                $port['frack'], $port['retries'], 300, [], $port);
            $send = static fn(string $peer, string $frame): bool => $transmit[$number]($frame);
            $log = static function (array $event) use ($number): void {
                cm_fido_kiss_log($event['event'], ['port' => $number] + $event);
            };
            $spool = $directory . '/mail-port-' . $number;
            $mailPoll = null;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
            if ((is_dir($spool) || @mkdir($spool, 0750)) && !is_link($spool) && is_writable($spool)) {
                $mailPoll = new CM_FIDO_KISS_Mail_Poll($local, $mailForSource, $spool, $link, $send, $log,
                    (int) $number, 'kiss', [$root,$server]);
            } else {
                cm_fido_kiss_log('mail_poll_unavailable', ['port' => $number, 'error' => 'KISS mail spool is not writable.']);
            }
            $linkOptions = CM_FIDO_Radio_Link_Options::configured($number);
            $callers = !empty($linkOptions['yapp']) ? new CM_FIDO_KISS_Callers($link, [$root, $server], [
                'mail_access_port' => $number, 'ax25_file_port' => $number, 'ax25_file_paclen' => (int) $port['paclen'],
                'node' => trim((string) ($packet['nodealias'] ?? '') . ':' . $local, ':'),
                'bbs' => explode('-', $local, 2)[0], 'welcome' => (string) ($packet['ctext'] ?? ''),
                'info' => (string) ($packet['infomsg'] ?? ''), 'version' => CM_FIDO_VERSION,
            ], $send, $log) : null;
            $circuits[$number] = [
                'endpoint' => $endpoint, 'path' => $path, 'bridge' => $bridge, 'link' => $link,
                'send' => $send, 'log' => $log, 'mail_poll' => $mailPoll, 'callers' => $callers,
                'netrom'=>($port['driver'] ?? '')==='kiss' && !empty($port['netrom_peers']) && !empty($port['quality']) && $port['paclen']>=40
                    ? new CM_FIDO_KISS_NETROM($local,$number,$port,(string)($packet['nodealias'] ?? ''),$log) : null,
            ];
        }
    }

    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $handler = static function () use (&$stop): void {
            $stop = true;
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }
    foreach ($digipeat as $source => $policy) {
        if (!isset($transmit[$policy['target']])) {
            cm_fido_kiss_log('digipeat_target_unavailable', ['port' => $source, 'target' => $policy['target']]);
            unset($digipeat[$source]);
        }
    }
    $aprs = new CM_FIDO_APRS_Receiver(static function (array $event): void {
        cm_fido_kiss_log($event['event'], $event);
    });
    $recentUi = [];
    $receive = static function (int $port, string $bytes) use ($directory, $local, &$ports, $circuits, $monitors,
        $digipeat, $transmit, $aprs, $aprsMessages, $aprsGateway, &$recentUi, &$forwardingRoutes): void {
        $frame = cm_fido_kiss_receive($directory, $ports, $port, $bytes);
        if ($frame === null) {
            return;
        }
        $monitors[$port]->record($frame, false);
        $aprsGateway->hear($port, $frame);
        if (!$aprsMessages->receive($port, $frame)) {
            $aprs->receive($port, $frame);
        }
        if (!$ports[$port]['listen_only'] && isset($digipeat[$port])) {
            $policy = $digipeat[$port];
            $repeat = CM_FIDO_KISS_UI::repeat($frame, $local, $policy['mode']);
            if ($repeat !== null) {
                $target = $policy['target'];
                $ui = ($frame['control'] & 0xEF) === 0x03;
                $now = hrtime(true) / 1e9;
                $key = $ui ? hash('sha256', $target . ':' . $repeat) : '';
                if ((!$ui || ($recentUi[$key] ?? 0) <= $now) && $transmit[$target]($repeat)) {
                    if ($ui) {
                        if (count($recentUi) >= 512) {
                            array_shift($recentUi);
                        }
                        $recentUi[$key] = $now + 5;
                    }
                    $ports[$port]['digipeated_frames']++;
                }
            }
        }

        $circuit = $circuits[$port] ?? null;
        if ($circuit === null || $ports[$port]['listen_only']) {
            return;
        }
        $mailPoll = $circuit['mail_poll'];
        $netrom = $circuit['netrom'];
        $peer = $frame['source'];
        if ($netrom?->receiveNodes($frame)) return;
        $announced = $mailPoll === null ? [] : CM_FIDO_Mail_For::recipients($frame);
        if ($announced) {
            $mailPoll->hear($peer, $announced, $forwardingRoutes);
            return;
        }
        if ($frame['destination'] !== $local || $frame['address_count'] !== 2) {
            return;
        }
        if ($mailPoll !== null && isset($mailPoll->ownedPeers()[$peer])) {
            $mailPoll->handle($frame, $peer);
            return;
        }
        $bridge = $circuit['bridge'];
        if ($circuit['callers']) {
            $reserved = (bool) ($bridge?->reservedPeers() ?: $mailPoll?->ownedPeers()) || isset($netrom?->peers()[$peer]);
            if (!$reserved && ($frame['control'] & 0xEF) === 0x2F) {
                $reserved = in_array($peer, CM_FIDO_AX25_FBB_Forwarder::rfPeers($forwardingRoutes, $port), true);
            }
            if ($circuit['callers']->handle($frame, $peer, $reserved)) {
                return;
            }
        }
        $terminalOwned = $bridge?->owns($peer) ?? false;
        if (!$terminalOwned && !isset($netrom?->peers()[$peer])) {
            return;
        }
        $link = $circuit['link'];
        $wasConnected = $link->isConnected($peer);
        $reset = $wasConnected && $link->kissHasTraffic($peer) && ($frame['control'] & 0xEF) === 0x2F;
        $link->handle($frame,$peer,$circuit['send'],$circuit['log'],$bridge ? [$bridge,'information'] : null,
            $netrom ? static function (string $peer,string $bytes) use ($bridge,$netrom): void {
                $client=$bridge?->netromCircuit($peer,$bytes);
                if ($client) $client->receive($bytes);
                else $netrom->receiveData($peer,$bytes,isset($bridge?->reservedPeers()[$peer]));
            } : null);
        $connected = $link->isConnected($peer);
        if ($reset || $connected !== $wasConnected) {
            $bridge?->linkChanged($peer, $connected, $reset);
            if ($reset && $terminalOwned) {
                $link->releaseTerminalPeer($peer, $circuit['send'], $circuit['log']);
            }
        }
    };

    $nextStatus = 0.0;
    $nextCaptureRefresh = 0;
    $nextMailFor = $nextMailForFrame = [];
    $stationIds = $nextStationId = [];
    $stationIdMessage = (string) ($packet['idmsg'] ?? '');
    $stationIdDefault = min(1440, max(0, (int) ($packet['idinterval'] ?? 10)));
    $started = hrtime(true) / 1e9;
    $mailForQueues = [];
    $mailForInterval = min(1440, max(0, (int) ($packet['beacon_mail_interval'] ?? 10))) * 60;
    $nextRetention = $nextManualBeacon = 0;
    $beaconEndpoints = [];
    foreach ($groups as $channels) {
        foreach ($channels as $card) {
            $port = $card['portnum'];
            $beaconEndpoints[$port] = CM_FIDO_RF_Beacon::endpoint($card);
            $ports[$port]['beacon_types'] = [];
            if (isset($transmit[$port])) {
                if (!empty($card['beacon_id'])) {
                    $frame = CM_FIDO_KISS_UI::stationIdFrame($local, $stationIdMessage, (int) $card['paclen']);
                    if ($frame !== null) {
                        $interval = min(1440, max(0, (int) ($card['id_interval'] ?? $stationIdDefault))) * 60;
                        $stationIds[$port] = ['frame' => $frame, 'interval' => $interval];
                        $nextStationId[$port] = $started + $interval;
                    }
                }
                foreach (['id' => isset($stationIds[$port]), 'position' => $aprsTransmit->beaconEnabled($port), 'weather' => $aprsWeather->beaconEnabled($port),
                    'mail' => $mailForInterval > 0 && isset($mailForPorts[$port])] as $type => $enabled) {
                    if ($enabled) {
                        $ports[$port]['beacon_types'][] = $type;
                    }
                }
            }
        }
    }
    $statusError = false;
    $nextPolicy = $lastLoop = $maxLoop = $settingsMs = 0;
    $savedPartners = null;
    $activeChannels = $groups;
    $beaconRetries = $mailFailures = $idFailures = [];
    cm_fido_kiss_log('worker_started', ['ports' => array_keys($ports)]);
    try {
        do {
            $wall = time();
            $clock = hrtime(true)/1e9;
            if ($lastLoop) $maxLoop = max($maxLoop,($clock-$lastLoop)*1000);
            $lastLoop = $clock;
            CM_FIDO_AXIP_Application::reap();
            if ($clock >= $nextPolicy) {
                $nextPolicy = $clock+1;
                $policy = CM_FIDO_KISS_Policy::snapshot();
                $settingsMs = round((hrtime(true)/1e9-$clock)*1000,2);
                $changed = false;
                if ($circuits && ($savedPartners !== ($policy['partners'] ?? null) || $wall >= $nextForwardingRefresh)) {
                    $savedPartners = $policy['partners'] ?? null;
                    $routes = $policy ? CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes($savedPartners) : [];
                    $changed = $routes !== $forwardingRoutes;
                    $forwardingRoutes = $routes;
                    $nextForwardingRefresh = $wall + 60;
                }
                foreach ($groups as $endpoint=>$channels) {
                    $allowed = [];
                    $reset = false;
                    foreach ($channels as $channel=>$card) {
                        $number = $card['portnum'];
                        $reason = CM_FIDO_KISS_Policy::restriction($card,$policy,$packet,$initialAprs);
                        if (!in_array($reason,['disabled','endpoint changed','settings unavailable or packet mail disabled'],true)) {
                            $allowed[$channel] = ['listen_only'=>(int)($reason!=='')]+$card;
                        }
                        if (!$validCall && $reason === '') {
                            $reason = 'invalid station identity';
                            $allowed[$channel]['listen_only'] = 1;
                        }
                        $ports[$number]['restriction'] = $reason;
                        $ports[$number]['listen_only'] = $reason !== '';
                        $poll = $circuits[$number]['mail_poll'] ?? null;
                        if ($changed && $poll && $poll->ownedPeers()) $reset = true;
                        if ($reason !== '') {
                            unset($mailForQueues[$number],$beaconRetries[$number],$mailFailures[$number],$idFailures[$number]);
                            if (isset($circuits[$number])) {
                                $circuits[$number]['link']->resetKissTransport();
                                $circuits[$number]['callers']?->reset();
                                $circuits[$number]['netrom']?->resetTransport();
                                $poll?->reset();
                            }
                        }
                        $command = $policy['command'] ?? [];
                        if ($poll && is_array($command) && is_string($command['action'] ?? null)
                            && is_string($command['peer'] ?? null) && ($command['port'] ?? null)===$number
                            && CM_FIDO_KISS_Policy::claim($command,$card)) {
                            $ports[$number]['recovery_result'] = $reason!=='' && $command['action']==='retry'
                                ? 'Transmission suspended.' : $poll->recover($command['action'],$command['peer'],$forwardingRoutes);
                            $ports[$number]['recovery_result'] = gmdate('c').' '.$command['action'].' '.$command['peer'].' '.$ports[$number]['recovery_result'];
                            cm_fido_kiss_log('kiss_recovery',['port'=>$number,'action'=>$command['action'],
                                'result'=>$ports[$number]['recovery_result']]);
                        }
                    }
                    $activeChannels[$endpoint] = $allowed;
                    if ($connections[$endpoint]->restrictChannels($allowed,$clock,$reset)) {
                        foreach ($channels as $card) {
                            $number = $card['portnum'];
                            if (!isset($circuits[$number])) continue;
                            $circuits[$number]['link']->resetKissTransport();
                            $circuits[$number]['callers']?->reset();
                            $circuits[$number]['netrom']?->resetTransport();
                            $circuits[$number]['mail_poll']?->reset();
                        }
                    }
                }
            }
            if ($wall >= $nextRetention) {
                $nextRetention = $wall + 3600;
                $retention = CM_FIDO_File_Retention::policy();
                foreach (array_keys($ports) as $port) {
                    if (!CM_FIDO_File_Retention::prune_log($directory . '/mheard-port-' . $port . '.jsonl',
                        (int) ($retention['log_retention_days'] ?? 0), ['received_at'], $wall)) {
                        cm_fido_kiss_log('mheard_retention_failed', ['port' => $port]);
                    }
                }
            }
            foreach ($connections as $endpoint => $connection) {
                $now = hrtime(true) / 1e9;
                $wasConnected = $connection->connected();
                if ($activeChannels[$endpoint] && !$stop) $connection->tick($now, $receive);
                if ($wasConnected && !$connection->connected()) {
                    foreach ($groups[$endpoint] as $port) {
                        $number = $port['portnum'];
                        if (isset($circuits[$number])) {
                            $circuits[$number]['link']->resetKissTransport();
                            $circuits[$number]['callers']?->reset();
                            $circuits[$number]['netrom']?->resetTransport();
                            if ($circuits[$number]['mail_poll'] !== null) {
                                $circuits[$number]['mail_poll']->reset();
                            }
                        }
                    }
                }
                $status = ['driver' => reset($groups[$endpoint])['driver']] + $connection->status($now);
                $previous = $groupStatus[$endpoint] ?? [];
                if (($previous['connection_state'] ?? null) !== $status['connection_state']
                    || ($previous['last_error'] ?? null) !== $status['last_error']) {
                    cm_fido_kiss_log('tcp_state', $status);
                }
                $groupStatus[$endpoint] = $status;
            }
            foreach ($circuits as $port => $circuit) {
                $link = $circuit['link'];
                $bridge = $circuit['bridge'];
                if ($ports[$port]['listen_only'] || $stop) {
                    $bridge?->suspendKiss();
                    continue;
                }
                $link->tick($circuit['send'], $circuit['log']);
                $callers = $circuit['callers'];
                $callers?->tick();
                $callerPeers = $callers?->peers() ?? [];
                $mailPoll = $circuit['mail_poll'];
                $netrom = $circuit['netrom'];
                if (!$stop && $mailPoll !== null && $connections[$circuit['endpoint']]->connected()) {
                    $mailPoll->tick($forwardingRoutes, ($bridge?->reservedPeers() ?? []) + $callerPeers);
                }
                if ($bridge !== null) {
                    $bridge->tick($link, [], ($mailPoll?->ownedPeers() ?? []) + $callerPeers,
                        $circuit['send'], $circuit['log'], $netrom ? [$netrom,'nodes'] : null, $local);
                }
                if ($netrom && $connections[$circuit['endpoint']]->connected()) {
                    $busy=($bridge?->reservedPeers() ?? [])+($mailPoll?->ownedPeers() ?? [])+$callerPeers;
                    $netrom->tick($now,$wall,$link,$busy,$mailPoll?->ownedPeers() ?? [],$circuit['send']);
                }

            }
            $now = hrtime(true) / 1e9;
            if (!$stop && $wall >= $nextManualBeacon) {
                $nextManualBeacon = $wall + 1;
                $request = CM_FIDO_RF_Beacon::take($wall);
                if ($request !== null) {
                    $port = $request['port'];
                    $type = $request['type'];
                    $target = $weatherPorts[$port] ?? null;
                    $result = 'port_or_type_unavailable';
                    if ($target && !$ports[$port]['listen_only'] && $target['connection']->connected() && $request['endpoint'] === $beaconEndpoints[$port]
                        && in_array($type, $ports[$port]['beacon_types'], true)) {
                        if ($type === 'mail') {
                            $frames = CM_FIDO_Mail_For::frames($mailForSource, CM_FIDO_Mail_For::pendingRecipients(), $target['paclen']);
                            $frame = array_shift($frames);
                        } elseif ($type === 'id') {
                            $frame = $stationIds[$port]['frame'];
                        } else {
                            $frame = $type === 'position'
                                ? $aprsTransmit->beacon($port, $target['paclen'], $wall, true)
                                : $aprsWeather->frame($port, $target['paclen'], $wall, true);
                        }
                        $result = $frame === null ? 'no_beacon_data'
                            : ($transmit[$port]($frame) ? 'queued_to_modem' : 'modem_queue_unavailable');
                        if ($result === 'modem_queue_unavailable') {
                            // Retry definite refusals only. A partial TCP write may already have reached the modem.
                            $beaconRetries[$port][$type] = ['frame'=>$frame,'attempt'=>1,'due'=>$wall+5,
                                'manual'=>true,'remaining'=>$type==='mail' ? $frames : []];
                            $result = 'retry_scheduled';
                        } else {
                            unset($beaconRetries[$port][$type]);
                        }
                        if ($type === 'mail' && $result === 'queued_to_modem') {
                            unset($mailFailures[$port]);
                            $mailForQueues[$port] = $frames;
                            $nextMailFor[$port] = $now + $mailForInterval;
                            $nextMailForFrame[$port] = $now + 5;
                        } elseif ($type === 'id' && $result === 'queued_to_modem') {
                            $nextStationId[$port] = $now + $stationIds[$port]['interval'];
                        }
                    }
                    cm_fido_kiss_log('packet_rf_manual_beacon', ['port' => $port, 'type' => $type, 'result' => $result]);
                }
            }
            if (!$stop) {
                foreach ($stationIds as $port => $id) {
                    if (isset($beaconRetries[$port]['id']) || $ports[$port]['listen_only'] || $id['interval'] === 0 || $now < $nextStationId[$port]
                        || !$weatherPorts[$port]['connection']->connected()) {
                        continue;
                    }
                    $queued = $transmit[$port]($id['frame']);
                    $idFailures[$port] = $queued ? 0 : ($idFailures[$port] ?? 0)+1;
                    if ($idFailures[$port] >= 4) {
                        cm_fido_kiss_log('packet_rf_station_id_refused', compact('port'));
                        $idFailures[$port] = 0;
                    }
                    $nextStationId[$port] = $now + ($idFailures[$port] ? 5 : $id['interval']);
                    if ($queued) {
                        cm_fido_kiss_log('packet_rf_station_id_queued', ['port' => $port]);
                    }
                }
            }
            if (!$stop && $mailForInterval > 0) {
                $recipients = null;
                foreach ($mailForPorts as $port => $target) {
                    if ($ports[$port]['listen_only'] || !$target['connection']->connected()) {
                        unset($mailForQueues[$port], $nextMailFor[$port], $nextMailForFrame[$port]);
                        continue;
                    }
                    if (isset($beaconRetries[$port]['mail'])) continue;
                    if (empty($mailForQueues[$port]) && $now >= ($nextMailFor[$port] ?? 0)) {
                        $recipients = $recipients ?? CM_FIDO_Mail_For::pendingRecipients();
                        $mailForQueues[$port] = CM_FIDO_Mail_For::frames($mailForSource, $recipients, $target['paclen']);
                        $nextMailFor[$port] = $now + $mailForInterval;
                    }
                    if (!empty($mailForQueues[$port]) && $now >= ($nextMailForFrame[$port] ?? 0)) {
                        $frame = $mailForQueues[$port][0];
                        if ($transmit[$port]($frame)) {
                            unset($mailFailures[$port]);
                            array_shift($mailForQueues[$port]);
                            cm_fido_kiss_log('packet_mail_for_beacon_queued', ['port' => $port, 'frames' => 1]);
                        } else {
                            $mailFailures[$port] = ($mailFailures[$port] ?? 0)+1;
                            if ($mailFailures[$port] >= 4) {
                                cm_fido_kiss_log('packet_mail_for_beacon_refused', compact('port'));
                                unset($mailForQueues[$port],$mailFailures[$port]);
                            }
                        }
                        $nextMailForFrame[$port] = $now + 5;
                    }
                }
            }
            if (!$stop) {
                foreach ($weatherPorts as $port => $target) {
                    if ($ports[$port]['listen_only'] || !$target['connection']->connected()) {
                        unset($beaconRetries[$port],$idFailures[$port],$mailFailures[$port]);
                        continue;
                    }
                    foreach (['weather','position','mail','id'] as $kind) {
                        $retry = $beaconRetries[$port][$kind] ?? null;
                        if (!$retry && in_array($kind,['mail','id'],true)) continue;
                        if ($retry && $retry['due']>$wall) continue;
                        $frame = $retry['frame'] ?? ($kind==='weather'
                            ? $aprsWeather->frame($port,$target['paclen'],$wall)
                            : $aprsTransmit->beacon($port,$target['paclen'],$wall));
                        if ($frame === null) continue;
                        unset($beaconRetries[$port][$kind]);
                        $attempt = ($retry['attempt'] ?? 0)+1;
                        if ($transmit[$port]($frame)) {
                            if ($kind==='mail') {
                                $mailForQueues[$port] = $retry['remaining'];
                                $nextMailFor[$port] = $now+$mailForInterval;
                                $nextMailForFrame[$port] = $now+5;
                            } elseif ($kind==='id') {
                                $nextStationId[$port] = $now+$stationIds[$port]['interval'];
                            }
                            cm_fido_kiss_log(!empty($retry['manual']) ? 'packet_manual_beacon_queued' : 'packet_aprs_beacon_queued',compact('port','kind'));
                        } elseif ($attempt < 4) {
                            $beaconRetries[$port][$kind] = compact('frame','attempt') + ['due'=>$wall+5] + ($retry ?? []);
                        } else {
                            cm_fido_kiss_log('packet_rf_beacon_refused',compact('port','kind'));
                        }
                    }
                    $sendAprs = static fn(string $frame,string $peer='',string $reference=''): bool => $transmit[$port]($frame,'aprs',$reference);
                    $aprsMessages->tick($port, $target['paclen'], $sendAprs, $wall);
                    $aprsGateway->tickRf($port, $target['paclen'], $sendAprs, $wall, $aprsCall);
                    if ($aprsNotice->tick($port, $target['paclen'], $sendAprs, $wall)) {
                        cm_fido_kiss_log('packet_aprs_mail_notice_sent', ['port' => $port]);
                    }
                }
            }
            if ($now >= $nextStatus || $stop) {
                CM_FIDO_RF_History::flush('packet');
                CM_FIDO_DB_Diagnostics::flush();
                if ($wall >= $nextCaptureRefresh) {
                    foreach ($monitors as $number => $monitor) {
                        $monitor->capture(CM_FIDO_Radio_Link_Options::configured($number, true), [$local]);
                    }
                    $nextCaptureRefresh = $wall + 10;
                }
                foreach ($monitors as $monitor) {
                    $monitor->publish();
                }
                foreach ($circuits as $number=>$circuit) {
                    $ports[$number]['beacon_backlog'] = count($mailForQueues[$number] ?? []) + count($beaconRetries[$number] ?? []);
                    $ports[$number]['links'] = $circuit['link']->kissLinkStatus();
                    $ports[$number]['fbb'] = $circuit['mail_poll']?->diagnostics();
                    $ports[$number]['netrom'] = empty($ports[$number]['listen_only']) ? $circuit['netrom']?->status() : null;
                    $ports[$number]['loop_max_ms'] = round($maxLoop,2);
                    $ports[$number]['settings_ms'] = $settingsMs;
                }
                $maxLoop = 0;
                $snapshot = [];
                foreach ($groups as $endpoint => $channels) {
                    foreach ($channels as $port) {
                        $snapshot[] = $ports[$port['portnum']] + $groupStatus[$endpoint];
                    }
                }
                usort($snapshot, static fn(array $a, array $b): int => $a['port'] <=> $b['port']);
                $statusPath = $directory . '/status.json';
                $temporary = $statusPath . '.tmp';
                $data = json_encode([
                    'updated_at' => gmdate('c'), 'running' => !$stop && $connections !== [], 'ports' => $snapshot,
                ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
                $ok = @file_put_contents($temporary, $data . "\n") === strlen($data) + 1 && @rename($temporary, $statusPath);
                if (!$ok && !$statusError) {
                    cm_fido_kiss_log('status_write_failed');
                }
                $statusError = !$ok;
                $nextStatus = $now + 1;
            }
            if (!$stop && $connections !== []) {
                usleep(20000);
            }
        } while (!$stop && $connections !== []);
    } finally {
        foreach ($connections as $connection) {
            $connection->close();
        }
        CM_FIDO_RF_History::flush('packet');
        foreach ($circuits as $circuit) {
            $circuit['link']->resetKissTransport();
            $circuit['callers']?->reset();
            $circuit['mail_poll']?->reset();
            if ($circuit['path'] !== null) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
                @unlink($circuit['path']);
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Keep KISS worker locks, native stream I/O, and atomic local state publication.
        CM_FIDO_AXIP_Application::reap(true);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the advisory worker lock by closing its local descriptor.
        fclose($lock);
        cm_fido_kiss_log('worker_stopped');
    }
}

try {
    umask(0027);
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- This variable belongs to the standalone CLI entry point.
    $options = getopt('', ['wp-path:', 'server-name:', 'state-dir:', 'help']);
    if (isset($options['help'])) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Retain the worker's existing CLI output path.
        fwrite(STDOUT, "Usage: php cm-fido-kiss-worker.php [--wp-path=PATH] [--server-name=HOST] [--state-dir=PATH]\n");
        exit(0);
    }
    cm_fido_kiss_run($options);
} catch (Throwable $error) {
    cm_fido_kiss_log('worker_error', ['error' => $error->getMessage()]);
    exit(1);
}
