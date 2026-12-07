<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Tool;

use ArrayObject;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Tool\AbstractLazyToolCollection;
use ByCerfrance\LlmApiLib\Tool\FilteredToolCollection;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolCollectionInterface;
use ByCerfrance\LlmApiLib\Tool\ToolInterface;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FilteredToolCollection::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(AbstractLazyToolCollection::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolName::class)]
#[UsesClass(ToolResult::class)]
class FilteredToolCollectionTest extends TestCase
{
    /**
     * A collection that discovers "files_read" and "files_delete" on first access, as a remote one does.
     */
    private function createLazyCollection(): AbstractLazyToolCollection
    {
        return new class () extends AbstractLazyToolCollection {
            public int $discoveries = 0;

            /** @var list<string> */
            public array $executed = [];

            #[Override]
            protected function doInitialize(): void
            {
                $this->discoveries++;

                foreach (['files_read', 'files_delete'] as $name) {
                    $this->tools[$name] = new Tool($name, $name, ['type' => 'object'], static fn (): string => $name);
                }
            }

            #[Override]
            public function execute(ToolCall $call): ToolResult
            {
                $this->executed[] = $call->getName();

                return new ToolResult($call->getId(), 'ran ' . $call->getName());
            }
        };
    }

    private function createCollection(): ToolCollection
    {
        return new ToolCollection(
            new Tool('tool_a', 'Tool A', ['type' => 'object'], fn () => 'a'),
            new Tool('tool_b', 'Tool B', ['type' => 'object'], fn () => 'b'),
            new Tool('tool_c', 'Tool C', ['type' => 'object'], fn () => 'c'),
        );
    }

    // -----------------------------------------------------------------------
    // Include filter
    // -----------------------------------------------------------------------

    public function testIncludeFilter(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a', 'tool_b']);

        $this->assertTrue($filtered->has('tool_a'));
        $this->assertTrue($filtered->has('tool_b'));
        $this->assertFalse($filtered->has('tool_c'));
        $this->assertSame(2, $filtered->count());
    }

    public function testIncludeSingleTool(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_b']);

        $this->assertFalse($filtered->has('tool_a'));
        $this->assertTrue($filtered->has('tool_b'));
        $this->assertFalse($filtered->has('tool_c'));
        $this->assertSame(1, $filtered->count());
    }

    // -----------------------------------------------------------------------
    // Exclude filter
    // -----------------------------------------------------------------------

