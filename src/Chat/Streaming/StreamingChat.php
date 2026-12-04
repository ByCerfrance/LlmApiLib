<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\Streaming;

use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatRequestInterface;
use ByCerfrance\LlmApiLib\Chat\ChatResponse;
use ByCerfrance\LlmApiLib\Chat\InterruptedChatException;
use ByCerfrance\LlmApiLib\Chat\InterruptedProviderException;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Model\ModelInterface;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\NullResponseNormalizer;
use ByCerfrance\LlmApiLib\Normalization\PromptNormalizerInterface;
use ByCerfrance\LlmApiLib\Normalization\ResponseNormalizerInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use Closure;
use Override;
use RuntimeException;

readonly class StreamingChat extends Chat implements StreamingChatInterface
{
    private StreamingChatProviderInterface $streamingProvider;

    public function __construct(
        StreamingChatProviderInterface $provider,
        ModelInterface $model,
        ?int $maxTokens = null,
        int|float|null $temperature = null,
        int|float|null $topP = null,
        ?ReasoningEffort $reasoningEffort = null,
        ToolExecutor $toolExecutor = new ToolExecutor(),
        ?Closure $registryFactory = null,
        PromptNormalizerInterface $promptNormalizer = new NullPromptNormalizer(),
        ResponseNormalizerInterface $responseNormalizer = new NullResponseNormalizer(),
    ) {
        parent::__construct(
            $provider,
            $model,
            $maxTokens,
            $temperature,
            $topP,
            $reasoningEffort,
            $toolExecutor,
            $registryFactory,
            $promptNormalizer,
            $responseNormalizer,
        );
        $this->streamingProvider = $provider;
    }

    #[Override]
    public function stream(ChatRequestInterface|string $request): ChatStream
    {
        return new ChatStream(function (StreamControl $control) use ($request): iterable {
            $request = $this->toRequest($request);
            $resolved = $this->resolveRequest($request);
            $registry = $this->createRegistry($resolved);
            $turns = [];
            for ($round = 0; !$control->isClosed(); $round++) {
                $result = null;

                try {
                    foreach ($this->streamingProvider->stream(new ProviderChatRequest($this->model, $this->promptNormalizer->normalize($resolved)), $control) as $event) {
                        if ($control->isClosed()) {
                            return;
                        }

                        if ($event->result !== null) {
                            $result = $event->result;
                        } else {
                            $type = match ($event->type) {
                                ProviderStreamEventType::TEXT_DELTA => ChatEventType::TEXT_DELTA,
                                ProviderStreamEventType::TOOL_DELTA => ChatEventType::TOOL_DELTA,
                                // A completed turn without a result has nothing to forward.
                                ProviderStreamEventType::TURN_COMPLETED => null,
                            };

                            if ($type !== null) {
                                yield new ChatEvent($type, $event->text, $event->toolIndex);
                            }
                        }
                    }
                } catch (ProviderException $failure) {
                    throw $turns === [] ? $failure : new InterruptedProviderException($failure, $turns, $resolved->getConversation());
                }

                if ($control->isClosed()) {
                    return;
                }

                if ($result === null) {
                    $message = 'Stream ended without a completed provider turn.';

                    throw $turns === [] ? new RuntimeException($message) : new InterruptedChatException($message, $turns, $resolved->getConversation());
                }
                $turns[] = $result;
                $conversation = $resolved->getConversation()->withNewMessage($result->getMessage());

                if ($result->getToolCalls() === []) {
                    yield new ChatEvent(ChatEventType::COMPLETED, response: $this->responseNormalizer->normalize(new ChatResponse($conversation, $result, $turns, $request)));

                    return;
                }

                try {
                    $tools = $this->getExecutableTools($resolved, $round);

                    foreach ($result->getToolCalls() as $call) {
                        yield new ChatEvent(ChatEventType::TOOL_STARTED, toolCall: $call);

                        if ($control->isClosed()) {
                            return;
                        }
                        $toolResult = $this->toolExecutor->execute($call, $tools, $registry, $resolved->getToolErrorPolicy());
                        $conversation = $conversation->withNewMessage($toolResult);
                        yield new ChatEvent(ChatEventType::TOOL_COMPLETED, toolCall: $call, toolResult: $toolResult);

                        if ($control->isClosed()) {
                            return;
                        }
                    }
                } catch (RuntimeException $failure) {
                    throw new InterruptedChatException($failure->getMessage(), $turns, $conversation, $failure->getPrevious());
                }
                $resolved = $this->continueAfterTools($resolved, $conversation);
            }
        });
    }
}
