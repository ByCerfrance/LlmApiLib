<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Image;

use ByCerfrance\LlmApiLib\Image\FailoverImageGenerator;
use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Image\ImageGeneratorInterface;
use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Image\ImageRequestInterface;
use ByCerfrance\LlmApiLib\Image\ImageResponse;
use ByCerfrance\LlmApiLib\Image\ImageResponseInterface;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Throwable;

#[CoversClass(FailoverImageGenerator::class)]
#[UsesClass(ImageAsset::class)]
#[UsesClass(ImageRequest::class)]
#[UsesClass(ImageResponse::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ImageResult::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(TokenUsage::class)]
class FailoverImageGeneratorTest extends TestCase
{
    public function testFirstSuccessIsReturnedWithoutCallingTheFallbacks(): void
    {
        $first = self::generator('first');
        $second = self::generator('second');
        $response = (new FailoverImageGenerator($first, $second))->generate('Draw');
        $this->assertSame('first', $response->getResult()->getProviderId());
        $this->assertSame(1, $first->calls);
        $this->assertSame(0, $second->calls);
    }

    /** @return iterable<string, array{FailureKind}> */
    public static function transientKinds(): iterable
    {
        yield 'transport' => [FailureKind::TRANSPORT];
        yield 'rate limit' => [FailureKind::RATE_LIMIT];
        yield 'unavailable' => [FailureKind::UNAVAILABLE];
    }

    #[DataProvider('transientKinds')]
    public function testTransientFailureMovesToTheNextGeneratorWithTheSameRequest(FailureKind $kind): void
    {
        $first = self::generator('first', new ProviderException('Unavailable.', kind: $kind));
        $second = self::generator('second');
        $request = new ImageRequest('Draw', aspectRatio: '1:1');
        $response = (new FailoverImageGenerator($first, $second))->generate($request);
        $this->assertSame('second', $response->getResult()->getProviderId());
        $this->assertSame([$request], $first->requests);
        $this->assertSame([$request], $second->requests);
    }

    /** @return iterable<string, array{Throwable}> */
    public static function nonTransientFailures(): iterable
    {
        yield 'invalid request' => [new ProviderException('Rejected.', kind: FailureKind::INVALID_REQUEST)];
        yield 'authentication' => [new ProviderException('Unauthorized.', kind: FailureKind::AUTHENTICATION)];
        yield 'content refused' => [new ProviderException('Refused.', kind: FailureKind::CONTENT_REFUSED)];
        yield 'invalid response' => [new ProviderException('Malformed.', kind: FailureKind::INVALID_RESPONSE)];
        yield 'local validation' => [new InvalidArgumentException('Unsupported option.')];
    }

    #[DataProvider('nonTransientFailures')]
    public function testNonTransientFailureIsRethrownWithoutTryingTheNextGenerator(Throwable $failure): void
    {
        $first = self::generator('first', $failure);
        $second = self::generator('second');

        try {
            (new FailoverImageGenerator($first, $second))->generate('Draw');
            $this->fail('A non-transient failure must be rethrown.');
        } catch (Throwable $thrown) {
            $this->assertSame($failure, $thrown);
        }
        $this->assertSame(1, $first->calls);
        $this->assertSame(0, $second->calls);
    }

    public function testLastFailureIsThrownWhenEveryGeneratorFailed(): void
    {
        $last = new ProviderException('Second unavailable.', kind: FailureKind::UNAVAILABLE);
        $first = self::generator('first', new ProviderException('First rate limited.', kind: FailureKind::RATE_LIMIT));
        $second = self::generator('second', $last);

        try {
            (new FailoverImageGenerator($first, $second))->generate('Draw');
            $this->fail('The last failure must be thrown.');
        } catch (ProviderException $thrown) {
            $this->assertSame($last, $thrown);
        }
        $this->assertSame(1, $first->calls);
        $this->assertSame(1, $second->calls);
    }

    /**
     * A generator that records its calls, then fails with the given failure or answers as the given provider.
     *
     * @return ImageGeneratorInterface&object{calls: int, requests: list<ImageRequestInterface|string>}
     */
    private static function generator(string $providerId, ?Throwable $failure = null): ImageGeneratorInterface
    {
        return new class ($providerId, $failure) implements ImageGeneratorInterface {
            public int $calls = 0;
            /** @var list<ImageRequestInterface|string> */
            public array $requests = [];

            public function __construct(private readonly string $providerId, private readonly ?Throwable $failure)
            {
            }

            #[Override]
            public function generate(ImageRequestInterface|string $request): ImageResponseInterface
            {
                $this->calls++;
                $this->requests[] = $request;

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return new ImageResponse(new ImageResult([ImageAsset::fromBytes('pixels', 'image/png')], new TokenUsage(), $this->providerId, 'model'));
            }
        };
    }
}
