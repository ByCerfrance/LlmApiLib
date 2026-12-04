<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\OpenAiCompatible;

use ByCerfrance\LlmApiLib\Model\ParameterPolicy;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * Streaming for a custom OpenAI-compatible endpoint.
 *
 * Use it only with an endpoint that streams chat completions as server-sent events.
 */
readonly class StreamingGeneric extends Generic implements StreamingChatProviderInterface
{
    use StreamingTrait;

    /** @param array<string, mixed> $extraBody */
    public function __construct(
        string|UriInterface $uri,
        #[SensitiveParameter]
        string $apiKey,
        ClientInterface $client,
        StreamingTransportInterface $transport,
        ?string $id = null,
        array $extraBody = [],
        ?LoggerInterface $logger = null,
        ParameterPolicy $parameterPolicy = ParameterPolicy::STRICT,
    ) {
        parent::__construct($uri, $apiKey, $client, $id, $extraBody, $logger, $parameterPolicy);
        $this->streamingTransport = $transport;
    }
}
