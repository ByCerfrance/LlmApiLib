<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

readonly class UsageTotal
{
    public function __construct(
        private string $name,
        private string $unit,
        private int|float $knownValue = 0,
        private int $unknownCount = 0,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getUnit(): string
    {
        return $this->unit;
    }

    /** Sum of the known values; getValue() is null as soon as one value is unknown. */
    public function getKnownValue(): int|float
    {
        return $this->knownValue;
    }

    /** Number of records whose value for this measurement is unknown. */
    public function getUnknownCount(): int
    {
        return $this->unknownCount;
    }

    public function getValue(): int|float|null
    {
        return $this->unknownCount === 0 ? $this->knownValue : null;
    }
}
