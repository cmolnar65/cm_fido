<?php
declare(strict_types=1);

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

    public function messageId(int $id): string
    {
        return $this->sources['packet']->messageId($id);
    }
}
