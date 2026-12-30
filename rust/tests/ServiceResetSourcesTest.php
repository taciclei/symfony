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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\RewindableGenerator;
use Symfony\Component\DependencyInjection\Compiler\ResettableServicePass;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServicesResetter;
use Symfony\Component\VarExporter\LazyObjectInterface;

final class ServiceResetSourcesTest extends TestCase
{
    protected function setUp(): void
    {
        ResetSourceService::$log = [];
        ResetSourceService::$onReset = null;
    }

    public function testACompiledContainerListsItsServices()
    {
        $builder = $this->createBuilder();
        $builder->getDefinition('public')->addTag('kernel.reset', ['method' => 'close', 'on_shutdown' => 'only']);
        $builder->getDefinition('private')->addTag('kernel.reset', ['method' => 'missing', 'on_invalid' => 'ignore']);
        $builder->register('decorated', ResetSourceService::class)->setPublic(true)->setArguments(['decorated'])->addTag('kernel.reset', ['method' => 'reset', 'on_shutdown' => 'flag']);
        $builder->register('decorator', ResetSourceService::class)->setPublic(true)->setDecoratedService('decorated')->setArguments(['decorator', new Reference('.inner')]);
        [$container, $code] = $this->compile($builder);

        self::assertStringContainsString('sources: [', $code);
        self::assertStringContainsString("[true, 'public', 'public']", $code);
        self::assertStringContainsString("[false, 'private', 'private']", $code);
        self::assertStringContainsString("[true, 'decorator', 'decorated']", $code);
        self::assertStringNotContainsString("'unused', 'unused'", $code);

        $resetter = $container->get('services_resetter');
        $resetter->reset();
        self::assertSame([], ResetSourceService::$log);

        $container->get('holder');
        $container->get('decorated');
        $resetter->reset();
        self::assertSame([['private', 'reset', []], ['decorator', 'reset', []]], ResetSourceService::$log);

        $container->get('public');
        ResetSourceService::$log = [];
        $resetter->reset();
        self::assertSame([['public', 'reset', []], ['private', 'reset', []], ['decorator', 'reset', []]], ResetSourceService::$log);

        ResetSourceService::$log = [];
        $resetter->reset(true);
        self::assertSame([['public', 'reset', []], ['public', 'close', []], ['private', 'reset', []], ['decorator', 'reset', [true]]], ResetSourceService::$log);

        ResetSourceService::$log = [];
        $resetter->reset();
        self::assertSame([], ResetSourceService::$log);
    }

    public function testInstancesThatAreNotSharedFollow()
    {
        $builder = $this->createBuilder();
        $builder->register('many', ResetSourceService::class)->setShared(false)->setPublic(true)->setArguments(['many'])->addTag('kernel.reset', ['method' => 'reset']);
        [$container, $code] = $this->compile($builder);
        self::assertStringContainsString('sources: [', $code);

        $instances = [$container->get('many'), $container->get('many')];
        $container->get('public');
        $container->get('services_resetter')->reset();
        self::assertCount(2, $instances);
        self::assertSame([['public', 'reset', []], ['many', 'reset', []], ['many', 'reset', []]], ResetSourceService::$log);
    }

    public function testAnIteratorOfTheApplicationIsNotDescribed()
    {
        $builder = new ContainerBuilder();
        $builder->register('one', ResetSourceService::class)->setPublic(true)->setArguments(['one']);
        $builder->register('services_resetter', ServicesResetter::class)->setPublic(true)->setArguments([
            new IteratorArgument(['one' => new Reference('one', ContainerInterface::NULL_ON_INVALID_REFERENCE)]),
            ['one' => ['reset']],
        ]);
        $container = $this->dump($builder, $code);

        self::assertStringNotContainsString('sources:', $code);
        $container->get('services_resetter')->reset();
        self::assertSame([['one', 'reset', []]], ResetSourceService::$log);
    }

