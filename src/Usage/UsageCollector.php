<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use InvalidArgumentException;
use WeakMap;

/** Mutable ingestion boundary with immutable snapshots and optional retained detail. */
class UsageCollector
{
    /** @var list<UsageRecord> Ingested records, in order. */
    private array $entries = [];
    /** @var array<string, UsageRecord> Distinct records by identity. */
    private array $records = [];
    private UsageAccumulator $compact;
    /** @var array<string, UsageBoundary> Distinct accounting boundaries of accepted records. */
    private array $boundaries = [];
    /** @var WeakMap<ChatResultInterface, bool> */
    private WeakMap $seenTurns;

    public function __construct(private readonly bool $retainDetails = true)
    {
        $this->compact = new UsageAccumulator();
        $this->seenTurns = new WeakMap();
    }

    public function add(UsageRecord $record, UsageBoundary $boundary = UsageBoundary::PROVIDER): void
    {
        $compatible = match ($boundary) {
            UsageBoundary::IMAGE => [UsageBoundary::IMAGE, UsageBoundary::CHAT, UsageBoundary::PROVIDER],
            UsageBoundary::CHAT, UsageBoundary::PROVIDER => [$boundary, UsageBoundary::IMAGE],
        };

        foreach ($this->boundaries as $existing) {
            if (!in_array($existing, $compatible, true)) {
                throw new InvalidArgumentException(sprintf('Cannot mix "%s" and "%s" accounting in one collector.', $existing->value, $boundary->value));
            }
        }

        if ($this->retainDetails) {
            $known = $this->records[$record->getId()] ?? null;

            if ($known !== null && !$known->equals($record)) {
                throw new InvalidArgumentException('A usage identity cannot describe different consumption.');
            }
            $this->records[$record->getId()] = $record;
            $this->entries[] = $record;
        } else {
            $this->compact->add($record);
        }
        $this->boundaries[$boundary->value] = $boundary;
    }

    public function addTurn(ChatResultInterface $turn): void
    {
        if (isset($this->seenTurns[$turn])) {
            return;
        }
        $this->add(UsageRecord::fromTokens(bin2hex(random_bytes(16)), $turn->getUsage(), $turn->getProviderId(), $turn->getModelName()), UsageBoundary::CHAT);
        $this->seenTurns[$turn] = true;
    }

    public function snapshot(): UsageSnapshot
    {
        if (!$this->retainDetails) {
            return $this->compact->snapshot();
        }
        $accumulator = new UsageAccumulator();

        foreach ($this->records as $record) {
            $accumulator->add($record);
        }

        return $accumulator->snapshot();
    }

    public function getDetails(): ?UsageComposite
    {
        return $this->retainDetails ? new UsageComposite(...$this->entries) : null;
    }
}
