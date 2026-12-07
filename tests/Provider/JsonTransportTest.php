<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

#[CoversClass(JsonTransport::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ProviderException::class)]
class JsonTransportTest extends TestCase
{
    private string|false $ignoreArgs;

    protected function setUp(): void
    {
        // Keep the arguments in stack traces, as a production configuration may do.
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if ($this->ignoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
    }

    public function testPostSendsJsonBodyWithHeaders(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): Response {
                $this->assertSame('POST', $request->getMethod());
                $this->assertSame('https://api.example.test/v1', (string) $request->getUri());
                $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
                $this->assertSame('Bearer key', $request->getHeaderLine('Authorization'));
                $this->assertSame('{"prompt":"Draw"}', (string) $request->getBody());

                return new Response('{}');
            }
        );
        $response = (new JsonTransport($client))->post(
            'provider',
            'https://api.example.test/v1',
            ['prompt' => 'Draw'],
            ['Authorization' => 'Bearer key']
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testPostRejectsBodyThatCannotBeEncodedWithoutKeepingIt(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');

        try {
            (new JsonTransport($client))->post(
                'provider',
                'https://api.example.test/v1',
                ['prompt' => "secret \xB1\x31"],
                ['Authorization' => 'Bearer key']
            );
            $this->fail('A body with invalid UTF-8 must be rejected.');
        } catch (InvalidArgumentException $failure) {
            $this->assertSame('The request cannot be encoded as JSON.', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
            $trace = $this->transportFrames($failure);
            $this->assertStringNotContainsString('secret', $trace);
            $this->assertStringNotContainsString('Bearer key', $trace);
        }
    }

    public function testTransportFailureDoesNotKeepTheRequest(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException(
            new class ('refused') extends RuntimeException implements ClientExceptionInterface {
            }
        );

        try {
            (new JsonTransport($client))->post(
                'provider',
                'https://api.example.test/v1',
                ['prompt' => 'secret'],
                ['Authorization' => 'Bearer key']
            );
            $this->fail('A client failure must be reported.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::TRANSPORT, $failure->getKind());
            $trace = $this->transportFrames($failure);
            $this->assertStringNotContainsString('secret', $trace);
            $this->assertStringNotContainsString('Bearer key', $trace);
        }
    }

    public function testResponseAndStreamedBodyAreDecodedAlike(): void
    {
        $transport = new JsonTransport($this->createStub(ClientInterface::class));

        $this->assertSame(['a' => 1], $transport->decode('provider', new Response('{"a":1}')));
        $this->assertSame(['a' => 1], $transport->decodeBody('provider', '{"a":1}'));
    }

    #[TestWith(['{"secret":', 'The provider returned invalid JSON.'])]
    #[TestWith(['"secret"', 'Expected a JSON response object.'])]
    public function testUndecodableBodyKeepsTheRequestIdButNotTheBody(string $body, string $message): void
    {
        $transport = new JsonTransport($this->createStub(ClientInterface::class));
        $attempts = [
            static fn (): array => $transport->decode('provider', new Response($body, headers: ['x-request-id' => 'req-1'])),
            static fn (): array => $transport->decodeBody('provider', $body, 'req-1'),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('An undecodable body must be rejected.');
            } catch (ProviderException $failure) {
                $this->assertSame($message, $failure->getMessage());
                $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
                $this->assertSame('req-1', $failure->getRequestId());
                $this->assertSame('provider', $failure->getProviderId());
                $this->assertStringNotContainsString('secret', $this->transportFrames($failure));
            }
        }
    }

    /** Dump of the arguments kept by the stack frames of the transport. */
    private function transportFrames(Throwable $failure): string
    {
        return print_r(array_filter(
            $failure->getTrace(),
            fn (array $frame): bool => ($frame['class'] ?? null) === JsonTransport::class
        ), true);
    }
}
