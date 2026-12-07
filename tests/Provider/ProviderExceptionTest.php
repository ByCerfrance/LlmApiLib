<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProviderException::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(TokenUsage::class)]
class ProviderExceptionTest extends TestCase
{
    public static function statusProvider(): iterable
    {
        yield 'unauthorized' => [401, FailureKind::AUTHENTICATION, false];
        yield 'forbidden' => [403, FailureKind::AUTHENTICATION, false];
        yield 'rate limit' => [429, FailureKind::RATE_LIMIT, true];
        yield 'timeout' => [408, FailureKind::UNAVAILABLE, true];
        yield 'unavailable' => [503, FailureKind::UNAVAILABLE, true];
        yield 'origin error' => [520, FailureKind::UNAVAILABLE, true];
        yield 'overloaded' => [529, FailureKind::UNAVAILABLE, true];
        yield 'last server error' => [599, FailureKind::UNAVAILABLE, true];
        yield 'outside server error range' => [600, FailureKind::UNKNOWN, false];
        yield 'not implemented' => [501, FailureKind::UNKNOWN, false];
        yield 'unsupported HTTP version' => [505, FailureKind::UNKNOWN, false];
        yield 'variant also negotiates' => [506, FailureKind::UNKNOWN, false];
        yield 'loop detected' => [508, FailureKind::UNKNOWN, false];
        yield 'not extended' => [510, FailureKind::UNKNOWN, false];
        yield 'network authentication required' => [511, FailureKind::UNKNOWN, false];
        yield 'invalid request' => [422, FailureKind::INVALID_REQUEST, false];
        yield 'unknown' => [302, FailureKind::UNKNOWN, false];
    }

    #[DataProvider('statusProvider')]
    public function testFromHttpStatusClassifiesFailures(int $status, FailureKind $kind, bool $transient): void
    {
        $exception = ProviderException::fromHttpStatus('provider', $status);

        self::assertSame($kind, $exception->getKind());
        self::assertSame($status, $exception->getCode());
        self::assertSame($transient, $exception->isTransient());
        self::assertSame('provider', $exception->getProviderId());
        self::assertNull($exception->getRequestId());
        self::assertNull($exception->getRetryAfterMs());
    }

    public function testFromResponseRetainsOnlySafeMetadata(): void
    {
        $exception = ProviderException::fromResponse('provider', new Response(
            '{"error":"secret prompt","usage":{"prompt_tokens":4,"completion_tokens":1,"total_tokens":5}}',
            429,
            headers: ['Retry-After' => '3', 'x-request-id' => 'req-1'],
        ));

        self::assertSame(3000, $exception->getRetryAfterMs());
        self::assertSame('req-1', $exception->getRequestId());
        self::assertSame(5, $exception->getReportedUsage()?->getTotalTokens());
        self::assertStringNotContainsString('secret', $exception->getMessage());
        self::assertNull($exception->getProviderReason());
    }

