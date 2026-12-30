<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyPath;

final class PropertyPathEndTest extends TestCase
{
    public function testMethodsOfTheLastObjectAreCalledOnce()
    {
        $accessor = new PropertyAccessor();
        $data = new PathEnd();
        $data->next = new PathEnd();
        for ($i = 1; $i < 5; ++$i) {
            self::assertSame($i, $accessor->getValue($data, 'next.count'));
            // PHP asks for the property before it reads it
            self::assertSame(2 * $i, $accessor->getValue(['a' => $data], '[a].next.hook'));
            self::assertSame($i + 10, $accessor->getValue($data, new PropertyPath('next.magic')));
        }
        self::assertSame([4, 8, 4], $data->next->calls);
        self::assertSame([0, 0, 0], $data->calls);
    }

    public function testMissingKeysFollowTheOptions()
    {
        $accessor = new PropertyAccessor();
        $strict = new PropertyAccessor(throw: PropertyAccessor::THROW_ON_INVALID_INDEX);
        $data = ['a' => ['none' => null], 'object' => new ArrayObject(['k' => 1])];
        for ($i = 0; $i < 3; ++$i) {
            self::assertNull($accessor->getValue($data, '[missing]'));
            self::assertNull($accessor->getValue($data, '[missing][b][c]'));
            self::assertNull($accessor->getValue($data, '[a][b]'));
            self::assertNull($strict->getValue($data, '[a][none]'));
            self::assertSame(1, $strict->getValue($data, '[object][k]'));
            self::assertThrows(NoSuchIndexException::class, static fn () => $strict->getValue($data, '[a][b]'));
            self::assertThrows(NoSuchPropertyException::class, static fn () => $accessor->getValue($data, '[missing].b'));
            self::assertThrows(UnexpectedTypeException::class, static fn () => $accessor->getValue($data, '[a][none][b]'));
        }
    }

    public function testWildcardsReadTheItemsOfArrays()
    {
        $accessor = new PropertyAccessor(wildcardReads: true);
        $end = new PathEnd();
        $data = ['list' => [['k' => 1], ['k' => null], []], 'nested' => ['x' => [[1], [2]], 'y' => [[3]]], 'empty' => [], 'objects' => [$end], '*' => 'star'];
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame([1, null, null], $accessor->getValue($data, '[list][*][k]'));
            self::assertSame([[1, 2], [3]], $accessor->getValue($data, '[nested][*][*][0]'));
            self::assertSame([], $accessor->getValue($data, '[empty][*][k].name'));
            self::assertSame([$i], $accessor->getValue($data, '[objects][*].count'));
            self::assertSame('star', (new PropertyAccessor())->getValue($data, '[*]'));
            self::assertThrows(InvalidPropertyPathException::class, static fn () => $accessor->getValue($data, '[empty][*]?.k'));
            self::assertThrows(UnexpectedTypeException::class, static fn () => $accessor->getValue($data, '[list][0][k][*]'));
        }
        self::assertSame([3, 0, 0], $end->calls);
    }

    public function testPathsOfOtherClassesGiveTheirText()
    {
        $accessor = new PropertyAccessor();
        $data = new PathEnd();
        $data->next = 'value';
        $counted = new CountedPath('next');
        $plain = new class('next') extends PropertyPath {};
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame('value', $accessor->getValue($data, $counted));
            self::assertSame($i, $counted->casts);
            self::assertSame('value', $accessor->getValue($data, $plain));
            self::assertSame($i, $accessor->getValue($data, new CountedPath('count')));
            self::assertSame('v', $accessor->getValue(['k' => 'v'], new CountedPath('[k]')));
        }
    }

    public function testPropertiesOfStandardObjectsComeBeforePaths()
    {
        $accessor = new PropertyAccessor();
        $data = (object) ['a.b' => null, 'a' => (object) ['b' => 'path']];
        for ($i = 0; $i < 3; ++$i) {
            self::assertNull($accessor->getValue($data, 'a.b'));
        }
        unset($data->{'a.b'});
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('path', $accessor->getValue($data, 'a.b'));
        }
        $data->{'a.b'} = 'name';
        self::assertSame('name', $accessor->getValue($data, 'a.b'));
        // property_exists() does not see the properties of a lazy object
        $lazy = (new ReflectionClass(stdClass::class))->newLazyGhost(static function ($object) { $object->{'x[y]'} = 'lazy'; });
        self::assertThrows(NoSuchPropertyException::class, static fn () => $accessor->getValue($lazy, 'x[y]'));
    }

    public function testErrorsOfTheLastObjectAreReported()
    {
        $accessor = new PropertyAccessor();
        $data = new PathEnd();
        $data->next = new PathEnd();
        for ($i = 0; $i < 3; ++$i) {
            self::assertThrows(UninitializedPropertyException::class, static fn () => $accessor->getValue($data, 'next.unset'));
            self::assertThrows(UninitializedPropertyException::class, static fn () => $accessor->getValue($data, 'next.typed'));
            self::assertThrows(LogicException::class, static fn () => $accessor->getValue($data, 'next.failure'));
        }
        $data->next->unset = 5;
        self::assertSame(5, $accessor->getValue($data, 'next.unset'));
        self::assertSame(5, $accessor->getValue($data, 'next.typed'));
    }

    private static function assertThrows(string $class, Closure $call): void
    {
        try {
            $call();
        } catch (Exception $error) {
            self::assertSame($class, $error::class);

            return;
        }
        self::fail('Expected '.$class.'.');
    }
}

class PathEnd
{
    public $next;
    public int $unset;
    public $calls = [0, 0, 0];
    public $hook { get => ++$this->calls[1]; }

    public function getCount()
    {
        return ++$this->calls[0];
    }

    public function getTyped(): int
    {
        return $this->unset;
    }

    public function getFailure()
    {
        throw new LogicException();
    }

    public function __isset(string $name)
    {
        return 'magic' === $name;
    }

    public function __get(string $name)
    {
        return 10 + ++$this->calls[2];
    }
}

class CountedPath extends PropertyPath
{
    public int $casts = 0;

    public function __toString(): string
    {
        ++$this->casts;

        return parent::__toString();
    }
}
