<?php
declare(strict_types=1);
defined('ABSPATH') || exit;

/** Administrator download assembled from explicit, nonsecret fields only. */
final class CM_FIDO_Support_Bundle
{
    private const ACTION = 'cm_fido_download_support_bundle';

    public static function init(): void
    {
        add_action('admin_post_'.self::ACTION,[self::class,'download']);
    }

    public static function safeConfiguration(array $station, array $packet, array $ports): array
    {
        $pick = static function (array $source,array $keys): array {
            $out = [];
            foreach ($keys as $key) {
                if (isset($source[$key]) && (is_scalar($source[$key]) || $source[$key]===null)) {
                    $out[$key] = is_string($source[$key]) ? mb_substr($source[$key],0,160) : $source[$key];
                }
            }
            return $out;
        };
        $radios = [];
        foreach ($ports as $number=>$port) {
            if (!is_array($port)) continue;
            $radios[] = ['port'=>(int)$number] + $pick($port,['driver','enabled','listen_only']);
        }
        return [
            'station'=>$pick($station,['bbs_name','primary_aka','location_city','location_state','location_country','enable_packet_mail']),
            'packet'=>$pick($packet,['nodecall','nodealias','chat_enabled','convers_enabled']),
            'radio_ports'=>$radios,
            'note'=>'Endpoints, users, credentials, message bodies and private logs are excluded.',
        ];
    }

    public static function files(): array
    {
        require_once __DIR__.'/class-cm-fido-worker-status.php';
        require_once __DIR__.'/class-cm-fido-delivery-overview.php';
        require_once __DIR__.'/class-cm-fido-config-checks.php';
        require_once __DIR__.'/class-cm-fido-station-health.php';
        $station = (array)get_option(CM_FIDO_Settings::OPTION_NAME,[]);
        $packet = (array)get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME,[]);
        $summary = [
            'generated_utc'=>gmdate('c'),
            'plugin_version'=>CM_FIDO_VERSION,
            'plugin_build'=>CM_FIDO_Build::display(),
            'wordpress_version'=>get_bloginfo('version'),
            'php_version'=>PHP_VERSION,
        ];
        $workers = CM_FIDO_Worker_Status::service_states();
        $queues = CM_FIDO_Delivery_Overview::snapshot();
        $checks = CM_FIDO_Config_Checks::current();
        $health = CM_FIDO_Station_Health::assess($workers,CM_FIDO_KISS_Port_Settings::ports(),
            CM_FIDO_KISS_Port_Settings::liveStatus(),(array)get_option('cm_fido_packet_forwarding_status',[]),
            CM_FIDO_Delivery_Overview::totals($queues),time(),(array)get_option('cm_fido_isp_worker_status',[]));
        $json = static fn(array $data): string => wp_json_encode($data,JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        return [
            'README.txt'=>"Anything Goes BBS support bundle\nGenerated for an administrator. Review before sharing.\nIncludes version and build identifiers, a limited station and port summary, service states, aggregate delivery counts and configuration check findings.\nExcludes credentials, tokens, host endpoints, private logs, message bodies and individual mail records.\nUnavailable status means this host could not read that source.\n",
            'manifest.json'=>$json($summary),
            'configuration.json'=>$json(self::safeConfiguration($station,$packet,CM_FIDO_KISS_Port_Settings::ports())),
            'workers.json'=>$json(['services'=>$workers,'health'=>$health]),
            'queues.json'=>$json(['transports'=>array_map(static fn($row)=>['groups'=>$row['groups'],'unavailable'=>$row['unavailable']], $queues)]),
            'diagnostics.json'=>$json(['configuration_checks'=>$checks]),
        ];
    }

    public static function create(array $files): string
    {
        require_once ABSPATH.'wp-admin/includes/class-pclzip.php';
        foreach ($files as $name=>$content) {
            if (!preg_match('/^[A-Za-z0-9_-]+\.(?:json|txt)$/D',$name) || !is_string($content)) {
                throw new RuntimeException('Invalid support bundle entry.');
            }
        }
        $directory = sys_get_temp_dir().'/cm-fido-support-'.bin2hex(random_bytes(8));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create local staging with owner-only access in the same operation.
        if (!mkdir($directory,0700)) throw new RuntimeException('Cannot create temporary bundle directory.');
        $archive = false;
        try {
            foreach ($files as $name=>$content) {
                if (file_put_contents($directory.'/'.$name,$content)===false) {
                    throw new RuntimeException('Cannot write support bundle content.');
                }
            }
            // tempnam creates the archive with mode 0600 before PclZip writes any data.
            $archive = tempnam(sys_get_temp_dir(),'cm-fido-support-');
            if ($archive===false) throw new RuntimeException('Cannot reserve a private support archive.');
            $zip = new PclZip($archive);
            if ($zip->create(array_map(static fn($name)=>$directory.'/'.$name,array_keys($files)),
                PCLZIP_OPT_REMOVE_PATH,$directory)===0) {
                throw new RuntimeException('Cannot create a private support archive.');
            }
        } catch (Throwable $e) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the local archive created by this request without download or filesystem filters.
            if ($archive!==false) unlink($archive);
            throw $e;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only validated names in this request's private staging directory.
            foreach (array_keys($files) as $name) if (is_file($directory.'/'.$name)) unlink($directory.'/'.$name);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty local staging directory owned by this request.
            rmdir($directory);
        }
        return $archive;
    }

    public static function download(): void
    {
        if (!current_user_can('manage_options')) wp_die('Access denied.', '', ['response'=>403]);
        check_admin_referer(self::ACTION);
        $archive = self::create(self::files());
        try {
            nocache_headers();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="anything-goes-bbs-support-'.gmdate('Ymd-His').'.zip"');
            header('Content-Length: '.filesize($archive));
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream the authorized local ZIP verbatim without buffering the archive.
            readfile($archive);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the private temporary archive even when streaming fails.
            unlink($archive);
        }
        exit;
    }

    public static function render(): void
    {
        echo '<h2 id="bbs-support-bundle">Support bundle</h2><p>Download a sanitized ZIP containing build identifiers, limited configuration, service states, aggregate queue counts and configuration findings. It excludes credentials, endpoints, logs and message bodies. Review the archive before sharing it.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'
            .'<input type="hidden" name="action" value="'.esc_attr(self::ACTION).'">';
        wp_nonce_field(self::ACTION);
        echo '<button class="button" type="submit">Download support bundle</button></form>';
    }
}