    /** @return iterable<string, array{string, int, FailureKind, FinishReason|null, string|null}> */
    public static function errorCodeProvider(): iterable
    {
        yield 'OpenAI image moderation' => ['{"error":{"code":"moderation_blocked","message":"Your prompt..."}}', 400, FailureKind::CONTENT_REFUSED, FinishReason::CONTENT_FILTER, 'moderation_blocked'];
        yield 'image content policy' => ['{"error":{"code":"content_policy_violation"}}', 400, FailureKind::CONTENT_REFUSED, FinishReason::CONTENT_FILTER, 'content_policy_violation'];
        yield 'other code' => ['{"error":{"code":"invalid_value"}}', 400, FailureKind::INVALID_REQUEST, null, 'invalid_value'];
        yield 'Google status' => ['{"error":{"code":400,"status":"INVALID_ARGUMENT"}}', 400, FailureKind::INVALID_REQUEST, null, 'INVALID_ARGUMENT'];
        yield 'refusal code on server error' => ['{"error":{"code":"content_filter"}}', 500, FailureKind::UNAVAILABLE, null, 'content_filter'];
        yield 'free text is discarded' => ['{"error":{"code":"secret prompt text"}}', 400, FailureKind::INVALID_REQUEST, null, null];
        yield 'type when there is no code' => ['{"error":{"code":null,"type":"invalid_request_error"}}', 400, FailureKind::INVALID_REQUEST, null, 'invalid_request_error'];
        yield 'safe type after an unsafe code' => ['{"error":{"code":"secret prompt text","type":"invalid_request_error"}}', 400, FailureKind::INVALID_REQUEST, null, 'invalid_request_error'];
        yield 'Mistral root error prefers the named type' => ['{"object":"error","message":"Invalid model","type":"invalid_model","param":null,"code":"1500"}', 400, FailureKind::INVALID_REQUEST, null, 'invalid_model'];
        yield 'Mistral numeric code alone' => ['{"object":"error","message":"Invalid model","code":"1500"}', 400, FailureKind::INVALID_REQUEST, null, '1500'];
        yield 'Google compatibility list' => ['[{"error":{"code":400,"message":"Invalid value","status":"INVALID_ARGUMENT"}}]', 400, FailureKind::INVALID_REQUEST, null, 'INVALID_ARGUMENT'];
        yield 'Gemini invalid key' => ['{"error":{"code":400,"message":"API key not valid. Please pass a valid API key.","status":"INVALID_ARGUMENT","details":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"API_KEY_INVALID","domain":"googleapis.com"}]}}', 400, FailureKind::AUTHENTICATION, null, 'API_KEY_INVALID'];
        yield 'Gemini invalid key on the compatibility endpoint' => ['[{"error":{"code":400,"message":"API key not valid. Please pass a valid API key.","status":"INVALID_ARGUMENT","details":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"API_KEY_INVALID","domain":"googleapis.com"}]}}]', 400, FailureKind::AUTHENTICATION, null, 'API_KEY_INVALID'];
        yield 'detail reason takes precedence over the status' => ['{"error":{"code":429,"status":"RESOURCE_EXHAUSTED","details":[{"@type":"type.googleapis.com/google.rpc.Help"},{"reason":"RATE_LIMIT_EXCEEDED"}]}}', 429, FailureKind::RATE_LIMIT, null, 'RATE_LIMIT_EXCEEDED'];
        yield 'unsafe detail reason is ignored' => ['{"error":{"status":"INVALID_ARGUMENT","details":["text",{"reason":"secret prompt text"},{"reason":400}]}}', 400, FailureKind::INVALID_REQUEST, null, 'INVALID_ARGUMENT'];
        yield 'details that are not a list' => ['{"error":{"status":"INVALID_ARGUMENT","details":"secret prompt text"}}', 400, FailureKind::INVALID_REQUEST, null, 'INVALID_ARGUMENT'];
        yield 'root fields without the error marker' => ['{"type":"invalid_model","code":"1500"}', 400, FailureKind::INVALID_REQUEST, null, null];
    }

    #[DataProvider('errorCodeProvider')]
    public function testFromResponseKeepsTheErrorCode(string $body, int $status, FailureKind $kind, ?FinishReason $reason, ?string $code): void
    {
        $exception = ProviderException::fromResponse('provider', new Response($body, $status));

        self::assertSame($kind, $exception->getKind());
        self::assertSame($reason, $exception->getFinishReason());
        self::assertSame($code, $exception->getProviderReason());
    }

    public function testFromHttpErrorKeepsTheSameMetadataAsAResponse(): void
    {
        $exception = ProviderException::fromHttpError(
            'provider',
            400,
            '{"error":{"message":"secret prompt","type":"invalid_request_error","param":"model","code":"model_not_found"},"usage":{"prompt_tokens":4,"completion_tokens":1,"total_tokens":5}}',
            '3',
            'req-1',
        );

        self::assertSame(FailureKind::INVALID_REQUEST, $exception->getKind());
        self::assertSame(400, $exception->getCode());
        self::assertSame('model_not_found', $exception->getProviderReason());
        self::assertSame('model', $exception->getProviderParameter());
        self::assertSame(3000, $exception->getRetryAfterMs());
        self::assertSame('req-1', $exception->getRequestId());
        self::assertSame('provider', $exception->getProviderId());
        self::assertSame(5, $exception->getReportedUsage()?->getTotalTokens());
        self::assertStringNotContainsString('secret', $exception->getMessage());
        self::assertNull(ProviderException::fromHttpError('provider', 500, 'not JSON')->getRequestId());
    }

