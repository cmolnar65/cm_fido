<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
    exit(1);
}

function cm_fido_js8_publish(string $path, array $data): void
{
    // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Strict CLI snapshot serialization must expose failures.
    $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Worker-owned snapshot is published locally and atomically.
    if (file_put_contents($path . '.tmp', $json) !== strlen($json)
        || !rename($path . '.tmp', $path)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish the snapshot atomically.
        throw new RuntimeException('Could not publish JS8 worker state.');
    }
}

function cm_fido_js8_run(): void
{
    require_once __DIR__ . '/wordpress-bootstrap-guard.php';
    $root = cm_fido_worker_wp_root((string) (getenv('WP_ROOT') ?: ''));
    if ($root === null) {
        throw new RuntimeException('Set WP_ROOT to the directory containing wp-load.php.');
    }
    $_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = getenv('WP_SERVER_NAME') ?: 'localhost';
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
        throw new RuntimeException('Activate Anything Goes BBS before starting the JS8 worker.');
    }
    require_once __DIR__ . '/class-cm-fido-js8-worker-state.php';
    require_once __DIR__ . '/class-cm-fido-js8-port.php';
    require_once __DIR__ . '/class-cm-fido-aprs-weather.php';
    require_once __DIR__ . '/class-cm-fido-js8net-port.php';
    require_once __DIR__ . '/class-cm-fido-file-retention.php';
    $state = CM_FIDO_KISS_Port_Settings::js8StateDirectory();
    $lock = fopen($state . '/worker.lock', 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold a local worker lock.
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not lock the JS8 worker state directory.');
    }

    $ports = [];
    $published = [];
    $monitorVersions = [];
    $valid = true;
    $publishedActivity = [];
    $publishedHearing = [];
    $publishedGroups = [];
    $packetSettings = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
    $nodeCall = strtoupper(trim((string) ($packetSettings['nodecall'] ?? '')));
    $localCall = explode('-', $nodeCall, 2)[0];
    $system = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
    foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
        if (!CM_FIDO_JS8_Worker_State::validCard($port) || empty($system['enable_packet_mail']) || empty($port['enabled'])) {
            continue;
        }
        if (($port['driver'] ?? '') === 'js8net') {
            $ports[$number] = new CM_FIDO_JS8Net_Port($port, CM_FIDO_JS8_Received::read((int) $number),
                CM_FIDO_JS8_Received::readActivity((int) $number), $localCall,
                CM_FIDO_JS8_Received::readHearing((int) $number), CM_FIDO_JS8_Groups::read((int) $number, $port, time()));
        } elseif (in_array($port['driver'] ?? '', ['js8', 'js8modem'], true)) {
            $ports[$number] = new CM_FIDO_JS8_Port($port, CM_FIDO_JS8_Received::read((int) $number),
                CM_FIDO_JS8_Received::readActivity((int) $number), $localCall, (int) $number, CM_FIDO_JS8_Received::readHearing((int) $number), CM_FIDO_JS8_Groups::read((int) $number, $port, time()));
            $ports[$number]->restoreRadioHold();
        }
    }
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $handler = static function () use (&$stop): void { $stop = true; };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }
    $nextStatus = 0;
    $nextMailMaintenance = 0;
    $nextArchiveMaintenance = 0;
    do {
        foreach ($ports as $port) {
            $port->tick(microtime(true));
        }
        $now = microtime(true);
        if ($now >= $nextStatus) {
            CM_FIDO_RF_History::flush('js8');
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current transmit settings across processes before sending.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s,%s,%s,%s)',
                $wpdb->options, CM_FIDO_Settings::OPTION_NAME, CM_FIDO_KISS_Port_Settings::OPTION_NAME,
                CM_FIDO_Packet_Mail_Settings::OPTION_NAME, CM_FIDO_APRS::OPTION_NAME, CM_FIDO_JS8_Microblog::OPTION), ARRAY_A);
            $options = array_column((array) $rows, 'option_value', 'option_name');
            $settings = maybe_unserialize($options[CM_FIDO_Settings::OPTION_NAME] ?? '');
            $cards = maybe_unserialize($options[CM_FIDO_KISS_Port_Settings::OPTION_NAME] ?? '');
            $packet = maybe_unserialize($options[CM_FIDO_Packet_Mail_Settings::OPTION_NAME] ?? '');
            $wasValid = $valid;
            $valid = empty($wpdb->last_error) && CM_FIDO_JS8_Worker_State::valid($settings, $cards, $packet);
            if ($valid !== $wasValid) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
                error_log($valid ? 'JS8 settings restored' : 'JS8 settings unavailable or invalid. Ports suspended, relay work retained.');
            }
            $saved = $valid && !empty($settings['enable_packet_mail']) ? $cards : [];
            $packet = $valid ? $packet : [];
            if ($now >= $nextMailMaintenance && array_filter($saved, static fn(array $card): bool =>
                !empty($card['enabled']) && in_array($card['driver'] ?? '', ['js8', 'js8modem'], true) && !empty($card['js8_mail']))) {
                CM_FIDO_JS8_Mail::maintain((int) $now);
                $nextMailMaintenance = $now + 30;
            }
            if ($valid && $now >= $nextArchiveMaintenance) {
                CM_FIDO_Radio_Archive::maintain(CM_FIDO_Radio_Archive::directory(), $saved, (int) $now);
                CM_FIDO_JS8_Message_Log::maintain((int)$now);
                foreach (array_keys($ports) as $number) {
                    if (!CM_FIDO_File_Retention::prune_log($state . '/mheard-port-' . (int) $number . '.jsonl',
                        (int) ($settings['log_retention_days'] ?? 0), ['received_at'], (int) $now)) {
                        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Send operational failure or recovery status to the worker journal without message content.
                        error_log('JS8 MHEARD retention failed on port ' . (int) $number);
                    }
                }
                $nextArchiveMaintenance = $now + 3600;
            }
            $manual = $valid ? CM_FIDO_RF_Beacon::take((int) $now, true) : null;
            $weather = (array) maybe_unserialize($options[CM_FIDO_APRS::OPTION_NAME] ?? '');
            $stationCall = CM_FIDO_JS8_Queries::stationCall($packet);
            $query = !$valid ? null : CM_FIDO_JS8_Queries::take((int) $now, static fn(int $number): bool =>
                !empty($saved[$number]['enabled']) && empty($saved[$number]['listen_only'])
                && ($ports[$number] ?? null) instanceof CM_FIDO_JS8_Port && $ports[$number]->canQueueStationQuery()
                && !CM_FIDO_JS8_Tx_Queue::held($number), true);
            if ($query !== null) {
                $ports[$query['port']]->queueStationQuery($query);
            }
            foreach ($ports as $number => $port) {
                $card = $saved[$number] ?? [];
                if ($port instanceof CM_FIDO_JS8Net_Port) {
                    $port->checkSettings($card, $now);
                } else {
                    if ($card !== []) {
                        $card['station_query_callsign'] = $stationCall;
                        $card['js8_station_revision'] = (int) ($packet['js8_station_revision'] ?? 0);
                        $card['weather_settings'] = $weather;
                        $card['microblog_area_enabled'] = ($options[CM_FIDO_JS8_Microblog::OPTION] ?? '') === '1';
                    }
                    $requested = ($manual['port'] ?? null) === (int) $number && $card !== []
                        && $manual['endpoint'] === CM_FIDO_RF_Beacon::endpoint($card);
                    $port->heartbeatTick((int) $now, $card, $requested, $valid ? CM_FIDO_JS8_Radio_Control::take((int) $number) : null, $valid);
                }
                $cutoff = CM_FIDO_JS8_Received::activityCutoff($card, (int) $now);
                $groups = $port->groups($cutoff, (int) $now);
                if ($groups !== ($publishedGroups[$number] ?? null)) {
                    cm_fido_js8_publish(CM_FIDO_JS8_Groups::path((int) $number), $groups);
                    $publishedGroups[$number] = $groups;
                }
                $hearing = $port->hearing($cutoff);
                if ($hearing !== ($publishedHearing[$number] ?? null)) {
                    cm_fido_js8_publish(CM_FIDO_JS8_Received::hearingPath((int) $number), $hearing);
                    $publishedHearing[$number] = $hearing;
                }
                $activity = $port->activity($cutoff);
                if (!array_key_exists($number, $publishedActivity) || $activity !== $publishedActivity[$number]) {
                    cm_fido_js8_publish(CM_FIDO_JS8_Received::activityPath((int) $number), $activity);
                    $publishedActivity[$number] = $activity;
                }
                $stations = $port->stations();
                if ($stations !== ($published[$number] ?? [])) {
                    cm_fido_js8_publish(CM_FIDO_JS8_Received::path((int) $number), $stations);
                    $published[$number] = $stations;
                }
                $monitor = $port->monitor();
                $path = CM_FIDO_KISS_Port_Status::monitorPath((int) $number, $state);
                if (CM_FIDO_JS8_Worker_State::monitorChanged($monitorVersions, (int) $number, $monitor, $path)) {
                    cm_fido_js8_publish($path, $monitor);
                }
            }
            cm_fido_js8_publish($state . '/status.json', ['updated_at' => gmdate('c'), 'running' => true, 'settings_valid' => $valid,
                'ports' => array_values(array_map(static fn(CM_FIDO_JS8_RF_Backend $port): array => $port->status(), $ports))]);
            $nextStatus = $now + 1;
        }
        usleep(20000);
    } while (!$stop && $ports !== []);
    foreach ($ports as $port) {
        $port->archiveStop(time());
    }
    CM_FIDO_RF_History::flush('js8');
    cm_fido_js8_publish($state . '/status.json', ['updated_at' => gmdate('c'), 'running' => false, 'ports' => []]);
}

try {
    umask(0027);
    cm_fido_js8_run();
} catch (Throwable $error) {
    fwrite(STDERR, 'JS8 worker: ' . $error->getMessage() . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write a CLI diagnostic.
    exit(1);
}
