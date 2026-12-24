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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsMetadata;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernel;

final class KernelNamedArgumentsTest extends TestCase
{
    public function testNullsMissingPositionsAndExtraValues()
    {
        $event = self::event(static fn ($id, $page, $lang = 'en') => null, [null]);
        self::assertSame(['id' => null, 'lang' => 'en'], $event->getNamedArguments());
        $event->setArguments([1 => 2]);
        self::assertSame(['page' => 2, 'lang' => 'en'], $event->getNamedArguments());
        $event->setArguments([3, 5, null, 'ignored']);
        self::assertSame(['id' => 3, 'page' => 5, 'lang' => null], $event->getNamedArguments());
    }

    public function testTheVariadicOffsetIsAPositionInTheOriginalArray()
    {
        $event = self::event(static fn ($head, ...$rest) => null, ['first' => 'a', 0 => 'b', 9 => 'c', 'tail' => 'd']);
        self::assertSame(['head' => 'b', 'rest' => ['b', 'c', 'tail' => 'd']], $event->getNamedArguments());
        $event->setArguments([]);
        self::assertSame(['rest' => []], $event->getNamedArguments());
        $event->setArguments([1, 2, 3]);
        self::assertSame(['head' => 1, 'rest' => [2, 3]], $event->getNamedArguments());
    }

    public function testOnlyTheSlicePreservesElementReferences()
    {
        $value = 'before';
        $event = self::event(static fn (&$item, &...$items) => null, [&$value, &$value]);
        $named = $event->getNamedArguments();
        self::assertNull(ReflectionReference::fromArrayElement($named, 'item'));
        self::assertNotNull(ReflectionReference::fromArrayElement($named['items'], 0));
        $value = 'after';
        self::assertSame(['item' => 'before', 'items' => ['after']], $event->getNamedArguments());
        $named['items'][0] = 'shared';
        self::assertSame('shared', $value);
    }

    public function testTheSliceDetachesReferencesWithNoOtherOwner()
    {
        foreach ([[0], ['tail']] as [$key]) {
            $value = 1;
            $values = [$key => &$value];
            unset($value);
            $event = self::event(static fn (...$tail) => null, $values);
            $named = $event->getNamedArguments();
            self::assertNull(ReflectionReference::fromArrayElement($named['tail'], $key));
            $named['tail'][$key] = 100;
            self::assertSame(1, $values[$key]);
        }
    }

    public function testAStringKeyWithArbitraryBytesKeepsItsReference()
    {
        $key = "a\0\xff";
        $value = 'a';
        $values = [1, $key => &$value, 14 => 9];
        $event = self::event(static fn ($n, ...$tail) => null, $values);
        $named = $event->getNamedArguments();
        $value = 'b';
        self::assertSame([$key => 'b', 9], $named['tail']);
    }

    public function testLiteralDefaultsKeepNullAndArrayValues()
    {
        $event = self::event(static fn ($a = null, $b = [1, 2], $c = 42, $d = 'str') => null, [2 => false, 5 => 12]);
        $named = $event->getNamedArguments();
        self::assertSame(['a' => null, 'b' => [1, 2], 'c' => false, 'd' => 'str'], $named);
        $named['b'][] = 3;
        $event->setArguments([1]);
        self::assertSame(['a' => 1, 'b' => [1, 2], 'c' => 42, 'd' => 'str'], $event->getNamedArguments());
    }

    public function testTheVariadicArrayHasItsOwnCursorAndStorage()
    {
        $values = [1, 2, 3];
        next($values);
        $event = self::event(static fn (...$args) => null, $values);
        $named = $event->getNamedArguments();
        self::assertSame(0, key($named['args']));
        self::assertSame(1, key($values));
        $named['args'][0] = 'updated';
        self::assertSame(['args' => [1, 2, 3]], $event->getNamedArguments());
    }

    public function testControllerAndArgumentReplacementInvalidateTheCachedNames()
    {
        $dispatcher = new EventDispatcher();
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = new Request();
        $first = new ControllerEvent($kernel, static fn ($title) => null, $request, 1);
        $event = new ControllerArgumentsEvent($kernel, $first, ['record'], $request, 1);
        $metadata = new ControllerArgumentsMetadata($first, $event);
        self::assertSame(['title' => 'record'], $metadata->getNamedArguments());
        $controller = new InheritedNamedController();
        $event->setController([$controller, 'show']);
        self::assertSame(['slug' => 'record', 'labels' => []], $metadata->getNamedArguments());
        $event->setArguments(['item', 'a', 'b']);
        self::assertSame(['slug' => 'item', 'labels' => ['a', 'b']], $metadata->getNamedArguments());
        $event->setController($controller->show(...));
        self::assertSame($metadata->getNamedArguments(), $event->evaluate(static fn ($values) => $values, null));
        $event->setController(InheritedNamedController::class.'::search');
        self::assertSame(['query' => 'item'], $metadata->getNamedArguments());
        $event->setController('strlen');
        self::assertSame(['string' => 'item'], $metadata->getNamedArguments());
    }