    public function testExcludeFilter(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), exclude: ['tool_c']);

        $this->assertTrue($filtered->has('tool_a'));
        $this->assertTrue($filtered->has('tool_b'));
        $this->assertFalse($filtered->has('tool_c'));
        $this->assertSame(2, $filtered->count());
    }

    public function testExcludeMultiple(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), exclude: ['tool_a', 'tool_c']);

        $this->assertFalse($filtered->has('tool_a'));
        $this->assertTrue($filtered->has('tool_b'));
        $this->assertFalse($filtered->has('tool_c'));
        $this->assertSame(1, $filtered->count());
    }

    // -----------------------------------------------------------------------
    // Include and exclude together
    // -----------------------------------------------------------------------

    public function testExcludeAppliesToIncludedTools(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a', 'tool_c'], exclude: ['tool_c']);

        $this->assertTrue($filtered->has('tool_a'));
        $this->assertFalse($filtered->has('tool_b'));
        $this->assertFalse($filtered->has('tool_c'));
        $this->assertSame(1, $filtered->count());
    }

    // -----------------------------------------------------------------------
    // Empty and absent lists
    // -----------------------------------------------------------------------

    public function testEmptyIncludeListExposesNothing(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: []);

        $this->assertSame(0, $filtered->count());
        $this->assertFalse($filtered->has('tool_a'));
        $this->assertSame([], $filtered->jsonSerialize());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "tool_a" is not allowed by filter');
        $filtered->execute(new ToolCall(id: 'call_1', name: 'tool_a', arguments: []));
    }

    public function testEmptyIncludeListExposesNothingEvenWithExclusions(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: [], exclude: ['tool_c']);

        $this->assertSame(0, $filtered->count());
    }

    public function testNoFilterAllowsAll(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection());

        $this->assertSame(3, $filtered->count());
        $this->assertTrue($filtered->has('tool_a'));
        $this->assertTrue($filtered->has('tool_b'));
        $this->assertTrue($filtered->has('tool_c'));
    }

    public function testNullIncludeAppliesOnlyExclusions(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: null, exclude: ['tool_a']);

        $this->assertFalse($filtered->has('tool_a'));
        $this->assertSame(2, $filtered->count());
    }

    #[TestWith([['tool_a', '!tool_c'], []])]
    #[TestWith([null, ['!tool_c']])]
    public function testRemovedNegationSyntaxIsRejected(?array $include, array $exclude): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "!tool_c" syntax is no longer supported: pass "tool_c" in the exclude argument.');
        new FilteredToolCollection($this->createCollection(), $include, $exclude);
    }

    #[TestWith([['tool_a', 'files.delete'], [], 'files.delete', 'files_delete'])]
    #[TestWith([null, ['files.delete'], 'files.delete', 'files_delete'])]
    #[TestWith([[' tool_a'], [], ' tool_a', '_tool_a'])]
    #[TestWith([['été'], [], 'été', '_t_'])]
    public function testNameThatNoExposedToolCanHaveIsRejected(?array $include, array $exclude, string $name, string $exposed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Tool name "%s" cannot match an exposed tool: filters use the exposed names, made of 1 to 64 letters, digits, "_" and "-" (for example "%s").',
            $name,
            $exposed,
        ));
        new FilteredToolCollection($this->createCollection(), $include, $exclude);
    }

    public function testTooLongNameIsRejectedWithItsTruncatedForm(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('(for example "%s").', str_repeat('a', 64)));
        new FilteredToolCollection($this->createCollection(), exclude: [str_repeat('a', 65)]);
    }

    public function testEmptyNameIsRejectedWithoutExample(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool name "" cannot match an exposed tool: filters use the exposed names, made of 1 to 64 letters, digits, "_" and "-".');
        new FilteredToolCollection($this->createCollection(), include: ['']);
    }

    #[TestWith([[1], [], 'int'])]
    #[TestWith([[null], [], 'null'])]
    #[TestWith([null, [['tool_a']], 'array'])]
    public function testEntryThatIsNotAStringIsRejected(?array $include, array $exclude, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Tool filters only accept exposed tool names as strings, %s given.', $type));
        new FilteredToolCollection($this->createCollection(), $include, $exclude);
    }

    public function testEveryEntryIsCheckedWhenBothListsShareAKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool name "files.delete" cannot match an exposed tool');
        new FilteredToolCollection($this->createCollection(), include: ['name' => 'files.delete'], exclude: ['name' => 'tool_a']);
    }

    // -----------------------------------------------------------------------
    // Lazy inner collection
    // -----------------------------------------------------------------------

    public function testLazyCollectionIsNotDiscoveredBeforeItIsRead(): void
    {
        $lazy = $this->createLazyCollection();
        $filtered = new FilteredToolCollection($lazy, exclude: ['files_delete']);

        $this->assertSame(0, $lazy->discoveries);
        $this->assertSame(['files_read'], array_map(
            static fn (ToolInterface $tool): string => $tool->getName(),
            $filtered->jsonSerialize(),
        ));
        $this->assertSame(1, $lazy->discoveries);
    }

    public function testExcludedToolOfALazyCollectionIsHiddenAndCannotBeExecuted(): void
    {
        $lazy = $this->createLazyCollection();
        $filtered = new FilteredToolCollection($lazy, exclude: ['files_delete']);

        $this->assertFalse($filtered->has('files_delete'));
        $this->assertTrue($filtered->has('files_read'));
        $this->assertSame(1, $filtered->count());
        $this->assertSame('ran files_read', $filtered->execute(new ToolCall('call_1', 'files_read', []))->getContentText());

        try {
            $filtered->get('files_delete');
            $this->fail('An excluded tool must not be returned.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Tool "files_delete" not found in collection', $exception->getMessage());
        }

        try {
            $filtered->execute(new ToolCall('call_2', 'files_delete', []));
            $this->fail('An excluded tool must not be executed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Tool "files_delete" is not allowed by filter', $exception->getMessage());
        }
        $this->assertSame(['files_read'], $lazy->executed);
    }

    // -----------------------------------------------------------------------
    // get() with filtered tools
    // -----------------------------------------------------------------------

    public function testGetAllowedTool(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a']);

        $tool = $filtered->get('tool_a');
        $this->assertSame('tool_a', $tool->getName());
    }

    public function testGetFilteredToolThrowsException(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "tool_b" not found in collection');
        $filtered->get('tool_b');
    }

    // -----------------------------------------------------------------------
    // execute() with filtered tools
    // -----------------------------------------------------------------------

    public function testExecuteAllowedTool(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a']);

        $toolCall = new ToolCall(id: 'call_1', name: 'tool_a', arguments: []);
        $result = $filtered->execute(call: $toolCall);

        $this->assertInstanceOf(ToolResult::class, $result);
    }

    public function testExecuteFilteredToolThrowsException(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a']);

        $toolCall = new ToolCall(id: 'call_1', name: 'tool_b', arguments: []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "tool_b" is not allowed by filter');
        $filtered->execute($toolCall);
    }

    // -----------------------------------------------------------------------
    // getIterator() / jsonSerialize()
    // -----------------------------------------------------------------------

    public function testIteratorRespectsFilter(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), exclude: ['tool_b']);

        $names = array_map(
            fn ($tool) => $tool->getName(),
            iterator_to_array($filtered->getIterator(), false),
        );

        $this->assertSame(['tool_a', 'tool_c'], $names);
    }

    public function testJsonSerializeRespectsFilter(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection(), include: ['tool_a', 'tool_c']);

        $serialized = $filtered->jsonSerialize();

        $this->assertCount(2, $serialized);
        $this->assertSame('tool_a', $serialized[0]->getName());
        $this->assertSame('tool_c', $serialized[1]->getName());
    }

    public function testInnerCollectionMayReturnAnyTraversable(): void
    {
        $inner = $this->createStub(ToolCollectionInterface::class);
        $inner->method('getIterator')->willReturnCallback(
            fn (): ArrayObject => new ArrayObject($this->createCollection()->jsonSerialize()),
        );
        $filtered = new FilteredToolCollection($inner, exclude: ['tool_b']);

        $this->assertSame(2, $filtered->count());
        $this->assertSame(['tool_a', 'tool_c'], array_map(
            static fn (ToolInterface $tool): string => $tool->getName(),
            $filtered->jsonSerialize(),
        ));
    }

    // -----------------------------------------------------------------------
    // ToolCollectionInterface compliance
    // -----------------------------------------------------------------------

    public function testImplementsToolCollectionInterface(): void
    {
        $filtered = new FilteredToolCollection($this->createCollection());

        $this->assertInstanceOf(ToolCollectionInterface::class, $filtered);
    }
}
