<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use CallbackFilterIterator;
use InvalidArgumentException;
use IteratorIterator;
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
 * Names are the exposed ones, as returned by ToolInterface::getName(): an MCP or OpenAPI collection exposes
 * "files.delete" as "files_delete".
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
     * @param string[]|null $include Exposed names of the only tools to keep; null for no restriction, an empty list for none
     * @param string[] $exclude Exposed names of tools to hide, even when they are included
     *
     * @throws InvalidArgumentException When an entry is not a string, uses the removed "!name" syntax, or is a
     *                                  name that no exposed tool can have
     */
    public function __construct(
        private ToolCollectionInterface $inner,
        private ?array $include = null,
        private array $exclude = [],
    ) {
        foreach ([$include ?? [], $exclude] as $names) {
            foreach ($names as $name) {
                self::assertExposedName($name);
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
    public function execute(ToolCall $call): ToolResult
    {
        if (!$this->isAllowed($call->getName())) {
            throw new RuntimeException(
                sprintf('Tool "%s" is not allowed by filter', $call->getName())
            );
        }

        return $this->inner->execute($call);
    }

    #[Override]
    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    #[Override]
    public function getIterator(): Traversable
    {
        // The inner collection may return any Traversable, such as another IteratorAggregate.
        return new CallbackFilterIterator(
            new IteratorIterator($this->inner->getIterator()),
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

    /**
     * A name that no tool can be exposed under would silently filter nothing.
     *
     * @throws InvalidArgumentException
     */
    private static function assertExposedName(mixed $name): void
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException(sprintf(
                'Tool filters only accept exposed tool names as strings, %s given.',
                get_debug_type($name),
            ));
        }

        if (str_starts_with($name, '!')) {
            throw new InvalidArgumentException(sprintf(
                'The "%s" syntax is no longer supported: pass "%s" in the exclude argument.',
                $name,
                substr($name, 1),
            ));
        }

        if (ToolName::isExposable($name)) {
            return;
        }
        $exposed = ToolName::sanitize($name);

        throw new InvalidArgumentException(sprintf(
            'Tool name "%s" cannot match an exposed tool: filters use the exposed names, made of 1 to 64 letters, digits, "_" and "-"%s.',
            $name,
            $exposed !== '' ? sprintf(' (for example "%s")', $exposed) : '',
        ));
    }
}
