<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Mcp;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Mcp\McpServer;
use ByCerfrance\LlmApiLib\Mcp\McpTool;
use ByCerfrance\LlmApiLib\Mcp\Transport\HttpStreamable;
use ByCerfrance\LlmApiLib\Mcp\Transport\TransportInterface;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkResponse;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkTransport;
use ByCerfrance\LlmApiLib\Tool\AbstractLazyToolCollection;
use ByCerfrance\LlmApiLib\Tool\AbstractTool;
use ByCerfrance\LlmApiLib\Tool\FilteredToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollectionInterface;
use ByCerfrance\LlmApiLib\Tool\ToolInterface;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\SseEvent;
use Closure;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

#[CoversClass(McpServer::class)]
#[CoversClass(AbstractLazyToolCollection::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(McpTool::class)]
#[UsesClass(HttpStreamable::class)]
#[UsesClass(AbstractTool::class)]
#[UsesClass(FilteredToolCollection::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolName::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(SseDecoder::class)]
#[UsesClass(SseEvent::class)]
class McpServerTest extends TestCase
{
    /**
     * Build a JSON-RPC success response; the transport double adds the ID of the request.
     */
    private function jsonRpcResult(array $result): array
    {
        return ['jsonrpc' => '2.0', 'result' => $result];
    }

