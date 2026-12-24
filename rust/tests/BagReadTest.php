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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\ServerBag;

final class BagReadTest extends TestCase
{
    public function testAnEmptyOrSharedMapRetainsItsCopyOnWriteSemantics()
    {
        foreach ([new InputBag(), new ServerBag(), new ParameterBag()] as $bag) {
            self::assertSame([], $bag->all());
            $bag->set('filters', ['tag' => 'news']);
            $copy = $bag->all();
            $copy['filters']['tag'] = 'updated';
            $filters = $bag->all('filters');
            $filters['tag'] = 'again';
            self::assertSame(['tag' => 'news'], $bag->all('filters'));
            self::assertSame([], $bag->all('missing'));
        }
    }

    public function testInputScalarReadsFollowReferencesWithoutReturningOne()
    {
        $value = null;
        $input = new InputBag(["a\0\xff" => &$value]);
        foreach ([null, false, true, 0, -1, 1.25, '', "a\0\xff"] as $item) {
            $value = $item;
            $result = $input->get("a\0\xff", 'fallback');
            self::assertSame($item, $result);
            self::assertSame((string) $item, $input->getString("a\0\xff", 'fallback'));
            $value = 'changed';
            self::assertSame($item, $result);
        }
        $value = ['tag'];
        self::assertSame(['tag'], $input->all("a\0\xff"));
        $this->expectException(BadRequestException::class);
        $input->getString("a\0\xff");
    }

    public function testLookupDistinguishesNumericKeysAndStoredNulls()
    {
        $data = [0 => 'zero', '-0' => 'minus', -1 => 'negative', '01' => 'code', '+1' => 'plus', '9223372036854775808' => 'large', 'null' => null];
        foreach ([new ParameterBag($data), new InputBag($data), new ServerBag($data)] as $bag) {
            foreach ($data as $key => $value) {
                self::assertTrue($bag->has((string) $key));
                self::assertSame($value, $bag->get((string) $key, 'missing'));
            }
            self::assertSame([], $bag->all('null'));
            self::assertSame('missing', $bag->get('1', 'missing'));
        }
    }

    public function testSelfReferencesAndObjectDefaultsKeepTheirIdentity()
    {
        $value = null;
        $bag = new ParameterBag(['self' => &$value]);
        $value = $bag;
        $default = new stdClass();
        self::assertSame($bag, $bag->get('self', $default));
        self::assertSame($bag, $bag->get('missing', $bag));
        self::assertSame($default, $bag->get('missing', $default));
        $input = new InputBag(['self' => &$value]);
        $value = $input;
        self::assertSame('default', $input->getString('self', 'default'));
        $reference = WeakReference::create($input);
        unset($input, $value, $bag);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testInvalidDefaultDoesNotInitializeALazyInput()
    {
        $calls = 0;
        $bag = (new ReflectionClass(InputBag::class))->newLazyGhost(static function (InputBag $bag) use (&$calls) {
            ++$calls;
            $bag->__construct(['page' => 3]);
        });
        try {
            $bag->get('page', []);
            self::fail('The default must be validated before the property read.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(0, $calls);
        }
        self::assertSame(3, $bag->get('page'));
        self::assertSame('3', $bag->getString('page'));
        self::assertSame(1, $calls);
    }

    public function testChangingAnAliasedMapRemainsVisibleAfterWarmup()
    {
        $map = ['key' => [1]];
        $bag = new ServerBag();
        Closure::bind(static function (ServerBag $bag) use (&$map) {
            $bag->parameters = &$map;
        }, null, ParameterBag::class)($bag);
        self::assertSame([1], $bag->get('key'));
        $map = ['key' => [2]];
        self::assertSame([2], $bag->all('key'));
        unset($map['key']);
        self::assertFalse($bag->has('key'));
        self::assertSame('missing', $bag->get('key', 'missing'));
    }

    public function testUnsetPropertyStillCoalescesOnlyForAKeyedArrayRead()
    {
        $bag = new ParameterBag(['key' => [1]]);
        self::assertSame([1], $bag->all('key'));
        Closure::bind(static function (ParameterBag $bag) {
            unset($bag->parameters);
        }, null, ParameterBag::class)($bag);
        self::assertSame([], $bag->all('key'));
        $this->expectException(Error::class);
        $bag->all();
    }
}
