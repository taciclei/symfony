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
use Symfony\Component\HttpFoundation\InputBag;

final class InputBagPlainWriteTest extends TestCase
{
    public function testTheClonedBagSeparatesItsMapButRetainsTypedReferences()
    {
        $owner = new class {
            public int $number = 1;
        };
        $source = new InputBag(['number' => &$owner->number, 'values' => ['a']]);
        $copy = clone $source;
        $copy->set('values', ['b']);
        $copy->set('number', 2);
        self::assertSame(['a'], $source->all('values'));
        self::assertSame(['b'], $copy->all('values'));
        self::assertSame(2, $source->get('number'));
        self::assertSame(2, $owner->number);
        try {
            $copy->set('number', []);
            self::fail('Assigning an array to the integer reference should fail.');
        } catch (TypeError) {
            self::assertSame(2, $owner->number);
        }
    }

    public function testTheOldValueSeesTheWriteInTheSetter()
    {
        $bag = null;
        $observed = [];
        $bag = new InputBag(['key' => new class($bag, $observed) {
            public function __construct(private mixed &$bag, private array &$observed)
            {
            }

            public function __destruct()
            {
                $this->observed = [$this->bag->get('key'), debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function']];
                $this->bag->set('nested', null);
            }
        }]);
        $bag->set('key', false);
        self::assertSame([false, 'set'], $observed);
        self::assertSame(['key' => false, 'nested' => null], $bag->all());
    }

    public function testOrdinaryWritesPreserveKeysAndStringableObjects()
    {
        $bag = new InputBag();
        $object = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('The setter should keep the object.');
            }
        };
        $bag->set('42', 1.5);
        $bag->set('042', false);
        $bag->set("x\0y", $object);
        self::assertSame([42 => 1.5, '042' => false, "x\0y" => $object], $bag->all());
        try {
            $bag->set('42', new stdClass());
            self::fail('An unsupported value should be rejected.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('InputBag::set()', $error->getMessage());
        }
        self::assertSame(1.5, $bag->get('42'));
    }
}
