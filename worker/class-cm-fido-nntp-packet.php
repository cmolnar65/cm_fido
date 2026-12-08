<?php
declare(strict_types=1);

/** Read-only view of enrolled Packet bulletin areas. */
final class CM_FIDO_NNTP_Packet
{
    private string $domain;

    public function __construct(private array $areas, string $domain)
    {
        $this->domain = preg_match('/^[a-z0-9.-]+$/iD', $domain) ? strtolower($domain) : 'packet.invalid';
        $this->areas = array_values(array_unique(array_filter(array_map('intval', $areas), static fn(int $id): bool => $id > 0)));
    }

    public static function name(string $tag, int $id): string
    {
        $tag = strtolower($tag);
        return preg_match('/^[a-z0-9_+-]+(?:\.[a-z0-9_+-]+)*$/D', $tag) && !str_starts_with($tag, 'xid.')
            ? 'packet.' . $tag : 'packet.xid.' . $id;
    }

    public function messageId(int $id): string
    {
        return '<packet.' . $id . '@' . $this->domain . '>';
    }

    public function groups(): array
    {
        global $wpdb;
        if (!$this->areas || !self::enabled()) {
            return [];
        }
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $messages = CM_FIDO_Packet_Bulletins::bulletins_table();
        $ids = implode(',', $this->areas);
        $rows = $wpdb->get_results(
            "SELECT a.id,a.area_tag,a.display_name,a.created_at,a.next_message_number,COUNT(b.id) AS total,
                MIN(b.message_number) AS first_number,MAX(b.message_number) AS last_number
             FROM {$areas} a LEFT JOIN {$messages} b ON b.area_id=a.id AND b.message_type='B'
             WHERE a.id IN ({$ids}) AND a.enabled=1
             GROUP BY a.id,a.area_tag,a.display_name,a.created_at,a.next_message_number ORDER BY a.area_tag"
        );
        $groups = [];
        foreach ((array) $rows as $row) {
            $name = self::name($row->area_tag, (int) $row->id);
            $groups[$name] = [
                'id' => (int) $row->id, 'name' => $name, 'description' => (string) $row->display_name, 'created_at' => (string) $row->created_at,
                'count' => (int) $row->total, 'first' => (int) ($row->first_number ?? $row->next_message_number),
                'last' => (int) ($row->last_number ?? ((int) $row->next_message_number - 1)),
            ];
        }
        return $groups;
    }

    public function article(?int $area, string $selector, string $direction = '='): ?object
    {
        global $wpdb;
        $messages = CM_FIDO_Packet_Bulletins::bulletins_table();
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        if (!$this->areas || !self::enabled()) {
            return null;
        }
        $ids = implode(',', $this->areas);
        if ($selector !== '' && $selector[0] === '<') {
            if (!preg_match('/^<packet\.([1-9][0-9]{0,17})@' . preg_quote($this->domain, '/') . '>$/D', $selector, $found)) {
                return null;
            }
            $match = $wpdb->prepare('b.id=%d', (int) $found[1]);
        } else {
            if ($area === null || !in_array($direction, ['=', '>', '<'], true)) {
                return null;
            }
            $match = $wpdb->prepare("b.area_id=%d AND b.message_number {$direction} %d", $area, (int) $selector);
        }
        $order = $direction === '<' ? 'DESC' : 'ASC';
        return $wpdb->get_row("SELECT b.*,a.area_tag FROM {$messages} b INNER JOIN {$areas} a ON a.id=b.area_id
            WHERE b.message_type='B' AND a.enabled=1 AND a.id IN ({$ids}) AND {$match}
            ORDER BY b.message_number {$order} LIMIT 1") ?: null;
    }

    /** Page through sparse article numbers while keeping query and response buffers bounded. */
    public function range(int $area, int $start, int $end, bool $withBody): iterable
    {
        global $wpdb;
        if (!in_array($area, $this->areas, true) || !self::enabled()) {
            return;
        }
        $messages = CM_FIDO_Packet_Bulletins::bulletins_table();
        $areas = CM_FIDO_Packet_Bulletins::areas_table();
        $fields = $withBody ? 'b.id,b.area_id,b.message_number,b.from_field,b.subject,b.message_date_utc,b.received_at,b.body,a.area_tag' : 'b.message_number';
        $pageSize = $withBody ? 32 : 500;
        while ($start <= $end) {
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT {$fields} FROM {$messages} b INNER JOIN {$areas} a ON a.id=b.area_id
                 WHERE b.area_id=%d AND a.enabled=1 AND b.message_type='B' AND b.message_number BETWEEN %d AND %d
                 ORDER BY b.message_number LIMIT %d", $area, $start, $end, $pageSize
            ));
            foreach ($rows as $row) {
                yield $row;
                $start = (int) $row->message_number + 1;
            }
            if (count($rows) < $pageSize) {
                break;
            }
        }
    }

    private static function enabled(): bool
    {
        $settings = (array) get_option(CM_FIDO_Settings::OPTION_NAME, []);
        return !empty($settings['enable_packet_mail']);
    }
}
