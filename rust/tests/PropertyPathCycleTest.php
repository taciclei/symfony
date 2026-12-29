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
use Symfony\Component\PropertyAccess\PropertyAccessor;

final class PropertyPathCycleTest extends TestCase
{
    public function testAPathCanLeadBackToItsObject()
    {
        $data = new CyclicParent();
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($data, $accessor->getValue($data, 'child.parent'));
            self::assertSame($data, $accessor->getValue($data, 'child.owner'));
            self::assertSame($data, $accessor->getValue($data, 'child.parent.child.parent'));
            self::assertSame($data->child, $accessor->getValue($data, 'child.parent.child'));
            self::assertSame($data, $accessor->getValue(['a' => $data], '[a].child.parent'));
        }
    }

    public function testAPathCanLeadToTheAccessor()
    {
        $accessor = new PropertyAccessor();
        $data = new CyclicParent();
        $data->child->parent = $accessor;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($accessor, $accessor->getValue($data, 'child.parent'));
            self::assertSame($accessor, $accessor->getValue($data->child, 'parent'));
        }
    }

    public function testDynamicPropertiesFollowTheirObject()
    {
        $accessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW);
        $value = 'reference';
        $data = (object) ['a' => 1, 'none' => null, '12' => 'number', "\0*\0b" => 'mangled'];
        $data->reference = &$value;
        $data->self = $data;
        for ($i = 1; $i < 4; ++$i) {
            $data->a = $i;
            self::assertSame($i, $accessor->getValue($data, 'a'));
            self::assertNull($accessor->getValue($data, 'none'));
            self::assertNull($accessor->getValue($data, 'missing'));
            self::assertSame('number', $accessor->getValue($data, '12'));
            self::assertSame('reference', $accessor->getValue($data, 'reference'));
            self::assertSame($data, $accessor->getValue($data, 'self'));
            self::assertNull($accessor->getValue($data, "\0*\0b"));
        }
        unset($data->a);
        self::assertNull($accessor->getValue($data, 'a'));
    }

    public function testChildrenOfStdClassCanHaveThePathAsName()
    {
        $data = new CyclicStandard();
        $data->a = new CyclicStandard();
        $data->a->b = 'path';
        $accessor = new PropertyAccessor();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('path', $accessor->getValue($data, 'a.b'));
        }
        $data->{'a.b'} = 'name';
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('name', $accessor->getValue($data, 'a.b'));
        }
    }
}

class CyclicParent
{
    public CyclicChild $child;

    public function __construct()
    {
        $this->child = new CyclicChild($this);
    }
}

class CyclicChild
{
    private object $owner;

    public function __construct(public object $parent)
    {
        $this->owner = $parent;
    }

    public function getOwner(): object
    {
        return $this->owner;
    }
}

class CyclicStandard extends stdClass
{
    public mixed $a = null;
    public mixed $b = null;
}
