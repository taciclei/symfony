<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class FiberListTest extends TestCase
{
    /**
     * @param Closure(Closure): mixed $wrap
     */
    #[DataProvider('provideResumes')]
    public function testAnotherFiberFinishesTheFirstQuestion(string $method, Closure $wrap)
    {
        $numbers = new FiberNumberNormalizer();
        $objects = new FiberCallbackNormalizer();
        $serializer = new Serializer([$objects, $numbers, new ObjectNormalizer()], [new JsonEncoder()]);
        $serializer->normalize(['a', 'b'], 'json');

        $other = new Fiber(static fn () => $serializer->$method([1, 2], 'json'));
        $other->start();
        self::assertTrue($other->isSuspended());

        // The serializer has no answer for numbers yet, then it learns one.
        $item = $wrap($other->resume(...));
        $result = $serializer->$method([1, 2, $item, 3, 4], 'json');
        $result = is_string($result) ? json_decode($result, true) : $result;
        self::assertSame([1, 2, '<3>', '<4>'], [$result[0], $result[1], $result[3], $result[4]]);

        $expected = ['<1>', '<2>'];
        self::assertSame('normalize' === $method ? $expected : json_encode($expected), $other->getReturn());
        self::assertSame([1], $numbers->questions);
    }

    public static function provideResumes(): iterable
    {
        foreach (['normalize', 'serialize'] as $method) {
            yield [$method, static fn ($resume) => new FiberCallback($resume)];
            yield [$method, static fn ($resume) => [new FiberCallback($resume)]];
            yield [$method, static fn ($resume) => new FiberItem($resume)];
            yield [$method, static fn ($resume) => [new FiberItem($resume)]];
            yield [$method, static fn ($resume) => new FiberTemporary($resume)];
        }
    }
}

final class FiberCallback
{
    public function __construct(public readonly Closure $callback)
    {
    }
}

final class FiberItem
{
    public function __construct(private readonly Closure $callback)
    {
    }

    public function getValue(): string
    {
        ($this->callback)();

        return 'value';
    }
}

final class FiberTemporary
{
    public function __construct(private readonly Closure $callback)
    {
    }

    public function getValue(): object
    {
        return new class($this->callback) {
            public string $name = 'temporary';

            public function __construct(private readonly Closure $callback)
            {
            }

            public function __destruct()
            {
                ($this->callback)();
            }
        };
    }
}

final class FiberCallbackNormalizer implements NormalizerInterface
{
    public function getSupportedTypes(?string $format): array
    {
        return [FiberCallback::class => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof FiberCallback;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        ($data->callback)();

        return 'callback';
    }
}

final class FiberNumberNormalizer implements NormalizerInterface
{
    public array $questions = [];

    public function getSupportedTypes(?string $format): array
    {
        return ['native-integer' => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        $this->questions[] = $data;
        if (Fiber::getCurrent()) {
            Fiber::suspend();
        }

        return true;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        return "<$data>";
    }
}
