<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat;

use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\InterruptedProviderException;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tests\Fixture\ScriptedChatProvider;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(InterruptedProviderException::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(Message::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(ChatResult::class)]
class InterruptedProviderExceptionTest extends TestCase
{
    public function testEveryPieceOfTheOriginalFailureIsKept(): void
    {
        $usage = new TokenUsage(10, 5, 15);
        $failure = new ProviderException(
            'Provider "provider" returned HTTP 400 (content_filter on "messages").',
            400,
            new RuntimeException('cause'),
            FailureKind::CONTENT_REFUSED,
            1500,
            'req-1',
            'provider',
            $usage,
            FinishReason::CONTENT_FILTER,
            'content_filter',
            'messages',
        );
        $turns = [ScriptedChatProvider::answer()];
        $conversation = new Conversation(['Hi']);

        $exception = new InterruptedProviderException($failure, $turns, $conversation);

        $this->assertSame($failure->getMessage(), $exception->getMessage());
        $this->assertSame(400, $exception->getCode());
        $this->assertSame($failure, $exception->getPrevious());
        $this->assertSame(FailureKind::CONTENT_REFUSED, $exception->getKind());
        $this->assertSame(1500, $exception->getRetryAfterMs());
        $this->assertSame('req-1', $exception->getRequestId());
        $this->assertSame('provider', $exception->getProviderId());
        $this->assertSame($usage, $exception->getReportedUsage());
        $this->assertSame(FinishReason::CONTENT_FILTER, $exception->getFinishReason());
        $this->assertSame('content_filter', $exception->getProviderReason());
        $this->assertSame('messages', $exception->getProviderParameter());
        $this->assertFalse($exception->isTransient());
        $this->assertSame($turns, $exception->getTurns());
        $this->assertSame($conversation, $exception->getConversation());
    }
}
