<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Mcp;

use ByCerfrance\LlmApiLib\Tool\AbstractTool;
use Override;

/**
 * A tool discovered from an MCP server.
 *
 * Acts as a value object carrying tool metadata (name, description, inputSchema)
 * and delegates execution to the parent McpServer via tools/call.
 */
readonly class McpTool extends AbstractTool
{
    /**
     * @internal Built by McpServer during tool discovery.
     *
     * @param string $name Tool name exposed to the model
     * @param string $description Tool description from MCP tools/list
     * @param array $parameters JSON Schema (inputSchema) from MCP tools/list
     * @param McpServer $server The MCP server that owns this tool
     * @param string|null $originalName Tool name from MCP tools/list, when it differs from the exposed name
     */
    public function __construct(
        string $name,
        string $description,
        array $parameters,
        private McpServer $server,
        private ?string $originalName = null,
    ) {
        parent::__construct($name, $description, $parameters);
    }

    /**
     * Get the tool name known by the MCP server.
     */
    public function getOriginalName(): string
    {
        return $this->originalName ?? $this->getName();
    }

    #[Override]
    public function execute(array $arguments): string
    {
        return $this->server->callTool($this->getOriginalName(), $arguments);
    }
}
