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
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The end of a value can run a destructor, and this one another fiber.
 */
final class FiberDestructorTest extends TestCase
{
    #[DataProvider('provideValues')]
    public function testTheEndOfAValueFinishesTheFirstQuestion(string $method, Closure $wrap, mixed $expected): void
    {
        // Rust prepares the plans with the first objects, which have no numbers.
        $value = $wrap(static fn () => null, 'text');
        [$serializer, $other] = self::suspended($method, new ObjectNormalizer(), $value);
        $resume = static fn () => $other->isSuspended() && $other->resume();
        $value = $wrap($resume, 5);
        self::assertSame($expected, self::decoded($serializer->$method($value, 'json')));
        self::assertTrue($other->isTerminated());
        self::assertSame(['<1>', '<2>'], self::decoded($other->getReturn()));
    }

    public static function provideValues(): iterable
    {
        foreach (['normalize', 'serialize'] as $method) {
            yield [$method, static fn ($resume, $number) => [new EndingParent($resume, $number), $number], [['child' => ['number' => 5]], '<5>']];
            yield [$method, static fn ($resume, $number) => [new EndingList($resume, $number), $number], [['children' => [['number' => 5]]], '<5>']];
            yield [$method, static fn ($resume, $number) => new EndingRoot($resume, $number), ['parent' => ['child' => ['number' => 5]], 'last' => '<5>']];
            yield [$method, static function ($resume, $number) {
                $lost = new EndingReference($resume, $number, $lost);

                return [&$lost, $number];
            }, [['name' => 'lost', 'number' => 5], '<5>']];
        }
    }

    #[DataProvider('provideMethods')]
    public function testAnInheritedNormalizerLearnsTheAnswer(string $method): void
    {
        [$serializer, $other] = self::suspended($method, new EndingNormalizer(), []);
        $value = new EndingAttributes($other->resume(...));
        self::assertSame(['before' => 1, 'callback' => 'called', 'after' => '<2>'], self::decoded($serializer->$method($value, 'json')));
        self::assertSame(['<1>', '<2>'], self::decoded($other->getReturn()));
    }

    public static function provideMethods(): iterable
    {
        yield ['normalize'];
        yield ['serialize'];
    }

    private static function suspended(string $method, NormalizerInterface $normalizer, mixed $first): array
    {
        $serializer = new Serializer([new EndingNumberNormalizer(), $normalizer], [new JsonEncoder()]);
        $serializer->normalize(['a', 'b'], 'json');
        for ($i = 0; $i < 3; ++$i) {
            $serializer->$method([$first, $first], 'json');
        }
        $other = new Fiber(static fn () => $serializer->$method([1, 2], 'json'));
        $other->start();
        self::assertTrue($other->isSuspended());

        return [$serializer, $other];
    }

    private static function decoded(mixed $result): mixed
    {
        return is_string($result) ? json_decode($result, true) : $result;
    }
}

final class EndingValue
{
    public function __construct(private readonly Closure $callback, public readonly mixed $number)
    {
    }

    public function __destruct()
    {
        ($this->callback)();
    }
}

final class EndingParent
{
    public function __construct(private readonly Closure $callback, private readonly mixed $value)
    {
    }

    public function getChild(): EndingValue
    {
        return new EndingValue($this->callback, $this->value);
    }
}

final class EndingList
{
    public function __construct(private readonly Closure $callback, private readonly mixed $value)
    {
    }

    public function getChildren(): array
    {
        return [new EndingValue($this->callback, $this->value)];
    }
}

final class EndingRoot
{
    public function __construct(private readonly Closure $callback, public readonly mixed $last)
    {
    }

    public function getParent(): EndingParent
    {
        return new EndingParent($this->callback, $this->last);
    }
}

final class EndingReference
{
    public function __construct(private readonly Closure $callback, public readonly mixed $number, private mixed &$reference)
    {
    }

    public function getName(): string
    {
        $this->reference = null;

        return 'lost';
    }

    public function __destruct()
    {
        ($this->callback)();
    }
}

final class EndingAttributes
{
    public int $before = 1;
    public string $callback = 'called';
    public int $after = 2;

    public function __construct(public readonly Closure $code)
    {
    }
}

final class EndingNormalizer extends AbstractObjectNormalizer
{
    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return ['before', 'callback', 'after'];
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        return 'callback' === $attribute ? new EndingCode($object->code) : $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
    {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|ArrayObject|null
    {
        if (!$data instanceof EndingCode) {
            return parent::normalize($data, $format, $context);
        }
        ($data->code)();

        return 'called';
    }
}

final class EndingCode
{
    public function __construct(public readonly Closure $code)
    {
    }
}

final class EndingNumberNormalizer implements NormalizerInterface
{
    public function getSupportedTypes(?string $format): array
    {
        return ['native-integer' => true];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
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
