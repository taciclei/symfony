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
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

final class MetadataBagBoundaryTest extends TestCase
{
    public static function provideThresholds(): array
    {
        return [
            [130, 100, 29, true], [130, 100, 30, true], [130, 100, 31, false],
            [99, 100, -1, true], [99, 100, 0, false], [0, 0, 0, true],
            [\PHP_INT_MAX, \PHP_INT_MIN, \PHP_INT_MAX, true],
            [\PHP_INT_MIN, \PHP_INT_MAX, \PHP_INT_MIN, false],
            [\PHP_INT_MAX, \PHP_INT_MAX - 1, 1, true],
            [9007199254740993, 0, 9007199254740993, true],
            [9007199254740992, 0, 9007199254740993, false],
            [130, '100', 31, false], [130, '1e2', 30, true], [130, 100.0, 30, true],
        ];
    }

    #[DataProvider('provideThresholds')]
    public function testUpdateThresholdKeepsIntegerPrecisionAndPhpNumericTypes(int $now, int|float|string $previous, int $threshold, bool $updated)
    {
        $clock = new MetadataBoundaryClock($now);
        $bag = new MetadataBag('probe', $threshold, 50, $clock);
        $data = ['c' => 12, 'u' => $previous, 'l' => 42, 'extra' => true];
        $bag->initialize($data);
        self::assertSame(['c' => 12, 'u' => $updated ? $now : $previous, 'l' => 42, 'extra' => true], $data);
        self::assertSame((int) $previous, $bag->getLastUsed());
        self::assertSame([extension_loaded('symfony_rust')], $clock->frames);
    }

    public static function provideCreated(): array
    {
        return [[null, true], [false, false], [0, false], ['0', false], [[], false]];
    }

    #[DataProvider('provideCreated')]
    public function testCreatedPresenceUsesIssetRatherThanTruthiness(mixed $created, bool $fresh)
    {
        $clock = new MetadataBoundaryClock(200);
        $bag = new MetadataBag('probe', 500, 60, $clock);
        $data = ['c' => $created, 'u' => 100, 'l' => 42];
        $bag->initialize($data);
        self::assertSame($fresh ? ['c' => 200, 'u' => 200, 'l' => 60] : ['c' => $created, 'u' => 100, 'l' => 42], $data);
        self::assertSame($fresh ? 200 : 100, $bag->getLastUsed());
        self::assertSame([extension_loaded('symfony_rust')], $clock->frames);
    }

    public function testInitializationPublishesTheReferenceAndLastUsedBeforeReadingTheClock()
    {
        $clock = new MetadataBoundaryClock(130);
        $bag = new MetadataBoundaryBag('probe', 30, 60, $clock);
        $data = ['c' => 10, 'u' => 100, 'l' => 42];
        $clock->hook = static function () use ($bag, &$data) {
            self::assertSame(100, $bag->getLastUsed());
            self::assertSame($data, $bag->snapshot());
            $data['u'] = 120;
        };
        $bag->initialize($data);
        self::assertSame(120, $data['u']);
        $data['c'] = 20;
        self::assertSame(20, $bag->getCreated());
    }

    public function testClockCanRebindTheOutputWhileTheComparisonUsesTheOriginalArray()
    {
        $clock = new MetadataBoundaryClock(130);
        $bag = new MetadataBoundaryBag('probe', 30, null, $clock);
        $data = ['c' => 10, 'u' => 100, 'l' => 42];
        $other = ['c' => 20, 'u' => 900, 'l' => 60];
        $clock->hook = static function () use ($bag, &$other) { $bag->bind($other); };
        $bag->initialize($data);
        self::assertSame(['c' => 10, 'u' => 100, 'l' => 42], $data);
        self::assertSame(['c' => 20, 'u' => 130, 'l' => 60], $other);
        self::assertSame(100, $bag->getLastUsed());
    }

    public function testClockCanReplaceTheThresholdBeforeTheComparison()
    {
        $clock = new MetadataBoundaryClock(130);
        $bag = new MetadataBag('probe', 30, 60, $clock);
        $data = ['c' => 10, 'u' => 100, 'l' => 42];
        $clock->hook = static function () use ($bag, $clock) { $bag->__construct('changed', 31, 90, $clock); };
        $bag->initialize($data);
        self::assertSame(100, $data['u']);
        self::assertSame('changed', $bag->getStorageKey());
    }

    public static function provideLifetimes(): array
    {
        return [[null, null, 73], [null, 0, 0], [null, 60, 60], [0, 60, 0], [15, 60, 15], [-10, null, -10]];
    }

