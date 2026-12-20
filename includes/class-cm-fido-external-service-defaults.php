<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Preserve the previous implicit defaults on upgrade, not on a fresh site. */
final class CM_FIDO_External_Service_Defaults
{
    public const OPTION = 'cm_fido_external_service_defaults_v1';

    public static function initialize(): bool
    {
        $existing = get_option(self::OPTION, false);
        if ($existing !== false) {
            return in_array($existing, ['new', 'legacy'], true);
        }

        // Run before activation/init creates schema markers or schedules jobs.
        // A deactivated older installation still has these per-site records.
        $legacy = false;
        foreach ([
            'cm_fido_settings',
            'cm_fido_nodes',
            'cm_fido_packet_mail_config',
            'cm_fido_nodelist_config',
            'cm_fido_nodelist_state',
            'cm_fido_nodelist_schema',
            'cm_fido_messages_db_version',
            'cm_fido_echomail_db_version',
            'cm_fido_packet_users_db_version',
            'cm_fido_packet_mail_db_version',
            'cm_fido_backbone_na_cache',
        ] as $option) {
            if (get_option($option, false) !== false) {
                $legacy = true;
                break;
            }
        }
        if (!$legacy) {
            $legacy = (bool) (wp_next_scheduled('cm_fido_nodelist_update')
                || wp_next_scheduled('cm_fido_refresh_backbone_na'));
        }

        // Publish once. Do not replace a decision made by a concurrent bootstrap.
        add_option(self::OPTION, $legacy ? 'legacy' : 'new', '', false);
        return in_array(get_option(self::OPTION, false), ['new', 'legacy'], true);
    }

    /** Missing or unknown policy fails closed; explicit service settings take precedence. */
    public static function enabledByDefault(): int
    {
        return get_option(self::OPTION, '') === 'legacy' ? 1 : 0;
    }
}
