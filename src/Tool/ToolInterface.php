<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use JsonSerializable;
use Throwable;

interface ToolInterface extends JsonSerializable
{
    /**
     * Get tool name.
     *
     * @return string
     */
    public function getName(): string;

    /**
     * Get tool description.
     *
     * @return string
     */
    public function getDescription(): string;

    /**
     * Get parameters JSON Schema.
     *
     * @return array<string, mixed> A JSON Schema object
     */
    public function getParameters(): array;

    /**
     * Execute the tool with given arguments.
     *
     * The result is sent to the model as text. Accepted results: a string (sent as is), an array, a scalar, null,
     * a stdClass or a JsonSerializable object (sent as JSON), a text ContentInterface, or a ToolResult (its content
     * is used). Any other value, and media content, is rejected.
     *
     * @param array<string, mixed> $arguments Arguments decoded from the model's JSON object
     *
     * @return mixed
     * @throws Throwable Any failure; the chat applies the request's ToolErrorPolicy
     */
    public function execute(array $arguments): mixed;
}
