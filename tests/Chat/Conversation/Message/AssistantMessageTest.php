<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat\Conversation\Message;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(NullContent::class)]
#[UsesClass(Capability::class)]
class AssistantMessageTest extends TestCase
{
    public function testConstructionWithString(): void
    {
        $message = new AssistantMessage(content: 'Hello');

        $this->assertSame(RoleEnum::ASSISTANT, $message->getRole());
        $this->assertInstanceOf(TextContent::class, $message->getContent());
        $this->assertSame('Hello', (string)$message->getContent());
        $this->assertFalse($message->hasToolCalls());
        $this->assertEmpty($message->getToolCalls());
    }

    public function testConstructionWithNull(): void
    {
        $message = new AssistantMessage(content: null);

        $this->assertSame('', (string)$message->getContent());
    }

    public function testConstructionWithContentInterface(): void
    {
        $content = new TextContent('Custom');
        $message = new AssistantMessage(content: $content);

        $this->assertSame($content, $message->getContent());
    }

    public function testConstructionWithToolCalls(): void
    {
        $toolCalls = [
            new ToolCall('call_1', 'tool_a', ['arg' => 'value']),
            new ToolCall('call_2', 'tool_b', []),
        ];

        $message = new AssistantMessage(content: null, toolCalls: $toolCalls);

        $this->assertTrue($message->hasToolCalls());
        $this->assertCount(2, $message->getToolCalls());
    }

    public function testToolCallsAreSerializedAsAList(): void
    {
        $first = new ToolCall('call_1', 'tool', []);
        $second = new ToolCall('call_2', 'other', []);
        $message = new AssistantMessage(content: null, toolCalls: [$first, $second]);

        $this->assertSame([$first, $second], $message->getToolCalls());
        $wire = json_decode(json_encode($message, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($wire->tool_calls);
        $this->assertSame(['call_1', 'call_2'], array_column($wire->tool_calls, 'id'));
    }

    #[TestWith(['invalid'])]
    #[TestWith([123])]
    #[TestWith([null])]
    #[TestWith([['id' => 'call_2']])]
    public function testToolCallsRejectOtherValues(mixed $invalid): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected ToolCall values.');

        new AssistantMessage(content: null, toolCalls: [new ToolCall('call_1', 'tool', []), $invalid]);
    }

    public function testToolCallsMustBeAList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a list of ToolCall values.');

        new AssistantMessage(content: null, toolCalls: ['call_1' => new ToolCall('call_1', 'tool', [])]);
    }

    public function testJsonSerializeWithoutToolCalls(): void
    {
        $message = new AssistantMessage(content: 'Response');

        $json = $message->jsonSerialize();

        $this->assertSame(RoleEnum::ASSISTANT, $json['role']);
        $this->assertInstanceOf(TextContent::class, $json['content']);
        $this->assertArrayNotHasKey('tool_calls', $json);
    }

    public function testJsonSerializeWithToolCalls(): void
    {
        $toolCalls = [
            new ToolCall('call_1', 'search', ['query' => 'test']),
        ];

        $message = new AssistantMessage(content: null, toolCalls: $toolCalls);

        $json = $message->jsonSerialize();

        $this->assertSame(RoleEnum::ASSISTANT, $json['role']);
        $this->assertArrayNotHasKey('content', $json);
        $this->assertArrayHasKey('tool_calls', $json);
        $this->assertCount(1, $json['tool_calls']);
    }

    public function testRequiredCapabilities(): void
    {
        $message = new AssistantMessage(content: 'Test');

        $capabilities = $message->requiredCapabilities();
        $this->assertNotEmpty($capabilities);
    }
}
