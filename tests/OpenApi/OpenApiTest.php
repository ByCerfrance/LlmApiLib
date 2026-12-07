<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\OpenApi;

use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\OpenApi\OpenApi;
use ByCerfrance\LlmApiLib\OpenApi\OpenApiTool;
use ByCerfrance\LlmApiLib\Tool\AbstractLazyToolCollection;
use ByCerfrance\LlmApiLib\Tool\AbstractTool;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollectionInterface;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use cebe\openapi\spec\OpenApi as OpenApiSpec;
use Closure;
use Exception;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use Throwable;

#[CoversClass(OpenApi::class)]
#[CoversClass(AbstractLazyToolCollection::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(OpenApiTool::class)]
#[UsesClass(AbstractTool::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolName::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(ToolSchema::class)]
class OpenApiTest extends TestCase
{
    /**
     * Create a cebe OpenAPI spec object for testing.
     */
    private function createSpec(array $paths = [], ?string $serverUrl = 'https://api.example.com'): OpenApiSpec
    {
        $data = [
            'openapi' => '3.0.0',
            'info' => ['title' => 'Test API', 'version' => '1.0.0'],
            'paths' => $paths,
        ];

        if (null !== $serverUrl) {
            $data['servers'] = [['url' => $serverUrl]];
        }

        return new OpenApiSpec($data);
    }

