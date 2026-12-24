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
use Symfony\Component\DependencyInjection\Container;

final class ContainerServiceSelectionTest extends TestCase
{
    public function testTheImmediateServiceWinsAndAnAliasIsResolvedOnlyOnce()
    {
        $container = new class extends Container {
            public object $first;
            public object $second;

            public function __construct()
            {
                parent::__construct();

                $this->services['first'] = $this->first = new stdClass();
                $this->services['second'] = $this->second = new stdClass();
                $this->services['nullable'] = null;
                $this->aliases = ['first' => 'second', 'one' => 'first', 'two' => 'one', 'nullable' => 'second', 'own' => 'service_container'];
            }

            public function shadow()
            {
                $this->services['service_container'] = $this->second;
            }
        };
        self::assertSame($container->first, $container->get('first'));
        self::assertSame($container->first, $container->get('one'));
        self::assertSame($container->second, $container->get('nullable'));
        self::assertNull($container->get('two', Container::NULL_ON_INVALID_REFERENCE));
        self::assertSame($container, $container->get('own'));
        $container->shadow();
        self::assertSame($container->second, $container->get('own'));
        self::assertSame($container->second, $container->get('service_container'));
    }

    public function testNumericBinaryAndDynamicallyConstructedIdentifiers()
    {
        $container = new class extends Container {
            public function populate(array $services, array $aliases)
            {
                $this->services = $services;
                $this->aliases = $aliases;
            }
        };
        $first = new stdClass();
        $second = new stdClass();
        $container->populate([$first, $second], ['one' => '1']);
        self::assertSame($first, $container->get('0'));
        self::assertSame($second, $container->get('one'));
        self::assertNull($container->get('01', Container::NULL_ON_INVALID_REFERENCE));
        $ids = ['01', '-1', '+1', '1', '000', '', "\0", "a\0b", "\xff", 'service_container', (string) \PHP_INT_MIN, (string) \PHP_INT_MAX, \PHP_INT_MAX.'0'];
        $map = [];
        foreach ($ids as $id) {
            $map[$id] = new stdClass();
        }
        $container->populate($map, ['integer' => -1, 'binary' => "a\0b"]);
        foreach ($ids as $id) {
            $copy = substr('!'.$id, 1);
            self::assertSame($map[$id], $container->get($copy));
            self::assertTrue($container->has($copy));
            self::assertSame('service_container' !== $id, $container->initialized($copy));
        }
        self::assertSame($map[-1], $container->get('integer'));
        self::assertSame($map["a\0b"], $container->get('binary'));
    }

    public function testTheFactoryOwnsItsArgumentsWhileTheServiceMapsChange()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->aliases['lookup'] = 'factory';
                $this->factories['factory'] = function ($receiver, $id, $behavior) {
                    $this->factories = $this->aliases = [];
                    Fiber::suspend([$receiver === $this, $id, $behavior, func_num_args()]);

                    return $this->get($id);
                };
            }
        };
        $fiber = new Fiber(static fn () => $container->get(invalidBehavior: 17, id: 'lookup'));
        self::assertSame([true, 'factory', 17, 3], $fiber->start());
        $container->reset();
        $container->set('factory', $next = new stdClass());
        gc_collect_cycles();
        $fiber->resume();
        self::assertSame($next, $fiber->getReturn());
        self::assertNull($container->get('lookup', Container::NULL_ON_INVALID_REFERENCE));
    }

    public function testSharedAndNonSharedFactoriesRespectReferencesAndReentry()
    {
        $container = new class extends Container {
            public object $current;
            public string $target = 'shared';

            public function __construct()
            {
                parent::__construct();

                $this->current = new stdClass();
                $this->services['shared'] = &$this->current;
                $this->aliases['lookup'] = &$this->target;
                $this->factories['create'] = $this->makeOne(...);
                $this->factories['callback'] = [$this, 'makeOne'];
                $this->factories['ref'] = fn &() => $this->current;
                $this->factories['reenter'] = static fn ($self) => $self->get('shared');
            }

            public function makeOne($receiver, $id, $behavior)
            {
                return (object) ['args' => [$receiver === $this, $id, $behavior]];
            }
        };
        $first = $container->get('lookup');
        self::assertSame($first, $container->get('ref'));
        $container->current = new stdClass();
        self::assertNotSame($first, $container->get('lookup'));
        self::assertSame($container->current, $container->get('ref'));
        self::assertSame($container->current, $container->get('reenter'));
        $container->target = 'create';
        $next = $container->get('lookup');
        self::assertSame([true, 'create', Container::EXCEPTION_ON_INVALID_REFERENCE], $next->args);
        self::assertNotSame($next, $container->get('lookup'));
        self::assertSame([true, 'callback', 4], $container->get('callback', 4)->args);
    }

    public function testFailureDoesNotRetainTheFactoryOrAnOldService()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->factories['fail'] = function () {
                    unset($this->factories['fail']);

                    throw new LogicException('creation failed');
                };
            }
        };
        $weak = WeakReference::create($container);
        try {
            $container->get('fail');
            self::fail('Expected the factory to throw.');
        } catch (LogicException $e) {
            self::assertSame('creation failed', $e->getMessage());
        }
        unset($e);
        self::assertNull($container->get('fail', Container::NULL_ON_INVALID_REFERENCE));
        unset($container);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testGetOwnsTheReturnTypeErrorForAnInvalidFactory()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->factories['invalid'] = static fn () => 42;
            }
        };
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage(Container::class.'::get(): Return value must be of type ?object, int returned');
        $container->get('invalid');
    }

    public function testOrdinaryLookupsCallTheirFactoryWithoutAnIntermediateMethod()
    {
        $container = new class extends Container {
            public array $frames = [];

            public function __construct()
            {
                parent::__construct();

                $this->aliases = ['alias' => 'factory'];
                $this->factories['factory'] = function (Container $container): Container {
                    $this->frames[] = array_column(array_slice(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 1, 2), 'function');

                    return $container;
                };
            }
        };
        self::assertSame($container, $container->get('factory'));
        self::assertSame($container, $container->get('alias'));
        self::assertSame([['get', __FUNCTION__], ['get', __FUNCTION__]], $container->frames);
    }

    public function testPublicSignatureNamedCallsParentCallsAndClosures()
    {
        $container = new class extends Container {
            public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
            {
                return parent::get($id, $invalidBehavior);
            }

            public function parentMethod(): Closure
            {
                return parent::get(...);
            }
        };
        $method = new ReflectionMethod(Container::class, 'get');
        [$id, $behavior] = $method->getParameters();
        self::assertTrue($method->isPublic());
        self::assertFalse($method->isFinal());
        self::assertSame('?object', (string) $method->getReturnType());
        self::assertSame(1, $method->getNumberOfRequiredParameters());
        self::assertSame('id', $id->name);
        self::assertSame('string', (string) $id->getType());
        self::assertSame('invalidBehavior', $behavior->name);
        self::assertSame('int', (string) $behavior->getType());
        self::assertSame('self::EXCEPTION_ON_INVALID_REFERENCE', $behavior->getDefaultValueConstantName());
        self::assertSame(Container::EXCEPTION_ON_INVALID_REFERENCE, $behavior->getDefaultValue());
        foreach ([$container->get(...), $container->parentMethod(), $method->getClosure($container)] as $call) {
            self::assertSame($container, $call(id: 'service_container'));
            self::assertNull($call(invalidBehavior: Container::NULL_ON_INVALID_REFERENCE, id: 'unknown'));
            self::assertSame($container, $call('service_container', 1, 'unused'));
        }
    }
}
