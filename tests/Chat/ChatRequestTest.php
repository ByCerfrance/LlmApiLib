<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat;

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\ChatRequestInterface;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\OutputModality;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Chat\ResponseFormat\JsonObjectFormat;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolErrorPolicy;
use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChatRequest::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(OutputModality::class)]
#[UsesClass(ReasoningEffort::class)]
#[UsesClass(JsonObjectFormat::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(ToolChoice::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolErrorPolicy::class)]
class ChatRequestTest extends TestCase
{
    /** @return iterable<string, array{Closure(ChatRequest): ChatRequestInterface, string, mixed}> */
    public static function copies(): iterable
    {
        yield 'maximum tool iterations' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withMaxToolIterations(maxToolIterations: 0),
            'maxToolIterations',
            0,
        ];
        yield 'tool error policy' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withToolErrorPolicy(toolErrorPolicy: ToolErrorPolicy::STOP),
            'toolErrorPolicy',
            ToolErrorPolicy::STOP,
        ];
        yield 'parallel tool calls' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withParallelToolCalls(parallelToolCalls: false),
            'parallelToolCalls',
            false,
        ];
        yield 'no parallel tool calls setting' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withParallelToolCalls(null),
            'parallelToolCalls',
            null,
        ];
        yield 'output modalities' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withOutputModalities(outputModalities: [OutputModality::IMAGE]),
            'outputModalities',
            [OutputModality::IMAGE],
        ];
        yield 'no output modalities' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withOutputModalities(null),
            'outputModalities',
            null,
        ];
        yield 'image configuration' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withImageConfig(imageConfig: ['imageSize' => '2K']),
            'imageConfig',
            ['imageSize' => '2K'],
        ];
        yield 'no image configuration' => [
            static fn (ChatRequest $request): ChatRequestInterface => $request->withImageConfig(null),
            'imageConfig',
            null,
        ];
    }

    /** @param Closure(ChatRequest): ChatRequestInterface $copy */
    #[DataProvider('copies')]
    public function testCopyChangesOneValueAndKeepsTheOthers(Closure $copy, string $property, mixed $value): void
    {
        // Every value differs from its default, so a copy that resets another property is detected.
        $request = new ChatRequest(
            conversation: new Conversation(),
            maxTokens: 200,
            temperature: 0.5,
            topP: 0.9,
            responseFormat: new JsonObjectFormat(),
            reasoningEffort: ReasoningEffort::LOW,
            serviceTier: ServiceTier::FLEX,
            seed: 7,
            tools: new ToolCollection(),
            maxToolIterations: 3,
            toolErrorPolicy: ToolErrorPolicy::RETURN_ERROR,
            toolChoice: ToolChoice::REQUIRED,
            parallelToolCalls: true,
            outputModalities: [OutputModality::TEXT, OutputModality::IMAGE],
            imageConfig: ['aspectRatio' => '16:9'],
        );
        $before = self::state($request);
        $this->assertNotSame($value, $before[$property]);

        $changed = $copy($request);

        $this->assertNotSame($request, $changed);
        $this->assertSame([...$before, $property => $value], self::state($changed));
        $this->assertSame($before, self::state($request));
    }

    /** @return array<string, mixed> */
    private static function state(ChatRequestInterface $request): array
    {
        return [
            'conversation' => $request->getConversation(),
            'maxTokens' => $request->getMaxTokens(),
            'temperature' => $request->getTemperature(),
            'topP' => $request->getTopP(),
            'responseFormat' => $request->getResponseFormat(),
            'reasoningEffort' => $request->getReasoningEffort(),
            'serviceTier' => $request->getServiceTier(),
            'seed' => $request->getSeed(),
            'tools' => $request->getTools(),
            'maxToolIterations' => $request->getMaxToolIterations(),
            'toolErrorPolicy' => $request->getToolErrorPolicy(),
            'toolChoice' => $request->getToolChoice(),
            'parallelToolCalls' => $request->getParallelToolCalls(),
            'outputModalities' => $request->getOutputModalities(),
            'imageConfig' => $request->getImageConfig(),
        ];
    }
}