    /** @return iterable<string, array{array<string, string>, string|null}> */
    public static function requestIdHeaderProvider(): iterable
    {
        yield 'OpenAI' => [['x-request-id' => 'req-openai'], 'req-openai'];
        yield 'plain header' => [['request-id' => 'req-plain'], 'req-plain'];
        yield 'Mistral' => [['mistral-correlation-id' => 'req-mistral'], 'req-mistral'];
        yield 'OVH' => [['x-kong-request-id' => 'req-ovh'], 'req-ovh'];
        yield 'first known header wins' => [['x-kong-request-id' => 'req-ovh', 'x-request-id' => 'req-openai'], 'req-openai'];
        yield 'empty header is skipped' => [['x-request-id' => '', 'mistral-correlation-id' => 'req-mistral'], 'req-mistral'];
        yield 'unknown header' => [['x-trace-id' => 'trace'], null];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('requestIdHeaderProvider')]
    public function testRequestIdIsReadFromTheHeaderOfEachProvider(array $headers, ?string $requestId): void
    {
        self::assertSame($requestId, ProviderException::requestIdFrom(static fn (string $name): string => $headers[$name] ?? ''));
        self::assertSame($requestId, ProviderException::fromResponse('provider', new Response('{}', 500, headers: $headers))->getRequestId());
    }

    public function testFromResponseKeepsTheRejectedParameter(): void
    {
        $exception = ProviderException::fromResponse('provider', new Response(
            '{"error":{"message":"Invalid type for temperature: secret prompt","type":"invalid_request_error","param":"messages[2].content","code":"invalid_type"}}',
            400,
        ));

        self::assertSame('invalid_type', $exception->getProviderReason());
        self::assertSame('messages[2].content', $exception->getProviderParameter());
        self::assertSame('Provider "provider" returned HTTP 400 (invalid_type on "messages[2].content").', $exception->getMessage());
    }

    public function testUnsafeParameterIsDiscarded(): void
    {
        $exception = ProviderException::fromResponse('provider', new Response('{"error":{"param":"secret prompt text"}}', 400));

        self::assertNull($exception->getProviderParameter());
        self::assertSame('Provider "provider" returned HTTP 400.', $exception->getMessage());
        self::assertSame('Provider "provider" returned HTTP 400 (on "top_p").', ProviderException::fromHttpStatus('provider', 400, providerParameter: 'top_p')->getMessage());
        self::assertSame('Provider "provider" returned HTTP 402 (billing_no_api_budget_configured).', ProviderException::fromResponse('provider', new Response(
            '{"object":"error","message":"You need a subscription to access this API.","type":"billing_no_api_budget_configured","code":"2314"}',
            402,
        ))->getMessage());
    }

