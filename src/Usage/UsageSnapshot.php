<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

readonly class UsageSnapshot
{
    /** @param list<UsageTotal> $totals */
    public function __construct(private int $recordCount, private array $totals)
    {
    }

    public function getRecordCount(): int
    {
        return $this->recordCount;
    }

    /** @return list<UsageTotal> */
    public function getTotals(): array
    {
        return $this->totals;
    }

    public function get(string $name, string $unit): ?UsageTotal
    {
        foreach ($this->totals as $total) {
            if ($total->getName() === $name && $total->getUnit() === $unit) {
                return $total;
            }
        }

        return null;
    }
}
