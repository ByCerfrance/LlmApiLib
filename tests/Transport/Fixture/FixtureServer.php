<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Transport\Fixture;

use RuntimeException;

/** Local HTTP server running server.php, to exercise the cURL transport without leaving the machine. */
class FixtureServer
{
    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(private $process, private array $pipes, public readonly string $address)
    {
    }

    /** @throws RuntimeException When the server does not accept connections. */
    public static function start(): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0', '-S', $address, __DIR__ . '/server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $server = new self($process, $pipes, $address);

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $probe = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.05);

            if ($probe !== false) {
                fclose($probe);

                return $server;
            }
            usleep(10000);
        }
        $server->stop();

        throw new RuntimeException('Local fixture server must start.');
    }

    /** @param array<string, string|int> $query Scenario played by server.php. */
    public function url(array $query): string
    {
        return 'http://' . $this->address . '/?' . http_build_query($query);
    }

    public function stop(): void
    {
        proc_terminate($this->process);

        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->process);
    }
}
