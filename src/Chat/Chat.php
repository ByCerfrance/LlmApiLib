<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\ConversationInterface;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Model\ModelInterface;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\NullResponseNormalizer;
use ByCerfrance\LlmApiLib\Normalization\PromptNormalizerInterface;
use ByCerfrance\LlmApiLib\Normalization\ResponseNormalizerInterface;
use ByCerfrance\LlmApiLib\Provider\ChatProviderInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistryInterface;
use ByCerfrance\LlmApiLib\Tool\ToolCollectionInterface;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use Closure;
use Override;
use RuntimeException;

readonly class Chat implements ChatInterface
{
    /** @param Closure(): InvocationRegistryInterface|null $registryFactory Fresh registry per execution by default. */
    public function __construct(
        /** @internal Protected for StreamingChat only. */
        protected ChatProviderInterface $provider,
        /** @internal Protected for StreamingChat only. */
        protected ModelInterface $model,
        private ?int $maxTokens = null,
        private int|float|null $temperature = null,
        private int|float|null $topP = null,
        private ?ReasoningEffort $reasoningEffort = null,
        /** @internal Protected for StreamingChat only. */
        protected ToolExecutor $toolExecutor = new ToolExecutor(),
        /** @internal Protected for StreamingChat only. */
        protected ?Closure $registryFactory = null,
        /** @internal Protected for StreamingChat only. */
        protected PromptNormalizerInterface $promptNormalizer = new NullPromptNormalizer(),
        /** @internal Protected for StreamingChat only. */
        protected ResponseNormalizerInterface $responseNormalizer = new NullResponseNormalizer(),
    ) {
        // Apply the same validation to defaults and explicit request options.
        new ChatRequest(new Conversation(), $maxTokens, $temperature, $topP, reasoningEffort: $reasoningEffort);
    }

    /** @internal Protected for StreamingChat only. */
    protected function toRequest(ChatRequestInterface|string $request): ChatRequestInterface
    {
        return is_string($request) ? new ChatRequest(new Conversation([$request])) : $request;
    }

    /**
     * Apply executor defaults to the options the request leaves unset.
     *
     * @internal Protected for StreamingChat only.
     */
    protected function resolveRequest(ChatRequestInterface $request): ChatRequestInterface
    {
        return new ChatRequest(
            conversation: $request->getConversation(),
            maxTokens: $request->getMaxTokens() ?? $this->maxTokens,
            temperature: $request->getTemperature() ?? $this->temperature,
            topP: $request->getTopP() ?? $this->topP,
            responseFormat: $request->getResponseFormat(),
            reasoningEffort: $request->getReasoningEffort() ?? $this->reasoningEffort,
            serviceTier: $request->getServiceTier(),
            seed: $request->getSeed(),
            tools: $request->getTools(),
            maxToolIterations: $request->getMaxToolIterations(),
            toolErrorPolicy: $request->getToolErrorPolicy(),
            toolChoice: $request->getToolChoice(),
            parallelToolCalls: $request->getParallelToolCalls(),
            outputModalities: $request->getOutputModalities(),
            imageConfig: $request->getImageConfig(),
        );
    }

    #[Override]
    public function chat(ChatRequestInterface|string $request): ChatResponseInterface
    {
        $request = $this->toRequest($request);
        $resolved = $this->resolveRequest($request);
        $registry = $this->createRegistry($resolved);
        $turns = [];
        for ($round = 0; ; $round++) {
            try {
                $result = $this->provider->complete(new ProviderChatRequest($this->model, $this->promptNormalizer->normalize($resolved)));
            } catch (ProviderException $failure) {
                throw $turns === [] ? $failure : new InterruptedProviderException($failure, $turns, $resolved->getConversation());
            }
            $turns[] = $result;
            $conversation = $resolved->getConversation()->withNewMessage($result->getMessage());

            if ($result->getToolCalls() === []) {
                return $this->responseNormalizer->normalize(new ChatResponse($conversation, $result, $turns, $request));
            }

            try {
                $tools = $this->getExecutableTools($resolved, $round);

                foreach ($result->getToolCalls() as $call) {
                    $conversation = $conversation->withNewMessage(
                        $this->toolExecutor->execute($call, $tools, $registry, $resolved->getToolErrorPolicy()),
                    );
                }
            } catch (RuntimeException $failure) {
                throw new InterruptedChatException($failure->getMessage(), $turns, $conversation, $failure->getPrevious());
            }
            $resolved = $this->continueAfterTools($resolved, $conversation);
        }
    }

    /**
     * Creates the invocation registry of one execution, restored from completed history.
     *
     * @internal Protected for StreamingChat only.
     */
    protected function createRegistry(ChatRequestInterface $request): InvocationRegistryInterface
    {
        $registry = $this->registryFactory !== null ? ($this->registryFactory)() : new InvocationRegistry();
        $this->restoreCompletedInvocations($request->getConversation(), $registry);

        return $registry;
    }

    /**
     * @internal Protected for StreamingChat only.
     *
     * @throws RuntimeException When the provider requests tools that may not be executed.
     */
    protected function getExecutableTools(ChatRequestInterface $request, int $round): ToolCollectionInterface
    {
        $tools = $request->getTools();

        if ($tools === null || $request->getToolChoice() === ToolChoice::NONE) {
            throw new RuntimeException('The provider requested tools when tool execution was not enabled.');
        }

        if ($round >= $request->getMaxToolIterations()) {
            throw new RuntimeException(sprintf('Maximum tool iterations (%d) exceeded.', $request->getMaxToolIterations()));
        }

        return $tools;
    }

    /**
     * A required tool choice is satisfied once tools ran; later turns may answer freely.
     *
     * @internal Protected for StreamingChat only.
     */
    protected function continueAfterTools(ChatRequestInterface $request, ConversationInterface $conversation): ChatRequestInterface
    {
        $request = $request->withConversation($conversation);

        return $request->getToolChoice() === ToolChoice::REQUIRED ? $request->withToolChoice(ToolChoice::AUTO) : $request;
    }

    private function restoreCompletedInvocations(ConversationInterface $conversation, InvocationRegistryInterface $registry): void
    {
        $pending = [];

        foreach ($conversation as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->getToolCalls() as $call) {
                    if (isset($pending[$call->getId()])) {
                        throw new RuntimeException('Conversation contains duplicate unresolved tool invocation IDs.');
                    }
                    $pending[$call->getId()] = $call;
                }
            }

            if ($message instanceof ToolResult) {
                $id = $message->getToolCallId();

                if (!isset($pending[$id])) {
                    throw new RuntimeException(sprintf('Tool result "%s" has no preceding invocation.', $id));
                }
                $registry->record($pending[$id], $message);
                unset($pending[$id]);
            }
        }

        if ($pending !== []) {
            throw new RuntimeException('Conversation contains tool invocations without results.');
        }
    }
}
