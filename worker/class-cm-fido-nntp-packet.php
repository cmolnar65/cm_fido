<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Read-only view of enrolled Packet bulletin areas. */
class CM_FIDO_NNTP_Packet
{
    protected string $domain;

    public function __construct(private array $areas, string $domain, private bool $exclude = false, private array $readOnly = [])
    {
        $this->domain = preg_match('/^[a-z0-9.-]+$/iD', $domain) ? strtolower($domain) : 'packet.invalid';
        $this->areas = array_values(array_unique(array_filter(array_map('intval', $areas), static fn(int $id): bool => $id > 0)));
    }

    public static function name(string $tag, int $id): string
    {
        return self::groupName('packet', $tag, $id);
    }

    protected static function groupName(string $network, string $tag, int $id): string
    {
        $tag = strtolower($tag);
        return preg_match('/^[a-z0-9_+-]+(?:\.[a-z0-9_+-]+)*$/D', $tag) && !str_starts_with($tag, 'xid.')
            ? $network . '.' . $tag : $network . '.xid.' . $id;
    }

    public function messageId(int $id): string
    {
        return '<packet.' . $id . '@' . $this->domain . '>';
    }

    public function groups(int $user = 0): array
    {
        global $wpdb;
        if ((!$this->areas && !$this->exclude) || !$this->enabled()) {
            return [];
        }
        $areas = $this->areaTable();
        $messages = $this->messageTable();
        $allowed = $this->areaCondition();
        $areaVisibility = $this->areaVisibility($user);
        $visible = $this->visible();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
            $wpdb->prepare("SELECT a.id,a.area_tag,a.display_name,a.created_at,a.next_message_number,COUNT(b.id) AS total,
                MIN(b.message_number) AS first_number,MAX(b.message_number) AS last_number
             FROM %i a LEFT JOIN %i b ON b.area_id=a.id AND {$visible}
             WHERE {$allowed} AND {$areaVisibility}
             GROUP BY a.id,a.area_tag,a.display_name,a.created_at,a.next_message_number ORDER BY a.area_tag", $areas, $messages)
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        );
        $groups = [];
        foreach ((array) $rows as $row) {
            $name = static::name($row->area_tag, (int) $row->id);
            $groups[$name] = [
                'id' => (int) $row->id, 'name' => $name, 'tag' => $row->area_tag,
                'read_only' => in_array((int) $row->id, $this->readOnly, true), 'description' => (string) $row->display_name, 'created_at' => (string) $row->created_at,
                'count' => (int) $row->total, 'first' => (int) ($row->first_number ?? $row->next_message_number),
                'last' => (int) ($row->last_number ?? ((int) $row->next_message_number - 1)),
            ];
        }
        return $groups;
    }

    public function article(?int $area, string $selector, string $direction = '=', int $user = 0): ?object
    {
        global $wpdb;
        $messages = $this->messageTable();
        $areas = $this->areaTable();
        if ((!$this->areas && !$this->exclude) || !$this->enabled()) {
            return null;
        }
        $allowed = $this->areaCondition();
        $areaVisibility = $this->areaVisibility($user);
        $visible = $this->visible();
        if ($selector !== '' && $selector[0] === '<') {
            $match = $this->findMessageId($selector);
            if ($match === null) {
                return null;
            }
        } else {
            if ($area === null || !in_array($direction, ['=', '>', '<'], true)) {
                return null;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direction is a fixed comparison operator selected by the command.
            $match = $wpdb->prepare("b.area_id=%d AND b.message_number {$direction} %d", $area, (int) $selector);
        }
        $order = $direction === '<' ? 'DESC' : 'ASC';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only fixed SQL clauses, prepared predicates or bounded numeric lists are composed here.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $row = $wpdb->get_row($wpdb->prepare("SELECT b.*,a.area_tag FROM %i b INNER JOIN %i a ON a.id=b.area_id
            WHERE {$visible} AND {$areaVisibility} AND {$allowed} AND {$match}
            ORDER BY b.message_number {$order} LIMIT 1", $messages, $areas));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $row ? $this->decorate($row) : null;
    }

    /** Page through sparse article numbers while keeping query and response buffers bounded. */
    public function range(int $area, int $start, int $end, bool $withBody, int $user = 0): iterable
    {
        global $wpdb;
        if (in_array($area, $this->areas, true) === $this->exclude || !$this->enabled()) {
            return;
        }
        $messages = $this->messageTable();
        $areas = $this->areaTable();
        $fields = $withBody ? $this->overviewFields() : 'b.message_number';
        $visible = $this->visible();
        $areaVisibility = $this->areaVisibility($user);
        $pageSize = $withBody ? 32 : 500;
        while ($start <= $end) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compose only fixed SQL clauses, prepared predicates and bounded numeric port lists.
                "SELECT {$fields} FROM %i b INNER JOIN %i a ON a.id=b.area_id
                 WHERE b.area_id=%d AND {$areaVisibility} AND {$visible} AND b.message_number BETWEEN %d AND %d
                 ORDER BY b.message_number LIMIT %d", $messages, $areas, $area, $start, $end, $pageSize
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ));
            foreach ($rows as $row) {
                yield $withBody ? $this->decorate($row) : $row;
                $start = (int) $row->message_number + 1;
            }
            if (count($rows) < $pageSize) {
                break;
            }
        }
    }

    private function areaCondition(): string
    {
        if (!$this->areas) {
            return $this->exclude ? '1=1' : '1=0';
        }
        return 'a.id ' . ($this->exclude ? 'NOT IN' : 'IN') . ' (' . implode(',', $this->areas) . ')';
    }

    protected function areaTable(): string
    {
        return CM_FIDO_Packet_Bulletins::areas_table();
    }

    protected function areaVisibility(int $user): string
    {
        return 'a.enabled=1';
    }

    protected function messageTable(): string
    {
        return CM_FIDO_Packet_Bulletins::bulletins_table();
    }

    protected function visible(): string
    {
        return "b.message_type='B'";
    }

    protected function overviewFields(): string
    {
        return 'b.id,b.area_id,b.message_number,b.from_field,b.subject,b.message_date_utc,b.received_at,b.body,a.area_tag';
    }

    protected function findMessageId(string $selector): ?string
    {
        global $wpdb;
        return preg_match('/^<packet\.([1-9][0-9]{0,17})@' . preg_quote($this->domain, '/') . '>$/D', $selector, $found)
            ? $wpdb->prepare('b.id=%d', (int) $found[1]) : null;
    }

    protected function decorate(object $row): object
    {
        return $row;
    }

    protected function enabled(): bool
    {
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($settings['enable_packet_mail']);
    }
}
