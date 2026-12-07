<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Normalized provider failure.
 *
 * Only safe metadata is retained: provider error bodies may echo submitted content or identifiers.
 */
class ProviderException extends RuntimeException
{
    /** Provider error codes and native reasons that are known to mean a content refusal. */
    private const REFUSAL_CODES = ['moderation_blocked', 'content_policy_violation', 'content_filter'];

    /** Response headers that carry the request identifier, depending on the provider. */
    private const REQUEST_ID_HEADERS = ['x-request-id', 'request-id', 'mistral-correlation-id', 'x-kong-request-id'];

    /** HTTP status that usually comes with an error code or type, for errors sent with a successful status. */
    private const STATUS_OF_CODE = [
        'invalid_request_error' => 400, 'invalid_request' => 400, 'invalid_argument' => 400, 'bad_request' => 400,
        'rate_limit_exceeded' => 429, 'rate_limit_error' => 429, 'rate_limited' => 429, 'too_many_requests' => 429,
        'resource_exhausted' => 429,
        'server_error' => 500, 'internal_server_error' => 500, 'internal_error' => 500, 'internal' => 500, 'api_error' => 500,
        'overloaded' => 503, 'overloaded_error' => 503, 'server_overloaded' => 503, 'engine_overloaded' => 503,
        'service_unavailable' => 503, 'service_unavailable_error' => 503, 'unavailable' => 503,
        'timeout' => 504, 'deadline_exceeded' => 504,
    ];

    private readonly ?string $providerReason;
    private readonly ?string $providerParameter;

