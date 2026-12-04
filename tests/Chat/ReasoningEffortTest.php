<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat;

use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReasoningEffort::class)]
class ReasoningEffortTest extends TestCase
{
    public function testValues(): void
    {
        $this->assertSame('none', ReasoningEffort::NONE->value);
        $this->assertSame('minimal', ReasoningEffort::MINIMAL->value);
        $this->assertSame('low', ReasoningEffort::LOW->value);
        $this->assertSame('medium', ReasoningEffort::MEDIUM->value);
        $this->assertSame('high', ReasoningEffort::HIGH->value);
        $this->assertSame('xhigh', ReasoningEffort::XHIGH->value);
    }

    public function testFromString(): void
    {
        $this->assertSame(ReasoningEffort::NONE, ReasoningEffort::from('none'));
        $this->assertSame(ReasoningEffort::MINIMAL, ReasoningEffort::from('minimal'));
        $this->assertSame(ReasoningEffort::LOW, ReasoningEffort::from('low'));
        $this->assertSame(ReasoningEffort::MEDIUM, ReasoningEffort::from('medium'));
        $this->assertSame(ReasoningEffort::HIGH, ReasoningEffort::from('high'));
        $this->assertSame(ReasoningEffort::XHIGH, ReasoningEffort::from('xhigh'));
    }

    public function testTryFromReturnsNullForUnknown(): void
    {
        $this->assertNull(ReasoningEffort::tryFrom('unknown'));
        $this->assertNull(ReasoningEffort::tryFrom(''));
    }

    public function testTryFromReturnsEnumForKnown(): void
    {
        $this->assertSame(ReasoningEffort::HIGH, ReasoningEffort::tryFrom('high'));
        $this->assertSame(ReasoningEffort::NONE, ReasoningEffort::tryFrom('none'));
    }

    public function testCaseCount(): void
    {
        $this->assertCount(6, ReasoningEffort::cases());
    }
}
