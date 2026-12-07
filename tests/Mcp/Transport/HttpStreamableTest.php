<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Mcp\Transport;

use ByCerfrance\LlmApiLib\Mcp\Transport\HttpStreamable;
use ByCerfrance\LlmApiLib\Mcp\Transport\TransportInterface;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\SseEvent;
use Closure;
use Exception;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;

#[CoversClass(HttpStreamable::class)]
#[UsesClass(SseDecoder::class)]
#[UsesClass(SseEvent::class)]
class HttpStreamableTest extends TestCase
{
    /**
     * Create a mock PSR-7 Response.
     */
    private function createResponse(
        int $statusCode = 200,
        string $body = '',
        array $headers = [],
    ): ResponseInterface {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getContents')->willReturn($body);
        $stream->method('__toString')->willReturn($body);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getReasonPhrase')->willReturn(
            match (true) {
                $statusCode === 200 => 'OK',
                $statusCode === 202 => 'Accepted',
                $statusCode === 400 => 'Bad Request',
                $statusCode === 404 => 'Not Found',
                $statusCode === 405 => 'Method Not Allowed',
                $statusCode === 500 => 'Internal Server Error',
                default => 'Unknown',
            }
        );
        $response->method('getBody')->willReturn($stream);
        $response->method('getHeaderLine')
            ->willReturnCallback(fn (string $name): string => $headers[$name] ?? '');
        $response->method('getHeader')
            ->willReturnCallback(fn (string $name): array => isset($headers[$name]) ? [$headers[$name]] : []);