    public function testServicesCreatedOrRemovedByACall()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceService('a'), 'c' => new ResetSourceService('c')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [false, 'b', 'b'], [true, 'c', 'c']]);

        ResetSourceService::$onReset = static function (string $name) use ($container) {
            if ('a' === $name) {
                $container->fill('services', []);
                $container->fill('privates', ['b' => new ResetSourceService('b')]);
            }
        };
        $resetter->reset();

        self::assertSame([['a', 'reset', []], ['b', 'reset', []]], ResetSourceService::$log);
    }

    public function testARemovedServiceLivesUntilTheNextOneIsKnown()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceDestructible('a'), 'b' => new ResetSourceService('b'), 'c' => new ResetSourceDestructible('c')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b'], [true, 'c', 'c']]);

        ResetSourceService::$onReset = $container->remove(...);
        $resetter->reset();

        self::assertSame([['a', 'reset', []], ['a', 'destroyed', []], ['b', 'reset', []], ['c', 'reset', []], ['c', 'destroyed', []]], ResetSourceService::$log);
    }

    #[DataProvider('provideFailures')]
    public function testFailuresDoNotStopTheOthers(string $method, string $message)
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceService('a'), 'b' => new ResetSourceService('b'), 'c' => new ResetSourceService('c'), 'd' => new ResetSourceService('d')]);
        $methods = array_fill_keys(['a', 'd'], [['reset', false, null]]) + ['b' => [[$method, false, null], ['reset', false, null]], 'c' => [['fail', false, null], ['reset', false, null]]];
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b'], [true, 'c', 'c'], [true, 'd', 'd']], $methods);

        for ($i = 0; $i < 2; ++$i) {
            ResetSourceService::$log = [];
            try {
                $resetter->reset();
                self::fail('The first exception is expected.');
            } catch (Throwable $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
            self::assertSame(['a', 'b', 'c', 'd'], array_column(array_filter(ResetSourceService::$log, static fn ($call) => 'reset' === $call[1]), 0));
        }
    }

    public static function provideFailures(): iterable
    {
        yield 'exception' => ['fail', 'b failed'];
        yield 'missing method' => ['missing', 'Call to undefined method ResetSourceService::missing()'];
        yield 'private method' => ['hidden', 'Call to private method ResetSourceService::hidden() from scope '.ServicesResetter::class];
        yield 'missing argument' => ['resetWith', 'Too few arguments to function ResetSourceService::resetWith(), 0 passed in '];
        yield 'no failure' => ['CLOSE', 'c failed'];
        yield 'static method' => ['shared', 'c failed'];
    }

    public function testExceptionsOfDestructorsEndTheLoop()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceDestructible('a', true), 'b' => new ResetSourceService('b'), 'c' => new ResetSourceService('c')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b'], [true, 'c', 'c']]);
        ResetSourceService::$onReset = $container->remove(...);

        try {
            $resetter->reset();
            self::fail('An exception is expected.');
        } catch (RuntimeException $e) {
            self::assertSame('a was destroyed', $e->getMessage());
        }
        self::assertSame([['a', 'reset', []], ['a', 'destroyed', []]], ResetSourceService::$log);
    }

    public function testLaterExceptionsLiveUntilTheNextOne()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceService('a'), 'b' => new ResetSourceService('b')]);
        $calls = [['fail', false, null], ['reset', false, null], ['fail', false, null], ['close', false, null], ['fail', false, null], ['reset', false, null]];
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b']], ['a' => $calls, 'b' => $calls]);
        ResetSourceService::$failure = static fn (string $name) => new ResetSourceException($name);

        try {
            $resetter->reset();
            self::fail('An exception is expected.');
        } catch (ResetSourceException $e) {
            self::assertSame('a', $e->getMessage());
            unset($e);
        } finally {
            ResetSourceService::$failure = null;
        }

        self::assertSame([
            ['a', 'reset', []], ['a', 'close', []], ['a', 'released', []], ['a', 'reset', []], ['a', 'released', []],
            ['b', 'reset', []], ['b', 'released', []], ['b', 'close', []], ['b', 'released', []], ['b', 'reset', []], ['b', 'released', []],
            ['a', 'released', []],
        ], ResetSourceService::$log);
    }

    public function testInternalAndDeprecatedMethods()
    {
        $container = new ResetSourceContainer();
        $iterator = new ArrayIterator([1, 2]);
        $iterator->next();
        $container->fill('services', ['a' => $iterator, 'b' => new ResetSourceDeprecated('b'), 'c' => new ResetSourceService('c')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b'], [true, 'c', 'c']], ['a' => [['rewind', false, null]], 'b' => [['old', false, null], ['reset', false, null]], 'c' => [['reset', false, null]]]);

        set_error_handler(static function (int $type, string $message, string $file) {
            ResetSourceService::$log[] = [$type, $message, basename($file)];
            if (1 < count(ResetSourceService::$log)) {
                throw new ErrorException($message, 0, $type);
            }

            return true;
        });
        try {
            $resetter->reset();
            self::assertSame(1, $iterator->current());
            self::assertSame([[E_USER_DEPRECATED, 'Method ResetSourceDeprecated::old() is deprecated, use reset()', 'ServicesResetter.php'], ['b', 'old', []], ['b', 'reset', []], ['c', 'reset', []]], ResetSourceService::$log);

            ResetSourceService::$log = [['started']];
            $resetter->reset();
            self::fail('An exception is expected.');
        } catch (ErrorException $e) {
            self::assertSame('Method ResetSourceDeprecated::old() is deprecated, use reset()', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertSame([['b', 'reset', []], ['c', 'reset', []]], array_slice(ResetSourceService::$log, 2));
    }

    public function testAMethodCanReplaceTheServiceOfTheTrace()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceService('a'), 'b' => new ResetSourceService('b')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b']], array_fill_keys(['a', 'b'], [['reset', false, null], ['close', false, null]]));
        ResetSourceService::$onReset = static function (string $name) use ($container) {
            $container->remove($name);
            foreach (debug_backtrace() as $frame) {
                if ('symfony_rust_reset_services' === $frame['function']) {
                    $frame['args'][4] = null;
                }
            }
        };
        $resetter->reset();

        self::assertSame([['a', 'reset', []], ['a', 'close', []], ['b', 'reset', []], ['b', 'close', []]], ResetSourceService::$log);
    }

    public function testANestedShutdown()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceService('a'), 'b' => new ResetSourceService('b')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b']]);
        ResetSourceService::$onReset = static function (string $name) use ($resetter) {
            if ('a' === $name) {
                ResetSourceService::$onReset = null;
                $resetter->reset(true);
            }
        };

        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });
        try {
            $resetter->reset();
        } finally {
            restore_error_handler();
        }

        self::assertSame([['a', 'reset', []], ['a', 'reset', []], ['b', 'reset', []]], ResetSourceService::$log);
        self::assertSame(['Undefined array key "b"'], array_values(array_unique($warnings)));
    }

    public function testLazyServicesStayLazy()
    {
        $class = new ReflectionClass(ResetSourceService::class);
        $ghost = $class->newLazyGhost(static fn ($service) => $service->__construct('ghost'));
        $proxy = $class->newLazyProxy(static fn () => new ResetSourceService('proxy'));
        $container = new ResetSourceContainer();
        $container->fill('privates', ['a' => $ghost, 'b' => $proxy]);
        $resetter = $this->createResetter($container, [[false, 'a', 'a'], [false, 'b', 'b']]);

        $resetter->reset();
        self::assertTrue($class->isUninitializedLazyObject($ghost));
        self::assertTrue($class->isUninitializedLazyObject($proxy));
        self::assertSame([], ResetSourceService::$log);

        $class->initializeLazyObject($ghost);
        $class->initializeLazyObject($proxy);
        $resetter->reset();
        self::assertSame([['ghost', 'reset', []], ['proxy', 'reset', []]], ResetSourceService::$log);
    }

    public function testManyCallsAndMissingMethods()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => new ResetSourceMagic('a'), 'b' => new ResetSourceMagic('b')]);
        $methods = [];
        foreach (['reset', 'close', 'Clear', 'shared', 'CLOSE', 'purge', 'reset'] as $method) {
            $methods[] = [$method, false, null];
        }
        array_splice($methods, 3, 0, [['ignored', true, null], ['close', false, 'only']]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b']], ['a' => $methods, 'b' => [['Clear', false, 'flag']]]);
        $resetter->reset();

        self::assertSame([
            ['a', 'reset', []], ['a', 'close', []], ['a', 'Clear', []], [ResetSourceMagic::class, 'shared', []],
            ['a', 'close', []], ['a', 'purge', []], ['a', 'reset', []], ['b', 'Clear', []],
        ], ResetSourceService::$log);
    }

    public function testProxiesAnswerForThemselves()
    {
        $container = new ResetSourceContainer();
        $container->fill('services', ['a' => $first = new ResetSourceProxy('a'), 'b' => $second = new ResetSourceProxy('b'), 'c' => new ResetSourceService('c')]);
        $resetter = $this->createResetter($container, [[true, 'a', 'a'], [true, 'b', 'b'], [true, 'c', 'c']]);
        $second->initialized = true;
        $resetter->reset();
        self::assertSame([['a', 'asked', [true]], ['b', 'asked', [true]], ['b', 'reset', []], ['c', 'reset', []]], ResetSourceService::$log);

        ResetSourceService::$log = [];
        $first->initialized = null;
        try {
            $resetter->reset();
            self::fail('An exception is expected.');
        } catch (LogicException $e) {
            self::assertSame('a failed', $e->getMessage());
        }
        self::assertSame([['a', 'asked', [true]]], ResetSourceService::$log);
    }

    public function testInvalidSourcesLeaveTheIterator()
    {
        $service = new ResetSourceService('one');
        $resetter = new ServicesResetter(new ArrayIterator(['one' => $service]), ['one' => ['reset']], null, new ResetSourceContainer(), [['services', 'one']]);
        $resetter->reset();

        self::assertSame([['one', 'reset', []]], ResetSourceService::$log);
    }

    private function createResetter(ResetSourceContainer $container, array $sources, ?array $methods = null): ServicesResetter
    {
        return new ServicesResetter($container->read($sources), $methods ?? array_fill_keys(array_column($sources, 2), [['reset', false, null]]), null, $container, $sources);
    }

    private function createBuilder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->register('public', ResetSourceService::class)->setPublic(true)->setArguments(['public'])->addTag('kernel.reset', ['method' => 'reset']);
        $builder->register('private', ResetSourceService::class)->setArguments(['private'])->addTag('kernel.reset', ['method' => 'reset']);
        $builder->register('unused', ResetSourceService::class)->setArguments(['unused'])->addTag('kernel.reset', ['method' => 'reset']);
        $builder->register('holder', ArrayObject::class)->setPublic(true)->setArguments([[new Reference('private'), new Reference('private')]]);
        $builder->register('services_resetter', ServicesResetter::class)->setPublic(true)->setArguments([null, []]);
        $builder->addCompilerPass(new ResettableServicePass());

        return $builder;
    }

    private function compile(ContainerBuilder $builder): array
    {
        return [$this->dump($builder, $code), $code];
    }

    private function dump(ContainerBuilder $builder, ?string &$code): Container
    {
        static $count = 0;
        $builder->compile();
        $code = (new PhpDumper($builder))->dump(['class' => $class = 'ResetSourceContainer'.++$count]);
        eval('?>'.$code);

        return new $class();
    }
}