    /**
     * @param FinishReason|null $finishReason Normalized reason why the generation stopped, when the provider gave one.
     * @param string|null $providerReason Native reason code, for diagnostics; anything but a short code is discarded.
     * @param string|null $providerParameter Request field the provider rejected, such as "temperature"; anything but a short path is discarded.
     */
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        private readonly FailureKind $kind = FailureKind::UNKNOWN,
        private readonly ?int $retryAfterMs = null,
        private readonly ?string $requestId = null,
        private readonly ?string $providerId = null,
        private readonly ?TokenUsageInterface $reportedUsage = null,
        private readonly ?FinishReason $finishReason = null,
        ?string $providerReason = null,
        ?string $providerParameter = null,
    ) {
        parent::__construct($message, $code, $previous);
        // Codes and field paths only: free text could echo the submitted content.
        $this->providerReason = self::isCode($providerReason) ? $providerReason : null;
        $this->providerParameter = self::isParameter($providerParameter) ? $providerParameter : null;
    }

    /**
     * Create a failure from an unsuccessful HTTP response.
     *
     * Only the status, retry delay, request ID, reported token usage, error code and rejected field are kept.
     */
    public static function fromResponse(string $providerId, ResponseInterface $response): self
    {
        return self::fromHttpError(
            $providerId,
            $response->getStatusCode(),
            (string) $response->getBody(),
            $response->getHeaderLine('Retry-After'),
            self::requestIdFrom($response->getHeaderLine(...)) ?? '',
        );
    }

    /**
     * Create a failure from an unsuccessful HTTP status and its error body, synchronous or read from a stream.
     *
     * Only the status, retry delay, request ID, reported token usage, error code and rejected field are kept.
     */
    public static function fromHttpError(
        string $providerId,
        int $status,
        #[SensitiveParameter]
        string $body,
        string $retryAfter = '',
        string $requestId = '',
    ): self {
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];

        // Google's OpenAI-compatible endpoint wraps the error object in a list.
        if (count($data) === 1 && is_array($data[0] ?? null)) {
            $data = $data[0];
        }
        $error = self::errorObject($data);

        return self::fromHttpStatus(
            $providerId,
            $status,
            $retryAfter,
            $requestId,
            self::reportedUsage($data),
            self::errorCode($error),
            is_string($error['param'] ?? null) ? $error['param'] : null,
        );
    }

    /**
     * Read the request identifier from response headers, whichever header the provider uses.
     *
     * @param callable(string): string $header Returns the value of a header, or an empty string when it is absent.
     */
    public static function requestIdFrom(callable $header): ?string
    {
        foreach (self::REQUEST_ID_HEADERS as $name) {
            $value = $header($name);

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Create a failure from HTTP metadata, e.g. when the body is a stream that cannot be read.
     */
    public static function fromHttpStatus(
        string $providerId,
        int $status,
        string $retryAfter = '',
        string $requestId = '',
        ?TokenUsageInterface $reportedUsage = null,
        ?string $providerReason = null,
        ?string $providerParameter = null,
    ): self {
        $providerReason = self::isCode($providerReason) ? $providerReason : null;
        $providerParameter = self::isParameter($providerParameter) ? $providerParameter : null;
        $refused = $status >= 400 && $status < 500 && in_array($providerReason, self::REFUSAL_CODES, true);
        $kind = match (true) {
            $refused => FailureKind::CONTENT_REFUSED,
            // Gemini rejects an invalid key with HTTP 400.
            in_array($status, [401, 403], true), $providerReason === 'API_KEY_INVALID' => FailureKind::AUTHENTICATION,
            $status === 429 => FailureKind::RATE_LIMIT,
            in_array($status, [501, 505, 506, 508, 510, 511], true) => FailureKind::UNKNOWN,
            $status === 408, $status >= 500 && $status < 600 => FailureKind::UNAVAILABLE,
            $status >= 400 && $status < 500 => FailureKind::INVALID_REQUEST,
            default => FailureKind::UNKNOWN,
        };

        return new self(
            sprintf('Provider "%s" returned HTTP %d%s.', $providerId, $status, match (true) {
                $providerReason !== null && $providerParameter !== null => sprintf(' (%s on "%s")', $providerReason, $providerParameter),
                $providerReason !== null => sprintf(' (%s)', $providerReason),
                $providerParameter !== null => sprintf(' (on "%s")', $providerParameter),
                default => '',
            }),
            code: $status,
            kind: $kind,
            retryAfterMs: self::retryAfterMs(trim($retryAfter)),
            requestId: $requestId ?: null,
            providerId: $providerId,
            reportedUsage: $reportedUsage,
            finishReason: $refused ? FinishReason::CONTENT_FILTER : null,
            providerReason: $providerReason,
            providerParameter: $providerParameter,
        );
    }

    /**
     * Create a failure from an error object the provider sent with a successful status, e.g. as an event of a stream.
     *
     * The kind is the one of the HTTP status such an error usually comes with: a rate-limit code is a RATE_LIMIT,
     * an overload or server-error code is UNAVAILABLE, a moderation code is a CONTENT_REFUSED. An error that names
     * no known code is UNKNOWN. Only the request ID, reported token usage, error code and rejected field are kept.
     *
     * @param array<mixed> $data Decoded body or event holding the error object.
     */
    public static function fromErrorObject(string $providerId, #[SensitiveParameter] array $data, string $requestId = ''): self
    {
        $error = self::errorObject($data);
        $reason = self::errorCode($error);
        $status = in_array($reason, self::REFUSAL_CODES, true) ? 400 : 0;

        foreach ([$error['code'] ?? null, $error['status'] ?? null, $error['type'] ?? null, $reason] as $code) {
            if ($status !== 0) {
                break;
            }

            if (!is_string($code) && !is_int($code)) {
                continue;
            }
            $code = strtolower((string) $code);
            // Either a name known to come with a status, or the status itself, as gateways and Gemini send it.
            $status = self::STATUS_OF_CODE[$code] ?? (ctype_digit($code) && (int) $code >= 400 && (int) $code <= 599 ? (int) $code : 0);
        }
        $http = self::fromHttpStatus(
            $providerId,
            $status,
            '',
            $requestId,
            self::reportedUsage($data),
            $reason,
            is_string($error['param'] ?? null) ? $error['param'] : null,
        );

        // The HTTP status was a success: neither the message nor the code of the exception claims another one.
        return new self(
            sprintf('Provider "%s" reported an error%s.', $providerId, $http->providerReason !== null ? sprintf(' (%s)', $http->providerReason) : ''),
            kind: $http->kind,
            requestId: $http->requestId,
            providerId: $providerId,
            reportedUsage: $http->reportedUsage,
            finishReason: $http->finishReason,
            providerReason: $http->providerReason,
            providerParameter: $http->providerParameter,
        );
    }

    public function getKind(): FailureKind
    {
        return $this->kind;
    }

    /** @return FinishReason|null Normalized reason why the generation stopped, for example LENGTH for a truncated output. */
    public function getFinishReason(): ?FinishReason
    {
        return $this->finishReason;
    }

    /** @return string|null Native code of the provider, such as "moderation_blocked" or "IMAGE_SAFETY". */
    public function getProviderReason(): ?string
    {
        return $this->providerReason;
    }

    /** @return string|null Request field the provider rejected, such as "temperature" or "messages[2].content". */
    public function getProviderParameter(): ?string
    {
        return $this->providerParameter;
    }

    public function getReportedUsage(): ?TokenUsageInterface
    {
        return $this->reportedUsage;
    }

    public function getRetryAfterMs(): ?int
    {
        return $this->retryAfterMs;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getProviderId(): ?string
    {
        return $this->providerId;
    }

    public function isTransient(): bool
    {
        return in_array($this->kind, [FailureKind::TRANSPORT, FailureKind::RATE_LIMIT, FailureKind::UNAVAILABLE], true);
    }

    private static function retryAfterMs(string $retryAfter): ?int
    {
        if ($retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            $seconds = min((float) intdiv(PHP_INT_MAX, 1000000), (float) $retryAfter);

            return (int) $seconds * 1000;
        }

        if (($date = strtotime($retryAfter)) !== false) {
            return (int) min(intdiv(PHP_INT_MAX, 1000000), max(0, $date - time())) * 1000;
        }

        return null;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function errorObject(array $data): array
    {
        $error = $data['error'] ?? null;

        if (is_array($error)) {
            return $error;
        }

        // Mistral reports the error fields at the root of the body.
        return ($data['object'] ?? null) === 'error' ? $data : [];
    }

    /** @param array<mixed> $error */
    private static function errorCode(array $error): ?string
    {
        // A Google-style detail reason such as "API_KEY_INVALID" says more than the generic status.
        foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (is_array($detail) && is_string($detail['reason'] ?? null) && self::isCode($detail['reason'])) {
                return $detail['reason'];
            }
        }

        // OpenAI-style code first, then the Google-style status, then the error type.
        $codes = array_values(array_filter(
            [$error['code'] ?? null, $error['status'] ?? null, $error['type'] ?? null],
            static fn (mixed $code): bool => is_string($code) && self::isCode($code),
        ));

        // A named code says more than a number such as Mistral's "1500".
        foreach ($codes as $code) {
            if (!ctype_digit($code)) {
                return $code;
            }
        }

        return $codes[0] ?? null;
    }

    private static function isCode(?string $value): bool
    {
        return $value !== null && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $value) === 1;
    }

    private static function isParameter(?string $value): bool
    {
        return $value !== null && preg_match('/^[A-Za-z0-9_.\\[\\]-]{1,64}$/', $value) === 1;
    }

    /** @param array<mixed> $data */
    private static function reportedUsage(array $data): ?TokenUsage
    {
        $usage = $data['usage'] ?? null;

        if (!is_array($usage)) {
            return null;
        }
        $values = [];

        foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $key) {
            $value = $usage[$key] ?? null;
            $values[] = is_int($value) && $value >= 0 ? $value : null;
        }
        $details = $usage['prompt_tokens_details'] ?? null;
        $cached = is_array($details) ? ($details['cached_tokens'] ?? null) : null;
        $values[] = is_int($cached) && $cached >= 0 ? $cached : null;

        return new TokenUsage(...$values);
    }
}
