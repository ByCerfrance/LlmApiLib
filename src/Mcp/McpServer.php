<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Mcp;

use ByCerfrance\LlmApiLib\Mcp\Transport\TransportInterface;
use ByCerfrance\LlmApiLib\Tool\AbstractLazyToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use Composer\InstalledVersions;
use JsonException;
use Override;
use RuntimeException;
use stdClass;

/**
 * MCP client implementing the Model Context Protocol.
 *
 * Transport-agnostic: delegates all communication to a TransportInterface
 * (e.g. HttpStreamable for HTTP, or a future Stdio transport).
 *
 * Implements ToolCollectionInterface: can be passed directly to ChatRequest::withTools().
 * Tools are discovered lazily on first access via the MCP tools/list method.
 *
 * @see https://modelcontextprotocol.io/specification/2025-03-26/basic/lifecycle
 * @see https://modelcontextprotocol.io/specification/2025-03-26/server/tools
 */
class McpServer extends AbstractLazyToolCollection
{
    private const PACKAGE = 'bycerfrance/llm-api-lib';
    /** Reported when Composer cannot tell which release is installed. */
    private const FALLBACK_VERSION = '2.0';

    private array $serverCapabilities = [];
    private array $serverInfo = [];
    private int $jsonRpcId = 0;

    /**
     * @param TransportInterface $transport MCP transport layer
     * @param string $protocolVersion MCP protocol version to negotiate
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly string $protocolVersion = '2025-03-26',
    ) {
    }

    /**
     * Manually initialize the MCP session.
     *
     * Performs the full MCP lifecycle handshake:
     * 1. Send initialize request (capability negotiation)
     * 2. Send initialized notification
     * 3. Send tools/list (tool discovery with pagination)
     *
     * If already initialized, this is a no-op.
     */
    public function initialize(): void
    {
        $this->ensureInitialized();
    }

    /**
     * Gracefully shut down the MCP session.
     *
     * Delegates to the transport layer for connection cleanup.
     * Resets internal state so the server can be re-initialized.
     */
    public function shutdown(): void
    {
        try {
            $this->transport->close();
        } finally {
            $this->resetState();
        }
    }

    /**
     * Call a tool on the MCP server.
     *
     * The name is sent to the server as it is: no tool is looked up in the collection, and neither the name
     * nor the arguments are validated.
     *
     * @param string $name Original tool name, as listed by the MCP server (McpTool::getOriginalName()), not
     *                     the name exposed to the model when they differ ("files.read", not "files_read")
     * @param array $arguments Tool arguments
     *
     * @return string Tool result as text
     * @throws RuntimeException On JSON-RPC error, tool execution error, transport error, or arguments that
     *                          cannot be encoded as JSON
     */
    public function callTool(string $name, array $arguments): string
    {
        return $this->requestToolCall($name, (object)$arguments);
    }

    #[Override]
    public function execute(ToolCall $call): ToolResult
    {
        $tool = $this->get($call->getName());

        try {
            // Decoded as objects, the original JSON keeps nested empty objects from becoming arrays.
            $arguments = json_decode($call->getArgumentsJson(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('MCP tool arguments cannot be encoded as JSON.', previous: $exception);
        }

        return new ToolResult(
            toolCallId: $call->getId(),
            content: $this->requestToolCall(
                $tool instanceof McpTool ? $tool->getOriginalName() : $tool->getName(),
                $arguments instanceof stdClass ? $arguments : (object)$call->getArguments(),
            ),
        );
    }

    /**
     * Get the MCP session ID (delegated to the transport layer).
     */
    public function getSessionId(): ?string
    {
        return $this->transport->getSessionId();
    }

    /**
     * Get the MCP server capabilities (empty if not yet initialized).
     *
     * @return array
     */
    public function getServerCapabilities(): array
    {
        return $this->serverCapabilities;
    }

    /**
     * Get the MCP server info (empty if not yet initialized).
     *
     * @return array
     */
    public function getServerInfo(): array
    {
        return $this->serverInfo;
    }

    #[Override]
    protected function doInitialize(): void
    {
        $this->performInitialize();
        $this->sendInitializedNotification();
        $this->discoverTools();
    }

    /**
     * A failed handshake may have opened a session: close it instead of initializing over it.
     */
    #[Override]
    protected function discardInitialization(): void
    {
        $this->shutdown();
    }

    /**
     * Step 1: Send initialize request and negotiate capabilities.
     */
    private function performInitialize(): void
    {
        $result = $this->sendJsonRpc('initialize', [
            'protocolVersion' => $this->protocolVersion,
            'capabilities' => (object)[],
            'clientInfo' => [
                'name' => self::PACKAGE,
                'version' => self::clientVersion(),
            ],
        ]);

        $capabilities = $result['capabilities'] ?? [];
        $serverInfo = $result['serverInfo'] ?? [];

        if (!is_array($capabilities) || !is_array($serverInfo)) {
            throw new RuntimeException('MCP server returned an invalid initialize result.');
        }
        $this->serverCapabilities = $capabilities;
        $this->serverInfo = $serverInfo;
    }

    private static function clientVersion(): string
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled(self::PACKAGE)) {
            return self::FALLBACK_VERSION;
        }
        $version = InstalledVersions::getPrettyVersion(self::PACKAGE);

        // A root checkout without version metadata reports a placeholder.
        return $version === null || str_contains($version, 'no-version-set') ? self::FALLBACK_VERSION : $version;
    }

    /**
     * Step 2: Send initialized notification.
     */
    private function sendInitializedNotification(): void
    {
        $this->sendNotification('notifications/initialized');
    }

