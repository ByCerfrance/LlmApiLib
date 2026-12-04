<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Transport;

use Berlioz\Http\Message\Request;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingResponse;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
        [$process, $pipes, $address] = $this->startFixtureServer();
        $response = null;

        try {
            // The fixture sends a first event, then stays silent for five seconds.
            $response = (new CurlStreamingTransport(idleTimeoutMs: 300))->open(new Request(method: 'GET', uri: 'http://' . $address . '/?signal=never'));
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
            $this->stopFixtureServer($process, $pipes);
        }
        $response = null;
        gc_collect_cycles();
    }

    public function testTotalTimeoutCutsTheTransferWhenSet(): void
    {
        [$process, $pipes, $address] = $this->startFixtureServer();
        $response = null;

        try {
            $response = (new CurlStreamingTransport(idleTimeoutMs: 8000, totalTimeoutMs: 300))->open(new Request(method: 'GET', uri: 'http://' . $address . '/?signal=never'));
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
            $this->stopFixtureServer($process, $pipes);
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

    /** @return array{resource, array<int, resource>, string} The process, its pipes and the listening address. */
    private function startFixtureServer(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0', '-S', $address, __DIR__ . '/Fixture/server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $probe = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.05);

            if ($probe !== false) {
                fclose($probe);

                return [$process, $pipes, $address];
            }
            usleep(10000);
        }
        $this->stopFixtureServer($process, $pipes);
        $this->fail('Local fixture server must start.');
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function stopFixtureServer($process, array $pipes): void
    {
        proc_terminate($process);

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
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
