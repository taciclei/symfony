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
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyPath;

final class PropertyValueReadTest extends TestCase
{
    public function testEachKindOfPropertyKeepsItsValue()
    {
        $data = new ReadValue();
        $accessor = new PropertyAccessor();
        // The first read resolves the name, the next ones can use Rust.
        for ($i = 1; $i < 4; ++$i) {
            self::assertSame('text', $accessor->getValue($data, 'open'));
            self::assertSame('text', $accessor->getValue($data, new PropertyPath('open')));
            self::assertNull($accessor->getValue($data, 'nothing'));
            self::assertSame($data, $accessor->getValue($data, 'self'));
            self::assertSame('hidden', $accessor->getValue($data, 'hidden'));
            self::assertSame('7', $accessor->getValue($data, 'typed'));
            self::assertSame($i, $accessor->getValue($data, 'count'));
            self::assertSame('TEXT', $accessor->getValue($data, 'hooked'));
            self::assertSame('TEXT', $accessor->getValue(['a' => $data], '[a].hooked'));
        }
    }

    public function testClassesWithTheSameNamesAreNotMixed()
    {
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('hidden', $accessor->getValue(new ReadValue(), 'hidden'));
            self::assertSame('child', $accessor->getValue(new ReadChild(), 'hidden'));
        }
    }

    public function testDynamicPropertiesCanHaveThePathAsName()
    {
        $data = (object) ['a.b' => 'name', 'a' => (object) ['b' => 'path', 'c' => 'next']];
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('name', $accessor->getValue($data, 'a.b'));
            self::assertSame('next', $accessor->getValue($data, 'a.c'));
        }
        unset($data->{'a.b'});
        self::assertSame('path', $accessor->getValue($data, 'a.b'));
    }

    public function testUnsetPropertiesAreNotRead()
    {
        $data = new ReadUnset();
        $accessor = new PropertyAccessor();
        self::assertSame('set', $accessor->getValue($data, 'value'));
        self::assertSame('set', $accessor->getValue($data, 'value'));
        unset($data->value);
        try {
            $accessor->getValue($data, 'value');
            self::fail('This property has no value.');
        } catch (UninitializedPropertyException $e) {
            self::assertStringContainsString('ReadUnset::$value', $e->getMessage());
        }
        $data->value = 'again';
        self::assertSame('again', $accessor->getValue($data, 'value'));
    }

    public function testAPathCanChangeItsText()
    {
        $path = new class('open') extends PropertyPath {
            public function __toString(): string
            {
                return 'hidden';
            }
        };
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('text', $accessor->getValue(new ReadValue(), 'open'));
            self::assertSame('hidden', $accessor->getValue(new ReadValue(), 'hidden'));
            self::assertSame('hidden', $accessor->getValue(new ReadValue(), $path));
        }
    }

    public function testExtendedAccessorsAndErrors()
    {
        $accessor = new class extends PropertyAccessor {};
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('text', $accessor->getValue(new ReadValue(), 'open'));
            try {
                $accessor->getValue(new ReadValue(), 'secret');
                self::fail('This property is private.');
            } catch (NoSuchPropertyException $e) {
                self::assertStringContainsString('"secret"', $e->getMessage());
            }
        }
        $ignoring = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW);
        self::assertNull($ignoring->getValue(new ReadValue(), 'missing'));
        self::assertNull($ignoring->getValue(new ReadValue(), 'missing'));
    }
}

class ReadValue
{
    public string $open = 'text';
    public $nothing;
    public self $self;
    public string $hooked {
        get => strtoupper($this->open);
    }
    private $hidden = 'hidden';
    private $typed = 7;
    private $secret = 1;
    private int $calls = 0;

    public function __construct()
    {
        $this->self = $this;
    }

    public function getHidden()
    {
        return $this->hidden;
    }

    public function getTyped(): string
    {
        return $this->typed;
    }

    public function getCount()
    {
        return ++$this->calls;
    }
}

class ReadChild extends ReadValue
{
    private $hidden = 'child';

    public function getHidden()
    {
        return $this->hidden;
    }
}

class ReadUnset
{
    public $value = 'set';
}
