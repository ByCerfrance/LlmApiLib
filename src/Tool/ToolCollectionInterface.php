<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use RuntimeException;
use Throwable;
use Traversable;

/**
 * Tools exposed to the model, under the names it calls them by.
 *
 * A lazy collection (MCP, OpenAPI) discovers its tools on first access: reading it, counting it, iterating it
 * or serializing it may run that discovery, and throw a RuntimeException when it fails.
 *
 * @extends IteratorAggregate<int, ToolInterface>
 */
interface ToolCollectionInterface extends Countable, IteratorAggregate, JsonSerializable
{
    /**
     * Get tool by name.
     *
     * @param string $name Exposed tool name
     *
     * @return ToolInterface
     * @throws RuntimeException When no tool is exposed under that name (unknown or filtered out), or when a
     *                          lazy collection fails its discovery
     */
    public function get(string $name): ToolInterface;

    /**
     * Check if tool exists.
     *
     * @param string $name Exposed tool name
     *
     * @return bool
     * @throws RuntimeException When a lazy collection fails its discovery
     */
    public function has(string $name): bool;

    /**
     * Execute a tool call.
     *
     * Arguments are not checked against the JSON Schema of the tool here: ToolExecutor validates them first.
     *
     * @param ToolCall $call Invocation requested by the model
     *
     * @return ToolResult Result carrying the ID of the call
     * @throws RuntimeException When no tool is exposed under that name (unknown or filtered out), when a lazy
     *                          collection fails its discovery, or when a remote tool fails: arguments that
     *                          cannot be sent, transport or protocol failure, error returned by the tool
     * @throws InvalidArgumentException When what the tool returned cannot be a tool result: unsupported type,
     *                                  media content, value that is not JSON encodable or invalid UTF-8 text
     * @throws Throwable When a local tool callback throws: its exception is not wrapped
     */
    public function execute(ToolCall $call): ToolResult;

    /**
     * Count the exposed tools.
     *
     * @return int
     * @throws RuntimeException When a lazy collection fails its discovery
     */
    public function count(): int;

    /**
     * Iterate over the exposed tools.
     *
     * @return Traversable<int, ToolInterface>
     * @throws RuntimeException When a lazy collection fails its discovery
     */
    public function getIterator(): Traversable;
}
