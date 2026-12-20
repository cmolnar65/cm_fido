<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** Dispatch numbered and globally addressed articles to their own message store. */
final class CM_FIDO_NNTP_Catalog
{
    public function __construct(private array $sources)
    {
    }

    public function groups(): array
    {
        $groups = [];
        foreach ($this->sources as $network => $source) {
            foreach ($source->groups() as $name => $group) {
                $groups[$name] = $group + ['network' => $network];
            }
        }
        return $groups;
    }

    public function article(?int $area, string $selector, string $direction = '=', string $network = 'packet'): ?object
    {
        if (preg_match('/^<(packet|fidonet)\./D', $selector, $match)) {
            $network = $match[1];
            $area = null;
        }
        return isset($this->sources[$network]) ? $this->sources[$network]->article($area, $selector, $direction) : null;
    }

    public function range(int $area, int $start, int $end, bool $withBody, string $network = 'packet'): iterable
    {
        return isset($this->sources[$network]) ? $this->sources[$network]->range($area, $start, $end, $withBody) : [];
    }

    public function postingAvailable(): bool
    {
        foreach ($this->groups() as $group) {
            if (($group['read_only'] ?? true) === false) {
                return true;
            }
        }
        return false;
    }

    public function post(int $user, string $groupName, string $subject, string $body, array $references): bool
    {
        $group = $this->groups()[$groupName] ?? null;
        if (!$group || ($group['read_only'] ?? true) !== false || $user < 1 || !user_can($user, 'read')) {
            return false;
        }
        if ($group['network'] === 'packet') {
            return !is_wp_error(CM_FIDO_Packet_Bulletins::submit_bulletin($user, $group['tag'], '', $subject, $body));
        }
        $parentId = 0;
        foreach (array_reverse($references) as $reference) {
            if (!str_starts_with($reference, '<fidonet.')) {
                continue;
            }
            $parent = $this->sources['fidonet']->article(null, $reference);
            if ($parent && (int) $parent->area_id === (int) $group['id']) {
                $parentId = (int) $parent->id;
                break;
            }
        }
        return !is_wp_error(CM_FIDO_EchoMail::nntp_submit($user, (int) $group['id'], $subject, $body, $parentId));
    }

    public function messageId(int $id): string
    {
        return $this->sources['packet']->messageId($id);
    }
}