    /**
     * Create a mock PSR-7 Response.
     */
    private function createResponse(int $statusCode = 200, string $body = ''): ResponseInterface
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getContents')->willReturn($body);
        $stream->method('__toString')->willReturn($body);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getReasonPhrase')->willReturn(
            match (true) {
                $statusCode === 200 => 'OK',
                $statusCode === 201 => 'Created',
                $statusCode === 400 => 'Bad Request',
                $statusCode === 404 => 'Not Found',
                $statusCode === 500 => 'Internal Server Error',
                default => 'Unknown',
            }
        );
        $response->method('getBody')->willReturn($stream);

        return $response;
    }

    /**
     * Create a capturing mock PSR-18 client.
     */
    private function createCapturingClient(array $responses, array &$captured): ClientInterface
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(count($responses)))
            ->method('sendRequest')
            ->willReturnCallback(function (RequestInterface $req) use (&$responses, &$captured): ResponseInterface {
                $captured[] = $req;

                return array_shift($responses);
            });

        return $client;
    }

    // -----------------------------------------------------------------------
    // Tool discovery
    // -----------------------------------------------------------------------

    public function testDiscoverToolsFromSpec(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List all pets',
                    'parameters' => [
                        ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
                'post' => [
                    'operationId' => 'createPet',
                    'summary' => 'Create a pet',
                    'requestBody' => [
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => ['name' => ['type' => 'string']],
                                    'required' => ['name'],
                                ],
                            ],
                        ],
                    ],
                    'responses' => ['201' => ['description' => 'created']],
                ],
            ],
        ], 'https://api.example.com');

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->assertSame(2, $openApi->count());
        $this->assertTrue($openApi->has('listPets'));
        $this->assertTrue($openApi->has('createPet'));

        $listPets = $openApi->get('listPets');
        $this->assertInstanceOf(OpenApiTool::class, $listPets);
        $this->assertSame('listPets', $listPets->getName());
        $this->assertSame('List all pets', $listPets->getDescription());
        $this->assertSame('GET', $listPets->getMethod());
        $this->assertSame('/pets', $listPets->getPath());
    }

    public static function provideMalformedOperations(): iterable
    {
        $json = static fn (array $schema): array => ['requestBody' => ['content' => ['application/json' => ['schema' => $schema]]]];

        yield 'integer operationId' => [['operationId' => 42]];
        yield 'list operationId' => [['operationId' => ['op']]];
        yield 'list summary' => [['summary' => ['Text']]];
        yield 'integer description' => [['description' => 3]];
        yield 'string parameters' => [['parameters' => 'limit']];
        yield 'parameter without name' => [['parameters' => [['in' => 'query']]]];
        yield 'parameter without location' => [['parameters' => [['name' => 'limit']]]];
        yield 'integer parameter name' => [['parameters' => [['in' => 'header', 'name' => 3]]]];
        yield 'list parameter location' => [['parameters' => [['in' => ['query'], 'name' => 'limit']]]];
        yield 'list parameter description' => [['parameters' => [['in' => 'query', 'name' => 'limit', 'description' => ['Text']]]]];
        yield 'unresolved parameter' => [['parameters' => [['$ref' => '#/components/parameters/limit']]]];
        yield 'unresolved parameter schema' => [['parameters' => [['in' => 'query', 'name' => 'limit', 'schema' => ['$ref' => '#/components/schemas/limit']]]]];
        yield 'unresolved body schema' => [$json(['$ref' => '#/components/schemas/pet'])];
        yield 'string body properties' => [$json(['type' => 'object', 'properties' => 'name'])];
        yield 'string body required' => [$json(['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => 'name'])];
        yield 'string path parameters' => [[], ['parameters' => 'limit']];
    }

    #[DataProvider('provideMalformedOperations')]
    public function testMalformedOperationIsReportedByEveryAccess(array $operation, array $pathItem = []): void
    {
        $spec = $this->createSpec(['/pets' => $pathItem + [
            'post' => $operation + ['operationId' => 'createPet', 'responses' => ['201' => ['description' => 'created']]],
        ]]);

        foreach ([
            static fn (OpenApi $openApi): mixed => $openApi->count(),
            static fn (OpenApi $openApi): mixed => $openApi->has('createPet'),
            static fn (OpenApi $openApi): mixed => $openApi->execute(new ToolCall('call_1', 'createPet', [])),
        ] as $access) {
            $failure = null;

            try {
                $access(new OpenApi(spec: $spec, client: $this->createStub(ClientInterface::class)));
            } catch (Throwable $caught) {
                $failure = $caught;
            }

            $this->assertInstanceOf(RuntimeException::class, $failure);
            $this->assertSame('OpenAPI operation "POST /pets" has an invalid definition.', $failure->getMessage());
        }
    }

    #[TestWith([3])]
    #[TestWith([['https://api.example.com']])]
    public function testMalformedServerUrlIsAnInvalidBaseUrl(mixed $url): void
    {
        $spec = new OpenApiSpec(['openapi' => '3.0.0', 'servers' => [['url' => $url]], 'paths' => []]);
        $openApi = new OpenApi(spec: $spec, client: $this->createStub(ClientInterface::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAPI base URL must be an absolute http(s) URL without query or fragment; pass baseUrl.');
        $openApi->count();
    }

    public function testSkipsOperationsWithoutOperationId(): void
    {
        $spec = $this->createSpec([
            '/health' => [
                'get' => [
                    'summary' => 'Health check without operationId',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List pets',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->assertSame(1, $openApi->count());
        $this->assertTrue($openApi->has('listPets'));
        $this->assertFalse($openApi->has('healthCheck'));
    }

    public function testMergesPathLevelAndOperationLevelParameters(): void
    {
        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'parameters' => [
                    ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ],
                'get' => [
                    'operationId' => 'getPet',
                    'summary' => 'Get pet',
                    'parameters' => [
                        ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $tool = $openApi->get('getPet');
        $this->assertInstanceOf(OpenApiTool::class, $tool);
        $this->assertArrayHasKey('petId', $tool->getPathParams());
        $this->assertArrayHasKey('fields', $tool->getQueryParams());

        // The unified parameters should include both
        $params = $tool->getParameters();
        $this->assertArrayHasKey('petId', $params['properties']);
        $this->assertArrayHasKey('fields', $params['properties']);
        $this->assertContains('petId', $params['required']);
    }

    public function testHeaderParameters(): void
    {
        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'delete' => [
                    'operationId' => 'deletePet',
                    'summary' => 'Delete pet',
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'api_key', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $tool = $openApi->get('deletePet');
        $this->assertInstanceOf(OpenApiTool::class, $tool);
        $this->assertArrayHasKey('api_key', $tool->getHeaderParams());
    }

    public function testRequestBodyWithoutJsonIgnored(): void
    {
        $spec = $this->createSpec([
            '/upload' => [
                'post' => [
                    'operationId' => 'uploadFile',
                    'summary' => 'Upload a file',
                    'requestBody' => [
                        'content' => [
                            'application/octet-stream' => [
                                'schema' => ['type' => 'string', 'format' => 'binary'],
                            ],
                        ],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $tool = $openApi->get('uploadFile');
        $this->assertInstanceOf(OpenApiTool::class, $tool);
        $this->assertNull($tool->getBodySchema());
    }

    // -----------------------------------------------------------------------
    // Base URL
    // -----------------------------------------------------------------------

    public function testBaseUrlFromSpec(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{"id":1}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com/v3');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', []);

        $this->assertSame('https://api.example.com/v3/pets', (string)$captured[0]->getUri());
    }

    public function testBaseUrlOverride(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://wrong.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client, baseUrl: 'https://correct.example.com/v2');
        $openApi->callOperation('listPets', []);

        $this->assertSame('https://correct.example.com/v2/pets', (string)$captured[0]->getUri());
    }

    public function testBaseUrlTrailingSlashHandled(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com/v3/');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', []);

        $this->assertSame('https://api.example.com/v3/pets', (string)$captured[0]->getUri());
    }

    // -----------------------------------------------------------------------
    // callOperation() — request building
    // -----------------------------------------------------------------------

    public function testPathParameterSubstitution(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{"id":42}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'get' => [
                    'operationId' => 'getPet',
                    'summary' => 'Get pet',
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('getPet', ['petId' => 42]);

        $this->assertSame('https://api.example.com/pets/42', (string)$captured[0]->getUri());
        $this->assertSame('GET', $captured[0]->getMethod());
    }

    public function testQueryParameters(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '[]')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'parameters' => [
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', ['status' => 'available', 'limit' => 10]);

        $uri = (string)$captured[0]->getUri();
        $this->assertStringContainsString('status=available', $uri);
        $this->assertStringContainsString('limit=10', $uri);
    }

    public function testHeaderParametersSentInRequest(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'delete' => [
                    'operationId' => 'deletePet',
                    'summary' => 'Delete pet',
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'X-Api-Key', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('deletePet', ['petId' => 1, 'X-Api-Key' => 'secret']);

        $this->assertSame(['secret'], $captured[0]->getHeader('X-Api-Key'));
    }

    public function testPostWithJsonBody(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(statusCode: 201, body: '{"id":1,"name":"Fido"}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'post' => [
                    'operationId' => 'createPet',
                    'summary' => 'Create pet',
                    'requestBody' => [
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => ['type' => 'string'],
                                        'status' => ['type' => 'string'],
                                    ],
                                    'required' => ['name'],
                                ],
                            ],
                        ],
                    ],
                    'responses' => ['201' => ['description' => 'created']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $result = $openApi->callOperation('createPet', ['name' => 'Fido', 'status' => 'available']);

        $this->assertSame('POST', $captured[0]->getMethod());
        $this->assertSame(['application/json'], $captured[0]->getHeader('Content-Type'));
        $body = json_decode((string)$captured[0]->getBody(), true);
        $this->assertSame('Fido', $body['name']);
        $this->assertSame('available', $body['status']);
        $this->assertSame('{"id":1,"name":"Fido"}', $result);
    }

    public function testGetWithoutBody(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '[]')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', []);

        // GET should not have Content-Type header
        $this->assertEmpty($captured[0]->getHeader('Content-Type'));
    }

    public function testCustomHeadersSentOnEveryRequest(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(
            spec: $spec,
            client: $client,
            headers: ['Authorization' => 'Bearer my-token', 'X-Custom' => 'value'],
        );
        $openApi->callOperation('listPets', []);

        $this->assertSame(['Bearer my-token'], $captured[0]->getHeader('Authorization'));
        $this->assertSame(['value'], $captured[0]->getHeader('X-Custom'));
    }

    public function testMissingPathParameterThrowsException(): void
    {
        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'get' => [
                    'operationId' => 'getPet',
                    'summary' => 'Get pet',
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing required path parameter: petId');
        $openApi->callOperation('getPet', []);
    }

    // -----------------------------------------------------------------------
    // Error handling
    // -----------------------------------------------------------------------

    public function testHttpErrorThrowsException(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(statusCode: 500)],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAPI call "listPets" failed (500 Internal Server Error)');
        $openApi->callOperation('listPets', []);
    }

    public function testClientFailureIsWrapped(): void
    {
        // A PSR-18 failure that is not a RuntimeException, with a message that must not surface.
        $failure = new class ('Could not connect to https://api.example.com/pets?token=secret') extends Exception implements ClientExceptionInterface {
        };
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException($failure);
        $spec = $this->createSpec([
            '/pets' => ['get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'ok']]]],
        ]);
        $openApi = new OpenApi(spec: $spec, client: $client);

        try {
            $openApi->callOperation('listPets', []);
            $this->fail('A client failure must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('OpenAPI request failed for operation "listPets".', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public static function provideUnencodableCalls(): iterable
    {
        yield 'direct call' => [static fn (OpenApi $openApi) => $openApi->callOperation('createSearch', ['score' => INF])];
        yield 'tool call' => [static fn (OpenApi $openApi) => $openApi->execute(new ToolCall('call_1', 'createSearch', ['score' => INF]))];
    }

    #[DataProvider('provideUnencodableCalls')]
    public function testArgumentsThatCannotBeEncodedThrowBeforeAnyRequest(Closure $call): void
    {
        $spec = $this->createSpec([
            '/searches' => [
                'post' => [
                    'operationId' => 'createSearch',
                    'requestBody' => $this->createJsonBody(['type' => 'object', 'properties' => ['score' => ['type' => 'number']]]),
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');

        try {
            $call(new OpenApi(spec: $spec, client: $client));
            $this->fail('Arguments that are not JSON encodable must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Arguments of OpenAPI operation "createSearch" cannot be encoded as JSON.', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testGetNonExistentToolThrowsException(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'summary' => 'List',
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool "nonexistent" not found in collection');
        $openApi->get('nonexistent');
    }

    // -----------------------------------------------------------------------
    // execute() (ToolCollectionInterface)
    // -----------------------------------------------------------------------

    public function testExecuteReturnsToolResult(): void
    {
        $captured = [];
        $client = $this->createCapturingClient(
            [$this->createResponse(body: '{"id":42}')],
            $captured,
        );

        $spec = $this->createSpec([
            '/pets/{petId}' => [
                'get' => [
                    'operationId' => 'getPet',
                    'summary' => 'Get pet',
                    'parameters' => [
                        ['name' => 'petId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ], 'https://api.example.com');

        $openApi = new OpenApi(spec: $spec, client: $client);

        $toolCall = new ToolCall(id: 'call_123', name: 'getPet', arguments: ['petId' => 42]);
        $result = $openApi->execute(call: $toolCall);

        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertSame('call_123', $result->getToolCallId());
        $this->assertSame('{"id":42}', (string)$result->getContent());
    }

    // -----------------------------------------------------------------------
    // ToolCollectionInterface compliance
    // -----------------------------------------------------------------------

    public function testImplementsToolCollectionInterface(): void
    {
        $spec = $this->createSpec([]);
        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->assertInstanceOf(ToolCollectionInterface::class, $openApi);
    }

    public function testIteratorAndJsonSerialize(): void
    {
        $spec = $this->createSpec([
            '/a' => [
                'get' => [
                    'operationId' => 'opA',
                    'summary' => 'A',
                    'responses' => ['200' => ['description' => 'ok']]
                ]
            ],
            '/b' => [
                'post' => [
                    'operationId' => 'opB',
                    'summary' => 'B',
                    'responses' => ['200' => ['description' => 'ok']]
                ]
            ],
        ]);

        $client = $this->createStub(ClientInterface::class);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $tools = iterator_to_array($openApi->getIterator());
        $this->assertCount(2, $tools);

        $serialized = $openApi->jsonSerialize();
        $this->assertCount(2, $serialized);
    }

    // -----------------------------------------------------------------------
    // Model-controlled arguments
    // -----------------------------------------------------------------------

    /**
     * Spec of an operation that updates a project member.
     */
    private function createMemberSpec(array $operation = []): OpenApiSpec
    {
        return $this->createSpec([
            '/projects/{projectId}/members/{memberId}' => [
                'put' => $operation + [
                    'operationId' => 'updateMember',
                    'parameters' => [
                        ['name' => 'projectId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'memberId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);
    }

    private function createJsonBody(array $schema): array
    {
        return ['content' => ['application/json' => ['schema' => $schema]]];
    }

    public static function provideInvalidPathValues(): iterable
    {
        yield 'parent segment' => ['..'];
        yield 'current segment' => ['.'];
        yield 'empty string' => [''];
        yield 'null' => [null];
        yield 'list' => [['7']];
    }

    #[DataProvider('provideInvalidPathValues')]
    public function testInvalidPathParameterThrowsBeforeAnyRequest(mixed $memberId): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $openApi = new OpenApi(spec: $this->createMemberSpec(), client: $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid value for path parameter: memberId');
        $openApi->callOperation('updateMember', ['projectId' => 42, 'memberId' => $memberId]);
    }

    public function testPathParameterIsEncodedAsOneSegment(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse(), $this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $this->createMemberSpec(), client: $client);

        $openApi->callOperation('updateMember', ['projectId' => 42, 'memberId' => '../admin me']);
        $openApi->callOperation('updateMember', ['projectId' => 42, 'memberId' => true]);

        $this->assertSame(
            'https://api.example.com/projects/42/members/..%2Fadmin%20me',
            (string)$captured[0]->getUri(),
        );
        $this->assertSame('https://api.example.com/projects/42/members/true', (string)$captured[1]->getUri());
    }

    public function testReservedAndConfiguredHeaderParametersAreNotExposed(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'parameters' => [
                        ['name' => 'Authorization', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
                        ['name' => 'accept', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'Content-Type', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'x-tenant', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(
            spec: $spec,
            client: $client,
            headers: ['Authorization' => 'Bearer configured', 'X-Tenant' => 'acme'],
        );

        $tool = $openApi->get('listPets');
        $this->assertInstanceOf(OpenApiTool::class, $tool);
        $this->assertSame(['X-Trace'], array_keys($tool->getHeaderParams()));
        $this->assertSame(['X-Trace'], array_keys($tool->getParameters()['properties']));
        $this->assertArrayNotHasKey('required', $tool->getParameters());

        $openApi->callOperation('listPets', [
            'Authorization' => 'Bearer model',
            'accept' => 'text/html',
            'x-tenant' => 'other',
            'X-Trace' => 'abc',
        ]);

        $this->assertSame(['Bearer configured'], $captured[0]->getHeader('Authorization'));
        $this->assertSame(['acme'], $captured[0]->getHeader('X-Tenant'));
        $this->assertSame(['abc'], $captured[0]->getHeader('X-Trace'));
        $this->assertSame([], $captured[0]->getHeader('Accept'));
    }

    public function testAuthorizationHeaderParameterIsNotExposedWithoutConfiguredHeaders(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'parameters' => [
                        ['name' => 'AUTHORIZATION', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', ['AUTHORIZATION' => 'Bearer model']);

        $this->assertSame([], $captured[0]->getHeader('Authorization'));
    }

    public static function provideInvalidHeaderValues(): iterable
    {
        yield 'line feed' => ["abc\nX-Injected: 1"];
        yield 'carriage return' => ["abc\rX-Injected: 1"];
        yield 'list' => [['abc']];
    }

    #[DataProvider('provideInvalidHeaderValues')]
    public function testInvalidHeaderParameterThrowsBeforeAnyRequest(mixed $value): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'parameters' => [
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid value for header parameter: X-Trace');
        $openApi->callOperation('listPets', ['X-Trace' => $value]);
    }

    public function testBooleanAndNullHeaderParameters(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'parameters' => [
                        ['name' => 'X-Dry-Run', 'in' => 'header', 'schema' => ['type' => 'boolean']],
                        ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse(), $this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('listPets', ['X-Dry-Run' => true, 'X-Trace' => null]);
        $openApi->callOperation('listPets', ['X-Dry-Run' => false]);

        $this->assertSame(['true'], $captured[0]->getHeader('X-Dry-Run'));
        $this->assertSame([], $captured[0]->getHeader('X-Trace'));
        $this->assertSame(['false'], $captured[1]->getHeader('X-Dry-Run'));
    }

    public function testBodyOnlyCarriesDeclaredProperties(): void
    {
        $spec = $this->createMemberSpec([
            'requestBody' => $this->createJsonBody([
                'type' => 'object',
                'properties' => ['displayName' => ['type' => 'string']],
            ]),
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $tool = $openApi->get('updateMember');
        $this->assertFalse($tool->getParameters()['additionalProperties']);

        $openApi->callOperation(
            'updateMember',
            ['projectId' => 42, 'memberId' => '7', 'displayName' => 'Ada', 'role' => 'admin'],
        );

        $this->assertSame('{"displayName":"Ada"}', (string)$captured[0]->getBody());
    }

    public function testValidatorRejectsPropertiesOutsideAClosedBody(): void
    {
        $spec = $this->createMemberSpec([
            'requestBody' => $this->createJsonBody([
                'type' => 'object',
                'properties' => ['displayName' => ['type' => 'string']],
                'additionalProperties' => false,
            ]),
        ]);

        $openApi = new OpenApi(spec: $spec, client: $this->createStub(ClientInterface::class));
        $tool = $openApi->get('updateMember');
        $validator = new JsonSchemaArgumentsValidator();
        $arguments = ['projectId' => 42, 'memberId' => '7', 'displayName' => 'Ada'];

        $validator->validate($tool, new ToolCall('call_1', 'updateMember', $arguments));

        $this->expectException(InvalidArgumentException::class);
        $validator->validate($tool, new ToolCall('call_2', 'updateMember', $arguments + ['role' => 'admin']));
    }

    public static function provideOpenBodySchemas(): iterable
    {
        yield 'additional properties allowed' => [
            ['type' => 'object', 'properties' => ['displayName' => ['type' => 'string']], 'additionalProperties' => true],
        ];
        yield 'additional properties described by a schema' => [
            [
                'type' => 'object',
                'properties' => ['displayName' => ['type' => 'string']],
                'additionalProperties' => ['type' => 'string'],
            ],
        ];
        yield 'no declared property' => [['type' => 'object']];
        yield 'composed schema' => [
            ['allOf' => [['type' => 'object', 'properties' => ['displayName' => ['type' => 'string']]]]],
        ];
    }

    #[DataProvider('provideOpenBodySchemas')]
    public function testOpenBodyKeepsRemainingArguments(array $schema): void
    {
        $spec = $this->createMemberSpec(['requestBody' => $this->createJsonBody($schema)]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->assertArrayNotHasKey('additionalProperties', $openApi->get('updateMember')->getParameters());

        $openApi->callOperation(
            'updateMember',
            ['projectId' => 42, 'memberId' => '7', 'displayName' => 'Ada', 'nickname' => 'ada'],
        );

        $this->assertSame('{"displayName":"Ada","nickname":"ada"}', (string)$captured[0]->getBody());
    }

    public static function provideOperationsWithoutJsonBody(): iterable
    {
        yield 'no request body' => [[]];
        yield 'no JSON content' => [
            ['requestBody' => ['content' => ['application/xml' => ['schema' => ['type' => 'object']]]]],
        ];
        yield 'JSON content without schema' => [
            ['requestBody' => ['content' => ['application/json' => ['example' => ['role' => 'admin']]]]],
        ];
    }

    #[DataProvider('provideOperationsWithoutJsonBody')]
    public function testOperationWithoutJsonBodySendsNoBody(array $operation): void
    {
        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $this->createMemberSpec($operation), client: $client);

        $tool = $openApi->get('updateMember');
        $this->assertInstanceOf(OpenApiTool::class, $tool);
        $this->assertNull($tool->getBodySchema());
        $this->assertFalse($tool->getParameters()['additionalProperties']);

        $openApi->callOperation('updateMember', ['projectId' => 42, 'memberId' => '7', 'role' => 'admin']);

        $this->assertSame('PUT', $captured[0]->getMethod());
        $this->assertSame('https://api.example.com/projects/42/members/7', (string)$captured[0]->getUri());
        $this->assertSame('', (string)$captured[0]->getBody());
        $this->assertSame([], $captured[0]->getHeader('Content-Type'));
    }

    public function testValidatorRejectsArgumentsOfAnOperationWithoutJsonBody(): void
    {
        $openApi = new OpenApi(spec: $this->createMemberSpec(), client: $this->createStub(ClientInterface::class));
        $tool = $openApi->get('updateMember');
        $validator = new JsonSchemaArgumentsValidator();
        $arguments = ['projectId' => 42, 'memberId' => '7'];

        $validator->validate($tool, new ToolCall('call_1', 'updateMember', $arguments));

        $this->expectException(InvalidArgumentException::class);
        $validator->validate($tool, new ToolCall('call_2', 'updateMember', $arguments + ['role' => 'admin']));
    }

    public function testBodyPropertyNamedLikeAParameterIsSentInBoth(): void
    {
        $spec = $this->createSpec([
            '/projects/{id}' => [
                'put' => [
                    'operationId' => 'replaceProject',
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'name', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'dryRun', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                    ],
                    'requestBody' => $this->createJsonBody([
                        'type' => 'object',
                        'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                    ]),
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);
        $openApi->callOperation('replaceProject', ['id' => 42, 'name' => 'Apollo', 'dryRun' => true]);

        $this->assertSame(
            'https://api.example.com/projects/42?name=Apollo&dryRun=true',
            (string)$captured[0]->getUri(),
        );
        $this->assertSame('{"id":42,"name":"Apollo"}', (string)$captured[0]->getBody());
    }

    public function testQueryParametersUseFormStyle(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => [
                    'operationId' => 'listPets',
                    'parameters' => [
                        ['name' => 'archived', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                        ['name' => 'vaccinated', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                        ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                        ['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                        ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'object']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse(), $this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $openApi->callOperation('listPets', [
            'archived' => true,
            'vaccinated' => false,
            'tags' => ['a b', 'c&d'],
            'ids' => [],
            'cursor' => null,
            'q' => 'black cat',
            'filter' => ['status' => 'open'],
        ]);
        $openApi->callOperation('listPets', ['cursor' => null, 'ids' => []]);

        $this->assertSame(
            'https://api.example.com/pets'
            . '?archived=true&vaccinated=false&tags=a%20b&tags=c%26d&q=black%20cat&filter%5Bstatus%5D=open',
            (string)$captured[0]->getUri(),
        );
        $this->assertSame('https://api.example.com/pets', (string)$captured[1]->getUri());
    }

    public function testExecuteKeepsNestedEmptyObjectsInBody(): void
    {
        $spec = $this->createSpec([
            '/searches' => [
                'post' => [
                    'operationId' => 'createSearch',
                    'requestBody' => $this->createJsonBody([
                        'type' => 'object',
                        'properties' => [
                            'filter' => ['type' => 'object'],
                            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'options' => ['type' => 'object'],
                        ],
                    ]),
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse(body: 'done')], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $result = $openApi->execute(ToolCall::fromArray([
            'id' => 'call_1',
            'type' => 'function',
            'function' => [
                'name' => 'createSearch',
                'arguments' => '{"filter":{},"tags":[],"options":{"sort":{}},"role":"admin"}',
            ],
        ]));

        $this->assertSame('{"filter":{},"tags":[],"options":{"sort":{}}}', (string)$captured[0]->getBody());
        $this->assertSame('done', (string)$result->getContent());
    }

    // -----------------------------------------------------------------------
    // Tool names
    // -----------------------------------------------------------------------

    public function testToolNamesOnlyKeepCharactersAcceptedByProviders(): void
    {
        $operation = ['responses' => ['200' => ['description' => 'ok']]];
        $spec = $this->createSpec([
            '/orgs/{org}/repos' => ['get' => ['operationId' => 'repos/list-for-org'] + $operation],
            '/files' => ['get' => ['operationId' => 'drive.files.list'] + $operation],
            '/cafes' => ['get' => ['operationId' => 'listCafés'] + $operation],
            '/long' => ['get' => ['operationId' => str_repeat('a', 70)] + $operation],
        ]);

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse(body: '[]')], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client);

        $this->assertSame(
            ['repos_list-for-org', 'drive_files_list', 'listCaf_s', str_repeat('a', 64)],
            array_map(static fn (OpenApiTool $tool): string => $tool->getName(), iterator_to_array($openApi)),
        );
        $this->assertFalse($openApi->has('drive.files.list'));

        $result = $openApi->execute(new ToolCall(id: 'call_1', name: 'drive_files_list', arguments: []));

        $this->assertSame('https://api.example.com/files', (string)$captured[0]->getUri());
        $this->assertSame('[]', (string)$result->getContent());
    }

    public function testOperationsSharingAToolNameThrow(): void
    {
        $operation = ['responses' => ['200' => ['description' => 'ok']]];
        $spec = $this->createSpec([
            '/a' => ['get' => ['operationId' => 'files.list'] + $operation],
            '/b' => ['get' => ['operationId' => 'files/list'] + $operation],
        ]);

        $openApi = new OpenApi(spec: $spec, client: $this->createStub(ClientInterface::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAPI operations share the tool name "files_list".');
        $openApi->count();
    }

    // -----------------------------------------------------------------------
    // Base URL validation
    // -----------------------------------------------------------------------

    public static function provideInvalidBaseUrls(): iterable
    {
        yield 'relative server URL' => ['/api/v3', null];
        yield 'no server' => [null, null];
        yield 'other scheme' => ['ftp://api.example.com', null];
        yield 'query string' => ['https://api.example.com/v3?token=1', null];
        yield 'fragment' => ['https://api.example.com/v3#section', null];
        yield 'relative override' => ['https://api.example.com', 'api.example.com/v3'];
    }

    #[DataProvider('provideInvalidBaseUrls')]
    public function testInvalidBaseUrlThrowsAtInitialization(?string $serverUrl, ?string $baseUrl): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'ok']]],
            ],
        ], $serverUrl);

        $openApi = new OpenApi(spec: $spec, client: $this->createStub(ClientInterface::class), baseUrl: $baseUrl);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'OpenAPI base URL must be an absolute http(s) URL without query or fragment; pass baseUrl.'
        );
        $openApi->count();
    }

    public function testBaseUrlOverridesARelativeServerUrl(): void
    {
        $spec = $this->createSpec([
            '/pets' => [
                'get' => ['operationId' => 'listPets', 'responses' => ['200' => ['description' => 'ok']]],
            ],
        ], '/api/v3');

        $captured = [];
        $client = $this->createCapturingClient([$this->createResponse()], $captured);
        $openApi = new OpenApi(spec: $spec, client: $client, baseUrl: 'HTTPS://api.example.com/api/v3');
        $openApi->callOperation('listPets', []);

        $this->assertSame('/api/v3/pets', $captured[0]->getUri()->getPath());
        $this->assertSame('api.example.com', $captured[0]->getUri()->getHost());
    }

    public function testConfiguredHeadersAreHiddenFromStackTraces(): void
    {
        $headers = (new ReflectionMethod(OpenApi::class, '__construct'))->getParameters()[2];

        $this->assertSame('headers', $headers->getName());
        $this->assertCount(1, $headers->getAttributes(SensitiveParameter::class));
    }
}
