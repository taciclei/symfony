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
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;

final class SessionBagProxyBoundaryTest extends TestCase
{
    public static function provideTouches(): array
    {
        $cases = [];
        foreach (['getBag', 'isEmpty', 'initialize'] as $method) {
            foreach ([null, -2, -1, 0, \PHP_INT_MAX - 1] as $index) {
                $cases[] = [$method, $index];
            }
        }

        return $cases;
    }

    #[DataProvider('provideTouches')]
    public function testUsageIsIncrementedBeforeReportingWithNoArguments(string $method, ?int $index)
    {
        $expected = null === $index ? 1 : $index + 1;
        $bag = new AttributeBag('probe');
        $data = ['probe' => []];
        $calls = [];
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$calls, &$index) {
            $calls[] = [$index, func_num_args(), (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($name) => str_starts_with($name, 'symfony_rust_proxy_'))];
        });
        $array = ['input' => true];
        $result = 'initialize' === $method ? $proxy->initialize($array) : $proxy->$method();
        self::assertSame($expected, $index);
        self::assertSame(0 <= $expected ? [[$expected, 0, extension_loaded('symfony_rust')]] : [], $calls);
        self::assertSame('getBag' === $method ? $bag : ('isEmpty' === $method ? true : null), $result);
    }

    public function testConstructorConvertsMagicCallablesToClosures()
    {
        $receiver = new class {
            public array $calls = [];

            public function __call(string $method, array $arguments): void
            {
                $this->calls[] = [$method, $arguments];
            }
        };
        $bag = new AttributeBag('probe');
        $data = [];
        $index = 0;
        $proxy = new SessionBagProxy($bag, $data, $index, [$receiver, 'record']);
        self::assertInstanceOf(Closure::class, (new ReflectionProperty(SessionBagProxy::class, 'usageReporter'))->getValue($proxy));
        self::assertSame($bag, $proxy->getBag());
        self::assertSame([['record', []]], $receiver->calls);
        self::assertSame(1, $index);
    }

    public function testNullReporterStillCountsAndSharesTheExternalIndex()
    {
        $bag = new AttributeBag('probe');
        $data = ['probe' => []];
        $index = 0;
        $proxy = new SessionBagProxy($bag, $data, $index, null);
        self::assertNull((new ReflectionProperty(SessionBagProxy::class, 'usageReporter'))->getValue($proxy));
        $proxy->getBag();
        $proxy->isEmpty();
        $array = ['value' => true];
        $proxy->initialize($array);
        self::assertSame(3, $index);
        $array['external'] = true;
        self::assertSame(['value' => true, 'external' => true], $bag->all());
        self::assertSame(['probe' => $array], $data);
    }

    public function testMissingAndNullStorageSkipCountingAndReporting()
    {
        $bag = new ProxyBoundaryBag();
        $data = [];
        $index = 7;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () { throw new LogicException('Reporter must not run.'); });
        self::assertTrue($proxy->isEmpty());
        $data['probe'] = null;
        self::assertTrue($proxy->isEmpty());
        self::assertSame(7, $index);
        self::assertSame(['key', 'key'], $bag->calls);
    }

    public static function provideStoredValues(): array
    {
        return [[null, true, 0], [[], true, 1], [false, true, 1], [0, true, 1], ['0', true, 1], ['', true, 1], [[null], false, 1], [1, false, 1], ['value', false, 1], [true, false, 1]];
    }

    #[DataProvider('provideStoredValues')]
    public function testEmptyUsesPhpTruthinessAndCountsOnlyPresentNonNullValues(mixed $value, bool $empty, int $count)
    {
        $bag = new AttributeBag('probe');
        $data = ['probe' => $value];
        $index = 0;
        $reports = [];
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$reports, &$index) { $reports[] = $index; });
        self::assertSame($empty, $proxy->isEmpty());
        self::assertSame($count, $index);
        self::assertSame($count ? [1] : [], $reports);
    }

    public function testGetBagReadsTheReplacementAfterReporting()
    {
        $old = new AttributeBag('old');
        $replacement = new AttributeBag('replacement');
        $data = $other = [];
        $index = 0;
        $otherIndex = 20;
        $proxy = new SessionBagProxy($old, $data, $index, static function () use (&$proxy, $replacement, &$other, &$otherIndex) {
            $proxy->__construct($replacement, $other, $otherIndex, null);
        });
        self::assertSame($replacement, $proxy->getBag());
        self::assertSame(1, $index);
        self::assertSame(20, $otherIndex);
    }

    public function testEmptyRereadsTheStorageKeyAndBagAfterReporting()
    {
        $bag = new ProxyBoundaryBag();
        $replacement = new ProxyBoundaryBag('other');
        $data = ['probe' => ['old' => true]];
        $other = ['other' => []];
        $index = 0;
        $otherIndex = 20;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$proxy, $replacement, &$other, &$otherIndex) {
            $proxy->__construct($replacement, $other, $otherIndex, null);
        });
        self::assertTrue($proxy->isEmpty());
        self::assertSame(['key'], $bag->calls);
        self::assertSame(['key'], $replacement->calls);
        self::assertSame([1, 20], [$index, $otherIndex]);
    }

    public function testInitializeReportsThenBindsTheArrayBeforeCallingTheBag()
    {
        $bag = new ProxyBoundaryBag();
        $data = ['probe' => ['old' => true]];
        $index = 0;
        $calls = [];
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$calls, &$data, &$index) { $calls[] = ['report', $index, $data]; });
        $array = ['input' => true];
        $bag->onInitialize = static function (array &$value) use (&$calls, &$data): void {
            $value['changed'] = true;
            $calls[] = ['initialize', $data];
            throw new RuntimeException('Initialize failed.');
        };
        try {
            $proxy->initialize($array);
            self::fail('Initialization must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Initialize failed.', $error->getMessage());
        }
        self::assertSame([['report', 1, ['probe' => ['old' => true]]], ['initialize', ['probe' => ['input' => true, 'changed' => true]]]], $calls);
        $array['later'] = true;
        self::assertSame(['probe' => $array], $data);
        $owner = [&$array];
        self::assertSame(ReflectionReference::fromArrayElement($owner, 0)->getId(), ReflectionReference::fromArrayElement($data, 'probe')->getId());
        self::assertSame(['key', 'initialize'], $bag->calls);
    }

    public function testInitializationUsesTheBagInstalledByADisplacedDestructor()
    {
        $bag = new ProxyBoundaryBag();
        $replacement = new ProxyBoundaryBag('other');
        $data = $other = [];
        $index = 0;
        $otherIndex = 20;
        $proxy = new SessionBagProxy($bag, $data, $index, null);
        $data['probe'] = new class(static function () use ($proxy, $replacement, &$other, &$otherIndex): void {
            $proxy->__construct($replacement, $other, $otherIndex, null);
        }) {
            public function __construct(public Closure $action)
            {
            }

            public function __destruct()
            {
                ($this->action)();
            }
        };
        $array = ['input' => true];
        $proxy->initialize($array);
        self::assertSame(['key'], $bag->calls);
        self::assertSame(['initialize'], $replacement->calls);
        self::assertSame(['probe' => $array], $data);
        self::assertSame([], $other);
        self::assertSame([1, 20], [$index, $otherIndex]);
    }

    public function testKeyFailureKeepsTheIncrementButSkipsBinding()
    {
        $bag = new ProxyBoundaryBag();
        $bag->onKey = static function () { throw new RuntimeException('Key failed.'); };
        $data = ['probe' => ['old' => true]];
        $index = 0;
        $reports = [];
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$reports, &$index) { $reports[] = $index; });
        $array = ['input' => true];
        try {
            $proxy->initialize($array);
            self::fail('Key must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Key failed.', $error->getMessage());
        }
        self::assertSame([1], $reports);
        self::assertSame(['probe' => ['old' => true]], $data);
        self::assertSame(['key'], $bag->calls);
    }

    public function testReporterFailureStopsBeforeKeySelectionAndBinding()
    {
        $bag = new ProxyBoundaryBag();
        $data = ['probe' => ['old' => true]];
        $index = 0;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () { throw new RuntimeException('Report failed.'); });
        $array = ['input' => true];
        try {
            $proxy->initialize($array);
            self::fail('Reporter must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Report failed.', $error->getMessage());
        }
        self::assertSame(1, $index);
        self::assertSame(['probe' => ['old' => true]], $data);
        self::assertSame([], $bag->calls);
    }

    public static function provideMethods(): array
    {
        return [['getBag'], ['isEmpty'], ['initialize']];
    }

    #[DataProvider('provideMethods')]
    public function testCounterOverflowRetainsTheTypedReferenceAndStopsReporting(string $method)
    {
        $bag = new ProxyBoundaryBag();
        $data = ['probe' => []];
        $index = \PHP_INT_MAX;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () { throw new LogicException('Reporter must not run.'); });
        $array = [];
        try {
            'initialize' === $method ? $proxy->initialize($array) : $proxy->$method();
            self::fail('Typed counter must not overflow.');
        } catch (TypeError $error) {
            self::assertStringContainsString('usageIndex', $error->getMessage());
        }
        self::assertSame(\PHP_INT_MAX, $index);
        self::assertSame('isEmpty' === $method ? ['key'] : [], $bag->calls);
    }

    public function testNestedReporterCallsObserveTheIncrementedSharedIndex()
    {
        $bag = new AttributeBag('probe');
        $data = [];
        $index = 0;
        $calls = [];
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$proxy, &$calls, &$index) {
            $calls[] = $index;
            if (1 === $index) {
                $proxy->getBag();
            }
        });
        self::assertSame($bag, $proxy->getBag());
        self::assertSame([1, 2], $calls);
        self::assertSame(2, $index);
    }

    public function testClonesAndOtherProxiesKeepTheSameCounterReference()
    {
        $bag = new AttributeBag('probe');
        $data = [];
        $index = 0;
        $calls = [];
        $reporter = static function () use (&$calls, &$index) { $calls[] = $index; };
        $first = new SessionBagProxy($bag, $data, $index, $reporter);
        $clone = clone $first;
        $other = new SessionBagProxy($bag, $data, $index, $reporter);
        $first->getBag();
        $clone->getBag();
        $index = -2;
        $clone->getBag();
        $other->getBag();
        self::assertSame([1, 2, 0], $calls);
        self::assertSame(0, $index);
        self::assertSame($reporter, (new ReflectionProperty(SessionBagProxy::class, 'usageReporter'))->getValue($first));
    }

    public function testReporterReturnValueIsReleasedBeforeTheBagIsSelected()
    {
        $bag = new AttributeBag('probe');
        $replacement = new AttributeBag('other');
        $data = [];
        $index = 0;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () use (&$proxy, $replacement) {
            return new class($proxy, $replacement) {
                public function __construct(public SessionBagProxy $proxy, public AttributeBag $replacement)
                {
                }

                public function __destruct()
                {
                    (new ReflectionProperty(SessionBagProxy::class, 'bag'))->setValue($this->proxy, $this->replacement);
                }
            };
        });
        self::assertSame($replacement, $proxy->getBag());
        self::assertSame(1, $index);
    }

    public function testDirectDelegationDoesNotReportOrIncrement()
    {
        $bag = new ProxyBoundaryBag();
        $value = new stdClass();
        $bag->clearResult = $value;
        $data = [];
        $index = 0;
        $proxy = new SessionBagProxy($bag, $data, $index, static function () { throw new LogicException('Reporter must not run.'); });
        self::assertSame('probe-name', $proxy->getName());
        self::assertSame('probe', $proxy->getStorageKey());
        self::assertSame($value, $proxy->clear());
        self::assertSame(0, $index);
        self::assertSame(['name', 'key', 'clear'], $bag->calls);
    }
}

class ProxyBoundaryBag extends AttributeBag
{
    public array $calls = [];
    public ?Closure $onKey = null;
    public ?Closure $onInitialize = null;
    public mixed $clearResult = null;

    public function __construct(private string $key = 'probe')
    {
        parent::__construct($key);
    }

    public function getName(): string
    {
        $this->calls[] = 'name';

        return 'probe-name';
    }

    public function getStorageKey(): string
    {
        $this->calls[] = 'key';

        return $this->onKey ? ($this->onKey)() : $this->key;
    }

    public function initialize(array &$array): void
    {
        $this->calls[] = 'initialize';
        parent::initialize($array);
        if ($this->onInitialize) {
            ($this->onInitialize)($array);
        }
    }

    public function clear(): mixed
    {
        $this->calls[] = 'clear';

        return $this->clearResult;
    }
}
