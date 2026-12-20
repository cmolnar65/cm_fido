<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Preserve the previous implicit defaults on upgrade, not on a fresh site. */
final class CM_FIDO_External_Service_Defaults
{
    public const OPTION = 'cm_fido_external_service_defaults_v1';

    // Request-local fallback only for a policy successfully published/read during
    // initialization. Scope it to the current blog (including switch_to_blog()).
    private static array $confirmed = [];

    private static function valid($value): bool
    {
        return in_array($value, ['new', 'legacy'], true);
    }

    private static function refreshPolicy()
    {
        // This option is non-autoloaded. Clear its individual cache entry and
        // WordPress's negative-option cache, not the site's entire object cache.
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        return get_option(self::OPTION, false);
    }

    public static function initialize(): bool
    {
        $blog = get_current_blog_id();
        $existing = get_option(self::OPTION, false);
        if ($existing === false && isset(self::$confirmed[$blog])) {
            return true;
        }
        if ($existing === false) {
            $existing = self::refreshPolicy();
        }
        if ($existing !== false) {
            if (!self::valid($existing)) {
                return false;
            }
            self::$confirmed[$blog] = $existing;
            return true;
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

        // Recheck after inspecting legacy evidence: another request may have
        // published its marker and begun schema initialization in the meantime.
        $existing = self::refreshPolicy();
        if ($existing !== false) {
            if (!self::valid($existing)) {
                return false;
            }
            self::$confirmed[$blog] = $existing;
            return true;
        }
        $policy = $legacy ? 'legacy' : 'new';
        $saved = add_option(self::OPTION, $policy, '', false);
        $existing = get_option(self::OPTION, false);
        if ($existing === false) {
            $existing = self::refreshPolicy();
        }
        if (self::valid($existing)) {
            self::$confirmed[$blog] = $existing;
            return true;
        }
        // WordPress returns true only after a successful option write. A stale
        // negative cache/read-back must not abort initialization or change the
        // selected policy in this request. A failed write without a valid marker
        // (or a malformed marker) still fails closed and retries on the next load.
        if ($saved && $existing === false) {
            self::$confirmed[$blog] = $policy;
            return true;
        }
        return false;
    }

    /** Missing or unknown policy fails closed; explicit service settings take precedence. */
    public static function enabledByDefault(): int
    {
        $policy = get_option(self::OPTION, false);
        if ($policy === false && self::$confirmed !== []) {
            $policy = self::$confirmed[get_current_blog_id()] ?? false;
        }
        return $policy === 'legacy' ? 1 : 0;
    }
}
