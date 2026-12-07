<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

use InvalidArgumentException;

readonly class UsageRecord
{
    /** @var list<Measurement> */
    private array $measurements;

    /** @param list<Measurement> $measurements */
    public function __construct(
        private string $id,
        array $measurements,
        private ?string $providerId = null,
        private ?string $modelName = null,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('A usage record requires an identity.');
        }
        $keys = [];

        foreach ($measurements as $measurement) {
            if (!$measurement instanceof Measurement) {
                throw new InvalidArgumentException('Expected Measurement values.');
            }
            $key = json_encode([$measurement->name, $measurement->unit], JSON_THROW_ON_ERROR);

            if (isset($keys[$key])) {
                throw new InvalidArgumentException('Duplicate metric/unit in usage record.');
            }
            $keys[$key] = true;
        }
        $this->measurements = array_values($measurements);
    }

    public static function fromTokens(string $id, TokenUsageInterface $usage, ?string $providerId = null, ?string $modelName = null): self
    {
        return new self($id, [
            new Measurement(Measurement::INPUT, Measurement::UNIT_TOKEN, $usage->getPromptTokens()),
            new Measurement(Measurement::OUTPUT, Measurement::UNIT_TOKEN, $usage->getCompletionTokens()),
            new Measurement(Measurement::TOTAL, Measurement::UNIT_TOKEN, $usage->getTotalTokens()),
            new Measurement(Measurement::CACHED_INPUT, Measurement::UNIT_TOKEN, $usage->getCachedTokens()),
        ], $providerId, $modelName);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getProviderId(): ?string
    {
        return $this->providerId;
    }

    public function getModelName(): ?string
    {
        return $this->modelName;
    }

    /** @return list<Measurement> */
    public function getMeasurements(): array
    {
        return $this->measurements;
    }

    /** Strict comparison: an unknown value (null) is not zero, and an integer is not its float counterpart. */
    public function equals(self $other): bool
    {
        $describe = static fn (self $record): array => [
            $record::class, $record->id, $record->providerId, $record->modelName,
            array_map(
                static fn (Measurement $measurement): array => [$measurement::class, $measurement->name, $measurement->unit, $measurement->value],
                $record->measurements
            ),
        ];

        return $describe($this) === $describe($other);
    }
}
