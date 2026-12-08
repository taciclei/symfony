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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Component\EventDispatcher\DependencyInjection\AddEventAliasesPass;
use Symfony\Component\EventDispatcher\DependencyInjection\CompileListenersPass;
use Symfony\Component\EventDispatcher\DependencyInjection\ExtractingEventDispatcher;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\Event;

final class CompilerPassBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        CompilerBoundarySubscriber::$events = [];
        CompilerBoundarySubscriber::$frames = [];
        CompilerBoundaryListener::$made = 0;
        CompilerBoundaryListener::$called = [];
    }

    public function testAliasMergingUsesTheSelectedBackendAndPreservesPhpKeys()
    {
        $container = new CompilerBoundaryContainer();
        $container->setParameter('event_dispatcher.event_aliases', ['same' => 'old', 8 => 'numeric']);
        $container->setParameter('event_dispatcher.hot_path_events', ['01', '1', 1, "b\0\xff"]);
        (new AddEventAliasesPass(['same' => 'new', '0' => 'last'], [1, '01', "b\0\xff", 'cold'], ['cold', 'cold']))->process($container);
        self::assertSame(['same' => 'new', 0 => 'numeric', 1 => 'last'], $container->getParameter('event_dispatcher.event_aliases'));
        self::assertSame(['01', '1', "b\0\xff", 'cold'], $container->getParameter('event_dispatcher.hot_path_events'));
        self::assertSame(['cold'], $container->getParameter('event_dispatcher.no_preload_events'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_add_event_aliases', $container->parameterFrames, true));
    }

    public function testEmptyAliasContributionsDoNotReadParameters()
    {
        $container = new CompilerBoundaryContainer();
        (new AddEventAliasesPass())->process($container);
        self::assertSame([], $container->parameterFrames);
    }

    public function testRegistrationUsesTheSelectedBackendAndDoesNotInstantiateServices()
    {
        $container = $this->container();
        $container->register('listener', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first']);
        (new RegisterListenersPass())->process($container);
        self::assertSame(0, CompilerBoundaryListener::$made);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_register_listeners', $container->tagFrames['kernel.event_listener'], true));
        $call = $container->getDefinition('event_dispatcher')->getMethodCalls()[0];
        self::assertSame('event', $call[1][0]);
        self::assertSame('listener', (string) $call[1][1][0]->getValues()[0]);
    }

    public function testExtractionUsesTheSelectedBackendAndRetainsMissingPriorities()
    {
        CompilerBoundarySubscriber::$events = ['event' => ['method' => 'first', 'before' => 'listener']];
        $container = $this->container();
        $container->register('listener', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first', 'priority' => 9]);
        $container->register('subscriber', CompilerBoundarySubscriber::class)->addTag('kernel.event_subscriber');
        (new RegisterListenersPass())->process($container);
        self::assertSame([['subscriber', 'first', 9], ['listener', 'first', 9]], $this->calls($container));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_extract_subscriber', CompilerBoundarySubscriber::$frames, true));
    }

    public function testCompilationUsesTheSelectedBackendAndRetainsReferenceIdentity()
    {
        $container = $this->container();
        $definition = $container->getDefinition('event_dispatcher');
        $reference = new Reference('0');
        $definition->addMethodCall('addListener', ['0', [new ServiceClosureArgument($reference), 'first'], \PHP_INT_MIN]);
        $definition->addMethodCall('addListener', ['0', [new ServiceClosureArgument($reference), 'second'], \PHP_INT_MAX]);
        (new CompileListenersPass())->process($container);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_compile_listeners', $container->tagFrames['event_dispatcher.dispatcher'], true));
        self::assertSame([0 => [\PHP_INT_MAX => [['0', 'second']], \PHP_INT_MIN => [['0', 'first']]]], $definition->getArgument(0));
        self::assertSame($reference, $definition->getArgument(1)->getValues()[0]);
        self::assertSame([], $definition->getMethodCalls());
    }

    public function testCompilationRejectsTheEntireDefinitionWithoutPartialMutation()
    {
        $container = $this->container();
        $definition = $container->getDefinition('event_dispatcher');
        $definition->addMethodCall('addListener', ['event', [new ServiceClosureArgument(new Reference('listener')), 'first']]);
        $definition->addMethodCall('addListener', ['event', 'strlen']);
        $before = $definition->getMethodCalls();
        (new CompileListenersPass())->process($container);
        self::assertSame(EventDispatcher::class, $definition->getClass());
        self::assertSame($before, $definition->getMethodCalls());
        self::assertSame([], $definition->getArguments());
    }

    public function testMissingDecoratorTargetLeavesCallsUntouched()
    {
        $container = $this->container();
        $definition = $container->getDefinition('event_dispatcher');
        $definition->innerServiceId = 'missing';
        $definition->addMethodCall('addListener', ['event', [new ServiceClosureArgument(new Reference('listener')), 'first']]);
        (new CompileListenersPass())->process($container);
        self::assertSame(EventDispatcher::class, $definition->getClass());
        self::assertCount(1, $definition->getMethodCalls());
        self::assertSame([], $container->getCompiler()->getLog());
    }

    public function testDeepDecoratorsAndParameterClassesAreResolved()
    {
        $container = $this->container();
        $outer = $container->getDefinition('event_dispatcher');
        $outer->innerServiceId = 'middle';
        $container->register('middle', stdClass::class)->innerServiceId = 'inner';
        $inner = $container->register('inner', '%dispatcher_class%');
        $container->setParameter('dispatcher_class', EventDispatcher::class);
        $outer->addMethodCall('addListener', ['event', [new ServiceClosureArgument(new Reference('listener')), 'first']]);
        (new CompileListenersPass())->process($container);
        self::assertSame(CompiledEventDispatcher::class, $inner->getClass());
        self::assertSame([], $outer->getMethodCalls());
        self::assertSame(EventDispatcher::class, $outer->getClass());
    }

    public function testConstraintFailureDoesNotEmitPartialListenerCalls()
    {
        $container = $this->container();
        foreach (['a' => 'b', 'b' => 'a'] as $id => $target) {
            $container->register($id, CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => "event\0\xff", 'method' => 'first', 'before' => $target]);
        }
        try {
            (new RegisterListenersPass())->process($container);
            self::fail('A cycle must be reported.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString("Cannot order the listeners of event \"event\0\xff\"", $error->getMessage());
            self::assertInstanceOf(InvalidArgumentException::class, $error->getPrevious());
        }
        self::assertSame([], $container->getDefinition('event_dispatcher')->getMethodCalls());
    }

    public function testHotPathWinsOverNoPreloadAndThePassDoesNotRetainContainerState()
    {
        $pass = new RegisterListenersPass();
        foreach ([true, false] as $configured) {
            $container = $this->container();
            $listener = $container->register('listener', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first']);
            if ($configured) {
                (new AddEventAliasesPass([], ['event'], ['event']))->process($container);
            }
            $pass->process($container);
            self::assertSame($configured, $listener->hasTag('container.hot_path'));
            self::assertFalse($listener->hasTag('container.no_preload'));
        }
    }

    public function testSubscriberIsRegisteredOnEachDistinctNamedDispatcher()
    {
        CompilerBoundarySubscriber::$events = ['event' => 'first'];
        $container = $this->container();
        $container->register('other', EventDispatcher::class);
        $container->register('subscriber', CompilerBoundarySubscriber::class)
            ->addTag('kernel.event_subscriber', ['dispatcher' => 'other'])
            ->addTag('kernel.event_subscriber', ['dispatcher' => 'other'])
            ->addTag('kernel.event_subscriber');
        (new RegisterListenersPass())->process($container);
        self::assertSame([], $container->getDefinition('event_dispatcher')->getMethodCalls());
        self::assertCount(1, $container->getDefinition('other')->getMethodCalls());
    }

    public function testConstraintAliasesAndRepeatedMethodsKeepTheirOwnSlots()
    {
        $container = $this->container();
        $container->register('listener', CompilerBoundaryListener::class)
            ->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first', 'priority' => 100])
            ->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'second', 'priority' => -100]);
        $container->setAlias('alias', 'listener');
        $container->setAlias('chain', 'alias');
        $container->register('after', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first', 'after' => 'chain::second']);
        (new RegisterListenersPass())->process($container);
        self::assertSame([['listener', 'first', 100], ['listener', 'second', -100], ['after', 'first', -100]], $this->calls($container));
    }

    public function testGeneratedContainerIsDeterministicAndDispatchesLazily()
    {
        $dump = [];
        for ($i = 0; $i < 2; ++$i) {
            $container = $this->container();
            $container->register('listener', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'first']);
            $container->register('stopper', CompilerBoundaryListener::class)->addTag('kernel.event_listener', ['event' => 'event', 'method' => 'stop', 'before' => 'listener']);
            (new RegisterListenersPass())->process($container);
            (new CompileListenersPass())->process($container);
            $container->compile();
            $dump[] = (new PhpDumper($container))->dump(['class' => 'CompilerBoundaryDumpedContainer']);
        }
        self::assertSame($dump[0], $dump[1]);
        self::assertSame(0, CompilerBoundaryListener::$made);
        eval('?>'.$dump[0]);
        $dispatcher = (new CompilerBoundaryDumpedContainer())->get('event_dispatcher');
        self::assertInstanceOf(CompiledEventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new Event(), 'event');
        self::assertSame(['stop'], CompilerBoundaryListener::$called);
        self::assertSame(1, CompilerBoundaryListener::$made);
    }

    public function testExtractionPreservesArrayAccessChecksBeforeTheTypedConstraintError()
    {
        $params = new CompilerBoundaryDeclaration();
        CompilerBoundarySubscriber::$events = ['event' => $params];
        class_exists(RegisterListenersPass::class);
        $dispatcher = new ExtractingEventDispatcher();
        try {
            $dispatcher->addSubscriber(new CompilerBoundarySubscriber());
            self::fail('Object constraints must keep the PHP array type boundary.');
        } catch (TypeError $error) {
            self::assertStringContainsString('getConstraints(): Argument #1 ($params) must be of type array', $error->getMessage());
        }
        self::assertSame(['isset:method', 'get:method', 'isset:priority'], $params->accesses);
        self::assertSame([], $dispatcher->listeners);
    }

    private function container(): CompilerBoundaryContainer
    {
        $container = new CompilerBoundaryContainer();
        $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true)->addTag('event_dispatcher.dispatcher');

        return $container;
    }

    private function calls(ContainerBuilder $container): array
    {
        return array_map(static fn ($call) => [(string) $call[1][1][0]->getValues()[0], $call[1][1][1], $call[1][2]], $container->getDefinition('event_dispatcher')->getMethodCalls());
    }
}

class CompilerBoundaryContainer extends ContainerBuilder
{
    public array $parameterFrames = [];
    public array $tagFrames = [];

    public function hasParameter(string $name): bool
    {
        $this->parameterFrames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

        return parent::hasParameter($name);
    }

    public function findTaggedServiceIds(string $name, bool $throwOnAbstract = false): array
    {
        $this->tagFrames[$name] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

        return parent::findTaggedServiceIds($name, $throwOnAbstract);
    }
}

class CompilerBoundaryListener
{
    public static int $made = 0;
    public static array $called = [];

    public function __construct()
    {
        ++self::$made;
    }

    public function first(Event $event): void
    {
        self::$called[] = 'first';
    }

    public function second(Event $event): void
    {
        self::$called[] = 'second';
    }

    public function stop(Event $event): void
    {
        self::$called[] = 'stop';
        $event->stopPropagation();
    }
}

final class CompilerBoundarySubscriber extends CompilerBoundaryListener implements EventSubscriberInterface
{
    public static array $events = [];
    public static array $frames = [];

    public static function getSubscribedEvents(): array
    {
        self::$frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

        return self::$events;
    }
}

final class CompilerBoundaryDeclaration implements ArrayAccess
{
    public array $accesses = [];

    public function offsetExists(mixed $offset): bool
    {
        $this->accesses[] = 'isset:'.$offset;

        return 'method' === $offset;
    }

    public function offsetGet(mixed $offset): mixed
    {
        $this->accesses[] = 'get:'.$offset;

        return 'first';
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('No declaration writes expected.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('No declaration removal expected.');
    }
}
