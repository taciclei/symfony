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
use Symfony\Component\DependencyInjection\ServicesResetter;

final class ServiceResetCallsTest extends TestCase
{
    #[DataProvider('provideLists')]
    public function testCalls(array|string $methods, array $reset, array $shutdown)
    {
        $service = new ResetCallRecorder();
        $resetter = new ServicesResetter(new ArrayIterator(['one' => $service]), ['one' => $methods]);

        $resetter->reset();
        self::assertSame($reset, $service->calls);

        $service->calls = [];
        $resetter->reset(true);
        self::assertSame($shutdown, $service->calls);
    }

    public static function provideLists(): iterable
    {
        $reset = [['reset', []]];
        $close = [['close', []]];
        $long = 'aMethodNameThatIsLongerThanTheBufferOfTheNativeLookupInTheClassOfTheService';

        yield 'name' => ['reset', $reset, $reset];
        yield 'optional name' => ['?reset', $reset, $reset];
        yield 'missing name' => ['?missing', [], []];
        yield 'empty list' => [[], [], []];
        yield 'method' => [[['reset', false, null]], $reset, $reset];
        yield 'optional method' => [[['RESET', true, null]], $reset, $reset];
        yield 'missing method' => [[['missing', true, null]], [], []];
        yield 'long name' => [[[$long, true, null]], [[$long, []]], [[$long, []]]];
        yield 'missing long name' => [[[$long.'2', true, null]], [], []];
        yield 'shutdown flag' => [[['reset', false, 'flag']], $reset, [['reset', [true]]]];
        yield 'optional shutdown flag' => [[['reset', true, 'flag'], ['missing', true, 'flag']], $reset, [['reset', [true]]]];
        yield 'shutdown only' => [[['close', true, 'only']], [], $close];
        yield 'one of two' => [[['close', false, 'only'], ['reset', false, null]], $reset, [...$close, ...$reset]];
        yield 'several' => [['?missing', 'reset', ['close', true, null], ['reset', false, 'flag']], [...$reset, ...$close, ...$reset], [...$reset, ...$close, ['reset', [true]]]];
        yield 'older metadata' => [[['?missing' => null], ['reset' => 'flag']], $reset, [['reset', [true]]]];
        yield 'sparse' => [[3 => 'reset', 9 => 'close'], [...$reset, ...$close], [...$reset, ...$close]];
        yield 'truthy option' => [[['missing', 1, null]], [], []];
        yield 'unknown mode' => [[['reset', false, 'other']], $reset, $reset];
    }

    public function testAReferencedNameKeepsItsValue()
    {
        $name = 'reset';
        $service = new ResetCallRecorder();
        $resetter = new ServicesResetter(new ArrayIterator([$service, new ResetCallRecorder(), $service]), [[[&$name, false, null]], ['close'], [[&$name, false, null]]]);
        $resetter->reset();

        self::assertSame('reset', $name);
        self::assertSame([['reset', []], ['reset', []]], $service->calls);

        $name = 'close';
        $resetter->reset();
        self::assertSame(['close', []], end($service->calls));
    }

    public function testMagicAndHiddenMethods()
    {
        $magic = new class {
            public array $calls = [];

            private function hidden()
            {
                $this->calls[] = 'private';
            }

            public function __call(string $name, array $arguments)
            {
                $this->calls[] = $name;
            }
        };
        (new ServicesResetter(new ArrayIterator([$magic]), [['reset', ['optional', true, null], ['hidden', true, null]]]))->reset();
        self::assertSame(['reset', 'hidden'], $magic->calls);

        // method_exists() also knows the only method of a closure.
        $calls = 0;
        $closure = static function () use (&$calls) { ++$calls; };
        (new ServicesResetter(new ArrayIterator([$closure]), [[['__invoke', true, null]]]))->reset();
        self::assertSame(1, $calls);
    }

    public function testEachServiceIsReadAfterThePreviousCall()
    {
        $class = new ReflectionClass(ResetCallRecorder::class);
        $lazy = $class->newLazyGhost(static function () {});
        $first = new ResetCallRecorder();
        $first->callback = static fn () => $class->initializeLazyObject($lazy);
        $resetter = new ServicesResetter(new ArrayIterator(['before' => $lazy, 'first' => $first, 'after' => $lazy]), [
            'before' => ['close'],
            'first' => [['reset', false, null]],
            'after' => [['reset', true, null]],
        ]);
        $resetter->reset();
        self::assertSame([['reset', []]], $lazy->calls);
    }

    public function testNestedResetsAndTheFirstFailure()
    {
        $first = new LogicException('first');
        $last = new ResetCallRecorder();
        $failing = new ResetCallRecorder();
        $nested = new ResetCallRecorder();
        $failing->callback = static fn () => throw $first;
        $resetter = new ServicesResetter(new ArrayObject([$nested, $failing, $last]), [['reset'], [['reset', true, null]], [['absent', false, null]]]);
        $depth = 0;
        $nested->callback = static function () use (&$depth, $resetter) {
            if (!$depth++) {
                try {
                    $resetter->reset();
                } catch (LogicException) {
                }
            }
        };

        try {
            $resetter->reset();
            self::fail('The first failure is missing.');
        } catch (LogicException $e) {
            self::assertSame($first, $e);
        }
        self::assertCount(2, $nested->calls);
        self::assertCount(2, $failing->calls);
    }

    public function testAnUnknownIdentifierIsReported()
    {
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });
        try {
            (new ServicesResetter(new ArrayIterator(['one' => new ResetCallRecorder()]), []))->reset();
        } finally {
            restore_error_handler();
        }
        self::assertSame(['Undefined array key "one"'], $warnings);
    }

    public function testAnotherFailureIsReleasedBeforeTheNextService()
    {
        $weak = null;
        $alive = true;
        $one = new ResetCallRecorder();
        $one->callback = static fn () => throw new LogicException();
        $two = new ResetCallRecorder();
        $two->callback = static function () use (&$weak) {
            $weak = WeakReference::create($e = new LogicException());

            throw $e;
        };
        $three = new ResetCallRecorder();
        $three->callback = static function () use (&$weak, &$alive) {
            $alive = null !== $weak->get();
        };

        try {
            (new ServicesResetter(new ArrayIterator([$one, $two, $three]), ['reset', 'reset', 'reset']))->reset();
        } catch (LogicException) {
        }
        self::assertFalse($alive);
    }
}

final class ResetCallRecorder
{
    public array $calls = [];
    public ?Closure $callback = null;

    public function reset()
    {
        $this->calls[] = ['reset', func_get_args()];
        if ($this->callback) {
            ($this->callback)();
        }
    }

    public function close()
    {
        $this->calls[] = ['close', func_get_args()];
    }

    public function aMethodNameThatIsLongerThanTheBufferOfTheNativeLookupInTheClassOfTheService()
    {
        $this->calls[] = [__FUNCTION__, func_get_args()];
    }
}