    /**
     * Step 3: Discover tools via tools/list with pagination support.
     */
    private function discoverTools(): void
    {
        $cursor = null;
        $cursors = [];

        do {
            $params = null !== $cursor ? ['cursor' => $cursor] : null;
            $result = $this->sendJsonRpc('tools/list', $params);

            $tools = $result['tools'] ?? [];

            if (!is_array($tools)) {
                throw new RuntimeException('MCP server returned an invalid tool definition.');
            }

            foreach ($tools as $toolData) {
                // A missing description or schema is accepted; a value of another type is not.
                if (!is_array($toolData) || !is_string($toolData['name'] ?? null)
                    || !is_string($toolData['description'] ?? '') || !is_array($toolData['inputSchema'] ?? [])) {
                    throw new RuntimeException('MCP server returned an invalid tool definition.');
                }
                $name = ToolName::sanitize($toolData['name']);

                if (isset($this->tools[$name])) {
                    throw new RuntimeException(sprintf('MCP tools share the name "%s".', $name));
                }
                $this->tools[$name] = new McpTool(
                    name: $name,
                    description: $toolData['description'] ?? '',
                    parameters: $toolData['inputSchema'] ?? [],
                    server: $this,
                    originalName: $toolData['name'],
                );
            }

            // An empty or malformed cursor ends the listing, as a missing one does.
            $next = $result['nextCursor'] ?? null;
            $cursor = is_string($next) && $next !== '' ? $next : null;

            if (null !== $cursor) {
                if (in_array($cursor, $cursors, true)) {
                    throw new RuntimeException('MCP server repeated a tools/list cursor.');
                }
                $cursors[] = $cursor;
            }
        } while (null !== $cursor);
    }

    /**
     * Send tools/call and extract the text of its result.
     *
     * @throws RuntimeException On JSON-RPC error, tool execution error, or transport error
     */
    private function requestToolCall(string $name, stdClass $arguments): string
    {
        $this->ensureInitialized();

        $result = $this->sendJsonRpc('tools/call', [
            'name' => $name,
            'arguments' => $arguments,
        ]);

        if (!empty($result['isError'])) {
            $errorText = $this->extractTextFromContent($result['content'] ?? []);

            throw new RuntimeException(
                sprintf('MCP tool "%s" execution error: %s', $name, $errorText ?: 'unknown error')
            );
        }

        return $this->extractTextFromContent($result['content'] ?? []);
    }

    /**
     * Send a JSON-RPC request (expects a response with result).
     *
     * @param string $method JSON-RPC method
     * @param array|null $params Method parameters
     *
     * @return array The "result" field from the JSON-RPC response
     * @throws RuntimeException On transport error, JSON-RPC error, invalid response envelope or parameters
     *                          that cannot be encoded as JSON
     */
    private function sendJsonRpc(string $method, ?array $params = null): array
    {
        $id = ++$this->jsonRpcId;
        $body = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
        ];

        if (null !== $params) {
            $body['params'] = $params;
        }

        try {
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('MCP request cannot be encoded as JSON.', previous: $exception);
        }
        $responseBody = $this->transport->request($payload);

        try {
            $json = json_decode($responseBody, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('MCP server returned invalid JSON.', previous: $exception);
        }

        // A list is a batch (or an empty body): only the response to this request is accepted.
        if (!is_array($json) || array_is_list($json)
            || ($json['jsonrpc'] ?? null) !== '2.0' || ($json['id'] ?? null) !== $id) {
            throw new RuntimeException('Invalid MCP JSON-RPC response.');
        }
        $error = $json['error'] ?? null;

        if (is_array($error)) {
            throw new RuntimeException(
                sprintf(
                    'MCP JSON-RPC error %d: %s',
                    $error['code'] ?? 0,
                    $error['message'] ?? 'unknown error',
                )
            );
        }

        if ($error !== null || !is_array($json['result'] ?? null)) {
            throw new RuntimeException('Invalid MCP JSON-RPC response.');
        }

        return $json['result'];
    }

    /**
     * Send a JSON-RPC notification (no response expected).
     *
     * @param string $method JSON-RPC method
     * @param array|null $params Method parameters
     */
    private function sendNotification(string $method, ?array $params = null): void
    {
        $body = [
            'jsonrpc' => '2.0',
            'method' => $method,
        ];

        if (null !== $params) {
            $body['params'] = $params;
        }

        $this->transport->notify(json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * Extract text content from MCP tool result content array.
     *
     * @param mixed $content MCP content array [{type, text}, ...], as received from the server
     *
     * @return string Concatenated text from all text content items
     * @throws RuntimeException When the content is not a list of content items
     */
    private function extractTextFromContent(mixed $content): string
    {
        if (!is_array($content)) {
            throw new RuntimeException('MCP server returned an invalid tool result.');
        }
        $texts = [];

        foreach ($content as $item) {
            if (!is_array($item)) {
                throw new RuntimeException('MCP server returned an invalid tool result.');
            }

            if (($item['type'] ?? null) === 'text') {
                $text = $item['text'] ?? '';

                if (!is_string($text)) {
                    throw new RuntimeException('MCP server returned an invalid tool result.');
                }
                $texts[] = $text;
            }
        }

        return implode("\n", $texts);
    }

    /**
     * Reset internal state for re-initialization.
     */
    private function resetState(): void
    {
        $this->serverCapabilities = [];
        $this->serverInfo = [];
        $this->tools = [];
        $this->jsonRpcId = 0;
        $this->resetInitialized();
    }
}
