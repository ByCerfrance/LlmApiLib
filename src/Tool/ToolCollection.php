<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use ArrayIterator;
use ByCerfrance\LlmApiLib\Content\ContentInterface;
use ByCerfrance\LlmApiLib\Content\JsonContent;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use RuntimeException;
use stdClass;
use Traversable;

readonly class ToolCollection implements ToolCollectionInterface
{
    /** @var array<string, ToolInterface> */
    private array $tools;

    public function __construct(ToolInterface ...$tools)
    {
        $indexed = [];

        foreach ($tools as $tool) {
            $indexed[$tool->getName()] = $tool;
        }
        $this->tools = $indexed;
    }

    /**
     * Get tool by name.
     *
     * @param string $name
     *
     * @return ToolInterface
     * @throws RuntimeException If tool not found
     */
    public function get(string $name): ToolInterface
    {
        return $this->tools[$name] ?? throw new RuntimeException(
            sprintf('Tool "%s" not found in collection', $name)
        );
    }

    /**
     * Check if tool exists.
     *
     * @param string $name
     *
     * @return bool
     */
    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * Execute a tool call.
     *
     * @param ToolCall $toolCall
     *
     * @return ToolResult
     */
    public function execute(ToolCall $toolCall): ToolResult
    {
        $tool = $this->get($toolCall->name);
        $result = $tool->execute($toolCall->arguments);

        // A callback never receives the call ID, so the ID of its result cannot be trusted.
        if ($result instanceof ToolResult) {
            return new ToolResult($toolCall->id, $result->getContent());
        }

        return new ToolResult(
            toolCallId: $toolCall->id,
            content: match (true) {
                is_string($result), is_array($result), $result instanceof ContentInterface => $result,
                is_scalar($result), $result === null, $result instanceof stdClass, $result instanceof JsonSerializable => new JsonContent($result),
                default => throw new InvalidArgumentException(sprintf('Unsupported tool result type: %s.', get_debug_type($result))),
            },
        );
    }

    #[Override]
    public function count(): int
    {
        return count($this->tools);
    }

    #[Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator(array_values($this->tools));
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return array_values($this->tools);
    }
}