    #[DataProvider('provideLifetimes')]
    public function testStampChoosesExplicitConfiguredOrIniLifetime(?int $lifetime, ?int $configured, int $expected)
    {
        $old = ini_set('session.cookie_lifetime', '73');
        try {
            $clock = new MetadataBoundaryClock(200);
            $bag = new MetadataBoundaryBag('probe', 30, $configured, $clock);
            $data = ['c' => 10, 'u' => 100, 'l' => 42, 'extra' => true];
            $bag->bind($data);
            $bag->stampNew($lifetime);
            self::assertSame(['c' => 200, 'u' => 200, 'l' => $expected, 'extra' => true], $data);
            self::assertSame(200, $bag->getLastUsed());
            self::assertSame([extension_loaded('symfony_rust')], $clock->frames);
        } finally {
            ini_set('session.cookie_lifetime', $old);
        }
    }

    public function testStampPreservesChainedAssignmentCoercionThroughTypedReferences()
    {
        $holder = new class {
            public string $updated = '100';
        };
        $data = ['c' => 10, 'u' => &$holder->updated, 'l' => 42];
        $bag = new MetadataBoundaryBag('probe', 30, 60, new MetadataBoundaryClock(200));
        $bag->bind($data);
        $bag->stampNew();
        self::assertSame(['c' => '200', 'u' => '200', 'l' => 60], $data);
        self::assertSame(200, $bag->getLastUsed());
        self::assertSame('200', $holder->updated);
    }

    public function testClockFailureKeepsTheBoundArrayAndPreviousLastUsed()
    {
        $clock = new MetadataBoundaryClock(130);
        $clock->hook = static function () { throw new RuntimeException('clock failed'); };
        $bag = new MetadataBag('probe', 30, null, $clock);
        $data = ['c' => 10, 'u' => 100, 'l' => 42];
        try {
            $bag->initialize($data);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('clock failed', $error->getMessage());
        }
        self::assertSame(100, $bag->getLastUsed());
        $data['c'] = 20;
        self::assertSame(20, $bag->getCreated());
    }

    public function testLifetimeFailureKeepsThePublishedTimestamps()
    {
        $bag = new MetadataBoundaryMagic('probe', 30, null, new MetadataBoundaryClock(200));
        $data = ['c' => 10, 'u' => 100, 'l' => 42];
        $bag->bind($data);
        Closure::bind(function () { unset($this->cookieLifetime); }, $bag, MetadataBag::class)();
        try {
            $bag->stampNew();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('cookieLifetime failed', $error->getMessage());
        }
        self::assertSame(['c' => 200, 'u' => 200, 'l' => 42], $data);
        self::assertSame(200, $bag->getLastUsed());
    }

    public function testClonesShareMetadataButKeepTheirOwnLastUsed()
    {
        $clock = new MetadataBoundaryClock(100);
        $bag = new MetadataBag('probe', 30, 60, $clock);
        $data = [];
        $bag->initialize($data);
        $clone = clone $bag;
        $clock->value = 200;
        $clone->stampNew(90);
        self::assertSame(['u' => 200, 'c' => 200, 'l' => 90], $data);
        self::assertSame(200, $bag->getCreated());
        self::assertSame(100, $bag->getLastUsed());
        self::assertSame(200, $clone->getLastUsed());
    }

    public function testInitializationUsesThePrivateStampAndParentConstants()
    {
        $bag = new class('probe', 30, 60, new MetadataBoundaryClock(200)) extends MetadataBag {
            public const CREATED = 'other';

            public function stampCreated(?int $lifetime = null): void
            {
                throw new LogicException('Must not dispatch to this method.');
            }
        };
        $data = [];
        $bag->initialize($data);
        self::assertSame(['u' => 200, 'c' => 200, 'l' => 60], $data);
    }
}

class MetadataBoundaryClock implements ClockInterface
{
    public array $frames = [];
    public ?Closure $hook = null;

    public function __construct(public int $value)
    {
    }

    public function now(): DateTimeImmutable
    {
        $this->frames[] = (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($name) => str_starts_with($name, 'symfony_rust_metadata_'));
        ($this->hook ?? static function () {})();

        return new MetadataBoundaryDate($this->value);
    }
}

class MetadataBoundaryDate extends DateTimeImmutable
{
    public function __construct(private int $value)
    {
        parent::__construct('@0');
    }

    public function getTimestamp(): int
    {
        return $this->value;
    }
}

class MetadataBoundaryBag extends MetadataBag
{
    public function bind(array &$data): void
    {
        $this->meta = &$data;
    }

    public function snapshot(): array
    {
        return $this->meta;
    }
}

class MetadataBoundaryMagic extends MetadataBoundaryBag
{
    public function __get(string $name): mixed
    {
        throw new RuntimeException($name.' failed');
    }
}
