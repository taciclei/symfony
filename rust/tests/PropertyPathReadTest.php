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
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyPath;

final class PropertyPathReadTest extends TestCase
{
    public function testArraysAndPublicProperties()
    {
        $data = self::item(['x y' => ['01' => 'text', '1' => 'integer']]);
        $data->next = self::item(['last']);
        $accessor = new PropertyAccessor();
        // The first read resolves the properties, the next ones can use Rust.
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('text', $accessor->getValue($data, 'list[x y][01]'));
            self::assertSame('integer', $accessor->getValue($data, new PropertyPath('list[x y][1]')));
            self::assertSame('last', $accessor->getValue($data, 'next.list[0]'));
            self::assertSame($data->next, $accessor->getValue(['a' => ['b' => $data]], '[a][b].next'));
            self::assertNull($accessor->getValue($data, 'next.next'));
            self::assertNull($accessor->getValue($data, 'list[missing]'));
        }
    }

    public function testAccessorsKeepTheirPriority()
    {
        $data = self::item([]);
        $data->next = self::item([]);
        $accessor = new PropertyAccessor();
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame('getter '.$i, $accessor->getValue($data, 'next.label'));
            self::assertSame('hook', $accessor->getValue($data, 'next.hooked'));
        }
    }

    public function testInternalClassesReadTheirOwnProperties()
    {
        $date = new class('P3Y') extends \DateInterval {
            public $y = 'property';
        };
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($date->y, $accessor->getValue(['date' => $date], '[date].y'));
        }
    }

    public function testValuesAreNotSharedWithTheSource()
    {
        $value = ['b' => 1];
        $data = ['a' => &$value];
        $read = (new PropertyAccessor())->getValue($data, '[a]');
        $value['b'] = 2;
        self::assertSame(['b' => 1], $read);
    }

    public function testErrorsAreUnchanged()
    {
        $data = self::item([]);
        $data->next = self::item([]);
        $accessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);
        $errors = [
            '' => InvalidPropertyPathException::class,
            'next..next' => InvalidPropertyPathException::class,
            'list[missing]' => NoSuchIndexException::class,
            'next.secret' => NoSuchPropertyException::class,
            'next.late' => UninitializedPropertyException::class,
        ];
        foreach ([1, 2] as $_) {
            foreach ($errors as $path => $class) {
                try {
                    $accessor->getValue('' === $path ? ['a'] : $data, $path);
                    self::fail($path);
                } catch (\Exception $e) {
                    self::assertSame($class, $e::class, $path);
                }
            }
        }
    }

    public function testWildcardsAndOptionalSegments()
    {
        $accessor = new PropertyAccessor(wildcardReads: true);
        $data = ['rows' => [['id' => 1], ['id' => 2]], '*' => 'star', 'none' => null];
        self::assertSame([1, 2], $accessor->getValue($data, '[rows][*][id]'));
        self::assertSame('star', (new PropertyAccessor())->getValue($data, '[*]'));
        self::assertNull($accessor->getValue($data, '[none?].name'));
    }

    private static function item(array $list): object
    {
        return new class($list) {
            public ?object $next = null;
            public string $label = 'property';
            public string $late;
            public string $hooked { get => 'hook'; }
            private int $calls = 0;
            private int $secret = 1;

            public function __construct(public array $list)
            {
            }

            public function getLabel(): string
            {
                return 'getter '.++$this->calls;
            }
        };
    }
}
