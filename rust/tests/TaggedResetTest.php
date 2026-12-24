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
use Symfony\Component\DependencyInjection\ServicesResetter;
use Symfony\Component\VarExporter\LazyObjectInterface;

final class TaggedResetTest extends TestCase
{
    public function testShutdownFlagIsSelectedIndividuallyAndClearsBothSources()
    {
        $shared = new TaggedRecorder();
        $tracked = new TaggedRecorder();
        $methods = [
            'before',
            ['reset', false, 'flag'],
            ['close', false, 'only'],
            ['reset', false, null],
        ];
        $map = new WeakMap();
        $map[$tracked] = $methods;
        $resetter = new ServicesResetter(new ArrayIterator(['one' => $shared]), ['one' => $methods], $map);
        $resetter->reset();
        $resetter->reset(true);
        $resetter->reset();

        self::assertSame([
            ['before'], ['reset'], ['reset'],
            ['before'], ['reset', true], ['close'], ['reset'],
        ], $shared->events);
        self::assertSame($shared->events, $tracked->events);
        self::assertCount(1, $map);
    }

    public function testReferencesRemainLiveAcrossSuspension()
    {
        $mode = 'only';
        $name = 'close';
        $later = ['close', false, null];
        $service = new TaggedRecorder();
        $service->callback = static fn () => Fiber::suspend('paused');
        $resetter = new ServicesResetter(new ArrayIterator([$service]), [[
            'before',
            ['reset', false, &$mode],
            [&$name, false, null],
            &$later,
        ]]);
        $fiber = new Fiber(static fn () => $resetter->reset(true));

        self::assertSame('paused', $fiber->start());
        $mode = 'flag';
        $name = 'reset';
        $later = ['reset', false, 'flag'];
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        self::assertSame([['before'], ['reset', true], ['reset'], ['reset', true]], $service->events);
    }

    public function testAReferencedModeAlonePreventsEarlyResolution()
    {
        $mode = 'only';
        $service = new TaggedRecorder();
        $service->callback = static function () use (&$mode) {
            $mode = 'flag';
        };
        $resetter = new ServicesResetter(new ArrayIterator([$service]), [[
            ['before', false, null],
            ['reset', false, &$mode],
        ]]);
        $resetter->reset(true);
        self::assertSame([['before'], ['reset', true]], $service->events);
    }

    public function testCallbackMayInitializeLaterServices()
    {
        $class = new ReflectionClass(TaggedRecorder::class);
        $lazy = $class->newLazyGhost(static function () {});
        $first = new TaggedRecorder();
        $first->callback = static fn () => $class->initializeLazyObject($lazy);
        $resetter = new ServicesResetter(new ArrayIterator([$lazy, $first, $lazy]), [
            ['close'],
            ['before'],
            [['reset', false, 'flag']],
        ]);
        $resetter->reset(true);

        self::assertSame([['reset', true]], $lazy->events);
    }

    public function testFailureIdentityAndCleanupSurviveLaterErrors()
    {
        $first = new DomainException('first');
        $service = new TaggedRecorder();
        $service->callback = static fn () => throw $first;
        $next = new TaggedRecorder();
        $map = new WeakMap();
        $map[$next] = [['reset', false, 'flag']];
        $resetter = new ServicesResetter(new ArrayIterator([$service]), [[
            'before',
            ['fail', false, 'only'],
            ['reset', false, 'flag'],
        ]], $map);

        try {
            $resetter->reset(true);
            self::fail('Missing first failure.');
        } catch (DomainException $e) {
            self::assertSame($first, $e);
        }

        $resetter->reset(true);
        self::assertSame([['before'], ['fail'], ['reset', true]], $service->events);
        self::assertSame([['reset', true]], $next->events);
        $weak = WeakReference::create($next);
        unset($next);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testProxyStateIsCheckedBeforeEachVisit()
    {
        $service = new class extends TaggedRecorder implements LazyObjectInterface {
            public int $checks = 0;

            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                return $partial && ++$this->checks > 1;
            }

            public function initializeLazyObject(): object
            {
                throw new LogicException('Unexpected initialization.');
            }

            public function resetLazyObject(): bool
            {
                return false;
            }
        };
        $resetter = new ServicesResetter(new ArrayIterator([$service, $service]), [
            ['before'],
            [['reset', false, 'flag']],
        ]);
        $resetter->reset(true);

        self::assertSame(2, $service->checks);
        self::assertSame([['reset', true]], $service->events);
    }

    public function testLegacyAndMagicMethodsRetainOptionalLookupRules()
    {
        $service = new class extends TaggedRecorder {
            public function __call(string $name, array $arguments)
            {
                $this->events[] = [$name, ...$arguments];
            }
        };
        $resetter = new ServicesResetter(new ArrayIterator([$service, $service]), [
            [['?unknown' => 'flag'], ['reset' => 'flag'], '?missing', ['missing', true, null]],
            [['missing', false, 'flag'], ['?literal', false, null], 'again'],
        ]);
        $resetter->reset(true);

        self::assertSame([['reset', true], ['missing', true], ['?literal'], ['again']], $service->events);
    }
}

class TaggedRecorder
{
    public array $events = [];
    public ?Closure $callback = null;

    public function before(): void
    {
        $this->events[] = ['before'];
        if ($this->callback) {
            ($this->callback)();
        }
    }

    public function reset(bool $shutdown = false): void
    {
        $this->events[] = ['reset', ...func_get_args()];
    }

    public function close(): void
    {
        $this->events[] = ['close', ...func_get_args()];
    }

    public function fail(): void
    {
        $this->events[] = ['fail'];
        throw new LogicException('second');
    }
}