class ResetSourceService
{
    public static array $log = [];
    public static ?Closure $onReset = null;
    public static ?Closure $failure = null;

    public function __construct(
        protected string $name,
        public mixed $inner = null,
    ) {
    }

    public function reset(): void
    {
        self::$log[] = [$this->name, 'reset', func_get_args()];
        self::$onReset && (self::$onReset)($this->name);
    }

    public function close(): void
    {
        self::$log[] = [$this->name, 'close', func_get_args()];
    }

    public function fail(): never
    {
        throw self::$failure ? (self::$failure)($this->name) : new LogicException($this->name.' failed');
    }

    public function resetWith(mixed $value): void
    {
        self::$log[] = [$this->name, 'resetWith', [$value]];
    }

    public static function shared(): void
    {
        self::$log[] = [static::class, 'shared', []];
    }

    private function hidden(): void
    {
        self::$log[] = [$this->name, 'hidden', []];
    }
}

final class ResetSourceDestructible extends ResetSourceService
{
    public function __construct(
        string $name,
        private bool $throw = false,
    ) {
        parent::__construct($name);
    }

    public function __destruct()
    {
        self::$log[] = [$this->name, 'destroyed', []];
        if ($this->throw) {
            throw new RuntimeException($this->name.' was destroyed');
        }
    }
}

