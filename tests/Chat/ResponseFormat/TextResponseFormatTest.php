<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat\ResponseFormat;

use ByCerfrance\LlmApiLib\Chat\ResponseFormat\TextResponseFormat;
use ByCerfrance\LlmApiLib\Model\Capability;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TextResponseFormat::class)]
#[UsesClass(Capability::class)]
class TextResponseFormatTest extends TestCase
{
    public function testJsonSerialize(): void
    {
        $format = new TextResponseFormat();

        $this->assertEquals(
            ['type' => 'text'],
            $format->jsonSerialize()
        );
    }

    public function testRequiredCapabilities(): void
    {
        $format = new TextResponseFormat();

        $this->assertEquals(
            [Capability::TEXT],
            $format->requiredCapabilities(),
        );
    }
}