    /**
     * Build a JSON-RPC error response; the transport double adds the ID of the request.
     */
    private function jsonRpcError(int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * Build a mock TransportInterface that returns responses in sequence.
     *
     * @param list<array|string|Throwable> $requestResponses Outcomes of request() calls (in order): a JSON-RPC
     *                                                       response answering the request ID, a raw body or a failure
     * @param int $notifyCount Expected number of notify() calls
     * @param string|null $sessionId Session ID to return from getSessionId()
     * @param string[]|null &$capturedRequests Array to capture request() bodies
     * @param string[]|null &$capturedNotifications Array to capture notify() bodies
     */
    private function createTransport(
        array $requestResponses = [],
        int $notifyCount = 0,
        ?string $sessionId = 'test-session-123',
        ?array &$capturedRequests = null,
        ?array &$capturedNotifications = null,
    ): TransportInterface {
        $capturedRequests = $capturedRequests ?? [];
        $capturedNotifications = $capturedNotifications ?? [];

        $transport = $this->createMock(TransportInterface::class);

        $transport->expects($this->exactly(count($requestResponses)))
            ->method('request')
            ->willReturnCallback(function (string $body) use (&$requestResponses, &$capturedRequests): string {
                $capturedRequests[] = $body;
                $response = array_shift($requestResponses);

                if ($response instanceof Throwable) {
                    throw $response;
                }

                if (is_string($response)) {
                    return $response;
                }

                return json_encode(['id' => json_decode($body, true, flags: JSON_THROW_ON_ERROR)['id']] + $response, JSON_THROW_ON_ERROR);
            });

        $transport->expects($this->exactly($notifyCount))
            ->method('notify')
            ->willReturnCallback(function (string $body) use (&$capturedNotifications): void {
                $capturedNotifications[] = $body;
            });

        $transport->method('getSessionId')->willReturn($sessionId);

        return $transport;
    }

    /**
     * Build standard init responses: initialize result + tools/list result.
     * (The initialized notification goes through notify(), not request().)
     *
     * @param array $tools Tools for tools/list response
     *
     * @return list<array> Two JSON-RPC responses: [initialize, tools/list]
     */
    private function initResponses(array $tools = []): array
    {
        return [
            $this->jsonRpcResult([
                'protocolVersion' => '2025-03-26',
                'capabilities' => ['tools' => ['listChanged' => true]],
                'serverInfo' => ['name' => 'TestServer', 'version' => '1.0.0'],
            ]),
            $this->jsonRpcResult(['tools' => $tools]),
        ];
    }

    /**
     * Create a McpServer with standard init sequence.
     *
     * @param array $tools Tools to discover
     * @param string|null $sessionId Session ID
     * @param list<array|string|Throwable> $extraRequestResponses Additional responses after init
     * @param array|null &$capturedRequests Captured request() bodies
     * @param array|null &$capturedNotifications Captured notify() bodies
     */
    private function createInitializedServer(
        array $tools = [],
        ?string $sessionId = 'test-session-123',
        array $extraRequestResponses = [],
        ?array &$capturedRequests = null,
        ?array &$capturedNotifications = null,
    ): McpServer {
        $transport = $this->createTransport(
            requestResponses: [...$this->initResponses($tools), ...$extraRequestResponses],
            notifyCount: 1, // initialized notification
            sessionId: $sessionId,
            capturedRequests: $capturedRequests,
            capturedNotifications: $capturedNotifications,
        );

        return new McpServer(transport: $transport);
    }

    // -----------------------------------------------------------------------
    // Lifecycle tests
    // -----------------------------------------------------------------------

    public function testInitializePerformsFullHandshake(): void
    {
        $capturedRequests = [];
        $capturedNotifications = [];
        $server = $this->createInitializedServer(
            tools: [['name' => 'get_weather', 'description' => 'Get weather', 'inputSchema' => ['type' => 'object']]],
            capturedRequests: $capturedRequests,
            capturedNotifications: $capturedNotifications,
        );
        $server->initialize();

        // 2 request() calls: initialize + tools/list
        $this->assertCount(2, $capturedRequests);

        // Request 1: initialize
        $body1 = json_decode($capturedRequests[0], true);
        $this->assertSame('initialize', $body1['method']);
        $this->assertSame('2025-03-26', $body1['params']['protocolVersion']);
        $this->assertSame('bycerfrance/llm-api-lib', $body1['params']['clientInfo']['name']);
        $version = $body1['params']['clientInfo']['version'];
        $this->assertIsString($version);
        $this->assertNotSame('', $version);
        $this->assertStringNotContainsString('no-version-set', $version);
        $this->assertArrayHasKey('id', $body1);

        // 1 notify() call: initialized
        $this->assertCount(1, $capturedNotifications);
        $notif = json_decode($capturedNotifications[0], true);
        $this->assertSame('notifications/initialized', $notif['method']);
        $this->assertArrayNotHasKey('id', $notif);

        // Request 2: tools/list
        $body2 = json_decode($capturedRequests[1], true);
        $this->assertSame('tools/list', $body2['method']);
    }

    public function testInitializeIsIdempotent(): void
    {
        $server = $this->createInitializedServer();
        $server->initialize();
        $server->initialize(); // Second call: no-op (transport expects exact call counts)
    }

    public function testLazyInitializationOnGet(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'my_tool', 'description' => 'A tool', 'inputSchema' => ['type' => 'object']]],
        );

        // No explicit initialize() — should auto-init on get()
        $tool = $server->get('my_tool');

        $this->assertInstanceOf(McpTool::class, $tool);
        $this->assertSame('my_tool', $tool->getName());
    }

    public function testLazyInitializationOnCount(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'tool_a', 'description' => 'A', 'inputSchema' => []],
            ['name' => 'tool_b', 'description' => 'B', 'inputSchema' => []],
        ]);

        $this->assertSame(2, $server->count());
    }

    public function testLazyInitializationOnHas(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'existing_tool', 'description' => 'Exists', 'inputSchema' => []],
        ]);

        $this->assertTrue($server->has('existing_tool'));
        $this->assertFalse($server->has('nonexistent'));
    }

    public function testLazyInitializationOnIterator(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'tool_a', 'description' => 'A', 'inputSchema' => []],
            ['name' => 'tool_b', 'description' => 'B', 'inputSchema' => []],
        ]);

        $tools = iterator_to_array($server->getIterator());

        $this->assertCount(2, $tools);
        $this->assertSame('tool_a', $tools[0]->getName());
        $this->assertSame('tool_b', $tools[1]->getName());
    }

    public function testLazyInitializationOnJsonSerialize(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'tool_a', 'description' => 'A', 'inputSchema' => ['type' => 'object']],
        ]);

        $serialized = $server->jsonSerialize();

        $this->assertCount(1, $serialized);
        $this->assertInstanceOf(McpTool::class, $serialized[0]);
    }

    // -----------------------------------------------------------------------
    // Session management tests
    // -----------------------------------------------------------------------

    public function testSessionIdDelegatedToTransport(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getSessionId')->willReturn('my-session-abc');

        $server = new McpServer(transport: $transport);
        $this->assertSame('my-session-abc', $server->getSessionId());
    }

    public function testNoSessionIdWhenTransportReturnsNull(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getSessionId')->willReturn(null);

        $server = new McpServer(transport: $transport);
        $this->assertNull($server->getSessionId());
    }

    // -----------------------------------------------------------------------
    // Server capabilities and info
    // -----------------------------------------------------------------------

    public function testServerCapabilitiesAndInfo(): void
    {
        $server = $this->createInitializedServer();
        $server->initialize();

        $this->assertSame(['tools' => ['listChanged' => true]], $server->getServerCapabilities());
        $this->assertSame(['name' => 'TestServer', 'version' => '1.0.0'], $server->getServerInfo());
    }

    // -----------------------------------------------------------------------
    // Tool discovery tests
    // -----------------------------------------------------------------------

    public function testDiscoverToolsFromToolsList(): void
    {
        $server = $this->createInitializedServer(tools: [
            [
                'name' => 'get_weather',
                'description' => 'Get current weather for a location',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['location' => ['type' => 'string']],
                    'required' => ['location'],
                ],
            ],
            [
                'name' => 'search',
                'description' => 'Search the web',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['query' => ['type' => 'string']],
                ],
            ],
        ]);
        $server->initialize();

        $this->assertSame(2, $server->count());
        $this->assertTrue($server->has('get_weather'));
        $this->assertTrue($server->has('search'));

        $weather = $server->get('get_weather');
        $this->assertInstanceOf(McpTool::class, $weather);
        $this->assertSame('get_weather', $weather->getName());
        $this->assertSame('Get current weather for a location', $weather->getDescription());
        $this->assertSame(
            ['type' => 'object', 'properties' => ['location' => ['type' => 'string']], 'required' => ['location']],
            $weather->getParameters()
        );
    }

    public function testDiscoverToolsWithPagination(): void
    {
        $capturedRequests = [];
        $transport = $this->createTransport(
            requestResponses: [
                // initialize
                $this->jsonRpcResult([
                    'protocolVersion' => '2025-03-26',
                    'capabilities' => ['tools' => []],
                    'serverInfo' => ['name' => 'Test', 'version' => '1.0.0'],
                ]),
                // tools/list page 1 (with nextCursor)
                $this->jsonRpcResult([
                    'tools' => [['name' => 'tool_a', 'description' => 'A', 'inputSchema' => []]],
                    'nextCursor' => 'cursor-page-2',
                ]),
                // tools/list page 2 (no nextCursor)
                $this->jsonRpcResult([
                    'tools' => [['name' => 'tool_b', 'description' => 'B', 'inputSchema' => []]],
                ]),
            ],
            notifyCount: 1,
            capturedRequests: $capturedRequests,
        );

        $server = new McpServer(transport: $transport);
        $server->initialize();

        $this->assertSame(2, $server->count());
        $this->assertTrue($server->has('tool_a'));
        $this->assertTrue($server->has('tool_b'));

        // Verify page 2 request includes cursor
        $body3 = json_decode($capturedRequests[2], true);
        $this->assertSame('tools/list', $body3['method']);
        $this->assertSame('cursor-page-2', $body3['params']['cursor']);
    }

    public static function finalCursors(): iterable
    {
        yield 'empty string' => [''];
        yield 'null' => [null];
        yield 'integer' => [2];
        yield 'boolean' => [true];
        yield 'object' => [['page' => 2]];
    }

    #[DataProvider('finalCursors')]
    public function testEmptyOrMalformedCursorEndsDiscovery(mixed $cursor): void
    {
        // The transport expects exactly two requests: no second tools/list page is asked.
        $transport = $this->createTransport(
            requestResponses: [
                $this->initResponses()[0],
                $this->jsonRpcResult([
                    'tools' => [['name' => 'tool_a', 'description' => 'A', 'inputSchema' => []]],
                    'nextCursor' => $cursor,
                ]),
            ],
            notifyCount: 1,
        );

        $this->assertSame(1, (new McpServer(transport: $transport))->count());
    }

    public function testRepeatedCursorIsRejected(): void
    {
        $page = $this->jsonRpcResult(['tools' => [], 'nextCursor' => 'same-cursor']);
        $transport = $this->createTransport(
            requestResponses: [$this->initResponses()[0], $page, $page],
            notifyCount: 1,
        );
        $server = new McpServer(transport: $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP server repeated a tools/list cursor.');
        $server->initialize();
    }

    public function testToolNamesAreMadeAcceptableToProviders(): void
    {
        $long = str_repeat('a', 70);
        $capturedRequests = [];
        $server = $this->createInitializedServer(
            tools: [
                ['name' => 'files.read', 'description' => 'Read', 'inputSchema' => ['type' => 'object']],
                ['name' => 'été/search v2', 'description' => 'Search', 'inputSchema' => []],
                ['name' => $long, 'description' => 'Long', 'inputSchema' => []],
                ['name' => 'Valid-name_1', 'description' => 'Valid', 'inputSchema' => []],
            ],
            extraRequestResponses: [$this->jsonRpcResult(['content' => [['type' => 'text', 'text' => 'content']]])],
            capturedRequests: $capturedRequests,
        );

        $this->assertSame(
            ['files_read', '_t__search_v2', str_repeat('a', 64), 'Valid-name_1'],
            array_map(static fn (McpTool $tool): string => $tool->getName(), iterator_to_array($server)),
        );
        $this->assertFalse($server->has('files.read'));
        $tool = $server->get('files_read');
        $this->assertInstanceOf(McpTool::class, $tool);
        $this->assertSame('files.read', $tool->getOriginalName());
        $this->assertSame('files_read', $tool->jsonSerialize()['function']['name']);

        $result = $server->execute(new ToolCall('call_1', 'files_read', ['path' => '/tmp']));

        $this->assertSame('content', (string)$result->getContent());
        $this->assertSame('files.read', json_decode($capturedRequests[2], true)['params']['name']);
    }

    public function testFiltersUseTheExposedNames(): void
    {
        $capturedRequests = [];
        $server = $this->createInitializedServer(
            tools: [
                ['name' => 'files.read', 'description' => 'Read', 'inputSchema' => ['type' => 'object']],
                ['name' => 'files.delete', 'description' => 'Delete', 'inputSchema' => ['type' => 'object']],
            ],
            capturedRequests: $capturedRequests,
        );
        $filtered = new FilteredToolCollection($server, exclude: ['files_delete']);

        // Building the filter does not start the discovery.
        $this->assertSame([], $capturedRequests);
        $this->assertSame(['files_read'], array_map(
            static fn (ToolInterface $tool): string => $tool->getName(),
            $filtered->jsonSerialize(),
        ));
        $this->assertFalse($filtered->has('files_delete'));

        // The transport double expects no tools/call: the excluded tool is not executed.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "files_delete" is not allowed by filter');
        $filtered->execute(new ToolCall('call_1', 'files_delete', []));
    }

    public function testFilterOnAnOriginalNameIsRejected(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())->method('request');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool name "files.delete" cannot match an exposed tool: filters use the exposed names, made of 1 to 64 letters, digits, "_" and "-" (for example "files_delete").');
        new FilteredToolCollection(new McpServer($transport), exclude: ['files.delete']);
    }

    public function testToolsSharingAnExposedNameAreRejected(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'files.read', 'description' => 'Read', 'inputSchema' => []],
            ['name' => 'files_read', 'description' => 'Read too', 'inputSchema' => []],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP tools share the name "files_read".');
        $server->initialize();
    }

    public function testDiscoverToolsWithMissingDescription(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'minimal_tool', 'inputSchema' => ['type' => 'object']],
        ]);
        $server->initialize();

        $tool = $server->get('minimal_tool');
        $this->assertSame('', $tool->getDescription());
    }

    public static function malformedToolLists(): iterable
    {
        yield 'missing name' => [[['description' => 'No name', 'inputSchema' => []]]];
        yield 'null name' => [[['name' => null]]];
        yield 'integer name' => [[['name' => 42]]];
        yield 'list name' => [[['name' => ['tool']]]];
        yield 'integer description' => [[['name' => 'tool', 'description' => 42]]];
        yield 'list description' => [[['name' => 'tool', 'description' => ['Text']]]];
        yield 'string schema' => [[['name' => 'tool', 'inputSchema' => '{"type":"object"}']]];
        yield 'boolean schema' => [[['name' => 'tool', 'inputSchema' => true]]];
        yield 'string entry' => [['tool']];
        yield 'entry after a valid one' => [[['name' => 'tool'], ['name' => false]]];
        yield 'string list' => ['tool'];
        yield 'integer list' => [42];
    }

    #[DataProvider('malformedToolLists')]
    public function testMalformedToolDefinitionIsReportedByEveryAccess(mixed $tools): void
    {
        foreach ([
            static fn (McpServer $server): mixed => $server->count(),
            static fn (McpServer $server): mixed => $server->has('tool'),
            static fn (McpServer $server): mixed => $server->get('tool'),
            static fn (McpServer $server): mixed => $server->execute(new ToolCall('call_1', 'tool', [])),
            static fn (McpServer $server): mixed => $server->callTool('tool', []),
        ] as $access) {
            $server = new McpServer(transport: $this->createTransport(
                requestResponses: [$this->initResponses()[0], $this->jsonRpcResult(['tools' => $tools])],
                notifyCount: 1,
            ));
            $failure = null;

            try {
                $access($server);
            } catch (Throwable $caught) {
                $failure = $caught;
            }

            $this->assertInstanceOf(RuntimeException::class, $failure);
            $this->assertSame('MCP server returned an invalid tool definition.', $failure->getMessage());
        }
    }

    public function testToolWithoutDescriptionOrSchemaIsAccepted(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'bare'],
            ['name' => 'nulls', 'description' => null, 'inputSchema' => null],
        ]);

        $this->assertSame(2, $server->count());
        $this->assertSame('', $server->get('nulls')->getDescription());
        $this->assertSame([], $server->get('bare')->getParameters());
    }

    #[TestWith([['capabilities' => 'tools']])]
    #[TestWith([['capabilities' => true]])]
    #[TestWith([['serverInfo' => 'TestServer']])]
    #[TestWith([['capabilities' => [], 'serverInfo' => 1]])]
    public function testMalformedInitializeResultIsRejected(array $result): void
    {
        // The handshake stops there: no notification and no tools/list request.
        $server = new McpServer(transport: $this->createTransport(
            requestResponses: [$this->jsonRpcResult(['protocolVersion' => '2025-03-26'] + $result)],
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP server returned an invalid initialize result.');
        $server->count();
    }

    public function testInitializeResultWithoutCapabilitiesOrServerInfoIsAccepted(): void
    {
        $server = new McpServer(transport: $this->createTransport(
            requestResponses: [
                $this->jsonRpcResult(['protocolVersion' => '2025-03-26', 'capabilities' => null]),
                $this->jsonRpcResult(['tools' => []]),
            ],
            notifyCount: 1,
        ));

        $this->assertSame(0, $server->count());
        $this->assertSame([], $server->getServerCapabilities());
        $this->assertSame([], $server->getServerInfo());
    }

    public function testGetNonExistentToolThrowsException(): void
    {
        $server = $this->createInitializedServer(tools: [
            ['name' => 'existing', 'description' => 'Exists', 'inputSchema' => []],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "nonexistent" not found in collection');
        $server->get('nonexistent');
    }

    // -----------------------------------------------------------------------
    // Tool execution tests
    // -----------------------------------------------------------------------

    public function testCallToolSuccess(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'get_weather', 'description' => 'Get weather', 'inputSchema' => ['type' => 'object']]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [['type' => 'text', 'text' => 'Temperature: 22°C, Sunny']],
                    'isError' => false,
                ]),
            ],
        );
        $server->initialize();

        $result = $server->callTool('get_weather', ['location' => 'Paris']);
        $this->assertSame('Temperature: 22°C, Sunny', $result);
    }

    public function testCallToolWithMultipleTextContent(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'report', 'description' => 'Generate report', 'inputSchema' => []]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [
                        ['type' => 'text', 'text' => 'Line 1'],
                        ['type' => 'text', 'text' => 'Line 2'],
                        ['type' => 'text', 'text' => 'Line 3'],
                    ],
                    'isError' => false,
                ]),
            ],
        );
        $server->initialize();

        $result = $server->callTool('report', []);
        $this->assertSame("Line 1\nLine 2\nLine 3", $result);
    }

    public function testCallToolWithNonTextContentIgnored(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'mixed', 'description' => 'Mixed content', 'inputSchema' => []]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [
                        ['type' => 'text', 'text' => 'Some text'],
                        ['type' => 'image', 'data' => 'base64...', 'mimeType' => 'image/png'],
                        ['type' => 'text', 'text' => 'More text'],
                    ],
                    'isError' => false,
                ]),
            ],
        );
        $server->initialize();

        $result = $server->callTool('mixed', []);
        $this->assertSame("Some text\nMore text", $result);
    }

    public function testCallToolExecutionError(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'failing', 'description' => 'Fails', 'inputSchema' => []]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [['type' => 'text', 'text' => 'API rate limit exceeded']],
                    'isError' => true,
                ]),
            ],
        );
        $server->initialize();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP tool "failing" execution error: API rate limit exceeded');
        $server->callTool('failing', []);
    }

    #[TestWith(['text'])]
    #[TestWith([['text']])]
    #[TestWith([[['type' => 'text', 'text' => ['nested']]]])]
    public function testCallToolRejectsAMalformedResult(mixed $content): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'odd', 'description' => 'Odd', 'inputSchema' => []]],
            extraRequestResponses: [$this->jsonRpcResult(['content' => $content])],
        );
        $server->initialize();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP server returned an invalid tool result.');
        $server->callTool('odd', []);
    }

    public function testCallToolSendsCorrectJsonRpc(): void
    {
        $capturedRequests = [];
        $server = $this->createInitializedServer(
            tools: [['name' => 'my_tool', 'description' => 'Tool', 'inputSchema' => ['type' => 'object']]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [['type' => 'text', 'text' => 'ok']],
                    'isError' => false,
                ]),
            ],
            capturedRequests: $capturedRequests,
        );
        $server->initialize();
        $server->callTool('my_tool', ['key' => 'value', 'num' => 42]);

        // Request 3 (index 2) is the tools/call (after initialize + tools/list)
        $body = json_decode($capturedRequests[2], true);
        $this->assertSame('tools/call', $body['method']);
        $this->assertSame('my_tool', $body['params']['name']);
        $this->assertSame(['key' => 'value', 'num' => 42], (array)$body['params']['arguments']);
    }

    // -----------------------------------------------------------------------
    // execute() (ToolCollectionInterface) tests
    // -----------------------------------------------------------------------

    public function testExecuteReturnsToolResult(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'calculator', 'description' => 'Calculate', 'inputSchema' => ['type' => 'object']]],
            extraRequestResponses: [
                $this->jsonRpcResult([
                    'content' => [['type' => 'text', 'text' => '42']],
                    'isError' => false,
                ]),
            ],
        );
        $server->initialize();

        $toolCall = new ToolCall(id: 'call_123', name: 'calculator', arguments: ['expr' => '6*7']);
        $result = $server->execute(call: $toolCall);

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertSame('call_123', $result->getToolCallId());
        $this->assertSame('42', (string)$result->getContent());
    }

    public function testExecuteKeepsNestedEmptyObjects(): void
    {
        $capturedRequests = [];
        $server = $this->createInitializedServer(
            tools: [['name' => 'search', 'description' => 'Search', 'inputSchema' => ['type' => 'object']]],
            extraRequestResponses: [$this->jsonRpcResult(['content' => [['type' => 'text', 'text' => 'ok']]])],
            capturedRequests: $capturedRequests,
        );
        $toolCall = ToolCall::fromArray([
            'id' => 'call_1',
            'type' => 'function',
            'function' => ['name' => 'search', 'arguments' => '{"filter":{},"tags":[],"sort":{"by":{}}}'],
        ]);

        $server->execute($toolCall);

        $this->assertStringContainsString(
            '"params":{"name":"search","arguments":{"filter":{},"tags":[],"sort":{"by":{}}}}',
            $capturedRequests[2],
        );
    }

    public function testExecuteSendsAnObjectWithoutArguments(): void
    {
        $capturedRequests = [];
        $server = $this->createInitializedServer(
            tools: [['name' => 'ping', 'description' => 'Ping', 'inputSchema' => []]],
            extraRequestResponses: [
                $this->jsonRpcResult(['content' => [['type' => 'text', 'text' => 'pong']]]),
                $this->jsonRpcResult(['content' => [['type' => 'text', 'text' => 'pong']]]),
            ],
            capturedRequests: $capturedRequests,
        );

        $server->execute(new ToolCall('call_1', 'ping', []));
        $server->callTool('ping', []);

        $this->assertStringContainsString('"arguments":{}', $capturedRequests[2]);
        $this->assertStringContainsString('"arguments":{}', $capturedRequests[3]);
    }

    public function testExecuteUnknownToolIsNotSentToTheServer(): void
    {
        $server = $this->createInitializedServer();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "unknown" not found in collection');
        $server->execute(new ToolCall('call_1', 'unknown', []));
    }

    // -----------------------------------------------------------------------
    // Error handling tests
    // -----------------------------------------------------------------------

    public function testJsonRpcErrorThrowsException(): void
    {
        $transport = $this->createTransport(
            requestResponses: [$this->jsonRpcError(-32602, 'Unsupported protocol version')],
            sessionId: null,
        );

        $server = new McpServer(transport: $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP JSON-RPC error -32602: Unsupported protocol version');
        $server->initialize();
    }

    public function testTransportErrorPropagates(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('request')
            ->willThrowException(new RuntimeException('MCP HTTP error (500 Internal Server Error)'));

        $server = new McpServer(transport: $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP HTTP error (500 Internal Server Error)');
        $server->initialize();
    }

    public function testInvalidJsonFromTheServerIsATransportFailure(): void
    {
        foreach ([
            static fn (McpServer $server) => $server->initialize(),
            static fn (McpServer $server) => count($server),
            static fn (McpServer $server) => $server->has('my_tool'),
        ] as $access) {
            try {
                $access(new McpServer(transport: $this->createTransport(requestResponses: ['secret payload'])));
                $this->fail('Invalid JSON must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame('MCP server returned invalid JSON.', $exception->getMessage());
                $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
            }
        }
    }

    public static function unencodableCalls(): iterable
    {
        yield 'direct call' => [static fn (McpServer $server) => $server->callTool('my_tool', ['score' => INF]), 'MCP request cannot be encoded as JSON.'];
        yield 'tool call' => [
            static fn (McpServer $server) => $server->execute(new ToolCall('call_1', 'my_tool', ['score' => INF])),
            'MCP tool arguments cannot be encoded as JSON.',
        ];
    }

    #[DataProvider('unencodableCalls')]
    public function testArgumentsThatCannotBeEncodedAreNotSentToTheServer(Closure $call, string $message): void
    {
        // The transport double only expects the two requests of the handshake.
        $server = $this->createInitializedServer(
            tools: [['name' => 'my_tool', 'description' => 'Tool', 'inputSchema' => ['type' => 'object']]],
        );

        try {
            $call($server);
            $this->fail('Arguments that are not JSON encodable must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testBufferedSseAnswersPassEnvelopeValidation(): void
    {
        $notifications = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(4))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): Response {
                $rpc = json_decode((string)$request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                if (!isset($rpc['id'])) {
                    return new Response('', 202);
                }
                $message = json_encode(['jsonrpc' => '2.0', 'id' => $rpc['id'], 'result' => match ($rpc['method']) {
                    'initialize' => ['protocolVersion' => '2025-06-18', 'capabilities' => []],
                    'tools/list' => ['tools' => [['name' => 'my_tool', 'inputSchema' => ['type' => 'object']]]],
                    default => ['content' => [['type' => 'text', 'text' => 'buffered']]],
                }], JSON_THROW_ON_ERROR);

                // Discovery is answered as JSON, the other requests as SSE preceded by a notification.
                return $rpc['method'] === 'tools/list'
                    ? new Response($message, 200, ['Content-Type' => 'application/json'])
                    : new Response(
                        "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\ndata: $message\n\n",
                        200,
                        ['Content-Type' => 'text/event-stream'],
                    );
            },
        );
        $server = new McpServer(
            new HttpStreamable(
                'https://mcp.example.com/mcp',
                $client,
                notificationHandler: static function (array $notification) use (&$notifications): void {
                    $notifications[] = $notification['method'];
                },
            ),
            '2025-06-18',
        );

        $this->assertSame('buffered', $server->callTool('my_tool', []));
        $this->assertSame(['notifications/progress', 'notifications/progress'], $notifications);
    }

    public function testStreamedResponsesPassEnvelopeValidation(): void
    {
        $responses = [];

        foreach ([
            ['protocolVersion' => '2025-06-18', 'capabilities' => []],
            ['tools' => [['name' => 'my_tool', 'inputSchema' => ['type' => 'object']]]],
            ['content' => [['type' => 'text', 'text' => 'streamed']]],
        ] as $index => $result) {
            $message = json_encode(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $result], JSON_THROW_ON_ERROR);
            // Discovery is answered as JSON, the other requests as SSE preceded by a notification.
            $responses[] = $index === 1
                ? new ChunkResponse([$message], headers: ['content-type' => 'application/json'])
                : new ChunkResponse(["data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\ndata: $message\n\n"]);
        }
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturn(new Response('', 202));
        $server = new McpServer(
            new HttpStreamable('https://mcp.example.com/mcp', $client, streamingTransport: new ChunkTransport($responses)),
            '2025-06-18',
        );

        $this->assertSame('streamed', $server->callTool('my_tool', []));
    }

    public static function invalidEnvelopes(): iterable
    {
        yield 'empty list' => ['[]'];
        yield 'empty object' => ['{}'];
        yield 'null' => ['null'];
        yield 'text' => ['"ok"'];
        yield 'batch' => ['[{"jsonrpc":"2.0","id":1,"result":{}}]'];
        yield 'missing result' => ['{"jsonrpc":"2.0","id":1}'];
        yield 'null result' => ['{"jsonrpc":"2.0","id":1,"result":null}'];
        yield 'scalar result' => ['{"jsonrpc":"2.0","id":1,"result":"ok"}'];
        yield 'wrong ID' => ['{"jsonrpc":"2.0","id":2,"result":{}}'];
        yield 'ID of another type' => ['{"jsonrpc":"2.0","id":"1","result":{}}'];
        yield 'missing ID' => ['{"jsonrpc":"2.0","result":{}}'];
        yield 'missing version' => ['{"id":1,"result":{}}'];
        yield 'wrong version' => ['{"jsonrpc":"1.0","id":1,"result":{}}'];
        yield 'scalar error' => ['{"jsonrpc":"2.0","id":1,"error":"failed"}'];
    }

    #[DataProvider('invalidEnvelopes')]
    public function testInvalidJsonRpcEnvelopeIsRejected(string $body): void
    {
        $server = new McpServer(transport: $this->createTransport(requestResponses: [$body]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid MCP JSON-RPC response.');
        $server->initialize();
    }

    public function testToolCallWithInvalidEnvelopeIsNotAnEmptyResult(): void
    {
        $server = $this->createInitializedServer(
            tools: [['name' => 'my_tool', 'description' => 'Tool', 'inputSchema' => []]],
            // The third request has the ID 3: this response belongs to another request.
            extraRequestResponses: ['{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"stale"}]}}'],
        );
        $server->initialize();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid MCP JSON-RPC response.');
        $server->callTool('my_tool', []);
    }

    public function testJsonRpcErrorWithoutDetailsThrowsException(): void
    {
        $server = new McpServer(transport: $this->createTransport(requestResponses: ['{"jsonrpc":"2.0","id":1,"error":{}}']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP JSON-RPC error 0: unknown error');
        $server->initialize();
    }

    // -----------------------------------------------------------------------
    // Failed initialization tests
    // -----------------------------------------------------------------------

    public function testFailedDiscoveryClosesTheSessionAndStartsAfresh(): void
    {
        $capturedRequests = [];
        $transport = $this->createTransport(
            requestResponses: [
                // First attempt: the second tools/list page fails
                $this->initResponses()[0],
                $this->jsonRpcResult([
                    'tools' => [['name' => 'tool_a', 'description' => 'A', 'inputSchema' => []]],
                    'nextCursor' => 'cursor-page-2',
                ]),
                new RuntimeException('MCP HTTP error (500 Internal Server Error)'),
                // Second attempt
                ...$this->initResponses([['name' => 'tool_b', 'description' => 'B', 'inputSchema' => []]]),
            ],
            notifyCount: 2,
            capturedRequests: $capturedRequests,
        );
        $transport->expects($this->once())->method('close');
        $server = new McpServer(transport: $transport);

        try {
            $server->initialize();
            $this->fail('The failed discovery must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('MCP HTTP error (500 Internal Server Error)', $exception->getMessage());
        }
        $this->assertSame([], $server->getServerCapabilities());
        $this->assertSame([], $server->getServerInfo());

        $this->assertFalse($server->has('tool_a'));
        $this->assertTrue($server->has('tool_b'));
        $this->assertSame(1, $server->count());
        $this->assertCount(5, $capturedRequests);
        $retry = json_decode($capturedRequests[3], true);
        $this->assertSame('initialize', $retry['method']);
        $this->assertSame(1, $retry['id']);
    }

    public function testFailedNotificationClosesTheSession(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())->method('request')
            ->willReturn('{"jsonrpc":"2.0","id":1,"result":{"serverInfo":{"name":"TestServer"}}}');
        $transport->expects($this->once())->method('notify')
            ->willThrowException(new RuntimeException('MCP notification failed (500 Internal Server Error)'));
        $transport->expects($this->once())->method('close');
        $server = new McpServer(transport: $transport);

        try {
            $server->initialize();
            $this->fail('The failed notification must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('MCP notification failed (500 Internal Server Error)', $exception->getMessage());
        }
        $this->assertSame([], $server->getServerInfo());
    }

    public function testCleanupFailureDoesNotMaskTheInitializationFailure(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('request')->willThrowException(new RuntimeException('MCP HTTP error (500 Internal Server Error)'));
        $transport->expects($this->once())->method('close')
            ->willThrowException(new RuntimeException('MCP shutdown failed (500 Internal Server Error)'));
        $server = new McpServer(transport: $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP HTTP error (500 Internal Server Error)');
        $server->initialize();
    }

    public function testFailedInitializationDropsTheHttpSession(): void
    {
        $methods = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(3))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$methods): Response {
                $methods[] = $request->getMethod();

                return match (count($methods)) {
                    1 => new Response(
                        '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-03-26"}}',
                        headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'half-open'],
                    ),
                    2 => new Response('', 500),
                    default => (function () use ($request): Response {
                        $this->assertSame('half-open', $request->getHeaderLine('Mcp-Session-Id'));

                        return new Response('', 204);
                    })(),
                };
            },
        );
        $server = new McpServer(new HttpStreamable('https://mcp.example.com/mcp', $client));

        $failure = null;

        try {
            $server->initialize();
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('MCP HTTP error (500', $failure->getMessage());
        $this->assertSame(['POST', 'POST', 'DELETE'], $methods);
        $this->assertNull($server->getSessionId());
    }

    // -----------------------------------------------------------------------
    // Shutdown tests
    // -----------------------------------------------------------------------

    public function testShutdownDelegatesToTransportClose(): void
    {
        $transport = $this->createTransport(
            requestResponses: $this->initResponses(),
            notifyCount: 1,
        );
        $transport->expects($this->once())->method('close');

        $server = new McpServer(transport: $transport);
        $server->initialize();
        $server->shutdown();
    }

    public function testShutdownResetsStateForReinitialization(): void
    {
        // We need two separate transport mocks for two lifecycles
        // Instead, use a single transport that handles both init cycles
        $requestResponses = [
            // First init: initialize + tools/list
            ...$this->initResponses([['name' => 'tool_v1', 'description' => 'V1', 'inputSchema' => []]]),
            // Second init: initialize + tools/list (different tool)
            ...$this->initResponses([['name' => 'tool_v2', 'description' => 'V2', 'inputSchema' => []]]),
        ];

        $transport = $this->createTransport(
            requestResponses: $requestResponses,
            notifyCount: 2, // Two initialized notifications
        );

        $server = new McpServer(transport: $transport);

        // First lifecycle
        $server->initialize();
        $this->assertTrue($server->has('tool_v1'));

        $server->shutdown();

        // Second lifecycle (re-initialize)
        $server->initialize();
        $this->assertTrue($server->has('tool_v2'));
        $this->assertFalse($server->has('tool_v1'));
    }

    // -----------------------------------------------------------------------
    // ToolCollectionInterface compliance
    // -----------------------------------------------------------------------

    public function testImplementsToolCollectionInterface(): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $server = new McpServer(transport: $transport);

        $this->assertInstanceOf(ToolCollectionInterface::class, $server);
    }
}
