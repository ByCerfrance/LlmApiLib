<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat\Conversation\Message;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Role;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\SystemMessage;
use ByCerfrance\LlmApiLib\Content\TextContent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SystemMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(Role::class)]
#[UsesClass(TextContent::class)]
class SystemMessageTest extends TestCase
{
    public function testRoleIsSystem(): void
    {
        $message = new SystemMessage('You are a helpful assistant');

        $this->assertSame(Role::SYSTEM, $message->getRole());
    }

    public function testContentFromString(): void
    {
        $message = new SystemMessage('instructions');

        $this->assertInstanceOf(TextContent::class, $message->getContent());
        $this->assertSame('instructions', (string)$message->getContent());
    }

    public function testContentFromContentInterface(): void
    {
        $content = new TextContent('system prompt');
        $message = new SystemMessage($content);

        $this->assertSame($content, $message->getContent());
    }

    public function testJsonSerialize(): void
    {
        $message = new SystemMessage('prompt');

        $json = $message->jsonSerialize();

        $this->assertSame(Role::SYSTEM, $json['role']);
        $this->assertInstanceOf(TextContent::class, $json['content']);
    }

    public function testIsInstanceOfMessage(): void
    {
        $message = new SystemMessage('prompt');

        $this->assertInstanceOf(Message::class, $message);
    }
}
