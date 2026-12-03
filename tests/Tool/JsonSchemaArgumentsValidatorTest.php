<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Tool;

use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolInterface;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use ByCerfrance\LlmApiLib\Tool\ToolSchemaLoader;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonSchemaArgumentsValidator::class)]
#[CoversClass(ToolSchemaLoader::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolSchema::class)]
class JsonSchemaArgumentsValidatorTest extends TestCase
{
    public static function schemaLifetimes(): iterable
    {
        yield 'default, fixed schema' => [false, false];
        yield 'default, dynamic schema' => [false, true];
        yield 'injected, fixed schema' => [true, false];
        yield 'injected, dynamic schema' => [true, true];
    }

    #[DataProvider('schemaLifetimes')]
    public function testRetainedMemoryIsBounded(bool $injected, bool $dynamic): void
    {
        $validator = new JsonSchemaArgumentsValidator($injected ? new Validator() : null);
        $tool = $this->createStub(ToolInterface::class);
        $revision = 0;
        $tool->method('getParameters')->willReturnCallback(static function () use (&$revision, $dynamic): array {
            return [
                'title' => 'Revision ' . ($dynamic ? ++$revision : $revision),
                'properties' => ['city' => ['type' => 'string']],
            ];
        });
        $call = new ToolCall('id', 'weather', ['city' => 'Paris']);
        $validator->validate($tool, $call);
        gc_collect_cycles();
        $start = memory_get_usage();

        for ($i = 0; $i < 1000; $i++) {
            $validator->validate($tool, $call);
        }

        gc_collect_cycles();
        // Allow allocator noise while detecting the old multi-megabyte growth.
        self::assertLessThan(1024 * 1024, memory_get_usage() - $start);
    }

    public function testChangedDefinitionWithSameIdUsesCurrentConstraints(): void
    {
        $validator = new JsonSchemaArgumentsValidator();
        $tool = $this->createStub(ToolInterface::class);
        $tool->method('getParameters')->willReturn(
            ['$id' => 'urn:tool:weather', 'required' => ['city']],
            ['$id' => 'urn:tool:weather', 'required' => ['country']],
        );
        $call = new ToolCall('id', 'weather', ['city' => 'Paris']);

        $validator->validate($tool, $call);
        $this->expectException(InvalidArgumentException::class);
        $validator->validate($tool, $call);
    }

    public function testInjectedValidatorKeepsParserOptionsAndPreloadedReferences(): void
    {
        $opis = new Validator();
        $opis->parser()->setOption('allowFormats', false);
        $opis->loader()->loadObjectSchema((object) ['$id' => 'urn:city', 'type' => 'string']);
        $validator = new JsonSchemaArgumentsValidator($opis);
        $tool = $this->createStub(ToolInterface::class);
        $tool->method('getParameters')->willReturn([
            'properties' => ['city' => ['allOf' => [['$ref' => 'urn:city'], ['format' => 'email']]]],
        ]);

        $validator->validate($tool, new ToolCall('id', 'weather', ['city' => 'Paris']));
        self::assertTrue($opis->validate('Paris', 'urn:city')->isValid());
        $this->expectException(InvalidArgumentException::class);
        $validator->validate($tool, new ToolCall('id', 'weather', ['city' => 42]));
    }
}