        return $response;
    }

    /**
     * A PSR-18 failure that is not a RuntimeException, with a message that must not surface.
     */
    private function createClientFailure(): ClientExceptionInterface
    {
        return new class ('Could not connect to https://user:secret@mcp.example.com/mcp') extends Exception implements ClientExceptionInterface {
        };
    }

    /**
     * Create a mock PSR-18 client that captures requests and returns responses.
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
    // TransportInterface compliance
    // -----------------------------------------------------------------------

    public function testImplementsTransportInterface(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->assertInstanceOf(TransportInterface::class, $transport);
    }

    public function testHeadersAreHiddenFromStackTraces(): void
    {
        $parameters = (new ReflectionMethod(HttpStreamable::class, '__construct'))->getParameters();
        $sensitive = array_filter(
            $parameters,
            static fn (ReflectionParameter $parameter): bool => $parameter->getAttributes(SensitiveParameter::class) !== [],
        );

        $this->assertSame(['headers'], array_values(array_map(
            static fn (ReflectionParameter $parameter): string => $parameter->getName(),
            $sensitive,
        )));
    }

    // -----------------------------------------------------------------------
    // request() tests
    // -----------------------------------------------------------------------

    public function testRequestReturnsJsonBody(): void
    {
        $jsonBody = '{"jsonrpc":"2.0","id":1,"result":{"tools":[]}}';
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(body: $jsonBody, headers: ['Content-Type' => 'application/json']),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $result = $transport->request('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');

        $this->assertSame($jsonBody, $result);
    }

    public function testRequestSendsPostWithCorrectHeaders(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json']
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{"test":true}');

        $this->assertCount(1, $captured);
        $req = $captured[0];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://mcp.example.com/mcp', (string)$req->getUri());
        $this->assertSame(['application/json'], $req->getHeader('Content-Type'));
        $this->assertSame(['application/json, text/event-stream'], $req->getHeader('Accept'));
    }

    public function testRequestSendsCustomHeaders(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json']
            ),
        ], $captured);

        $transport = new HttpStreamable(
            uri: 'https://mcp.example.com/mcp',
            client: $client,
            headers: ['Authorization' => 'Bearer my-token', 'X-Custom' => 'value'],
        );
        $transport->request('{}');

        $req = $captured[0];
        $this->assertSame(['Bearer my-token'], $req->getHeader('Authorization'));
        $this->assertSame(['value'], $req->getHeader('X-Custom'));
    }

    public function testRequestReadsABufferedSseResponse(): void
    {
        $response = '{"jsonrpc":"2.0","id":7,"result":{"tools":[]}}';
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: ": keep-alive\n\n"
                    . "event: message\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\n"
                    . "event: ping\ndata: ignored\n\n"
                    . "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/message\"}\n\n"
                    . "data: $response\n\n"
                    . "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/late\"}\n\n",
                headers: ['Content-Type' => 'text/event-stream; charset=utf-8', 'Mcp-Session-Id' => 'sse-session'],
            ),
        ], $captured);
        $notifications = [];
        $transport = new HttpStreamable(
            'https://mcp.example.com/mcp',
            $client,
            notificationHandler: static function (array $notification) use (&$notifications): void {
                $notifications[] = $notification['method'];
            },
        );

        $this->assertSame($response, $transport->request('{"jsonrpc":"2.0","id":7,"method":"tools/list"}'));
        // Notifications are delivered in order; the stream is not read past the correlated response.
        $this->assertSame(['notifications/progress', 'notifications/message'], $notifications);
        $this->assertSame('sse-session', $transport->getSessionId());
    }

    public function testBufferedSseResponseNeedsNoNotificationHandler(): void
    {
        $response = '{"jsonrpc":"2.0","id":"a","error":{"code":-32601,"message":"Method not found"}}';
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\ndata: $response\n\n",
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->assertSame($response, $transport->request('{"jsonrpc":"2.0","id":"a","method":"tools/list"}'));
    }

    public static function unusableSseBodies(): iterable
    {
        yield 'no event' => ['', 'MCP SSE interrupted before the correlated response. Request was not replayed.'];
        yield 'notification only' => [
            "data: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\"}\n\n",
            'MCP SSE interrupted before the correlated response. Request was not replayed.',
        ];
        yield 'unterminated response' => [
            'data: {"jsonrpc":"2.0","id":1,"result":{}}',
            'MCP SSE interrupted before the correlated response. Request was not replayed.',
        ];
        yield 'response to another request' => [
            "data: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{}}\n\n",
            'MCP response ID or result/error envelope is invalid.',
        ];
        yield 'server request' => [
            "data: {\"jsonrpc\":\"2.0\",\"id\":\"server\",\"method\":\"sampling/createMessage\"}\n\n",
            'Server-initiated MCP requests are not supported.',
        ];
        yield 'invalid JSON' => ["data: {not json\n\n", 'MCP server returned invalid JSON.'];
    }

    #[DataProvider('unusableSseBodies')]
    public function testBufferedSseResponseWithoutCorrelatedResponseThrows(string $body, string $message): void
    {
        $captured = [];
        // The request is sent once: it is not replayed.
        $client = $this->createCapturingClient([
            $this->createResponse(body: $body, headers: ['Content-Type' => 'text/event-stream']),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $transport->request('{"jsonrpc":"2.0","id":1,"method":"tools/call"}');
    }

    public function testInvalidJsonInBufferedSseResponseKeepsItsCause(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(body: "data: {secret payload\n\n", headers: ['Content-Type' => 'text/event-stream']),
        ], $captured);

        try {
            (new HttpStreamable('https://mcp.example.com/mcp', $client))->request('{"jsonrpc":"2.0","id":1,"method":"tools/call"}');
            $this->fail('Invalid JSON must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('MCP server returned invalid JSON.', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testBufferedSseResponseCannotAnswerARequestWithoutId(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(body: "data: {}\n\n", headers: ['Content-Type' => 'text/event-stream']),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected a JSON-RPC request with an ID.');
        $transport->request('not json');
    }

    public function testBufferedSseResponseDoesNotNegotiateTheProtocolVersion(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: "data: {\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"protocolVersion\":\"2024-11-05\"}}\n\n",
                headers: ['Content-Type' => 'text/event-stream'],
            ),
            $this->createResponse(body: '{"jsonrpc":"2.0","id":2,"result":{}}', headers: ['Content-Type' => 'application/json']),
        ], $captured);

        // As with a JSON answer, the version is left to the caller on the buffered path.
        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{"jsonrpc":"2.0","id":1,"method":"initialize"}');
        $transport->request('{"jsonrpc":"2.0","id":2,"method":"tools/list"}');

        $this->assertSame('', $captured[1]->getHeaderLine('MCP-Protocol-Version'));
    }

    public function testRequestThrowsOnUnexpectedContentType(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(body: '<html>', headers: ['Content-Type' => 'text/html']),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected MCP response content type: text/html');
        $transport->request('{}');
    }

    public function testRequestThrowsOnHttpError(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(statusCode: 500),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP HTTP error (500 Internal Server Error)');
        $transport->request('{}');
    }

    public function testRequestThrowsOnSessionExpired404(): void
    {
        $captured = [];
        // First request: initialize (sets session)
        // Second request: 404 (session expired)
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess-123'],
            ),
            $this->createResponse(statusCode: 404),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        // First request captures session ID
        $transport->request('{}');
        $this->assertSame('sess-123', $transport->getSessionId());

        // Second request gets 404 with active session → session expired
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP session expired (404)');
        $transport->request('{}');
    }

    public function testRequestHandlesContentTypeWithCharset(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json; charset=utf-8'],
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $result = $transport->request('{}');

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $result);
    }

    // -----------------------------------------------------------------------
    // PSR-18 client failures
    // -----------------------------------------------------------------------

    public static function clientCalls(): iterable
    {
        yield 'request' => [static fn (HttpStreamable $transport) => $transport->request('{"jsonrpc":"2.0","id":1,"method":"initialize"}')];
        yield 'notify' => [static fn (HttpStreamable $transport) => $transport->notify('{"jsonrpc":"2.0","method":"notifications/initialized"}')];
    }

    #[DataProvider('clientCalls')]
    public function testClientFailureIsWrapped(Closure $call): void
    {
        $failure = $this->createClientFailure();
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException($failure);

        try {
            $call(new HttpStreamable('https://user:secret@mcp.example.com/mcp', $client));
            $this->fail('A client failure must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('MCP transport failure.', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testClientFailureOnCloseIsWrappedAndDropsTheSession(): void
    {
        $failure = $this->createClientFailure();
        $responses = [
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess'],
            ),
        ];
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(
            static function () use (&$responses, $failure): ResponseInterface {
                return array_shift($responses) ?? throw $failure;
            },
        );
        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');

        try {
            $transport->close();
            $this->fail('A client failure must surface.');
        } catch (RuntimeException $exception) {
            $this->assertSame('MCP transport failure.', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertNull($transport->getSessionId());
        }
    }

    // -----------------------------------------------------------------------
    // Session ID management
    // -----------------------------------------------------------------------

    public function testSessionIdCapturedOnRequest(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'my-session'],
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $this->assertNull($transport->getSessionId());

        $transport->request('{}');
        $this->assertSame('my-session', $transport->getSessionId());
    }

    public function testSessionIdCapturedOnNotify(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(statusCode: 202, headers: ['Mcp-Session-Id' => 'notify-session']),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->notify('{}');

        $this->assertSame('notify-session', $transport->getSessionId());
    }

    public function testSessionIdSentOnSubsequentRequests(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            // First: response with session ID
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess-42'],
            ),
            // Second: subsequent request
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":2,"result":{}}',
                headers: ['Content-Type' => 'application/json'],
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');
        $transport->request('{}');

        // First request should NOT have session ID
        $this->assertEmpty($captured[0]->getHeader('Mcp-Session-Id'));

        // Second request SHOULD have session ID
        $this->assertSame(['sess-42'], $captured[1]->getHeader('Mcp-Session-Id'));
    }

    public function testNoSessionIdWhenServerDoesNotProvideOne(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json'],
            ),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');

        $this->assertNull($transport->getSessionId());
    }

    // -----------------------------------------------------------------------
    // notify() tests
    // -----------------------------------------------------------------------

    public function testNotifyAccepts202(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(statusCode: 202),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->notify('{"jsonrpc":"2.0","method":"notifications/initialized"}');

        $this->assertCount(1, $captured);
        $this->assertSame('POST', $captured[0]->getMethod());
    }

    public function testNotifyAccepts200(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(statusCode: 200),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->notify('{}'); // Should not throw
    }

    public function testNotifyThrowsOnUnexpectedStatus(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(statusCode: 400),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MCP HTTP error (400 Bad Request)');
        $transport->notify('{}');
    }

    // -----------------------------------------------------------------------
    // close() tests
    // -----------------------------------------------------------------------

    public function testCloseSendsDeleteWithSessionId(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            // First: request that sets session ID
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'close-session'],
            ),
            // Second: DELETE response
            $this->createResponse(statusCode: 200),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');
        $transport->close();

        $this->assertCount(2, $captured);
        $deleteReq = $captured[1];
        $this->assertSame('DELETE', $deleteReq->getMethod());
        $this->assertSame(['close-session'], $deleteReq->getHeader('Mcp-Session-Id'));
    }

    public function testCloseHandles405Silently(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess'],
            ),
            $this->createResponse(statusCode: 405),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');
        $transport->close(); // Should not throw

        $this->assertNull($transport->getSessionId());
    }

    public function testCloseWithoutSessionIsNoop(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->close(); // No session, no-op
    }

    public function testCloseResetsSessionId(): void
    {
        $captured = [];
        $client = $this->createCapturingClient([
            $this->createResponse(
                body: '{"jsonrpc":"2.0","id":1,"result":{}}',
                headers: ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess'],
            ),
            $this->createResponse(statusCode: 200),
        ], $captured);

        $transport = new HttpStreamable('https://mcp.example.com/mcp', $client);
        $transport->request('{}');
        $this->assertSame('sess', $transport->getSessionId());

        $transport->close();
        $this->assertNull($transport->getSessionId());
    }
}
