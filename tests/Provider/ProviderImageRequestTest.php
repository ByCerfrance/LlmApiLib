<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider;

use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Image\ImageRequestInterface;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequestInterface;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProviderImageRequest::class)]
#[UsesClass(ImageRequest::class)]
#[UsesClass(Model::class)]
class ProviderImageRequestTest extends TestCase
{
    public function testModelAndRequestAreKept(): void
    {
        $model = new Model('model');
        $request = new ImageRequest('Draw', aspectRatio: '1:1');
        $providerRequest = new ProviderImageRequest($model, $request);
        $this->assertInstanceOf(ProviderImageRequestInterface::class, $providerRequest);
        $this->assertSame($model, $providerRequest->getModel());
        $this->assertSame($request, $providerRequest->getRequest());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'empty prompt' => ['', '1:1'];
        yield 'malformed aspect ratio' => ['Draw', 'wide'];
        yield 'aspect ratio with a line break' => ['Draw', "16:9\n"];
    }

    #[DataProvider('invalidRequests')]
    public function testThirdPartyRequestsFollowTheSameRules(string $prompt, string $aspectRatio): void
    {
        $request = new readonly class ($prompt, $aspectRatio) implements ImageRequestInterface {
            public function __construct(private string $prompt, private string $aspectRatio)
            {
            }

            #[Override]
            public function getPrompt(): string
            {
                return $this->prompt;
            }

            #[Override]
            public function getCount(): int
            {
                return 1;
            }

            #[Override]
            public function getOptions(): array
            {
                return [];
            }

            #[Override]
            public function getAspectRatio(): ?string
            {
                return $this->aspectRatio;
            }

            #[Override]
            public function getImages(): array
            {
                return [];
            }
        };
        $this->expectException(InvalidArgumentException::class);
        new ProviderImageRequest(new Model('model'), $request);
    }
}
