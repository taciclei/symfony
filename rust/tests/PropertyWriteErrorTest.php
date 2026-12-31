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
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Writing a property can run PHP code, which must run once.
 */
final class PropertyWriteErrorTest extends TestCase
{
    protected function tearDown(): void
    {
        WrittenPrevious::$error = null;
    }

    #[DataProvider('provideErrors')]
    public function testAnExceptionOfToStringIsThrownOnce(string $class): void
    {
        $text = new WrittenText(new $class('text'));
        try {
            self::serializer()->denormalize(['name' => $text, 'last' => 'written'], WrittenTarget::class);
            $error = null;
        } catch (Throwable $error) {
        }
        self::assertSame([$class, 'text', 1], [null === $error ? null : $error::class, $error?->getMessage(), $text->calls]);
    }

    #[DataProvider('provideErrors')]
    public function testAnExceptionOfThePreviousValueIsThrownOnce(string $class): void
    {
        $serializer = self::serializer();
        WrittenPrevious::$calls = 0;
        WrittenPrevious::$error = new $class('previous');
        try {
            $serializer->denormalize(['object' => 1, 'last' => 'written'], WrittenTarget::class);
            $error = null;
        } catch (Throwable $error) {
        }
        self::assertSame([$class, 'previous', 1], [null === $error ? null : $error::class, $error?->getMessage(), WrittenPrevious::$calls]);
    }

    public static function provideErrors(): iterable
    {
        foreach ([RuntimeException::class, Error::class, ValueError::class, TypeError::class] as $class) {
            yield $class => [$class];
        }
    }

    public function testAMissingPropertyIsIgnored(): void
    {
        $text = new WrittenText(new NoSuchPropertyException('text'));
        $result = self::serializer()->denormalize(['name' => $text, 'last' => 'written'], WrittenTarget::class);
        self::assertSame(['', 'written', 1], [$result->name, $result->last, $text->calls]);
    }

    public function testAnErrorHandlerRunsOnce(): void
    {
        $serializer = self::serializer();
        $calls = 0;
        set_error_handler(static function (int $level, string $message) use (&$calls) {
            ++$calls;
            throw new ErrorException($message);
        });
        try {
            $serializer->denormalize(['number' => 2.5], WrittenTarget::class);
            $message = null;
        } catch (ErrorException $error) {
            $message = $error->getMessage();
        } finally {
            restore_error_handler();
        }
        self::assertSame(['Implicit conversion from float 2.5 to int loses precision', 1], [$message, $calls]);
    }

    public function testTheTextIsWritten(): void
    {
        $text = new WrittenText();
        $result = self::serializer()->denormalize(['name' => $text, 'either' => $text, 'last' => 'written'], WrittenTarget::class);
        self::assertSame(['a text', $text, 'written', 1], [$result->name, $result->either, $result->last, $text->calls]);
    }

    public function testAWrongTypeIsReported(): void
    {
        $text = new WrittenText();
        try {
            self::serializer()->denormalize(['number' => $text], WrittenTarget::class);
            $error = null;
        } catch (NotNormalizableValueException $error) {
        }
        self::assertSame([['int'], 0], [$error?->getExpectedTypes(), $text->calls]);
    }

    private static function serializer(): Serializer
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        // Rust prepares its plan with the first object.
        $serializer->denormalize(['last' => 'first'], WrittenTarget::class);

        return $serializer;
    }
}

final class WrittenTarget
{
    public string $name = '';
    public string|Stringable $either = '';
    public int $number = 0;
    public mixed $object;
    public string $last = '';

    public function __construct()
    {
        $this->object = new WrittenPrevious();
    }
}

final class WrittenPrevious
{
    public static int $calls = 0;
    public static ?Throwable $error = null;

    public function __destruct()
    {
        if (null !== $error = self::$error) {
            ++self::$calls;
            self::$error = null;
            throw $error;
        }
    }
}

final class WrittenText
{
    public int $calls = 0;

    public function __construct(private readonly ?Throwable $error = null)
    {
    }

    public function __toString(): string
    {
        ++$this->calls;

        return null === $this->error ? 'a text' : throw $this->error;
    }
}
