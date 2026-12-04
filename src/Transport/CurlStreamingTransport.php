<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Transport;

use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

readonly class CurlStreamingTransport implements StreamingTransportInterface
{
    /**
     * @param int $idleTimeoutMs Longest silence accepted while waiting for data, before and during the response
     * @param int $connectTimeoutMs Limit for establishing the connection
     * @param int|null $totalTimeoutMs Limit for the whole transfer; null for none
     */
    public function __construct(
        private int $idleTimeoutMs = 120000,
        private int $connectTimeoutMs = 10000,
        private ?int $totalTimeoutMs = null,
    ) {
        if ($idleTimeoutMs < 1 || $connectTimeoutMs < 1 || ($totalTimeoutMs !== null && $totalTimeoutMs < 1)) {
            throw new InvalidArgumentException('Streaming timeouts must be positive.');
        }
    }

    #[Override]
    public function open(RequestInterface $request): StreamingResponseInterface
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('The cURL extension is required for progressive HTTP streaming.');
        }

        return new CurlStreamingResponse($request, $this->idleTimeoutMs, $this->connectTimeoutMs, $this->totalTimeoutMs);
    }
}
