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
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagMethodsTest extends TestCase
{
    public function testCallerReferencesAndNamedDefaultsSurviveCoercion()
    {
        foreach ([new ParameterBag(), new InputBag()] as $bag) {
            $bag->set('7', null);
            $key = 7;
            $default = 'fallback';
            $get = new ReflectionMethod($bag, 'get');
            self::assertNull($get->invokeArgs($bag, ['default' => &$default, 'key' => &$key]));
            self::assertSame(7, $key);
            self::assertSame('fallback', $default);
            self::assertSame('fallback', $bag->get(default: $default, key: '07'));
            self::assertNull($bag->get('7', true, 'extra'));
            self::assertTrue($bag->has(7, 'extra'));
            self::assertSame([], $bag->all(key: '7'));
            self::assertSame([7 => null], $bag->all(null, 'extra'));
        }
    }

    public function testInheritedReadersKeepParentScopeAndPropertyHooks()
    {
        $bag = new class(['a' => [42]]) extends ParameterBag {
            public int $reads = 0;

            protected array $parameters {
                get {
                    ++$this->reads;

                    return $this->parameters;
                }
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return parent::get(strtolower($key), $default);
            }

            private function readValueScoped(): never
            {
                throw new LogicException('A parent read reached the private method of its child.');
            }
        };
        self::assertSame([42], $bag->get('A'));
        self::assertSame(2, $bag->reads);
        self::assertTrue($bag->has('a'));
        self::assertSame([42], $bag->all('a'));
        self::assertSame(4, $bag->reads);
    }

    public function testInheritedMapUsesCurrentStorageAndPreservesNestedReferences()
    {
        $id = 1;
        $bag = new class(['row' => ['id' => &$id]]) extends ParameterBag {
            public bool $enabled = true;

            public function bind(array &$values): void
            {
                $this->parameters = &$values;
            }
        };
        $row = $bag->all('row');
        $row['extra'] = true;
        $id = 2;
        self::assertSame(['id' => 2], $bag->get('row'));
        $values = ['row' => null];
        $bag->bind($values);
        self::assertTrue($bag->has('row'));
        self::assertSame([], $bag->all('row'));
        $values = [1 => 'one', '01' => 'code'];
        self::assertFalse($bag->has('row'));
        self::assertSame('one', $bag->get('1'));
        self::assertSame('code', $bag->get('01'));
        self::assertSame($values, $bag->all());
    }

    public function testKeyConversionCanReplaceTheMapBeforeLookup()
    {
        foreach ([new ParameterBag(), new InputBag()] as $bag) {
            $key = new class($bag) implements Stringable {
                public function __construct(private ParameterBag $bag)
                {
                }

                public function __toString(): string
                {
                    $this->bag->replace(['version' => $this->bag->get('version', 0) + 1]);

                    return 'version';
                }
            };
            self::assertSame(1, $bag->get($key));
            self::assertTrue($bag->has($key));
            self::assertSame(2, $bag->get('version'));
        }
    }

    public function testInputReturnConversionCanReenterPublicReader()
    {
        $bag = new InputBag(['present' => 'ok']);
        $value = new class($bag) implements Stringable {
            public int $calls = 0;

            public function __construct(private InputBag $bag)
            {
            }

            public function __toString(): string
            {
                ++$this->calls;

                return $this->bag->get('present');
            }
        };
        self::assertSame('ok', $bag->get('present', $value));
        self::assertSame(0, $value->calls);
        self::assertSame('ok', $bag->get('missing', $value));
        self::assertSame(1, $value->calls);
        try {
            $bag->get('present', []);
            self::fail('An invalid default must fail even on a hit.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(InputBag::class.'::get()', $exception->getMessage());
        }
    }

    public function testLazyReadersInitializeOnceBeforeReadingTheMap()
    {
        $calls = 0;
        $bag = (new ReflectionClass(ParameterBag::class))->newLazyProxy(static function () use (&$calls) {
            ++$calls;

            return new ParameterBag(['list' => [3], 'empty' => null]);
        });
        self::assertSame(0, $calls);
        self::assertTrue($bag->has('empty'));
        self::assertNull($bag->get('empty', 5));
        self::assertSame([3], $bag->all('list'));
        self::assertSame(1, $calls);
    }
}
