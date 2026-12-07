<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat;

use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatInterface;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\ChatResponse;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\InterruptedChatException;
use ByCerfrance\LlmApiLib\Chat\InterruptedChatInterface;
use ByCerfrance\LlmApiLib\Chat\InterruptedProviderException;
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Content\JsonContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\NullResponseNormalizer;
use ByCerfrance\LlmApiLib\Observation\ExecutionEvent;
use ByCerfrance\LlmApiLib\Observation\ExecutionObserverInterface;
use ByCerfrance\LlmApiLib\Observation\ExecutionPhase;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequestInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tests\Fixture\ScriptedChatProvider;
use ByCerfrance\LlmApiLib\Tool\ChatTool;
use ByCerfrance\LlmApiLib\Tool\FilteredToolCollection;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolErrorPolicy;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Tool\ToolInterface;
use ByCerfrance\LlmApiLib\Tool\ToolName;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Chat::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(ToolExecutor::class)]
#[CoversClass(InvocationRegistry::class)]
#[CoversClass(JsonSchemaArgumentsValidator::class)]
#[CoversClass(ChatTool::class)]
#[CoversClass(InterruptedChatException::class)]
#[CoversClass(InterruptedProviderException::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(Model::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(FilteredToolCollection::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolName::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(ToolSchema::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(JsonContent::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(ExecutionEvent::class)]
#[UsesClass(ExecutionPhase::class)]
class ToolsChatTest extends TestCase
{
    public function testRepeatedInvocationIsCachedButNewIdExecutesAgain(): void
    {
        $executions = 0;
        $tool = new Tool(
            'calculate',
            'Calculate',
            ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'integer']]],
            function (array $args) use (&$executions): string {
                $executions++;

                return (string) ($args['n'] * 2);
            }
        );
        [$chat, $provider] = $this->chat([
            $this->toolTurn($this->call('one', '{"n":2}')), $this->toolTurn($this->call('one', '{"n":2}')),
            $this->toolTurn($this->call('two', '{"n":2}')), $this->finalTurn(),
        ]);
        $request = new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), maxToolIterations: 3, toolChoice: ToolChoice::REQUIRED);
        $response = $chat->chat($request);
        $this->assertSame(2, $executions);
        $this->assertCount(4, $response->getTurns());
        $this->assertSame(12, $response->getUsage()->getTotalTokens());
        $this->assertNull($response->getUsage()->getCachedTokens());
        $this->assertSame(3, $response->getResult()->getUsage()->getTotalTokens());
        $this->assertCount(1, $request->getConversation());
        $this->assertCount(8, $response->toConversation());
        $this->assertSame(ToolChoice::REQUIRED, $provider->requests[0]->getRequest()->getToolChoice());
        $this->assertSame(ToolChoice::AUTO, $provider->requests[1]->getRequest()->getToolChoice());
        $messages = $this->messages($provider->requests[1]);
        $this->assertInstanceOf(AssistantMessage::class, $messages[1]);
        $this->assertInstanceOf(ToolResult::class, $messages[2]);
        $this->assertSame('one', $messages[2]->getToolCallId());
        $this->assertSame('4', (string) $messages[2]->getContent());
    }

    public function testCompletedHistoryCanBeForkedWithoutReplayingTools(): void
    {
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', ['type' => 'object'], function () use (&$executions): string {
            $executions++;

            return 'done';
        });
        [$chat] = $this->chat([
            $this->toolTurn($this->call('one')), $this->finalTurn(),
            $this->toolTurn($this->call('one')), $this->finalTurn(), $this->finalTurn(),
        ]);
        $request = new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool));
        $first = $chat->chat($request);
        $chat->chat($request->withConversation($first->toConversation()->withNewMessage('Branch A')));
        $chat->chat($request->withConversation($first->toConversation()->withNewMessage('Branch B')));
        $this->assertSame(1, $executions);
        $this->assertCount(4, $first->toConversation());
    }

    public function testInvalidArgumentsAreReportedBeforeCorrectedCallExecutes(): void
    {
        $executions = 0;
        $tool = new Tool(
            'calculate',
            'Calculate',
            ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'integer']]],
            function () use (&$executions): string {
                $executions++;

                return 'done';
            }
        );
        [$chat, $provider] = $this->chat([
            $this->toolTurn($this->call('bad', '{"n":"not a number"}')), $this->toolTurn($this->call('good', '{"n":2}')), $this->finalTurn(),
        ]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));
        $this->assertSame(1, $executions);
        $this->assertSame('invalid_arguments', $this->error($provider->requests[1], 2)['type']);
    }

    public function testNestedEmptyObjectIsNotConfusedWithAnArray(): void
    {
        $executions = 0;
        $tool = new Tool(
            'calculate',
            'Calculate',
            ['type' => 'object', 'properties' => ['options' => ['type' => 'object', 'properties' => []]], 'required' => ['options']],
            function () use (&$executions): string {
                $executions++;

                return 'done';
            }
        );
        [$chat, $provider] = $this->chat([
            $this->toolTurn($this->call('bad', '{"options":[]}')), $this->toolTurn($this->call('good', '{"options":{}}')), $this->finalTurn(),
        ]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));
        $this->assertSame(1, $executions);
        $this->assertSame('invalid_arguments', $this->error($provider->requests[1], 2)['type']);
    }

    public function testUnknownToolCanReturnAnErrorWithoutExecutingAnotherTool(): void
    {
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('missing')), $this->finalTurn()]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection(), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));
        $this->assertSame('unknown_tool', $this->error($provider->requests[1], 2)['type']);
    }

    public function testFilteredOutToolIsReportedAsUnknownWithoutBeingExecuted(): void
    {
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one')), $this->finalTurn()]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: $this->filteredTools(), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));

        $this->assertSame(['type' => 'unknown_tool', 'message' => 'The requested tool is not available.'], $this->error($provider->requests[1], 2));
        $this->assertSame(['other'], array_map(
            static fn (ToolInterface $tool): string => $tool->getName(),
            $provider->requests[0]->getRequest()->getTools()?->jsonSerialize() ?? [],
        ));
    }

    public function testFilteredOutToolStopsTheChatUnderTheStopPolicy(): void
    {
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one'))]);

        try {
            $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: $this->filteredTools()));
            $this->fail('A filtered-out tool must stop the execution.');
        } catch (InterruptedChatException $exception) {
            $this->assertSame('Tool "calculate" failed (unknown_tool).', $exception->getMessage());
            $this->assertSame('Tool "calculate" not found in collection', $exception->getPrevious()?->getMessage());
            $this->assertCount(1, $provider->requests);
        }
    }

    public function testToolFailureIsRecordedAndNotRepeated(): void
    {
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions): never {
            $executions++;

            throw new RuntimeException('private details');
        });
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one')), $this->toolTurn($this->call('one')), $this->finalTurn()]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));
        $this->assertSame(1, $executions);
        $error = $this->error($provider->requests[1], 2);
        $this->assertSame('execution_failed', $error['type']);
        $this->assertStringNotContainsString('private', $error['message']);
    }

    public function testStopPolicyStopsAfterValidationFailure(): void
    {
        $tool = new Tool('calculate', 'Calculate', ['type' => 'object', 'required' => ['n']], fn (): never => $this->fail('Invalid arguments must not execute.'));
        [$chat] = $this->chat([$this->toolTurn($this->call('one'))]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid_arguments');
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool)));
    }

    public function testInvalidToolOutputFollowsTheErrorPolicy(): void
    {
        $tool = new Tool('calculate', 'Calculate', [], static fn (): float => INF);
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one')), $this->finalTurn()]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR));

        $this->assertSame(['type' => 'execution_failed', 'message' => 'Tool execution failed.'], $this->error($provider->requests[1], 2));
    }

    public function testIterationLimitPreventsTheNextToolRound(): void
    {
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions): string {
            $executions++;

            return 'done';
        });
        [$chat] = $this->chat([$this->toolTurn($this->call('one')), $this->toolTurn($this->call('two'))]);

        try {
            $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), maxToolIterations: 1));
            $this->fail('Iteration limit should stop execution.');
        } catch (InterruptedChatException $exception) {
            $this->assertStringContainsString('Maximum tool iterations', $exception->getMessage());
            $this->assertSame(1, $executions);
            $this->assertCount(2, $exception->getTurns());
            // The question, both assistant turns and the one tool result.
            $this->assertCount(4, $exception->getConversation());
        }
    }

    public function testToolFailureCarriesTheCompletedTurnAndTheResultsObtained(): void
    {
        $failure = new RuntimeException('Database is down.');
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions, $failure): string {
            return ++$executions === 1 ? 'first' : throw $failure;
        });
        $turn = $this->toolTurn($this->call('one'), $this->call('two'), $this->call('three'));
        [$chat] = $this->chat([$turn]);

        try {
            $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool)));
            $this->fail('A failing tool must stop the execution.');
        } catch (InterruptedChatException $exception) {
            $this->assertSame('Tool "calculate" failed (execution_failed).', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertSame([$turn], $exception->getTurns());
            $this->assertSame(2, $executions);
            $messages = iterator_to_array($exception->getConversation(), false);
            $this->assertCount(3, $messages);
            $this->assertSame($turn->getMessage(), $messages[1]);
            $this->assertInstanceOf(ToolResult::class, $messages[2]);
            $this->assertSame('one', $messages[2]->getToolCallId());
        }
    }

    public function testProviderFailureOnALaterTurnKeepsItsMetadataAndAResumableHistory(): void
    {
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions): string {
            $executions++;

            return 'done';
        });
        $failure = ScriptedChatProvider::failure(FailureKind::RATE_LIMIT, 429, 2000);
        $turn = $this->toolTurn($this->call('one'));
        [$chat, $provider] = $this->chat([$turn, $failure, $this->finalTurn()]);
        $request = new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool));

        try {
            $chat->chat($request);
            $this->fail('The provider failure must surface.');
        } catch (ProviderException $exception) {
            $this->assertInstanceOf(InterruptedProviderException::class, $exception);
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertSame(FailureKind::RATE_LIMIT, $exception->getKind());
            $this->assertSame(429, $exception->getCode());
            $this->assertSame(2000, $exception->getRetryAfterMs());
            $this->assertSame('scripted', $exception->getProviderId());
            $this->assertTrue($exception->isTransient());
            $this->assertSame([$turn], $exception->getTurns());
            $this->assertCount(3, $exception->getConversation());
        }

        $response = $chat->chat($request->withConversation($exception->getConversation()));

        $this->assertSame('Done', $response->getText());
        $this->assertSame(1, $executions);
        $this->assertCount(3, $provider->requests);
    }

    public function testProviderFailureOnTheFirstTurnIsLeftUntouched(): void
    {
        $failure = ScriptedChatProvider::failure(FailureKind::UNAVAILABLE, 503);
        [$chat] = $this->chat([$failure]);

        try {
            $chat->chat('Calculate');
            $this->fail('The provider failure must surface.');
        } catch (ProviderException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertNotInstanceOf(InterruptedChatInterface::class, $exception);
        }
    }

    public function testToolCallsAreRejectedWhenToolsAreDisabled(): void
    {
        [$chat] = $this->chat([$this->toolTurn($this->call('one'))]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tool execution was not enabled');
        $chat->chat('Calculate');
    }

    public function testReusedIdWithDifferentArgumentsIsRejected(): void
    {
        $executions = 0;
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions): string {
            $executions++;

            return 'done';
        });
        [$chat] = $this->chat([$this->toolTurn($this->call('one', '{"n":1}')), $this->toolTurn($this->call('one', '{"n":2}'))]);

        $failure = null;

        try {
            $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool)));
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('reused', $failure->getMessage());
        $this->assertSame(1, $executions);
    }

    public function testTwoCallsInOneTurnExecuteSequentially(): void
    {
        $order = [];
        $tool = new Tool('calculate', 'Calculate', [], function (array $args) use (&$order): string {
            $order[] = $args['n'];

            return 'done';
        });
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one', '{"n":1}'), $this->call('two', '{"n":2}')), $this->finalTurn()]);
        $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool), parallelToolCalls: true));
        $this->assertSame([1, 2], $order);
        $messages = $this->messages($provider->requests[1]);
        $this->assertCount(4, $messages);
        $this->assertSame(['one', 'two'], [$messages[2]->getToolCallId(), $messages[3]->getToolCallId()]);
    }

    public function testInjectedRegistryRetainsCompletedInvocationAcrossExplicitRecovery(): void
    {
        $executions = 0;
        $registry = new InvocationRegistry();
        $tool = new Tool('calculate', 'Calculate', [], function () use (&$executions): string {
            $executions++;

            return 'done';
        });
        [$chat] = $this->chat([
            $this->toolTurn($this->call('one')), ScriptedChatProvider::failure(FailureKind::UNAVAILABLE, 503),
            $this->toolTurn($this->call('one')), $this->finalTurn(),
        ], fn (): InvocationRegistry => $registry);
        $request = new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool));

        try {
            $chat->chat($request);
            $this->fail('The provider should fail after the first invocation.');
        } catch (ProviderException $exception) {
            $this->assertSame(503, $exception->getCode());
        }
        $chat->chat($request);
        $this->assertSame(1, $executions);
    }

    public function testChatToolPreservesArrayAndNamedPromptBuilders(): void
    {
        $chat = $this->createMock(ChatInterface::class);
        $result = new ChatResult(new AssistantMessage('Delegated result'), new TokenUsage(), FinishReason::STOP, 'test');
        $chat->expects($this->exactly(2))->method('chat')->with('Explain PHP')->willReturn(new ChatResponse(new Conversation(), $result));
        $array = new ChatTool('delegate', 'Delegate', [], $chat, fn (array $args): string => 'Explain ' . $args['topic']);
        $named = new ChatTool('delegate', 'Delegate', [], $chat, fn (string $topic): string => 'Explain ' . $topic);
        $this->assertSame($chat, $named->getChat());
        $this->assertSame('Delegated result', $array->execute(['topic' => 'PHP']));
        $this->assertSame('Delegated result', $named->execute(['topic' => 'PHP', 'unused' => true]));
    }

    public function testCallbackReturningToolResultCompletesTheToolLoop(): void
    {
        $tool = new Tool('calculate', 'Calculate', [], fn (): ToolResult => new ToolResult('anything', 'done'));
        [$chat, $provider] = $this->chat([$this->toolTurn($this->call('one')), $this->finalTurn()]);
        $response = $chat->chat(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool)));

        $this->assertSame('Done', $response->getText());
        $result = $this->messages($provider->requests[1])[2];
        $this->assertInstanceOf(ToolResult::class, $result);
        $this->assertSame('one', $result->getToolCallId());
        $this->assertSame('done', (string) $result->getContent());
    }

    public function testMismatchedToolResultIdIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tool result ID does not match');
        (new InvocationRegistry())->record(new ToolCall('one', 'calculate', []), new ToolResult('wrong', 'done'));
    }

    public function testToolObservationDistinguishesExecutionFromReuse(): void
    {
        $phases = [];
        $observer = $this->createMock(ExecutionObserverInterface::class);
        $observer->expects($this->exactly(3))->method('observe')->willReturnCallback(static function (ExecutionEvent $event) use (&$phases): void {
            $phases[] = $event->phase;
        });
        $executor = new ToolExecutor(observer: $observer);
        $registry = new InvocationRegistry();
        $tools = new ToolCollection(new Tool('calculate', 'Calculate', [], static fn (): string => 'done'));
        $call = new ToolCall('one', 'calculate', []);
        $executor->execute($call, $tools, $registry, ToolErrorPolicy::STOP);
        $executor->execute($call, $tools, $registry, ToolErrorPolicy::STOP);
        $this->assertSame([ExecutionPhase::TOOL_STARTED, ExecutionPhase::TOOL_COMPLETED, ExecutionPhase::TOOL_REUSED], $phases);
    }

    public function testFailedToolIsNotObservedAsCompleted(): void
    {
        $events = [];
        $observer = $this->createMock(ExecutionObserverInterface::class);
        $observer->expects($this->exactly(3))->method('observe')->willReturnCallback(static function (ExecutionEvent $event) use (&$events): void {
            $events[] = [$event->phase, $event->failureKind];
        });
        $executor = new ToolExecutor(observer: $observer);
        $registry = new InvocationRegistry();
        $tools = new ToolCollection(new Tool('calculate', 'Calculate', [], static fn (): never => throw new RuntimeException('private details')));
        $call = new ToolCall('one', 'calculate', []);
        $result = $executor->execute($call, $tools, $registry, ToolErrorPolicy::RETURN_ERROR);

        $this->assertStringContainsString('execution_failed', (string) $result->getContent());
        // The error result is still recorded: the failed tool is not run again.
        $this->assertSame($result, $registry->get($call));
        $this->assertSame($result, $executor->execute($call, $tools, $registry, ToolErrorPolicy::RETURN_ERROR));
        $this->assertSame([[ExecutionPhase::TOOL_STARTED, null], [ExecutionPhase::TOOL_FAILED, 'execution_failed'], [ExecutionPhase::TOOL_REUSED, null]], $events);
    }

    public function testStoppedToolIsNotObservedAsCompleted(): void
    {
        $phases = [];
        $observer = $this->createMock(ExecutionObserverInterface::class);
        $observer->expects($this->exactly(2))->method('observe')->willReturnCallback(static function (ExecutionEvent $event) use (&$phases): void {
            $phases[] = $event->phase;
        });
        $registry = new InvocationRegistry();
        $call = new ToolCall('one', 'missing', []);

        $failure = null;

        try {
            (new ToolExecutor(observer: $observer))->execute($call, new ToolCollection(), $registry, ToolErrorPolicy::STOP);
        } catch (RuntimeException $caught) {
            $failure = $caught;
        }

        $this->assertInstanceOf(RuntimeException::class, $failure);
        $this->assertStringContainsString('unknown_tool', $failure->getMessage());
        $this->assertSame([ExecutionPhase::TOOL_STARTED, ExecutionPhase::TOOL_FAILED], $phases);
        $this->assertNull($registry->get($call));
    }

    /**
     * @param list<ChatResult|ProviderException> $script
     *
     * @return array{Chat, ScriptedChatProvider}
     */
    private function chat(array $script, ?Closure $registryFactory = null): array
    {
        $provider = new ScriptedChatProvider($script);

        return [new Chat($provider, new Model('tools'), registryFactory: $registryFactory), $provider];
    }

    /** The "calculate" tool that the scripted model calls is hidden by the filter. */
    private function filteredTools(): FilteredToolCollection
    {
        return new FilteredToolCollection(
            new ToolCollection(
                new Tool('calculate', 'Calculate', [], fn (): never => $this->fail('A filtered-out tool must not execute.')),
                new Tool('other', 'Other', [], static fn (): string => 'done'),
            ),
            exclude: ['calculate'],
        );
    }

    private function call(string $id, string $arguments = '{}'): ToolCall
    {
        return ToolCall::fromArray(['id' => $id, 'type' => 'function', 'function' => ['name' => 'calculate', 'arguments' => $arguments]]);
    }

    private function toolTurn(ToolCall ...$calls): ChatResult
    {
        return new ChatResult(new AssistantMessage('Calculating', $calls), new TokenUsage(2, 1, 3), FinishReason::TOOL_CALLS, 'scripted');
    }

    private function finalTurn(): ChatResult
    {
        return ScriptedChatProvider::answer(usage: new TokenUsage(2, 1, 3));
    }

    /** @return list<mixed> Messages sent with a provider request. */
    private function messages(ProviderChatRequestInterface $request): array
    {
        return iterator_to_array($request->getRequest()->getConversation(), false);
    }

    /** @return array{type: string, message: string} Structured error returned to the model. */
    private function error(ProviderChatRequestInterface $request, int $index): array
    {
        $result = $this->messages($request)[$index];
        $this->assertInstanceOf(ToolResult::class, $result);

        return json_decode((string) $result->getContent(), true, flags: JSON_THROW_ON_ERROR)['error'];
    }
}
