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
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyPath;

/**
 * Writes of an accessor, and the lists of a path. Each write runs twice: Rust
 * only knows what the accessor already found.
 */
final class PropertyPathWriteTest extends TestCase
{
    #[DataProvider('paths')]
    public function testPath(string $text, array $elements, array $indexes, array $optional)
    {
        $path = new PropertyPath($text);

        self::assertSame($elements, $path->getElements());
        self::assertSame(count($elements), $path->getLength());
        foreach ($elements as $i => $element) {
            self::assertSame($indexes[$i], $path->isIndex($i));
            self::assertSame($optional[$i], $path->isNullSafe($i));
        }
    }

    public static function paths(): iterable
    {
        yield 'name' => ['name', ['name'], [false], [false]];
        yield 'mixed' => ['items[1].price?.amount', ['items', '1', 'price', 'amount'], [false, true, false, false], [false, false, true, false]];
        yield 'key first' => ['[a.b][c?]', ['a.b', 'c'], [true, true], [false, true]];
        yield 'escapes' => ['a\.b\[c', ['a.b[c'], [false], [false]];
        yield 'closing bracket' => ['a]b', ['a]b'], [false], [false]];
        yield 'bytes' => ["\xff.é", ["\xff", 'é'], [false, false], [false, false]];
    }

    public function testParentKeepsPositions()
    {
        self::assertSame('items[1]', (string) (new PropertyPath('items[1].price'))->getParent());
    }

    #[DataProvider('mistakes')]
    public function testMistake(string $text, string $message)
    {
        $this->expectException(InvalidPropertyPathException::class);
        $this->expectExceptionMessage($message);
        new PropertyPath($text);
    }

    public static function mistakes(): iterable
    {
        yield ['', 'should not be empty'];
        yield ['a..b', 'Unexpected token "." at position 1'];
        yield ['a[b', 'Unexpected token "[" at position 1'];
        yield ['a[b]c', 'Unexpected token "c" at position 4'];
        yield ['.a', 'Unexpected token "." at position 0'];
    }

    public function testWrites()
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        foreach (['first', 'second'] as $text) {
            $object = new PropertyPathWriteSubject();
            $object->child = new PropertyPathWriteSubject();
            $accessor->setValue($object, 'text', $text);
            $accessor->setValue($object, 'number', $text);
            $accessor->setValue($object, 'child.text', $text);
            $accessor->setValue($object, 'child.number', $text);
            $accessor->setValue($object, 'list', [$text]);
            $accessor->setValue($object, 'integer', '12');

            self::assertSame([$text, 'set '.$text, [$text], 12], [$object->text, $object->getNumber(), $object->list, $object->integer]);
            self::assertSame([$text, 'set '.$text], [$object->child->text, $object->child->getNumber()]);
            self::assertTrue($accessor->isReadable($object, 'child.text'));
            self::assertFalse($accessor->isReadable($object, 'child.missing'));
        }
    }

    public function testArrays()
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        $inner = ['x' => 1];
        $array = ['a' => &$inner, '5' => 1];
        $copy = ['b' => ['c' => 1]];
        $same = $copy;
        $accessor->setValue($array, '[a][y]', 2);
        $accessor->setValue($array, '[5]', 3);
        $accessor->setValue($array, '[new][key]', 4);
        $accessor->setValue($copy, '[b][c]', 5);

        self::assertSame(['x' => 1, 'y' => 2], $inner);
        self::assertSame(['a' => ['x' => 1, 'y' => 2], 5 => 3, 'new' => ['key' => 4]], $array);
        self::assertSame([['b' => ['c' => 5]], ['b' => ['c' => 1]]], [$copy, $same]);
    }

    public function testStandardObject()
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        $object = (object) ['a' => 1, 'b.c' => 2];
        for ($i = 3; $i < 6; ++$i) {
            $accessor->setValue($object, 'a', $i);
            $accessor->setValue($object, 'b.c', $i);
            self::assertEquals((object) ['a' => $i, 'b.c' => $i], $object);
        }

        $this->expectException(NoSuchPropertyException::class);
        $accessor->setValue($object, 'missing', 1);
    }

    #[DataProvider('errors')]
    public function testErrors(string $path, mixed $value, string $class, string $message)
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        for ($i = 0; $i < 2; ++$i) {
            $object = new PropertyPathWriteSubject();
            try {
                $accessor->setValue($object, $path, $value);
                self::fail('The write must fail.');
            } catch (Throwable $e) {
                self::assertInstanceOf($class, $e);
                self::assertStringContainsString($message, $e->getMessage());
            }
            self::assertEquals(new PropertyPathWriteSubject(), $object);
        }
    }

    public static function errors(): iterable
    {
        yield 'property' => ['integer', 'text', InvalidTypeException::class, 'Expected argument of type "int", "string" given at property path "integer".'];
        yield 'method' => ['day', 'text', InvalidTypeException::class, 'Expected argument of type "DateTime", "string" given at property path "day".'];
        yield 'inside the method' => ['wrong', 'text', InvalidTypeException::class, 'Expected argument of type "int", "string" given at property path "wrong".'];
        yield 'readonly' => ['constant', 2, NoSuchPropertyException::class, 'constant'];
        yield 'asymmetric' => ['hidden', 2, NoSuchPropertyException::class, 'hidden'];
    }

    public function testDateIsConverted()
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        for ($i = 0; $i < 2; ++$i) {
            $object = new PropertyPathWriteSubject();
            $accessor->setValue($object, 'day', new DateTimeImmutable('@1'));
            self::assertInstanceOf(DateTime::class, $object->getDay());
        }
    }

    public function testDateAfterAnErrorInADestructor()
    {
        $accessor = PropertyAccess::createPropertyAccessor();
        for ($i = 0; $i < 2; ++$i) {
            $object = (object) ['day' => new class {
                public function __destruct()
                {
                    throw new TypeError('Late error.');
                }
            }];
            $accessor->setValue($object, 'day', new DateTimeImmutable('@1'));
            self::assertInstanceOf(DateTime::class, $object->day);
        }
    }
}

final class PropertyPathWriteSubject
{
    public string $text = '';
    public int $integer = 1;
    public array $list = [];
    public ?self $child = null;
    public readonly int $constant;
    public private(set) int $hidden = 1;
    private string $number = '';
    private ?DateTime $day = null;

    public function __construct()
    {
        $this->constant = 1;
    }

    public function setNumber(string $number): void
    {
        $this->number = 'set '.$number;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function setDay(DateTime $day): void
    {
        $this->day = $day;
    }

    public function getDay(): ?DateTime
    {
        return $this->day;
    }

    public function setWrong(mixed $value): void
    {
        $this->integer = $value;
    }
}
