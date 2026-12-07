<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use Berlioz\Http\Message\Request;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * Single-request JSON transport shared by the providers of this library.
 *
 * Transport errors and unsuccessful statuses become normalized ProviderException failures.
 *
 * @internal Not covered by the compatibility promise. A third-party provider builds the same failures with
 *     ProviderException::fromResponse().
 */
readonly class JsonTransport
{
    public function __construct(private ClientInterface $client)
    {
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     *
     * @throws InvalidArgumentException When the body cannot be encoded as JSON
     * @throws ProviderException
     */
    public function post(
        string $provider,
        string $url,
        #[SensitiveParameter]
        array $body,
        #[SensitiveParameter]
        array $headers,
    ): ResponseInterface {
        try {
            $json = json_encode($body, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // Not chained: the trace of the JsonException keeps the payload.
            throw new InvalidArgumentException('The request cannot be encoded as JSON.');
        }

        return $this->send($provider, new Request(
            method: Request::HTTP_METHOD_POST,
            uri: $url,
            body: $json,
            headers: ['Content-Type' => 'application/json', ...$headers],
        ));
    }

    /**
     * @throws ProviderException
     */
    public function send(string $provider, #[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $failure) {
            throw new ProviderException(
                sprintf('Transport failure for provider "%s".', $provider),
                previous: $failure,
                kind: FailureKind::TRANSPORT,
                providerId: $provider
            );
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw ProviderException::fromResponse($provider, $response);
        }

        return $response;
    }

    /**
     * @return array<mixed>
     * @throws ProviderException
     */
    public function decode(string $provider, ResponseInterface $response): array
    {
        return $this->decodeBody(
            $provider,
            (string) $response->getBody(),
            ProviderException::requestIdFrom($response->getHeaderLine(...)),
        );
    }

    /**
     * Decode a JSON body received outside a PSR-7 response, e.g. read from a stream.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    public function decodeBody(string $provider, #[SensitiveParameter] string $body, ?string $requestId = null): array
    {
        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new ProviderException(
                'The provider returned invalid JSON.',
                previous: $failure,
                kind: FailureKind::INVALID_RESPONSE,
                requestId: $requestId,
                providerId: $provider
            );
        }

        if (!is_array($data)) {
            throw new ProviderException(
                'Expected a JSON response object.',
                kind: FailureKind::INVALID_RESPONSE,
                requestId: $requestId,
                providerId: $provider
            );
        }

        return $data;
    }
}
