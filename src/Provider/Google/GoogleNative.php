<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Google;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\ProviderAssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\OutputModality;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Content\ArrayContent;
use ByCerfrance\LlmApiLib\Content\ContentInterface;
use ByCerfrance\LlmApiLib\Content\ImageContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\ModelInterface;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use ByCerfrance\LlmApiLib\Payload\ModelChatBuilder;
use ByCerfrance\LlmApiLib\Payload\PayloadBuilder;
use ByCerfrance\LlmApiLib\Provider\ChatProviderInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ImageProviderInterface;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequestInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequestInterface;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use Override;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * Gemini v1beta generateContent with full client-side native history replay.
 *
 * Also generates standalone images in a single request, for image-capable models such as Nano Banana 2.
 */
readonly class GoogleNative implements ChatProviderInterface, ImageProviderInterface
{
    private const PROTOCOL = 'google.generateContent.v1beta';
    private JsonTransport $transport;

    /** @param array<string, mixed> $generationConfig Additional native generation options. */
    public function __construct(
        #[SensitiveParameter]
        private string $apiKey,
        ClientInterface $client,
        private string $id = 'GoogleNative',
        private array $generationConfig = [],
    ) {
        foreach (['candidateCount', 'responseModalities', 'imageConfig', 'temperature', 'topP', 'maxOutputTokens', 'seed', 'responseMimeType', 'responseJsonSchema'] as $key) {
            if (array_key_exists($key, $generationConfig)) {
                throw new InvalidArgumentException(sprintf('Configure native option "%s" through ChatRequest.', $key));
            }
        }
        $this->transport = new JsonTransport($client);
    }

    #[Override]
    public function getId(): string
    {
        return $this->id;
    }

    #[Override]
    public function complete(ProviderChatRequestInterface $request): ChatResultInterface
    {
        $input = $request->getRequest();

        foreach ($input->requiredCapabilities() as $capability) {
            if ($request->getModel()->supports($capability) === false) {
                throw new InvalidArgumentException(sprintf('Model does not support %s.', $capability->value));
            }
        }

        if ($input->getReasoningEffort() !== null || $input->getParallelToolCalls() !== null) {
            throw new InvalidArgumentException('Native Google reasoning effort and parallel-call mappings are not configured; use native generationConfig for thinking settings.');
        }

        if ($input->getImageConfig() !== null && !in_array(OutputModality::IMAGE, $input->getOutputModalities() ?? [], true)) {
            throw new InvalidArgumentException('Image configuration requires explicit IMAGE output modality.');
        }
        $normalized = (new ModelChatBuilder())->build(new ChatPayload(array_filter([
            'temperature' => $input->getTemperature(), 'top_p' => $input->getTopP(),
            'max_completion_tokens' => $input->getMaxTokens(), 'seed' => $input->getSeed(), 'response_format' => $input->getResponseFormat(),
            'service_tier' => $input->getServiceTier(),
        ], static fn (mixed $value): bool => $value !== null)), new BuildContext($this, $request->getModel()))->jsonSerialize();
        $config = $this->generationConfig;

        foreach (['temperature' => 'temperature', 'top_p' => 'topP', 'max_completion_tokens' => 'maxOutputTokens', 'seed' => 'seed'] as $key => $native) {
            if (isset($normalized[$key])) {
                $config[$native] = $normalized[$key];
            }
        }

        if ($input->getOutputModalities() !== null) {
            $config['responseModalities'] = array_map(static fn (OutputModality $value): string => match ($value) {
                OutputModality::TEXT => 'TEXT',
                OutputModality::IMAGE => 'IMAGE',
            }, $input->getOutputModalities());
        }

        if ($input->getImageConfig() !== null) {
            $config['imageConfig'] = $input->getImageConfig();
        }
        $format = $normalized['response_format'] ?? null;

        if ($format !== null) {
            $config['responseMimeType'] = ($format['type'] ?? null) === 'text' ? 'text/plain' : 'application/json';

            if (($format['type'] ?? null) === 'json_schema') {
                $config['responseJsonSchema'] = $format['json_schema']['schema'];
            }
        }
        $this->validateConfig($config, $request->getModel());
        $contents = [];
        $system = [];
        $calls = [];

        foreach ($input->getConversation() as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->getToolCalls() as $call) {
                    $calls[$call->getId()] = $call;
                }
            }

            if ($message instanceof ProviderAssistantMessage) {
                if ($message->getProtocol() !== self::PROTOCOL || $message->getProviderId() !== $this->id || $message->getModelName() !== $request->getModel()->getName()) {
                    throw new InvalidArgumentException('Native continuation belongs to a different protocol, provider or model.');
                }
                $contents[] = $message->getNativeContent();
                continue;
            }

            if ($message instanceof ToolResult) {
                $call = $calls[$message->getToolCallId()] ?? throw new InvalidArgumentException('Tool response has no native invocation.');
                $functionResponse = ['name' => $call->getName(), 'response' => ['result' => $message->getContentText()]];

                if (isset($call->getAdditionalFields()['google_native_id'])) {
                    $functionResponse['id'] = $call->getAdditionalFields()['google_native_id'];
                }
                $lastIndex = array_key_last($contents);

                if ($lastIndex !== null && ($contents[$lastIndex]['role'] ?? null) === 'user'
                    && is_array($contents[$lastIndex]['parts'][0] ?? null) && isset($contents[$lastIndex]['parts'][0]['functionResponse'])) {
                    $contents[$lastIndex]['parts'][] = ['functionResponse' => $functionResponse];
                } else {
                    $contents[] = ['role' => 'user', 'parts' => [['functionResponse' => $functionResponse]]];
                }
                continue;
            }
            $parts = $this->parts($message->getContent());

            if ($message->getRole() === RoleEnum::SYSTEM) {
                if ($contents !== []) {
                    throw new InvalidArgumentException('Native system instructions must precede conversation messages.');
                }

                foreach ($parts as $part) {
                    if (!isset($part['text'])) {
                        throw new InvalidArgumentException('Native system instructions must be text.');
                    }
                }
                array_push($system, ...$parts);
                continue;
            }

            if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
                throw new InvalidArgumentException('Function-call history requires native continuation metadata.');
            }

            if (!in_array($message->getRole(), [RoleEnum::USER, RoleEnum::ASSISTANT], true)) {
                throw new InvalidArgumentException('Unsupported native message role.');
            }
            $contents[] = ['role' => $message->getRole() === RoleEnum::ASSISTANT ? 'model' : 'user', 'parts' => $parts];
        }

        if ($contents === []) {
            throw new InvalidArgumentException('A native chat requires user content.');
        }
        $body = ['contents' => $contents];
        $tier = self::serviceTier($normalized['service_tier'] ?? null);

        if ($tier !== null) {
            $body['serviceTier'] = $tier;
        }

        if ($config !== []) {
            $body['generationConfig'] = $config;
        }

        if ($system !== []) {
            $body['systemInstruction'] = ['parts' => $system];
        }

        if ($input->getTools() !== null && count($input->getTools()) > 0) {
            $declarations = [];

            foreach ($input->getTools() as $tool) {
                $declarations[] = ['name' => $tool->getName(), 'description' => $tool->getDescription(), 'parametersJsonSchema' => ToolSchema::normalize($tool->getParameters())];
            }
            $body['tools'] = [['functionDeclarations' => $declarations]];

            if ($input->getToolChoice() !== null) {
                $body['toolConfig'] = ['functionCallingConfig' => ['mode' => match ($input->getToolChoice()) {
                    ToolChoice::AUTO => 'AUTO', ToolChoice::NONE => 'NONE', ToolChoice::REQUIRED => 'ANY',
                }]];
            }
        } elseif ($input->getToolChoice() !== null) {
            throw new InvalidArgumentException('Tool choice requires native tool declarations.');
        }
        $response = $this->transport->post($this->id, $this->endpoint($request->getModel()->getName()), $body, ['x-goog-api-key' => $this->apiKey]);
        $data = $this->transport->decode($this->id, $response);
        $stopped = $this->interruption($data, $response->getHeaderLine('x-request-id') ?: null, partialAllowed: true);

        if ($stopped !== null) {
            throw $stopped;
        }

        try {
            $raw = json_decode((string) $response->getBody(), flags: JSON_THROW_ON_ERROR);

            if (!is_array($raw->candidates ?? null) || count($raw->candidates) !== 1) {
                throw new InvalidArgumentException('Expected one native candidate.');
            }
            $candidate = $raw->candidates[0];

            if (($candidate->finishReason ?? null) === 'CONTINUATION') {
                throw new InvalidArgumentException('Automatic continuation-token resumption is not supported.');
            }
            $native = $candidate->content ?? null;

            if (!$native instanceof stdClass || ($native->role ?? null) !== 'model' || !is_array($native->parts ?? null) || $native->parts === []) {
                throw new InvalidArgumentException('Missing native model content.');
            }
            $visible = [];
            $invocations = [];
            $invocationIds = [];

            foreach ($native->parts as $index => $part) {
                if (!$part instanceof stdClass) {
                    throw new InvalidArgumentException('Invalid native part.');
                }

                if (isset($part->text)) {
                    if (!is_string($part->text)) {
                        throw new InvalidArgumentException('Invalid text part.');
                    }

                    if (!($part->thought ?? false)) {
                        $visible[] = new TextContent($part->text);
                    }
                } elseif (isset($part->inlineData)) {
                    $image = ImageAsset::fromBase64(
                        $part->inlineData->data ?? throw new InvalidArgumentException('Missing native image data.'),
                        $part->inlineData->mimeType ?? throw new InvalidArgumentException('Missing native image MIME type.'),
                    );

                    if (!($part->thought ?? false)) {
                        $visible[] = new ImageContent($image);
                    }
                } elseif (isset($part->fileData)) {
                    $mimeType = $part->fileData->mimeType ?? null;

                    // An image type that ImageAsset refuses, such as one with parameters, is unknown rather than a failed turn.
                    if (is_string($mimeType) && str_starts_with($mimeType, 'image/') && preg_match('~^image/[a-zA-Z0-9][a-zA-Z0-9.+-]*$~D', $mimeType) !== 1) {
                        $mimeType = null;
                    }
                    $visible[] = new ImageContent(ImageAsset::fromUrl(
                        $part->fileData->fileUri ?? throw new InvalidArgumentException('Missing native file URI.'),
                        $mimeType,
                    ));
                } elseif (isset($part->functionCall)) {
                    $call = $part->functionCall;
                    $id = $call->id ?? bin2hex(random_bytes(16));

                    if (!is_string($id) || isset($invocationIds[$id])) {
                        throw new InvalidArgumentException('Invalid or duplicate native invocation ID.');
                    }
                    $invocationIds[$id] = true;
                    $invocations[] = ToolCall::fromArray(['id' => $id, 'type' => 'function', 'function' => [
                        'name' => $call->name, 'arguments' => json_encode($call->args ?? new stdClass(), JSON_THROW_ON_ERROR),
                    ], ...(isset($call->id) ? ['google_native_id' => $call->id] : [])]);
                } else {
                    throw new InvalidArgumentException('Unsupported native output part.');
                }
            }

            if ($visible === [] && $invocations === []) {
                throw new InvalidArgumentException('Missing visible output.');
            }
            $reason = self::finishReason($candidate->finishReason ?? null);

            if ($reason === FinishReason::STOP && $invocations !== []) {
                $reason = FinishReason::TOOL_CALLS;
            }

            return new ChatResult(
                new ProviderAssistantMessage(
                    new ArrayContent(...$visible),
                    $invocations,
                    self::PROTOCOL,
                    $this->id,
                    $request->getModel()->getName(),
                    (array) $native
                ),
                $this->usage($data),
                $reason,
                $this->id,
                $data['modelVersion'] ?? $request->getModel()->getName(),
                $response->getHeaderLine('x-request-id') ?: ($data['responseId'] ?? null),
                self::appliedServiceTier($data['usageMetadata']['serviceTier'] ?? ($response->getHeaderLine('x-gemini-service-tier') ?: null))
            );
        } catch (Throwable $failure) {
            throw new ProviderException(
                'Invalid native Gemini response.',
                previous: $failure,
                kind: FailureKind::INVALID_RESPONSE,
                providerId: $this->id,
                requestId: $response->getHeaderLine('x-request-id') ?: null,
                reportedUsage: $this->reportedUsage($data)
            );
        }
    }

    #[Override]
    public function generate(ProviderImageRequestInterface $request): ImageResultInterface
    {
        $input = $request->getRequest();

        if ($request->getModel()->supports(Capability::IMAGE_OUTPUT) === false) {
            throw new InvalidArgumentException('Model does not support image output.');
        }

        if ($input->getCount() !== 1) {
            throw new InvalidArgumentException('Native Gemini image generation returns one image per request.');
        }
        $imageConfig = [];

        foreach ($input->getOptions() as $key => $value) {
            if ($key !== 'imageSize' || !is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('Unsupported native image option "%s".', $key));
            }
            $imageConfig[$key] = $value;
        }

        if ($input->getAspectRatio() !== null) {
            $imageConfig['aspectRatio'] = $input->getAspectRatio();
        }
        $config = [...$this->generationConfig, 'responseModalities' => ['IMAGE']];

        if ($imageConfig !== []) {
            $config['imageConfig'] = $imageConfig;
        }
        $this->validateConfig($config, $request->getModel());
        $parts = [['text' => $input->getPrompt()]];

        if ($input->getImages() !== [] && $request->getModel()->supports(Capability::VISION) === false) {
            throw new InvalidArgumentException('Model does not support image input.');
        }

        foreach ($input->getImages() as $image) {
            if (!in_array($image->getMimeType(), ['image/png', 'image/jpeg', 'image/webp', 'image/heic', 'image/heif'], true)) {
                throw new InvalidArgumentException('Unsupported native image input MIME type.');
            }
            $parts[] = ['inlineData' => ['mimeType' => $image->getMimeType(), 'data' => $image->getBase64()]];
        }
        $body = ['contents' => [['role' => 'user', 'parts' => $parts]], 'generationConfig' => $config];
        $response = $this->transport->post($this->id, $this->endpoint($request->getModel()->getName()), $body, ['x-goog-api-key' => $this->apiKey]);
        $data = $this->transport->decode($this->id, $response);
        $requestId = $response->getHeaderLine('x-request-id') ?: null;
        // An interrupted generation (safety, token limit...) may hold a partial image or none: never report it as a success.
        $stopped = $this->interruption($data, $requestId, partialAllowed: false);

        if ($stopped !== null) {
            throw $stopped;
        }
        $candidates = $data['candidates'] ?? null;

        try {
            if (!is_array($candidates) || count($candidates) !== 1 || !is_array($candidates[0]['content']['parts'] ?? null)) {
                throw new InvalidArgumentException('Expected one native candidate.');
            }
            $images = [];

            foreach ($candidates[0]['content']['parts'] as $part) {
                if (is_array($part) && isset($part['inlineData']) && !($part['thought'] ?? false)) {
                    $images[] = ImageAsset::fromBase64(
                        $part['inlineData']['data'] ?? throw new InvalidArgumentException('Missing native image data.'),
                        $part['inlineData']['mimeType'] ?? throw new InvalidArgumentException('Missing native image MIME type.'),
                    );
                }
            }

            if ($images === []) {
                throw new InvalidArgumentException('The native response contains no image.');
            }

            return new ImageResult(
                $images,
                $this->usage($data),
                $this->id,
                $data['modelVersion'] ?? $request->getModel()->getName(),
                $requestId ?? ($data['responseId'] ?? null)
            );
        } catch (Throwable $failure) {
            throw new ProviderException(
                'Invalid native Gemini image response.',
                previous: $failure,
                kind: FailureKind::INVALID_RESPONSE,
                requestId: $requestId,
                providerId: $this->id,
                reportedUsage: $this->reportedUsage($data)
            );
        }
    }

    /**
     * Check the native generation config against the model constraints, using the normalized parameter names.
     *
     * @param array<string, mixed> $config
     */
    private function validateConfig(array $config, ModelInterface $model): void
    {
        foreach (['topK' => 'top_k', 'topP' => 'top_p', 'maxOutputTokens' => 'max_completion_tokens'] as $nativeKey => $key) {
            if (isset($config[$nativeKey])) {
                $config[$key] = $config[$nativeKey];
                unset($config[$nativeKey]);
            }
        }
        (new ModelChatBuilder())->build(new ChatPayload($config), new BuildContext($this, $model));
    }

    /** @param array<mixed> $data */
    private function reportedUsage(array $data): ?TokenUsage
    {
        try {
            return isset($data['usageMetadata']) ? $this->usage($data) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Native tier of a request; null lets Gemini apply its default (standard) tier.
     *
     * @see https://ai.google.dev/gemini-api/docs/flex-inference
     */
    private static function serviceTier(?ServiceTier $tier): ?string
    {
        return match ($tier) {
            ServiceTier::FLEX => 'flex',
            ServiceTier::PRIORITY => 'priority',
            ServiceTier::DEFAULT => 'standard',
            ServiceTier::AUTO, null => null,
        };
    }

    /** Normalize the reported native tier; null when unreported or unrecognized. */
    private static function appliedServiceTier(mixed $native): ?ServiceTier
    {
        return match (is_string($native) ? strtolower($native) : null) {
            'flex' => ServiceTier::FLEX,
            'priority' => ServiceTier::PRIORITY,
            'standard' => ServiceTier::DEFAULT,
            default => null,
        };
    }

    /** Normalize a native finish reason; null when it has no portable equivalent. */
    private static function finishReason(mixed $native): ?FinishReason
    {
        return match ($native) {
            'STOP' => FinishReason::STOP,
            'MAX_TOKENS' => FinishReason::LENGTH,
            'SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY', 'IMAGE_PROHIBITED_CONTENT' => FinishReason::CONTENT_FILTER,
            'RECITATION', 'IMAGE_RECITATION' => FinishReason::RECITATION,
            default => null,
        };
    }

    /**
     * Failure for a blocked prompt, or for a candidate that stopped abnormally.
     *
     * @param array<mixed> $data
     * @param bool $partialAllowed Whether a stopped candidate that still has content is returned to the caller.
     */
    private function interruption(array $data, ?string $requestId, bool $partialAllowed): ?ProviderException
    {
        $candidates = $data['candidates'] ?? [];
        $blocked = $data['promptFeedback']['blockReason'] ?? null;

        if ($candidates === [] && is_string($blocked)) {
            return new ProviderException(
                sprintf('Gemini blocked the prompt (%s).', $blocked),
                kind: FailureKind::CONTENT_REFUSED,
                requestId: $requestId,
                providerId: $this->id,
                reportedUsage: $this->reportedUsage($data),
                finishReason: self::finishReason($blocked) ?? FinishReason::CONTENT_FILTER,
                providerReason: $blocked
            );
        }
        // A JSON object decodes to an array without key 0: it is left to the response parsing, which rejects it.
        $candidate = is_array($candidates) && count($candidates) === 1 ? ($candidates[0] ?? null) : null;
        $native = is_array($candidate) ? ($candidate['finishReason'] ?? null) : null;

        if (!is_string($native) || in_array($native, ['STOP', 'CONTINUATION'], true)
            || ($partialAllowed && is_array($candidate['content']['parts'] ?? null) && $candidate['content']['parts'] !== [])) {
            return null;
        }
        $reason = self::finishReason($native);
        $refused = in_array($reason, [FinishReason::CONTENT_FILTER, FinishReason::RECITATION], true);

        return new ProviderException(
            sprintf('Gemini stopped the generation (%s).', $native),
            kind: $refused ? FailureKind::CONTENT_REFUSED : FailureKind::INVALID_RESPONSE,
            requestId: $requestId,
            providerId: $this->id,
            reportedUsage: $this->reportedUsage($data),
            finishReason: $reason,
            providerReason: $native
        );
    }

    private function endpoint(string $model): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
    }

    /**
     * @param array<mixed> $data
     *
     * @throws InvalidArgumentException On invalid usage metadata.
     */
    private function usage(array $data): TokenUsage
    {
        $usage = $data['usageMetadata'] ?? [];

        if (!is_array($usage)) {
            throw new InvalidArgumentException('Invalid usage metadata.');
        }
        $tokens = [];

        foreach (['promptTokenCount', 'candidatesTokenCount', 'totalTokenCount', 'cachedContentTokenCount', 'thoughtsTokenCount'] as $key) {
            $value = $usage[$key] ?? null;

            if ($value !== null && (!is_int($value) || $value < 0)) {
                throw new InvalidArgumentException('Invalid native usage.');
            }
            $tokens[$key] = $value;
        }

        $completion = $tokens['candidatesTokenCount'];

        // Thinking is separate from candidates in Gemini, unlike OpenAI's inclusive completion count.
        if (array_key_exists('thoughtsTokenCount', $usage)) {
            $thoughts = $tokens['thoughtsTokenCount'];

            if ($completion === null || $thoughts === null) {
                $completion = null;
            } else {
                if ($thoughts > PHP_INT_MAX - $completion) {
                    throw new InvalidArgumentException('Native output token count exceeds the supported integer range.');
                }
                $completion += $thoughts;
            }
        }

        return new TokenUsage(
            promptTokens: $tokens['promptTokenCount'],
            completionTokens: $completion,
            totalTokens: $tokens['totalTokenCount'],
            cachedTokens: $tokens['cachedContentTokenCount'],
        );
    }

    /** @return list<array<string, mixed>> */
    private function parts(ContentInterface $content): array
    {
        $wire = (new PayloadBuilder())->build($content);

        if (is_string($wire)) {
            return [['text' => $wire]];
        }

        if ($wire === null) {
            return [];
        }

        if (!is_array($wire)) {
            throw new InvalidArgumentException('Unsupported native input content.');
        }
        $parts = [];

        foreach (isset($wire['type']) ? [$wire] : $wire as $part) {
            if (($part['type'] ?? null) === 'text') {
                $parts[] = ['text' => $part['text']];
                continue;
            }

            if (($part['type'] ?? null) === 'input_audio') {
                $parts[] = ['inlineData' => ['mimeType' => 'audio/' . $part['input_audio']['format'], 'data' => $part['input_audio']['data']]];
                continue;
            }
            $url = $part['image_url']['url'] ?? $part['document_url']['url'] ?? null;

            // The data must not end with a line break: "s" lets "." match one, and "D" keeps "$" from ignoring it.
            if (!is_string($url) || !preg_match('~^data:([^;,]+);base64,(.*[^\r\n])$~sD', $url, $matches) || base64_decode($matches[2], true) === false) {
                throw new InvalidArgumentException('Native media input requires an inline base64 data URI; remote URLs are not downloaded.');
            }
            $parts[] = ['inlineData' => ['mimeType' => $matches[1], 'data' => $matches[2]]];
        }

        return $parts;
    }
}
