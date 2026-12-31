<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Signed-in APRS dashboard, directory, packet activity, and maps. */
final class CM_FIDO_APRS_Views
{
    private const PAGE_SIZE = 40;
    private const CACHE_GROUP = 'cm_fido_aprs_view';
    private const CACHE_TTL = 10;

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/aprs/(map|stations|objects|weather|activity)/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=$matches[1]');
        CM_FIDO_BBS_URL::addRule('/aprs/stations/([A-Za-z0-9-]+)/?$', 'index.php?cm_fido_route=aprs&cm_fido_aprs_view=station&cm_fido_aprs_call=$matches[1]');
    }

    public static function query_vars(array $vars): array
    {
        return array_merge($vars, ['cm_fido_aprs_view', 'cm_fido_aprs_call']);
    }

    private static function labels(): array
    {
        return [
            'map' => __('Map', 'anything-goes-bbs'),
            'stations' => __('Stations', 'anything-goes-bbs'),
            'objects' => __('Objects', 'anything-goes-bbs'),
            'weather' => __('Weather', 'anything-goes-bbs'),
            'activity' => __('Packet activity', 'anything-goes-bbs'),
            'messages' => __('Messages', 'anything-goes-bbs'),
        ];
    }

    private static function url(string $view, string $call = ''): string
    {
        return CM_FIDO_APRS::url() . ($view === 'station' ? 'stations/' . rawurlencode($call) . '/' : $view . '/');
    }

    public static function assets(bool $map): void
    {
        wp_enqueue_style('cm-fido-aprs', CM_FIDO_URL . 'assets/cm-fido-aprs.css', ['cm-fido-netmail'],
            (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-aprs.css'));
        if (!$map) {
            return;
        }
        $leaflet = CM_FIDO_URL . 'assets/leaflet/';
        wp_enqueue_style('cm-fido-leaflet', $leaflet . 'leaflet.css', [], '1.9.4');
        wp_enqueue_script('cm-fido-leaflet', $leaflet . 'leaflet.js', [], '1.9.4', true);
        wp_enqueue_script('cm-fido-aprs-symbols', CM_FIDO_URL . 'assets/cm-fido-aprs-symbols.js', [],
            (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-aprs-symbols.js'), true);
        wp_enqueue_script('cm-fido-aprs-map', CM_FIDO_URL . 'assets/cm-fido-aprs-map.js', ['cm-fido-leaflet', 'cm-fido-aprs-symbols'],
            (string) filemtime(CM_FIDO_DIR . 'assets/cm-fido-aprs-map.js'), true);
    }

    private static function port_label(int $port): string
    {
        /* translators: Packet port number. */
        return $port === 0 ? __('APRS-IS', 'anything-goes-bbs') : sprintf(__('Port %d', 'anything-goes-bbs'), $port);
    }

    private static function date(?string $utc): string
    {
        return $utc ? get_date_from_gmt($utc, get_option('date_format') . ' ' . get_option('time_format')) : '—';
    }

    public static function station(string $call): ?object
    {
        global $wpdb;
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[1-9]|1[0-5]))?$/D', $call)) {
            return null;
        }
        $table = CM_FIDO_APRS::station_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE entity_type='station' AND source_call=%s", $table, $call)) ?: null;
    }

    public static function render(string $view, ?object $station): void
    {
        $labels = self::labels();
        $label = $view === 'station' ? ($station->source_call ?? __('Station unavailable', 'anything-goes-bbs')) : ($labels[CM_FIDO_APRS_Message_Pages::is_message_view($view) ? 'messages' : $view] ?? 'APRS');
        echo '<header class="cm-fido-mail-heading"><a class="cm-fido-mail-back" href="' .
            esc_url($view === '' ? CM_FIDO_Menu_Standard::url('radio') : CM_FIDO_APRS::url()) . '">← ' .
            esc_html($view === '' ? __('Radio Tools', 'anything-goes-bbs') : __('APRS dashboard', 'anything-goes-bbs')) . '</a><h1>' . esc_html($label) . '</h1></header>';
        echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('APRS pages', 'anything-goes-bbs') . '">';
        foreach ($labels as $key => $name) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(self::url($key)) . '"' .
                ($view === $key ? ' aria-current="page"' : '') . '>' . esc_html($name) . '</a> ';
        }
        echo '</nav>';
        if (CM_FIDO_APRS_Message_Pages::is_message_view($view)) {
            CM_FIDO_APRS_Message_Pages::render($view, (string) get_query_var('cm_fido_aprs_call'));
            return;
        }
        switch ($view) {
            case 'map':
                self::map();
                break;
            case 'station':
                if ($station) {
                    self::detail($station);
                }
                break;
            case 'activity':
                self::activity();
                break;
            case 'stations':
            case 'objects':
            case 'weather':
                self::directory($view);
                break;
        }
    }

    /** Cache shared APRS reads briefly. Local weather still comes from the file on every map request. */
    private static function cached_rows(string $key, callable $read): array
    {
        global $wpdb;
        $rows = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($rows)) {
            return $rows;
        }
        $rows = $read();
        if (is_array($rows) && $wpdb->last_error === '') {
            wp_cache_set($key, $rows, self::CACHE_GROUP, self::CACHE_TTL);
        }
        return is_array($rows) ? $rows : [];
    }

    private static function directory(string $view): void
    {
        global $wpdb;
        $table = CM_FIDO_APRS::station_table();
        $page = self::page_number();
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;
        $rows = self::cached_rows('directory:' . $view . ':' . $page, static function () use ($wpdb, $view, $table, $limit, $offset) {
            if ($view === 'weather') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
                return $wpdb->get_results($wpdb->prepare(
                    'SELECT * FROM %i WHERE weather_at IS NOT NULL AND is_active=1 ORDER BY weather_at DESC,id DESC LIMIT %d OFFSET %d',
                    $table, $limit, $offset
                ));
            }
            $kind = $view === 'objects' ? 'object' : 'station';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE entity_type=%s AND (entity_type='station' OR is_active=1)
                 ORDER BY last_heard_at DESC,id DESC LIMIT %d OFFSET %d",
                $table, $kind, $limit, $offset
            ));
        });
        if (!$rows) {
            echo '<p>' . esc_html__('No records on this page.', 'anything-goes-bbs') . '</p>';
        }
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            echo '<article class="cm-fido-message-view"><h2>';
            if ($row->entity_type === 'station') {
                echo '<a href="' . esc_url(self::url('station', $row->source_call)) . '">' . esc_html($row->source_call) . '</a>';
            } else {
                echo esc_html($row->object_name . ' · ' . $row->source_call);
            }
            echo '</h2>';
            self::summary($row);
            if ($view === 'weather') {
                self::weather($row);
            }
            echo '</article>';
        }
        self::pagination(self::url($view), $page, count($rows));
    }

    private static function summary(object $row): void
    {
        /* translators: 1: last-heard time. 2: receive port label. */
        echo '<p>' . esc_html(sprintf(__('Last heard %1$s · %2$s', 'anything-goes-bbs'), self::date($row->last_heard_at), self::port_label((int) $row->last_port))) . '</p>';
        if ($row->latitude !== null && $row->longitude !== null) {
            /* translators: 1: latitude. 2: longitude. 3: APRS symbol pair. */
            echo '<p>' . esc_html(sprintf(__('Position %1$s, %2$s · Symbol %3$s', 'anything-goes-bbs'),
                $row->latitude, $row->longitude, $row->symbol_table . $row->symbol_code)) . '</p>';
        }
    }

    private static function weather_readings(mixed $weather): array
    {
        if (!is_array($weather) || !$weather) {
            return [];
        }
        $labels = [
            'temperature_f' => __('Temperature (°F)', 'anything-goes-bbs'), 'humidity_pct' => __('Humidity (%)', 'anything-goes-bbs'),
            'wind_direction_deg' => __('Wind direction (°)', 'anything-goes-bbs'), 'wind_speed_mph' => __('Wind (mph)', 'anything-goes-bbs'),
            'wind_gust_mph' => __('Gust (mph)', 'anything-goes-bbs'), 'pressure_hpa' => __('Pressure (hPa)', 'anything-goes-bbs'),
            'rain_hour_in' => __('Rain, last hour (in)', 'anything-goes-bbs'), 'rain_24h_in' => __('Rain, last 24 hours (in)', 'anything-goes-bbs'),
            'rain_since_midnight_in' => __('Rain since midnight (in)', 'anything-goes-bbs'),
        ];
        $readings = [];
        foreach ($labels as $field => $label) {
            if (isset($weather[$field]) && is_numeric($weather[$field])) {
                $readings[$label] = (string) $weather[$field];
            }
        }
        return $readings;
    }

    private static function weather(object $row): void
    {
        $readings = self::weather_readings(json_decode((string) $row->weather_json, true));
        if (!$readings) {
            return;
        }
        /* translators: Time the weather report was received. */
        echo '<p>' . esc_html(sprintf(__('Weather received %s', 'anything-goes-bbs'), self::date($row->weather_at))) . '</p><dl class="cm-fido-aprs-weather">';
        foreach ($readings as $label => $value) {
            echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd></div>';
        }
        echo '</dl>';
    }

    private static function detail(object $station): void
    {
        global $wpdb;
        $table = CM_FIDO_APRS::packet_table();
        self::summary($station);
        if ($station->status_text !== null && $station->status_text !== '') {
            echo '<p>' . esc_html($station->status_text) . '</p>';
        }
        if ($station->comment !== null && $station->comment !== '') {
            echo '<p>' . esc_html($station->comment) . '</p>';
        }
        self::weather($station);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $history = $wpdb->get_results($wpdb->prepare(
            "SELECT latitude,longitude FROM %i WHERE entity_id=%d AND is_duplicate=0
            AND latitude IS NOT NULL AND longitude IS NOT NULL ORDER BY received_at DESC,id DESC LIMIT 100",
            $table, $station->id
        )) ?: [];
        $trail = array_map(static fn(object $row): array => [(float) $row->latitude, (float) $row->longitude], array_reverse($history));
        self::map_element($station->latitude === null || $station->longitude === null ? [] : [self::marker($station)], $trail);
        echo '<h2>' . esc_html__('Recent packets', 'anything-goes-bbs') . '</h2>';
        self::activity((int) $station->id);
    }

    private static function marker(object $row): array
    {
        $port = (int) $row->last_port;
        $weather = self::weather_readings(json_decode((string) $row->weather_json, true));
        /* translators: 1: latitude. 2: longitude. */
        $details = [sprintf(__('Position %1$s, %2$s', 'anything-goes-bbs'), $row->latitude, $row->longitude)];
        foreach ([$row->status_text, $row->comment] as $text) {
            if ($text !== null && $text !== '') {
                $details[] = $text;
            }
        }
        return [
            'point' => [(float) $row->latitude, (float) $row->longitude],
            'label' => $row->entity_type === 'object' ? $row->object_name . ' · ' . $row->source_call : $row->source_call,
            /* translators: 1: last-heard time. 2: receive port label. */
            'heard' => sprintf(__('Last heard %1$s · %2$s', 'anything-goes-bbs'), self::date($row->last_heard_at), self::port_label((int) $row->last_port)),
            'port' => $port,
            'portLabel' => self::port_label($port),
            'details' => $details,
            'symbol' => $row->symbol_table . $row->symbol_code,
            'weather' => $weather,
            /* translators: Time the weather report was received. */
            'weatherHeard' => $weather ? sprintf(__('Weather received %s', 'anything-goes-bbs'), self::date($row->weather_at)) : '',
            'url' => $row->entity_type === 'station' ? self::url('station', $row->source_call) : self::url('objects'),
        ];
    }

    private static function local_marker(): ?array
    {
        $settings = CM_FIDO_APRS::settings();
        $weatherEnabled = !empty($settings['is_weather_enabled']);
        if (empty($settings['is_enabled']) || (!$weatherEnabled && empty($settings['is_beacon_enabled']))) {
            return null;
        }
        require_once CM_FIDO_DIR . 'worker/class-cm-fido-aprs-weather.php';
        $packet = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $call = CM_FIDO_APRS_Transmit::call($settings['callsign'] ?: (string) ($packet['nodecall'] ?? ''));
        $prefix = $weatherEnabled ? 'weather_' : 'beacon_';
        $lat = (string) $settings[$prefix . 'latitude'];
        $lon = (string) $settings[$prefix . 'longitude'];
        if ($call === '' || CM_FIDO_APRS_Transmit::coordinate($lat, 90, 'N', 'S') === null
            || CM_FIDO_APRS_Transmit::coordinate($lon, 180, 'E', 'W') === null) {
            return null;
        }

        $weather = [];
        $weatherTime = '';
        if ($weatherEnabled) {
            $reader = new CM_FIDO_APRS_Weather($call, $settings, []);
            $interval = min(1440, max(5, (int) $settings['is_weather_interval'])) * 60;
            $observation = $reader->observation(time(), $interval);
            if ($observation !== null) {
                $weather = self::weather_readings($observation['weather']);
                /* translators: Weather observation time. */
                $weatherTime = sprintf(__('Weather observed %s', 'anything-goes-bbs'),
                    self::date(gmdate('Y-m-d H:i:s', $observation['time'])));
            }
        }

        /* translators: 1: latitude. 2: longitude. */
        $details = [sprintf(__('Position %1$s, %2$s', 'anything-goes-bbs'), $lat, $lon)];
        if (!empty($settings['is_beacon_enabled']) && $settings['beacon_comment'] !== '') {
            $details[] = $settings['beacon_comment'];
        }
        return [
            'point' => [(float) $lat, (float) $lon],
            'label' => $call,
            'heard' => __('Local station · APRS-IS', 'anything-goes-bbs'),
            'port' => 0,
            'portLabel' => self::port_label(0),
            'details' => $details,
            'symbol' => $weatherEnabled ? '/_' : $settings['beacon_symbol'],
            'weather' => $weather,
            'weatherHeard' => $weatherTime,
            'url' => 'https://aprs.fi/#!call=' . rawurlencode($call),
        ];
    }

    private static function map(): void
    {
        global $wpdb;
        $table = CM_FIDO_APRS::station_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $rows = self::cached_rows('map', static fn() => $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE is_active=1 AND latitude IS NOT NULL AND longitude IS NOT NULL
             ORDER BY last_heard_at DESC,id DESC LIMIT 500',
            $table
        )));
        $local = self::local_marker();
        $markers = $local === null ? [] : [$local];
        foreach ($rows as $row) {
            if ($local !== null && $row->entity_type === 'station' && $row->source_call === $local['label']) {
                continue;
            }
            $markers[] = self::marker($row);
        }
        self::map_element($markers, []);
    }

    private static function map_element(array $markers, array $trail): void
    {
        if (!$markers && !$trail) {
            echo '<p>' . esc_html__('No positions have been received.', 'anything-goes-bbs') . '</p>';
            return;
        }
        echo '<div class="cm-fido-aprs-map" data-aprs-map="' . esc_attr(wp_json_encode([
            'markers' => $markers, 'trail' => $trail,
            'symbolLabel' => __('Symbol', 'anything-goes-bbs'),
            'weatherLegend' => __('w = Weather report', 'anything-goes-bbs'),
        ], JSON_INVALID_UTF8_SUBSTITUTE)) .
            '" aria-label="' . esc_attr__('APRS map', 'anything-goes-bbs') . '"></div>';
    }

    private static function activity(int $entity = 0): void
    {
        global $wpdb;
        $table = CM_FIDO_APRS::packet_table();
        $page = self::page_number();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read or change current plugin state without caching across requests or workers.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT source_call,destination_call,digipeater_path,port,packet_type,raw_payload,is_duplicate,received_at
             FROM %i WHERE (%d = 0 OR entity_id = %d) ORDER BY received_at DESC,id DESC LIMIT %d OFFSET %d",
            $table, $entity, $entity, self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE
        )) ?: [];
        if (!$rows) {
            echo '<p>' . esc_html__('No packets on this page.', 'anything-goes-bbs') . '</p>';
        }
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            echo '<article class="cm-fido-message-view"><h3>' . esc_html($row->source_call . ' → ' . $row->destination_call) . '</h3><p>' .
                /* translators: 1: packet reception time. 2: receive port label. 3: packet type. */
                esc_html(sprintf(__('%1$s · %2$s · %3$s', 'anything-goes-bbs'), self::date($row->received_at), self::port_label((int) $row->port), $row->packet_type)) .
                (!empty($row->is_duplicate) ? ' · ' . esc_html__('Duplicate reception', 'anything-goes-bbs') : '') . '</p>';
            if ($row->digipeater_path !== '') {
                echo '<p>' . esc_html($row->digipeater_path) . '</p>';
            }
            echo '<pre class="cm-fido-aprs-packet">' . esc_html(preg_replace('/[^\x20-\x7e]/', '.', $row->raw_payload)) . '</pre></article>';
        }
        self::pagination($entity > 0 ? self::url('station', strtoupper((string) get_query_var('cm_fido_aprs_call'))) : self::url('activity'), $page, count($rows));
    }

    private static function page_number(): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination performs no action.
        $page = is_string($_GET['aprs_page'] ?? null) ? absint(wp_unslash($_GET['aprs_page'])) : 1;
        return min(2000, max(1, $page));
    }

    private static function pagination(string $url, int $page, int $count): void
    {
        if ($page <= 1 && $count <= self::PAGE_SIZE) {
            return;
        }
        echo '<nav class="cm-fido-mail-pagination" aria-label="' . esc_attr__('APRS results pages', 'anything-goes-bbs') . '">';
        if ($page > 1) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('aprs_page', $page - 1, $url)) . '">' . esc_html__('Newer', 'anything-goes-bbs') . '</a> ';
        }
        if ($count > self::PAGE_SIZE && $page < 2000) {
            echo '<a class="cm-fido-mail-button" href="' . esc_url(add_query_arg('aprs_page', $page + 1, $url)) . '">' . esc_html__('Older', 'anything-goes-bbs') . '</a>';
        }
        echo '</nav>';
    }
}
