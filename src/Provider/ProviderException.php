<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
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
        $data = json_decode((string) $response->getBody(), true);
        $data = is_array($data) ? $data : [];

        // Google's OpenAI-compatible endpoint wraps the error object in a list.
        if (count($data) === 1 && is_array($data[0] ?? null)) {
            $data = $data[0];
        }
        $error = self::errorObject($data);

        return self::fromHttpStatus(
            $providerId,
            $response->getStatusCode(),
            $response->getHeaderLine('Retry-After'),
            $response->getHeaderLine('x-request-id'),
            self::reportedUsage($data),
            self::errorCode($error),
            is_string($error['param'] ?? null) ? $error['param'] : null,
        );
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
            in_array($status, [401, 403], true) => FailureKind::AUTHENTICATION,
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
