<?php
/**
 * Packet bulletin, BID, quarantine, and deferred-message storage.
 *
 * Packet mail is stored independently from FTN netmail and echomail. This
 * class installs the schema used by the AX.25 FBB receiver and later toss
 * and display phases.
 *
 * @package CM_Fido
 */

defined('ABSPATH') || exit;

final class CM_FIDO_Packet_Bulletins
{
    private const DB_VERSION = '2';
    private const DB_VERSION_OPTION = 'cm_fido_packet_mail_db_version';

    public static function init(): void
    {
        add_action('init', [self::class, 'maybe_install'], 0);
    }

    public static function activate(): void
    {
        self::install_tables();
    }

    /** Install newly added packet-mail tables without changing existing mail data. */
    public static function maybe_install(): void
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::install_tables();
        }
    }

    public static function areas_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletin_areas';
    }

    public static function bulletins_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_bulletins';
    }

    /** Raw uncompressed FBB bulletins awaiting Step 3 validation and toss. */
    public static function incoming_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_incoming_messages';
    }

    /** One canonical BID namespace shared by bulletins and deferred P/T mail. */
    public static function bids_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_bids';
    }

    /** Private holding storage for Personal and NTS messages awaiting handlers. */
    public static function deferred_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_deferred_messages';
    }

    public static function quarantine_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_quarantine';
    }

    /** Redacted receipt and duplicate audit events, including source MAP peer. */
    public static function events_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_packet_message_events';
    }

    private static function install_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $areas = self::areas_table();
        $bulletins = self::bulletins_table();
        $incoming = self::incoming_table();
        $bids = self::bids_table();
        $deferred = self::deferred_table();
        $quarantine = self::quarantine_table();
        $events = self::events_table();

        dbDelta("CREATE TABLE {$areas} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_tag varchar(64) NOT NULL,
            display_name varchar(160) NOT NULL DEFAULT '',
            enabled tinyint(1) unsigned NOT NULL DEFAULT 1,
            next_message_number bigint(20) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_tag (area_tag),
            KEY enabled_tag (enabled,area_tag)
        ) {$collate};");

        dbDelta("CREATE TABLE {$bulletins} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            area_id bigint(20) unsigned NOT NULL,
            message_number bigint(20) unsigned NOT NULL,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL DEFAULT 'B',
            from_field varchar(128) NOT NULL DEFAULT '',
            to_area varchar(64) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            message_date varchar(64) NOT NULL DEFAULT '',
            body longtext NOT NULL,
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY area_message_number (area_id,message_number),
            UNIQUE KEY bulletin_bid (bid_key),
            KEY area_received (area_id,received_at),
            KEY area_subject (area_id,subject(100))
        ) {$collate};");

        // FBB receive stores a complete raw message here before bulletin
        // validation/area creation. The toss phase owns this queue.
        dbDelta("CREATE TABLE {$incoming} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            from_field varchar(128) NOT NULL DEFAULT '',
            to_field varchar(128) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            proposal_size bigint(20) unsigned NOT NULL DEFAULT 0,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL DEFAULT 'pending_toss',
            received_at datetime NOT NULL,
            processed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY incoming_bid (bid_key),
            KEY state_received (state,received_at),
            KEY source_received (source_map_peer,received_at)
        ) {$collate};");

        // This table arbitrates BID uniqueness across all packet message types.
        dbDelta("CREATE TABLE {$bids} (
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            storage_type varchar(16) NOT NULL,
            storage_id bigint(20) unsigned NULL,
            state varchar(24) NOT NULL DEFAULT 'stored',
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (bid_key),
            KEY state_received (state,received_at),
            KEY source_received (source_map_peer,received_at)
        ) {$collate};");

        // No portal or account delivery reads this table; handlers can claim
        // these records later without requiring the remote BBS to resend them.
        dbDelta("CREATE TABLE {$deferred} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL,
            message_type char(1) NOT NULL,
            from_field varchar(128) NOT NULL DEFAULT '',
            to_field varchar(128) NOT NULL DEFAULT '',
            at_route varchar(255) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            message_date varchar(64) NOT NULL DEFAULT '',
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            state varchar(24) NOT NULL DEFAULT 'pending',
            received_at datetime NOT NULL,
            processed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY deferred_bid (bid_key),
            KEY state_received (state,received_at),
            KEY recipient_state (to_field(64),state)
        ) {$collate};");

        dbDelta("CREATE TABLE {$quarantine} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            message_type char(1) NOT NULL DEFAULT '',
            bid varchar(64) NOT NULL DEFAULT '',
            area_tag varchar(64) NOT NULL DEFAULT '',
            reason varchar(64) NOT NULL,
            detail text NOT NULL,
            message_metadata longtext NOT NULL,
            raw_headers longtext NOT NULL,
            raw_message longblob NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            received_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY area_received (area_tag,received_at),
            KEY bid_received (bid,received_at),
            KEY source_received (source_map_peer,received_at),
            KEY reason_received (reason,received_at)
        ) {$collate};");

        // Store no message content here. This records where duplicate BIDs and
        // other receive outcomes came from for audit and troubleshooting.
        dbDelta("CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bid_key varchar(64) NOT NULL DEFAULT '',
            message_type char(1) NOT NULL DEFAULT '',
            event_type varchar(32) NOT NULL,
            source_map_peer varchar(16) NOT NULL DEFAULT '',
            source_bbs varchar(32) NOT NULL DEFAULT '',
            detail text NOT NULL,
            occurred_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY bid_occurred (bid_key,occurred_at),
            KEY source_occurred (source_map_peer,occurred_at),
            KEY event_occurred (event_type,occurred_at)
        ) {$collate};");

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }
}
