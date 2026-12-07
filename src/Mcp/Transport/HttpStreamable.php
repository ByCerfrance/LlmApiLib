<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Mcp\Transport;

use Berlioz\Http\Message\Request;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use Closure;
use JsonException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * MCP Streamable HTTP with optional progressive JSON/SSE delivery.
 *
 * Sends JSON-RPC messages as HTTP POST requests to a single MCP endpoint.
 * Manages session lifecycle via the Mcp-Session-Id header.
 *
 * The server may answer a request with JSON or with an SSE stream. By default the PSR-18 client sends the
 * request and the answer is read in one piece, once the client has received it entirely: the notifications of an
 * SSE answer are then handed to the notification handler just before the response is returned. With a streaming
 * transport, requests go through it instead and the events are handled as they arrive.
 *
 * @see https://modelcontextprotocol.io/specification/2025-03-26/basic/transports#streamable-http
 */
class HttpStreamable implements TransportInterface
{
    private ?string $sessionId = null;
    private ?string $negotiatedVersion = null;

    /**
     * @param string $uri MCP endpoint URL (e.g. https://example.com/mcp)
     * @param ClientInterface $client PSR-18 HTTP client
     * @param array<string, string> $headers Additional HTTP headers (e.g. Authorization)
     * @param StreamingTransportInterface|null $streamingTransport Sends the requests and reads their answers
     *                                                             progressively, instead of the PSR-18 client
     * @param (Closure(array<string, mixed> $notification): void)|null $notificationHandler Receives each notification
     *        of an SSE answer as its decoded JSON-RPC message (`jsonrpc`, `method` and optional `params`); the return
     *        value is ignored
     */
    public function __construct(
        private readonly string $uri,
        private readonly ClientInterface $client,
        #[SensitiveParameter]
        private readonly array $headers = [],
        private readonly ?StreamingTransportInterface $streamingTransport = null,
        private readonly ?Closure $notificationHandler = null,
    ) {
    }

    #[Override]
    public function request(string $body): string
    {
        if ($this->streamingTransport !== null) {
            return $this->requestProgressively($body);
        }
        $response = $this->sendHttpPost($body);

        $this->captureSessionId($response);

        $contentType = $this->parseContentType($response);

        if (str_starts_with($contentType, 'text/event-stream')) {
            // The stream is already complete. As with a JSON answer on this path, no protocol version is negotiated.
            return $this->readEventStream([$response->getBody()->getContents()], $this->decodeRequest($body), false);
        }

        if (!str_starts_with($contentType, 'application/json')) {
            throw new RuntimeException(
                sprintf('Unexpected MCP response content type: %s', $contentType)
            );
        }

        return $response->getBody()->getContents();
    }

    #[Override]
    public function notify(string $body): void
    {
        $response = $this->sendHttpPost($body);

        $this->captureSessionId($response);

        $statusCode = $response->getStatusCode();

        if ($statusCode !== 200 && $statusCode !== 202) {
            throw new RuntimeException(
                sprintf('MCP notification failed (%d %s)', $statusCode, $response->getReasonPhrase())
            );
        }
    }

    #[Override]
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    #[Override]
    public function close(): void
    {
        if (null === $this->sessionId) {
            $this->negotiatedVersion = null;

            return;
        }

        try {
            $request = new Request(
                method: 'DELETE',
                uri: $this->uri,
                headers: $this->buildHeaders(),
            );
            $response = $this->sendRequest($request);

            // 405 = server does not support client-initiated shutdown, that's OK
            $statusCode = $response->getStatusCode();

            if (!in_array($statusCode, [200, 202, 204, 404, 405], true)) {
                throw new RuntimeException(
                    sprintf('MCP shutdown failed (%d %s)', $statusCode, $response->getReasonPhrase())
                );
            }
        } finally {
            $this->sessionId = null;
            $this->negotiatedVersion = null;
        }
    }

    /**
     * Send an HTTP POST request to the MCP endpoint.
     */
    private function sendHttpPost(string $body): ResponseInterface
    {
        $request = new Request(
            method: Request::HTTP_METHOD_POST,
            uri: $this->uri,
            body: $body,
            headers: array_merge(
                $this->buildHeaders(),
                [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json, text/event-stream',
                ],
            ),
        );

        $response = $this->sendRequest($request);

        $statusCode = $response->getStatusCode();

        if ($statusCode >= 400) {
            if ($statusCode === 404 && null !== $this->sessionId) {
                if ($this->streamingTransport !== null) {
                    $this->sessionId = null;
                    $this->negotiatedVersion = null;
                }

                throw new RuntimeException(
                    'MCP session expired (404). Client should re-initialize with a new session.'
                );
            }

            throw new RuntimeException(
                sprintf('MCP HTTP error (%d %s)', $statusCode, $response->getReasonPhrase())
            );
        }

        return $response;
    }

    /**
     * @throws RuntimeException When the PSR-18 client fails
     */
    private function sendRequest(RequestInterface $request): ResponseInterface
    {
        try {
            return $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            // The client's message may hold the endpoint URL: it is only kept as the previous exception.
            throw new RuntimeException('MCP transport failure.', previous: $exception);
        }
    }

