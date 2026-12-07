<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Tool;

use ByCerfrance\LlmApiLib\Tool\ToolName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(ToolName::class)]
class ToolNameTest extends TestCase
{
    #[TestWith(['Valid-name_1', 'Valid-name_1'])]
    #[TestWith(['files.read', 'files_read'])]
    #[TestWith(['été/search v2', '_t__search_v2'])]
    #[TestWith(["caf\xE9", 'caf_'])]
    #[TestWith(['', ''])]
    public function testSanitizeOnlyKeepsCharactersAcceptedByProviders(string $name, string $expected): void
    {
        $this->assertSame($expected, ToolName::sanitize($name));
    }

    public function testSanitizeKeepsTheFirst64Characters(): void
    {
        $this->assertSame(str_repeat('a', 64), ToolName::sanitize(str_repeat('a', 70)));
    }

    #[TestWith(['Valid-name_1', true])]
    #[TestWith(['files.read', false])]
    #[TestWith(['', false])]
    #[TestWith(["tool_a\n", false])]
    public function testIsExposable(string $name, bool $expected): void
    {
        $this->assertSame($expected, ToolName::isExposable($name));
    }

    public function testIsExposableUpTo64Characters(): void
    {
        $this->assertTrue(ToolName::isExposable(str_repeat('a', 64)));
        $this->assertFalse(ToolName::isExposable(str_repeat('a', 65)));
    }
}
