<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use CallbackFilterIterator;
use InvalidArgumentException;
use Override;
use RuntimeException;
use Traversable;

/**
 * Decorator that filters tools from any ToolCollectionInterface.
 *
 * - include: ['tool_a', 'tool_b'] → only tool_a and tool_b are exposed
 * - include: [] → no tool is exposed
 * - exclude: ['tool_c'] → every tool except tool_c
 * - include: ['tool_a', 'tool_c'], exclude: ['tool_c'] → only tool_a
 *
 * Usage:
 *
 *     $filtered = new FilteredToolCollection($mcpServer, include: ['get_weather']);
 *     $request->withTools($filtered);
 */
readonly class FilteredToolCollection implements ToolCollectionInterface
{
    /**
     * @param ToolCollectionInterface $inner The tool collection to filter
     * @param string[]|null $include Names of the only tools to expose; null for no restriction, an empty list for none
     * @param string[] $exclude Names of tools to hide, even when they are included
     *
     * @throws InvalidArgumentException When a name uses the removed "!name" syntax
     */
    public function __construct(
        private ToolCollectionInterface $inner,
        private ?array $include = null,
        private array $exclude = [],
    ) {
        foreach ([...($include ?? []), ...$exclude] as $name) {
            if (str_starts_with($name, '!')) {
                throw new InvalidArgumentException(sprintf(
                    'The "%s" syntax is no longer supported: pass "%s" in the exclude argument.',
                    $name,
                    substr($name, 1),
                ));
            }
        }
    }

    #[Override]
    public function get(string $name): ToolInterface
    {
        if (!$this->isAllowed($name)) {
            throw new RuntimeException(
                sprintf('Tool "%s" not found in collection', $name)
            );
        }

        return $this->inner->get($name);
    }

    #[Override]
    public function has(string $name): bool
    {
        return $this->isAllowed($name) && $this->inner->has($name);
    }

    #[Override]
    public function execute(ToolCall $toolCall): ToolResult
    {
        if (!$this->isAllowed($toolCall->name)) {
            throw new RuntimeException(
                sprintf('Tool "%s" is not allowed by filter', $toolCall->name)
            );
        }

        return $this->inner->execute($toolCall);
    }

    #[Override]
    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    #[Override]
    public function getIterator(): Traversable
    {
        return new CallbackFilterIterator(
            $this->inner->getIterator(),
            fn (ToolInterface $tool): bool => $this->isAllowed($tool->getName()),
        );
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return iterator_to_array($this->getIterator(), false);
    }

    private function isAllowed(string $name): bool
    {
        if ($this->include !== null && !in_array($name, $this->include, true)) {
            return false;
        }

        return !in_array($name, $this->exclude, true);
    }
}