    /**
     * Build HTTP headers including session ID if available.
     *
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $headers = $this->headers;

        if (null !== $this->sessionId) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        if ($this->negotiatedVersion !== null) {
            $headers['MCP-Protocol-Version'] = $this->negotiatedVersion;
        }

        return $headers;
    }

    /**
     * Capture the Mcp-Session-Id header from the response if present.
     */
    private function captureSessionId(ResponseInterface $response): void
    {
        $header = $response->getHeader('Mcp-Session-Id');

        if (!empty($header)) {
            $this->sessionId = $header[0];
        }
    }

    /**
     * Parse Content-Type header from response, stripping any charset/parameters.
     */
    private function parseContentType(ResponseInterface $response): string
    {
        $header = $response->getHeaderLine('Content-Type');
        $parts = explode(';', $header, 2);

        return trim($parts[0]);
    }

    /**
     * Decode the request an answer is correlated with.
     *
     * @throws RuntimeException When the body is not a JSON-RPC request with an ID
     */
    private function decodeRequest(string $body): array
    {
        $rpc = json_decode($body, true);

        if (!is_array($rpc) || ($rpc['jsonrpc'] ?? null) !== '2.0' || !isset($rpc['id'])
            || (!is_int($rpc['id']) && !is_string($rpc['id']))) {
            throw new RuntimeException('Expected a JSON-RPC request with an ID.');
        }

        return $rpc;
    }

    /**
     * Read SSE events up to the response correlated with the request; notifications go to the handler on the way.
     *
     * @param iterable<string> $chunks
     *
     * @throws RuntimeException When an event is invalid or the stream ends before the correlated response
     */
    private function readEventStream(iterable $chunks, array $rpc, bool $negotiate): string
    {
        foreach ((new SseDecoder())->events($chunks) as $event) {
            if ($event->event !== 'message') {
                continue;
            }

            if ($this->correlate(self::decodeMessage($event->data), $rpc, $negotiate)) {
                return $event->data;
            }
        }

        throw new RuntimeException('MCP SSE interrupted before the correlated response. Request was not replayed.');
    }

    /**
     * @throws RuntimeException When the server did not send JSON
     */
    private static function decodeMessage(string $json): mixed
    {
        try {
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('MCP server returned invalid JSON.', previous: $exception);
        }
    }

    private function requestProgressively(string $body): string
    {
        $rpc = $this->decodeRequest($body);
        $response = $this->streamingTransport->open(new Request(
            method: 'POST',
            uri: $this->uri,
            body: $body,
            headers: [...$this->buildHeaders(), 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream']
        ));

        try {
            $status = $response->getStatusCode();

            if ($status === 404 && $this->sessionId !== null) {
                $this->sessionId = null;
                $this->negotiatedVersion = null;

                throw new RuntimeException('MCP session expired (404). Explicit shutdown and re-initialization required.');
            }

            if ($status < 200 || $status >= 300) {
                throw new RuntimeException(sprintf('MCP HTTP error (%d).', $status));
            }
            $session = $response->getHeaderLine('Mcp-Session-Id');

            if ($session !== '') {
                $this->sessionId = $session;
            }
            $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));

            if ($type === 'text/event-stream') {
                return $this->readEventStream($response->chunks(), $rpc, true);
            }

            if ($type !== 'application/json') {
                throw new RuntimeException('Unexpected MCP response content type.');
            }
            $json = '';

            foreach ($response->chunks() as $chunk) {
                $json .= $chunk;

                if (strlen($json) > 16777216) {
                    throw new RuntimeException('MCP JSON response exceeds size limit.');
                }
            }

            if (!$this->correlate(self::decodeMessage($json), $rpc, true)) {
                throw new RuntimeException('Expected a correlated JSON-RPC response.');
            }

            return $json;
        } finally {
            $response->close();
        }
    }

    /**
     * @param bool $negotiate Whether the protocol version of an initialize response is checked, then sent with
     *                        the next requests
     */
    private function correlate(mixed $message, array $request, bool $negotiate): bool
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            throw new RuntimeException('Invalid MCP JSON-RPC message.');
        }

        if (isset($message['method'])) {
            if (!is_string($message['method']) || array_key_exists('result', $message) || array_key_exists('error', $message)) {
                throw new RuntimeException('Invalid MCP notification envelope.');
            }

            if (array_key_exists('id', $message)) {
                throw new RuntimeException('Server-initiated MCP requests are not supported.');
            }

            if ($this->notificationHandler !== null) {
                ($this->notificationHandler)($message);
            }

            return false;
        }

        if (($message['id'] ?? null) !== $request['id']
            || array_key_exists('result', $message) === array_key_exists('error', $message)) {
            throw new RuntimeException('MCP response ID or result/error envelope is invalid.');
        }

        if ($negotiate && ($request['method'] ?? null) === 'initialize' && isset($message['result'])) {
            $version = $message['result']['protocolVersion'] ?? null;

            if (!in_array($version, ['2025-03-26', '2025-06-18'], true)) {
                throw new RuntimeException('Unsupported negotiated MCP protocol version.');
            }
            $this->negotiatedVersion = $version;
        }

        return true;
    }
}
