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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\ServerBag;

final class ParameterBagConstructorTest extends TestCase
{
    public static function provideBagClasses(): iterable
    {
        yield 'parameters' => [ParameterBag::class];
        yield 'input' => [InputBag::class];
        yield 'server' => [ServerBag::class];
    }

    #[DataProvider('provideBagClasses')]
    public function testPromotedArray(string $class)
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $property = $reflection->getProperty('parameters');
        $parameter = $constructor->getParameters()[0];
        self::assertSame(extension_loaded('symfony_rust') && !\PHP_DEBUG && !ini_get('opcache.preload'), $constructor->isInternal());
        self::assertSame(ParameterBag::class, $constructor->getDeclaringClass()->getName());
        self::assertSame(ParameterBag::class, $property->getDeclaringClass()->getName());
        self::assertTrue($property->isPromoted());
        self::assertTrue($property->isProtected());
        self::assertFalse($property->hasDefaultValue());
        self::assertSame('array', (string) $property->getType());
        self::assertTrue($parameter->isPromoted());
        self::assertSame('parameters', $parameter->getName());
        self::assertSame('array', (string) $parameter->getType());
        self::assertSame([], $parameter->getDefaultValue());
        self::assertFalse($property->isInitialized($reflection->newInstanceWithoutConstructor()));
        self::assertSame([], (new $class())->all());
    }

    #[DataProvider('provideBagClasses')]
    public function testCopyOnWriteKeepsElementReferences(string $class)
    {
        $value = 1;
        $object = new stdClass();
        $input = ['ref' => &$value, '01' => $object, "k\0" => null];
        $bag = new $class(parameters: $input);
        $input['later'] = true;
        ++$value;
        self::assertSame(['ref' => 2, '01' => $object, "k\0" => null], $bag->all());
        $bag->remove('01');
        self::assertSame($object, $input['01']);
        $bag->__construct(['new' => true], 'extra');
        self::assertSame(['new' => true], $bag->all());
        $bag->__construct();
        self::assertSame([], $bag->all());
    }

    #[DataProvider('provideBagClasses')]
    public function testWrongTypeLeavesPreviousValueIntact(string $class)
    {
        $bag = new $class(['old']);
        try {
            $line = __LINE__ + 1;
            $bag->__construct(parameters: false);
            self::fail('Expected an array type error.');
        } catch (TypeError $e) {
            self::assertSame(ParameterBag::class.'::__construct(): Argument #1 ($parameters) must be of type array, false given, called in '.__FILE__.' on line '.$line, $e->getMessage());
        }

        self::assertSame(['old'], $bag->all());
    }

    public function testPropertyReferenceSurvivesReinitialization()
    {
        $bag = new class(['old']) extends ParameterBag {
            public function &values(): array
            {
                return $this->parameters;
            }
        };
        $values = &$bag->values();
        $bag->__construct(['new']);
        self::assertSame(['new'], $values);
        $values[] = 'later';
        self::assertSame(['new', 'later'], $bag->all());
    }

    public function testOverriddenSetterCanRejectAReplacement()
    {
        $bag = new class(['first']) extends ParameterBag {
            public int $calls = 0;
            public array $parameters {
                set {
                    if (++$this->calls > 1) {
                        throw new LogicException('Already initialized.');
                    }
                    $this->parameters = [...$value, 'hook'];
                }
            }
        };
        try {
            $bag->__construct(['second']);
            self::fail('Expected the setter to reject the second write.');
        } catch (LogicException $e) {
            self::assertSame('Already initialized.', $e->getMessage());
        }

        self::assertSame(2, $bag->calls);
        self::assertSame(['first', 'hook'], $bag->all());
    }

    public function testLazyGhostInitializesBeforeWriting()
    {
        $calls = 0;
        $bag = (new ReflectionClass(ParameterBag::class))->newLazyGhost(static function (ParameterBag $bag) use (&$calls) {
            ++$calls;
            $bag->__construct(['initial']);
        });
        $bag->__construct(['replacement']);
        self::assertSame(1, $calls);
        self::assertSame(['replacement'], $bag->all());
    }

    public function testSelfReferenceIsVisibleToTheCollector()
    {
        $bag = (new ReflectionClass(ParameterBag::class))->newInstanceWithoutConstructor();
        $bag->__construct([$bag]);
        self::assertSame($bag, $bag->all()[0]);
        $weak = WeakReference::create($bag);
        unset($bag);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
