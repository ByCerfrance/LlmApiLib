<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Tool;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Content\ArrayContent;
use ByCerfrance\LlmApiLib\Content\ContentInterface;
use ByCerfrance\LlmApiLib\Content\DocumentUrlContent;
use ByCerfrance\LlmApiLib\Content\ImageUrlContent;
use ByCerfrance\LlmApiLib\Content\InputAudioContent;
use ByCerfrance\LlmApiLib\Content\JsonContent;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ToolResult::class)]
#[UsesClass(ArrayContent::class)]
#[UsesClass(DocumentUrlContent::class)]
#[UsesClass(ImageUrlContent::class)]
#[UsesClass(InputAudioContent::class)]
#[UsesClass(JsonContent::class)]
#[UsesClass(NullContent::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(Capability::class)]
class ToolResultTest extends TestCase
{
    public function testConstructionWithString(): void
    {
        $result = new ToolResult(
            toolCallId: 'call_123',
            content: 'The weather is sunny',
        );

        $this->assertSame('call_123', $result->getToolCallId());
        $this->assertSame(RoleEnum::TOOL, $result->getRole());
        $this->assertInstanceOf(TextContent::class, $result->getContent());
        $this->assertSame('The weather is sunny', (string)$result->getContent());
    }

    public function testConstructionWithArray(): void
    {
        $result = new ToolResult(
            toolCallId: 'call_456',
            content: ['temperature' => 20, 'unit' => 'celsius'],
        );

        $this->assertInstanceOf(JsonContent::class, $result->getContent());
    }

    public function testConstructionWithContentInterface(): void
    {
        $textContent = new TextContent('Custom content');
        $result = new ToolResult(
            toolCallId: 'call_789',
            content: $textContent,
        );

        $this->assertSame($textContent, $result->getContent());
    }

    public function testJsonSerialize(): void
    {
        $result = new ToolResult(
            toolCallId: 'call_abc',
            content: 'Result data',
        );

        $json = $result->jsonSerialize();

        $this->assertSame(RoleEnum::TOOL, $json['role']);
        $this->assertSame('call_abc', $json['tool_call_id']);
        $this->assertSame('Result data', $json['content']);
    }

    public function testRequiredCapabilities(): void
    {
        $result = new ToolResult(
            toolCallId: 'call_def',
            content: 'Some result',
        );

        $capabilities = $result->requiredCapabilities();
        $this->assertNotEmpty($capabilities);
    }

    public function testStructuredTextContentIsEncodedAsJsonText(): void
    {
        $result = new ToolResult('id', new ArrayContent('photo', 'taken today'));

        $this->assertSame('[{"type":"text","text":"photo"},{"type":"text","text":"taken today"}]', $result->jsonSerialize()['content']);
    }

    public static function mediaContents(): iterable
    {
        yield 'image' => [new ImageUrlContent('data:image/png;base64,AAAA'), 'vision'];
        yield 'document' => [new DocumentUrlContent('report.pdf'), 'document'];
        yield 'audio' => [new InputAudioContent('AAAA', 'wav'), 'audio'];
        yield 'image among text' => [new ArrayContent('photo', new ImageUrlContent('image.png')), 'vision'];
    }

    #[DataProvider('mediaContents')]
    public function testMediaContentIsRejected(ContentInterface $content, string $capability): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('content requiring "%s" is not supported', $capability));
        new ToolResult('id', $content);
    }

    public function testNonEncodableResultFailsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool result content is not JSON encodable');
        new ToolResult('id', ['value' => INF]);
    }

    public function testAbsentContentRemainsEmptyText(): void
    {
        $result = new ToolResult('id', new NullContent());
        $this->assertSame('', $result->getContentText());
        $this->assertSame('', $result->jsonSerialize()['content']);
    }

    public function testMalformedTextFailsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool result text must be valid UTF-8');
        new ToolResult('id', "\xff");
    }
}
