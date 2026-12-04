<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\Streaming;

use ByCerfrance\LlmApiLib\Chat\ChatRequestInterface;
use ByCerfrance\LlmApiLib\Chat\ChatResponseInterface;
use ByCerfrance\LlmApiLib\Chat\ChatUsage;
use ByCerfrance\LlmApiLib\Chat\Guard\GuardException;
use ByCerfrance\LlmApiLib\Chat\InterruptedChatInterface;
use ByCerfrance\LlmApiLib\Usage\UsageCollector;
use Override;

readonly class StreamingChatUsage implements StreamingChatInterface
{
    public function __construct(private StreamingChatInterface $chat, private UsageCollector $collector)
    {
    }

    #[Override]
    public function chat(ChatRequestInterface|string $request): ChatResponseInterface
    {
        return (new ChatUsage($this->chat, $this->collector))->chat($request);
    }

    #[Override]
    public function stream(ChatRequestInterface|string $request): ChatStream
    {
        return new ChatStream(function (StreamControl $control) use ($request): iterable {
            $stream = $this->chat->stream($request);
            $closer = $control->onClose($stream->close(...));

            try {
                foreach ($stream as $event) {
                    if ($event->response !== null) {
                        foreach ($event->response->getTurns() as $turn) {
                            $this->collector->addTurn($turn);
                        }
                    }
                    yield $event;

                    if ($control->isClosed()) {
                        return;
                    }
                }
            } catch (GuardException $failure) {
                // A rejected response was paid for, as in chat().
                foreach ($failure->getResponse()->getTurns() as $turn) {
                    $this->collector->addTurn($turn);
                }

                throw $failure;
            } catch (InterruptedChatInterface $failure) {
                // The turns completed before the failure were paid for.
                foreach ($failure->getTurns() as $turn) {
                    $this->collector->addTurn($turn);
                }

                throw $failure;
            } finally {
                $stream->close();
                $control->remove($closer);
            }
        });
    }
}