    /** @return iterable<string, array{array<mixed>, FailureKind, bool, string|null, FinishReason|null}> */
    public static function errorObjectProvider(): iterable
    {
        yield 'rate limit' => [['error' => ['message' => 'private text', 'type' => 'server_error', 'code' => 'rate_limit_exceeded']], FailureKind::RATE_LIMIT, true, 'rate_limit_exceeded', null];
        yield 'rate limit status name' => [['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], FailureKind::RATE_LIMIT, true, 'RESOURCE_EXHAUSTED', null];
        yield 'overload' => [['error' => ['type' => 'overloaded_error', 'message' => 'private text']], FailureKind::UNAVAILABLE, true, 'overloaded_error', null];
        yield 'server error' => [['error' => ['type' => 'server_error', 'code' => null]], FailureKind::UNAVAILABLE, true, 'server_error', null];
        yield 'moderation code' => [['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation']], FailureKind::CONTENT_REFUSED, false, 'content_policy_violation', FinishReason::CONTENT_FILTER];
        yield 'moderation code with a server error type' => [['error' => ['type' => 'server_error', 'code' => 'moderation_blocked']], FailureKind::CONTENT_REFUSED, false, 'moderation_blocked', FinishReason::CONTENT_FILTER];
        yield 'numeric status as code' => [['error' => ['code' => 502, 'message' => 'private text']], FailureKind::UNAVAILABLE, true, null, null];
        yield 'numeric status as string code' => [['error' => ['code' => '429']], FailureKind::RATE_LIMIT, true, '429', null];
        yield 'numeric client status as code' => [['error' => ['code' => 404]], FailureKind::INVALID_REQUEST, false, null, null];
        yield 'number that is not a status' => [['error' => ['code' => '1500']], FailureKind::UNKNOWN, false, '1500', null];
        yield 'invalid request type' => [['error' => ['type' => 'invalid_request_error', 'code' => 'invalid_type']], FailureKind::INVALID_REQUEST, false, 'invalid_type', null];
        yield 'root error fields' => [['object' => 'error', 'type' => 'service_unavailable', 'code' => '3505'], FailureKind::UNAVAILABLE, true, 'service_unavailable', null];
        yield 'unknown code' => [['error' => ['message' => 'private text', 'code' => 'something_else']], FailureKind::UNKNOWN, false, 'something_else', null];
        yield 'no code' => [['error' => ['message' => 'private text']], FailureKind::UNKNOWN, false, null, null];
        yield 'error that is not an object' => [['error' => 'private text'], FailureKind::UNKNOWN, false, null, null];
        yield 'no error' => [[], FailureKind::UNKNOWN, false, null, null];
    }

    /** @param array<mixed> $data */
    #[DataProvider('errorObjectProvider')]
    public function testFromErrorObjectClassifiesTheErrorByItsCode(array $data, FailureKind $kind, bool $transient, ?string $reason, ?FinishReason $finishReason): void
    {
        $exception = ProviderException::fromErrorObject('provider', $data);

        self::assertSame($kind, $exception->getKind());
        self::assertSame($transient, $exception->isTransient());
        self::assertSame($reason, $exception->getProviderReason());
        self::assertSame($finishReason, $exception->getFinishReason());
        self::assertSame(sprintf('Provider "provider" reported an error%s.', $reason === null ? '' : ' (' . $reason . ')'), $exception->getMessage());
        // The HTTP status was a success: the exception claims no other one, and keeps no free text.
        self::assertSame(0, $exception->getCode());
        self::assertNull($exception->getPrevious());
        self::assertNull($exception->getRetryAfterMs());
        self::assertNull($exception->getRequestId());
        self::assertNull($exception->getProviderParameter());
        self::assertNull($exception->getReportedUsage());
        self::assertSame('provider', $exception->getProviderId());
    }

    public function testFromErrorObjectKeepsTheParameterUsageAndRequestId(): void
    {
        $exception = ProviderException::fromErrorObject('provider', [
            'error' => ['message' => 'secret prompt', 'type' => 'invalid_request_error', 'param' => 'messages[2].content', 'code' => 'invalid_type'],
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 1, 'total_tokens' => 5, 'prompt_tokens_details' => ['cached_tokens' => 2]],
        ], 'req-7');

        self::assertSame(FailureKind::INVALID_REQUEST, $exception->getKind());
        self::assertSame('invalid_type', $exception->getProviderReason());
        self::assertSame('messages[2].content', $exception->getProviderParameter());
        self::assertSame('req-7', $exception->getRequestId());
        self::assertSame(4, $exception->getReportedUsage()?->getPromptTokens());
        self::assertSame(1, $exception->getReportedUsage()?->getCompletionTokens());
        self::assertSame(5, $exception->getReportedUsage()?->getTotalTokens());
        self::assertSame(2, $exception->getReportedUsage()?->getCachedTokens());
        self::assertSame('Provider "provider" reported an error (invalid_type).', $exception->getMessage());
        self::assertStringNotContainsString('secret', $exception->getMessage());
    }

    public function testFromErrorObjectDiscardsAnUnsafeParameterAndCode(): void
    {
        $exception = ProviderException::fromErrorObject('provider', ['error' => ['code' => 'secret prompt text', 'param' => 'secret prompt text']]);

        self::assertSame(FailureKind::UNKNOWN, $exception->getKind());
        self::assertNull($exception->getProviderReason());
        self::assertNull($exception->getProviderParameter());
        self::assertSame('Provider "provider" reported an error.', $exception->getMessage());
    }

    public function testInvalidRetryAfterIsIgnored(): void
    {
        self::assertNull(ProviderException::fromHttpStatus('provider', 503, 'later')->getRetryAfterMs());
    }

    public function testResponseWithoutUsageReportsNone(): void
    {
        self::assertNull(ProviderException::fromResponse('provider', new Response('not JSON', 500))->getReportedUsage());
    }
}
