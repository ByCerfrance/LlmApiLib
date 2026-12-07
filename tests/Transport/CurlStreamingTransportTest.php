<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Transport;

use Berlioz\Http\Message\Request;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\FixtureServer;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingResponse;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;

#[CoversClass(CurlStreamingTransport::class)]
#[CoversClass(CurlStreamingResponse::class)]
#[RequiresPhpExtension('curl')]
#[RequiresFunction('proc_open')]
class CurlStreamingTransportTest extends TestCase
{
    public function testFirstBytesArriveBeforeServerProducesRemainingBody(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $signal = tempnam(sys_get_temp_dir(), 'llm-stream-');
        unlink($signal);
        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0', '-S', $address, __DIR__ . '/Fixture/server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $response = null;

        try {
            $ready = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $probe = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.05);

                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(10000);
            }
            $this->assertTrue($ready, 'Local fixture server must start.');
            $response = (new CurlStreamingTransport(8000))->open(new Request(method: 'GET', uri: 'http://' . $address . '/?signal=' . rawurlencode($signal)));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringStartsWith('text/event-stream', $response->getHeaderLine('Content-Type'));
            $body = '';

            foreach ($response->chunks() as $chunk) {
                $body .= $chunk;

                if (str_contains($body, "data: first\n\n")) {
                    touch($signal);
                }
            }
            $this->assertStringContainsString('data: progressive', $body);
            $this->assertStringNotContainsString('data: buffered', $body);
            $response->close();
        } finally {
            $response?->close();
            proc_terminate($process);

            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);

            if (is_file($signal)) {
                unlink($signal);
            }
        }
        // Destroy the response within this test so its destructor is not attributed to a later one.
        $response = null;
        gc_collect_cycles();
    }

    public function testSilentStreamFailsAfterTheIdleTimeout(): void
    {
        $server = FixtureServer::start();
        $response = null;

        try {
            // The fixture sends a first event, then stays silent for five seconds.
            $response = (new CurlStreamingTransport(idleTimeoutMs: 300))->open(new Request(method: 'GET', uri: $server->url(['signal' => 'never'])));
            $started = microtime(true);
            $body = '';

            try {
                foreach ($response->chunks() as $chunk) {
                    $body .= $chunk;
                }
                $this->fail('A silent stream must fail.');
            } catch (RuntimeException $failure) {
                $this->assertSame('Streaming transport received no data within the idle timeout.', $failure->getMessage());
            }
            $this->assertStringContainsString('data: first', $body);
            $this->assertLessThan(3.0, microtime(true) - $started);
        } finally {
            $response?->close();
            $server->stop();
        }
        $response = null;
        gc_collect_cycles();
    }

    public function testTotalTimeoutCutsTheTransferWhenSet(): void
    {
        $server = FixtureServer::start();
        $response = null;

        try {
            $response = (new CurlStreamingTransport(idleTimeoutMs: 8000, totalTimeoutMs: 300))->open(new Request(method: 'GET', uri: $server->url(['signal' => 'never'])));
            $started = microtime(true);

            try {
                iterator_to_array($response->chunks(), false);
                $this->fail('The total timeout must cut the transfer.');
            } catch (RuntimeException $failure) {
                $this->assertSame('Streaming transport interrupted.', $failure->getMessage());
            }
            $this->assertLessThan(3.0, microtime(true) - $started);
        } finally {
            $response?->close();
            $server->stop();
        }
        $response = null;
        gc_collect_cycles();
    }

    #[TestWith([0, 10000, null])]
    #[TestWith([120000, 0, null])]
    #[TestWith([120000, 10000, 0])]
    public function testTimeoutsMustBePositive(int $idle, int $connect, ?int $total): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CurlStreamingTransport($idle, $connect, $total);
    }

    public function testStreamOutlastsTheIdleTimeoutWhileDataKeepsArriving(): void
    {
        $server = FixtureServer::start();
        $response = null;

        try {
            // Eight events, 50 ms apart: the stream lasts longer than the idle timeout, no silence does.
            $response = (new CurlStreamingTransport(idleTimeoutMs: 250))->open(new Request(method: 'GET', uri: $server->url(['mode' => 'trickle', 'count' => 8, 'interval' => 50])));
            $started = microtime(true);
            $body = implode('', iterator_to_array($response->chunks(), false));

            $this->assertSame(8, substr_count($body, 'data: '));
            $this->assertGreaterThan(0.25, microtime(true) - $started);
        } finally {
            $response?->close();
            $server->stop();
        }
        $response = null;
        gc_collect_cycles();
    }

    public function testSlowConsumerDoesNotTripTheIdleTimeout(): void
    {
        $server = FixtureServer::start();
        $response = null;

        try {
            // The second event comes 300 ms after the first one: the consumer spends most of that time, not the network.
            $response = (new CurlStreamingTransport(idleTimeoutMs: 200))->open(new Request(method: 'GET', uri: $server->url(['mode' => 'trickle', 'count' => 2, 'interval' => 300])));
            $body = '';

            foreach ($response->chunks() as $chunk) {
                if ($body === '') {
                    usleep(250000);
                }
                $body .= $chunk;
            }

            $this->assertSame("data: 0\n\ndata: 1\n\n", $body);
        } finally {
            $response?->close();
            $server->stop();
        }
        $response = null;
        gc_collect_cycles();
    }

    public function testSilenceBeforeTheResponseHeadersFailsAfterTheIdleTimeout(): void
    {
        $server = FixtureServer::start();
        $response = null;

        try {
            $response = (new CurlStreamingTransport(idleTimeoutMs: 150))->open(new Request(method: 'GET', uri: $server->url(['mode' => 'silent'])));
            $started = microtime(true);

            try {
                $response->getStatusCode();
                $this->fail('A server that never answers must fail.');
            } catch (RuntimeException $failure) {
                $this->assertSame('Streaming transport received no data within the idle timeout.', $failure->getMessage());
            }
            $this->assertLessThan(2.0, microtime(true) - $started);
        } finally {
            $response?->close();
            $server->stop();
        }
        $response = null;
        gc_collect_cycles();
    }

    public function testMissingExtensionIsAConfigurationErrorNotATransportFailure(): void
    {
        $transport = new readonly class () extends CurlStreamingTransport {
            #[Override]
            protected function isAvailable(): bool
            {
                return false;
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The cURL extension is required for progressive HTTP streaming.');
        $transport->open(new Request(method: 'GET', uri: 'http://127.0.0.1/'));
    }

    /** The request carries the Authorization header: it must not appear in stack traces. */
    #[TestWith([StreamingTransportInterface::class, 'open'])]
    #[TestWith([CurlStreamingTransport::class, 'open'])]
    #[TestWith([CurlStreamingResponse::class, '__construct'])]
    public function testRequestIsHiddenFromStackTraces(string $class, string $method): void
    {
        $parameter = (new ReflectionMethod($class, $method))->getParameters()[0];

        $this->assertSame('request', $parameter->getName());
        $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class));
    }

    public function testProxyTunnelHeadersAreNotTakenForTheResponse(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixture/proxy.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        // libcurl reads the lowercase variables first.
        $environment = ['https_proxy' => getenv('https_proxy'), 'no_proxy' => getenv('no_proxy')];
        $response = null;

        try {
            $address = trim((string) fgets($pipes[1]));
            $this->assertNotSame('', $address, 'Local fixture proxy must start.');
            putenv('https_proxy=http://' . $address);
            putenv('no_proxy=');
            // The proxy resolves the host: the name is never looked up and no request leaves the machine.
            $response = (new CurlStreamingTransport(8000))->open(new Request(method: 'GET', uri: 'https://origin.invalid/'));
            // The tunnel is established, then closed: its 200 status is not the status of the response.
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Streaming transport failed before response headers.');
            $response->getStatusCode();
        } finally {
            $response?->close();

            foreach ($environment as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            proc_terminate($process);

            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
            // Destroy the response within this test so its destructor is not attributed to a later one.
            $response = null;
            gc_collect_cycles();
        }
    }
}
