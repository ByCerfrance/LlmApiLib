<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Tool;

use ByCerfrance\LlmApiLib\Content\ImageUrlContent;
use ByCerfrance\LlmApiLib\Content\JsonContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(ToolCollection::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(JsonContent::class)]
#[UsesClass(ImageUrlContent::class)]
class ToolCollectionTest extends TestCase
{
    private function createTool(string $name): Tool
    {
        return new Tool(
            name: $name,
            description: "Tool $name",
            parameters: ['type' => 'object'],
            callback: fn (array $args) => "Result from $name",
        );
    }

    public function testConstruction(): void
    {
        $tool1 = $this->createTool('tool_a');
        $tool2 = $this->createTool('tool_b');

        $collection = new ToolCollection($tool1, $tool2);

        $this->assertCount(2, $collection);
    }

    public function testGet(): void
    {
        $tool = $this->createTool('my_tool');
        $collection = new ToolCollection($tool);

        $this->assertSame($tool, $collection->get('my_tool'));
    }

    public function testGetThrowsOnNotFound(): void
    {
        $collection = new ToolCollection();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "unknown" not found');

        $collection->get('unknown');
    }

    public function testHas(): void
    {
        $tool = $this->createTool('existing');
        $collection = new ToolCollection($tool);

        $this->assertTrue($collection->has('existing'));
        $this->assertFalse($collection->has('not_existing'));
    }

    public function testExecute(): void
    {
        $tool = new Tool(
            name: 'calculator',
            description: 'Calculate',
            parameters: ['type' => 'object'],
            callback: fn (array $args) => $args['a'] * $args['b'],
        );

        $collection = new ToolCollection($tool);

        $toolCall = new ToolCall(
            id: 'call_123',
            name: 'calculator',
            arguments: ['a' => 6, 'b' => 7],
        );

        // The parameter name is part of the API: it is the same as in ToolExecutor and the validators.
        $result = $collection->execute(call: $toolCall);

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertSame('call_123', $result->getToolCallId());
        $this->assertSame('42', $result->jsonSerialize()['content']);
    }

    public static function callbackResults(): iterable
    {
        yield 'string' => ['hello', 'hello'];
        yield 'float' => [0.25, '0.25'];
        yield 'true' => [true, 'true'];
        yield 'false' => [false, 'false'];
        yield 'null' => [null, 'null'];
        yield 'array' => [['count' => 2], '{"count":2}'];
        yield 'object with public properties' => [(object) ['count' => 2], '{"count":2}'];
        yield 'empty object' => [new stdClass(), '{}'];
        yield 'text content' => [new TextContent('hello'), 'hello'];
        yield 'JSON content' => [new JsonContent(['count' => 2]), '{"count":2}'];
        yield 'JSON contract' => [new class () implements JsonSerializable {
            private string $secret = 'must not be disclosed';

            #[Override]
            public function jsonSerialize(): array
            {
                return ['length' => strlen($this->secret)];
            }
        }, '{"length":21}'];
    }

    #[DataProvider('callbackResults')]
    public function testCallbackResultIsSentAsText(mixed $value, string $expected): void
    {
        $tool = new Tool('work', 'Work', [], static fn (): mixed => $value);
        $result = (new ToolCollection($tool))->execute(new ToolCall('id', 'work', []));

        $this->assertSame($expected, $result->jsonSerialize()['content']);
    }

    public function testStringableObjectWithoutJsonContractIsRejected(): void
    {
        $tool = new Tool('work', 'Work', [], static fn (): RuntimeException => new RuntimeException('private details'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported tool result type: RuntimeException');
        (new ToolCollection($tool))->execute(new ToolCall('id', 'work', []));
    }

    public function testMediaContentIsRejected(): void
    {
        $tool = new Tool('work', 'Work', [], static fn (): ImageUrlContent => new ImageUrlContent('data:image/png;base64,AAAA'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool result content must be text');
        (new ToolCollection($tool))->execute(new ToolCall('id', 'work', []));
    }

    public function testCallbackCanReturnCompletedResult(): void
    {
        $content = new JsonContent(['status' => 'complete']);
        $tool = new Tool('work', 'Work', [], static fn (): ToolResult => new ToolResult('anything', $content));
        $result = (new ToolCollection($tool))->execute(new ToolCall('id', 'work', []));

        // The callback cannot know the call ID: only its content is kept.
        $this->assertSame('id', $result->getToolCallId());
        $this->assertSame($content, $result->getContent());
    }

    public function testIterable(): void
    {
        $tool1 = $this->createTool('first');
        $tool2 = $this->createTool('second');

        $collection = new ToolCollection($tool1, $tool2);

        $names = [];

        foreach ($collection as $tool) {
            $names[] = $tool->getName();
        }

        $this->assertContains('first', $names);
        $this->assertContains('second', $names);
    }

    public function testJsonSerialize(): void
    {
        $tool = $this->createTool('serializable');
        $collection = new ToolCollection($tool);

        $json = $collection->jsonSerialize();

        $this->assertIsArray($json);
        $this->assertCount(1, $json);
    }

    public function testDuplicateToolsOverwrite(): void
    {
        $tool1 = new Tool(
            name: 'same_name',
            description: 'First',
            parameters: [],
            callback: fn () => 'first',
        );
        $tool2 = new Tool(
            name: 'same_name',
            description: 'Second',
            parameters: [],
            callback: fn () => 'second',
        );

        $collection = new ToolCollection($tool1, $tool2);

        $this->assertCount(1, $collection);
        $this->assertSame('Second', $collection->get('same_name')->getDescription());
    }
}