final class ResetSourceException extends Exception
{
    public function __destruct()
    {
        ResetSourceService::$log[] = [$this->message, 'released', []];
    }
}

final class ResetSourceDeprecated extends ResetSourceService
{
    #[Deprecated('use reset()')]
    public function old(): void
    {
        self::$log[] = [$this->name, 'old', []];
    }
}

final class ResetSourceMagic extends ResetSourceService
{
    public function __call(string $method, array $arguments): void
    {
        self::$log[] = [$this->name, $method, $arguments];
    }
}

final class ResetSourceProxy extends ResetSourceService implements LazyObjectInterface
{
    public ?bool $initialized = false;

    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        self::$log[] = [$this->name, 'asked', func_get_args()];

        return $this->initialized ?? $this->fail();
    }

    public function initializeLazyObject(): object
    {
        return $this;
    }

    public function resetLazyObject(): bool
    {
        return true;
    }
}

final class ResetSourceContainer extends Container
{
    public function fill(string $map, array $services): void
    {
        $this->$map = $services;
    }

    public function remove(string $id): void
    {
        unset($this->services[$id], $this->privates[$id]);
    }

    public function read(array $sources): RewindableGenerator
    {
        return new RewindableGenerator(function () use ($sources) {
            foreach ($sources as [$public, $id, $key]) {
                $map = $public ? 'services' : 'privates';
                if (isset($this->$map[$id])) {
                    yield $key => $this->$map[$id];
                }
            }
        }, 0);
    }
}