    public function testTheLiveReflectorSuppliesTheNames()
    {
        $event = self::event(static fn ($id) => null, [42]);
        $reflector = $event->getControllerReflector();
        self::assertInstanceOf(ReflectionFunction::class, $reflector);
        $reflector->__construct(static fn ($number) => null);
        self::assertSame(['number' => 42], $event->getNamedArguments());
        $event = self::event([new InheritedNamedController(), 'show'], [19]);
        $event->getControllerReflector()->__construct(InheritedNamedController::class, 'search');
        self::assertSame(['query' => 19], $event->getNamedArguments());
    }

    public function testAThrowingDefaultCanBeRetriedAndIsOnlyEvaluatedOncePerSnapshot()
    {
        $event = self::event(static fn ($item = new NamedArgumentDefault()) => null, []);
        $calls = 0;
        NamedArgumentDefault::$construct = static function () use (&$calls) {
            if (1 === ++$calls) {
                throw new LogicException('retry');
            }
        };
        try {
            try {
                $event->getNamedArguments();
                self::fail('The first read should have failed.');
            } catch (LogicException $e) {
                self::assertSame('retry', $e->getMessage());
            }
            $item = $event->getNamedArguments()['item'];
            self::assertSame($item, $event->getNamedArguments()['item']);
            self::assertSame(2, $calls);
            $event->setArguments([]);
            self::assertNotSame($item, $event->getNamedArguments()['item']);
            self::assertSame(3, $calls);
        } finally {
            NamedArgumentDefault::$construct = null;
        }
    }

    public function testAChangeDuringDefaultConstructionDoesNotReplaceTheSnapshot()
    {
        $event = self::event(static fn ($head, $value = new NamedArgumentDefault(), ...$tail) => null, [7]);
        NamedArgumentDefault::$construct = static fn () => $event->setArguments([9, 'new', 11]);
        try {
            $values = $event->getNamedArguments();
            self::assertSame(7, $values['head']);
            self::assertInstanceOf(NamedArgumentDefault::class, $values['value']);
            self::assertSame([], $values['tail']);
            self::assertSame([9, 'new', 11], $event->getArguments());
            self::assertSame($values, $event->getNamedArguments());
        } finally {
            NamedArgumentDefault::$construct = null;
        }
    }

    public function testCustomReflectionRunsAgainstTheOriginalArguments()
    {
        $kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver());
        $request = new Request();
        $controller = new ControllerEvent($kernel, static fn ($key) => null, $request, 1);
        $event = new ControllerArgumentsEvent($kernel, $controller, ['old'], $request, 1);
        $reflector = new class(static fn ($col) => null) extends ReflectionFunction {
            public ControllerArgumentsEvent $event;
            public int $calls = 0;

            public function getParameters(): array
            {
                ++$this->calls;
                $this->event->setArguments(['new']);

                return parent::getParameters();
            }

            public function getClosure(): Closure
            {
                throw new LogicException('Unexpected closure conversion.');
            }
        };
        $reflector->event = $event;
        (new ReflectionProperty(ControllerEvent::class, 'controllerReflector'))->setValue($controller, $reflector);
        self::assertSame(['col' => 'old'], $event->getNamedArguments());
        self::assertSame(['col' => 'old'], $event->getNamedArguments());
        self::assertSame(['new'], $event->getArguments());
        self::assertSame(1, $reflector->calls);
    }

    public function testArgumentObjectsAreCollectibleAfterInvalidation()
    {
        $item = new stdClass();
        $item->cycle = $item;
        $reference = WeakReference::create($item);
        $event = self::event(static fn ($item, ...$rest) => null, [$item, $item]);
        self::assertSame($item, $event->getNamedArguments()['item']);
        self::assertSame($item, $event->getNamedArguments()['rest'][0]);
        unset($item);
        $event->setArguments([]);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    private static function event(callable $controller, array $values): ControllerArgumentsEvent
    {
        return new ControllerArgumentsEvent(new HttpKernel(new EventDispatcher(), new ControllerResolver()), $controller, $values, new Request(), 1);
    }
}

class NamedController
{
    public function show(string $slug, string ...$labels): void
    {
    }

    public static function search(string $query): void
    {
    }
}

final class InheritedNamedController extends NamedController
{
}

final class NamedArgumentDefault
{
    public static ?Closure $construct = null;

    public function __construct()
    {
        if (self::$construct) {
            (self::$construct)();
        }
    }
}
