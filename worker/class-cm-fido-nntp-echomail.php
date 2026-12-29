<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

require_once __DIR__ . '/class-cm-fido-nntp-packet.php';

/** Published echomail with native area numbers and FTN reply relationships. */
final class CM_FIDO_NNTP_Echomail extends CM_FIDO_NNTP_Packet
{
    public static function name(string $tag, int $id): string
    {
        return self::groupName('fidonet', $tag, $id);
    }

    protected function areaTable(): string
    {
        return CM_FIDO_EchoMail::areas_table();
    }

    protected function messageTable(): string
    {
        return CM_FIDO_EchoMail::messages_table();
    }

    protected function areaVisibility(int $user): string
    {
        return CM_FIDO_EchoMail::has_sysop_access($user) ? 'a.enabled=1' : 'a.enabled=1 AND a.sysop_only=0';
    }

    protected function visible(): string
    {
        return "b.status='published' AND b.message_number IS NOT NULL";
    }

    protected function overviewFields(): string
    {
        return 'b.id,b.area_id,b.message_number,b.parent_id,b.reply_msgid,b.dedupe_key,b.author_name,b.subject,b.created_at,b.body,a.area_tag';
    }

    protected function enabled(): bool
    {
        return true;
    }

    protected function findMessageId(string $selector): ?string
    {
        global $wpdb;
        return preg_match('/^<fidonet\\.([a-f0-9]{64})@' . preg_quote($this->domain, '/') . '>$/D', $selector, $found)
            ? $wpdb->prepare('b.dedupe_key=%s', $found[1]) : null;
    }

    private function echoId(string $dedupeKey): string
    {
        return '<fidonet.' . $dedupeKey . '@' . $this->domain . '>';
    }

    protected function decorate(object $row): object
    {
        $row->nntp_id = $this->echoId($row->dedupe_key);
        $row->nntp_group = self::name($row->area_tag, (int) $row->area_id);
        $row->nntp_references = $this->references($row);
        $row->from_field = (string) $row->author_name;
        $row->received_at = (string) $row->created_at;
        $row->message_date_utc = null;
        $row->nntp_author = (string) $row->author_name;
        return $row;
    }

    private function references(object $row): array
    {
        global $wpdb;
        $table = $this->messageTable();
        $area = (int) $row->area_id;
        $references = [];
        $seen = [(int) $row->id => true];
        for ($depth = 0; $depth < 8; ++$depth) {
            $parentId = (int) ($row->parent_id ?? 0);
            $reply = (string) ($row->reply_msgid ?? '');
            if (!$parentId && $reply === '') {
                break;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
            $parent = $parentId ? $wpdb->get_row($wpdb->prepare(
                "SELECT id,parent_id,reply_msgid,dedupe_key FROM %i WHERE area_id=%d AND id=%d
                 AND status='published' AND message_number IS NOT NULL", $table, $area, $parentId
            )) : null;
            if (!$parent && $reply !== '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Read live worker state and apply queue changes without an object cache. Use the prepared plugin query against current database state.
                $parent = $wpdb->get_row($wpdb->prepare(
                    "SELECT id,parent_id,reply_msgid,dedupe_key FROM %i WHERE area_id=%d AND msgid=%s
                     AND status='published' AND message_number IS NOT NULL ORDER BY id LIMIT 1", $table, $area, $reply
                ));
            }
            if (!$parent || isset($seen[(int) $parent->id])) {
                break;
            }
            $seen[(int) $parent->id] = true;
            $references[] = $this->echoId($parent->dedupe_key);
            $row = $parent;
        }
        return array_reverse($references);
    }
}
