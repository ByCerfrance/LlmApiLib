<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\OpenAiCompatible;

use Berlioz\Http\Message\Uri;
use ByCerfrance\LlmApiLib\Model\ParameterPolicy;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

readonly class Generic extends AbstractOpenAiCompatible
{
    /**
     * @param array<string, mixed> $extraBody
     * @param StreamingTransportInterface|null $streamingTransport Transport of stream(); CurlStreamingTransport by default.
     */
    public function __construct(
        private string|UriInterface $uri,
        #[SensitiveParameter]
        string $apiKey,
        ClientInterface $client,
        ?string $id = null,
        array $extraBody = [],
        ?LoggerInterface $logger = null,
        ParameterPolicy $parameterPolicy = ParameterPolicy::STRICT,
        ?StreamingTransportInterface $streamingTransport = null,
    ) {
        parent::__construct($apiKey, $client, $id, $extraBody, $logger, $parameterPolicy, $streamingTransport);
    }

    #[Override]
    protected function createUri(): UriInterface
    {
        return Uri::create($this->uri);
    }
}
