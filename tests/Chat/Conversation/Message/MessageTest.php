<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Chat\Conversation\Message;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Role;
use ByCerfrance\LlmApiLib\Content\DocumentUrlContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Message::class)]
#[UsesClass(Role::class)]
#[UsesClass(DocumentUrlContent::class)]
#[UsesClass(TextContent::class)]
class MessageTest extends TestCase
{
    public function testGetRole(): void
    {
        $message = new Message(content: 'foo', role: Role::SYSTEM);
        $this->assertEquals(
            Role::SYSTEM,
            $message->getRole()
        );

        $message = new Message(content: 'foo');
        $this->assertEquals(
            Role::USER,
            $message->getRole()
        );
    }

    public function testGetContent(): void
    {
        $message = new Message(content: 'foo');

        $this->assertEquals(
            'foo',
            $message->getContent()
        );
    }

    public function testJsonSerialize(): void
    {
        $message = new Message(content: 'foo');

        $this->assertEquals(
            [
                'content' => 'foo',
                'role' => Role::USER,
            ],
            $message->jsonSerialize()
        );
    }

    public function testRequiredCapabilities(): void
    {
        $message = new Message(
            content: $content = new DocumentUrlContent(url: 'https://bycerfrance.fr'),
            role: Role::SYSTEM,
        );

        $this->assertSame(
            $content->requiredCapabilities(),
            $message->requiredCapabilities(),
        );
    }

    #[TestWith([Role::ASSISTANT, 'A message with the role "assistant" must be built with AssistantMessage.'])]
    #[TestWith([Role::TOOL, 'A message with the role "tool" must be built with Tool\\ToolResult.'])]
    public function testRolesWithTheirOwnClassAreRejected(Role $role, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Message(content: 'foo', role: $role);
    }
}
