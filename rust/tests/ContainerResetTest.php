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
use Symfony\Component\VarExporter\LazyObjectInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Service\ShutdownInterface;

final class ContainerResetTest extends TestCase
{
    public function testShutdownPreservesTheUnionAndRethrowsTheFirstFailure()
    {
        $first = new RuntimeException('first');
        $a = new ResetRecorder($first);
        $b = new ResetRecorder(new LogicException('second'));
        $hidden = new ResetRecorder();
        $plain = new class implements ResetInterface {
            public array $calls = [];

            public function reset(): void
            {
                $this->calls[] = func_get_args();
            }
        };
        $container = new ResetSnapshot([5 => $a, 'alias' => $a, 'plain' => $plain], [5 => $hidden, 'other' => $b]);
        $map = $container->resetMap();
        try {
            $container->reset(true);
            self::fail('The first error must survive later errors.');
        } catch (RuntimeException $e) {
            self::assertSame($first, $e);
        }

        self::assertSame([[true], [true]], $a->calls);
        self::assertSame([[true]], $b->calls);
        self::assertSame([], $hidden->calls);
        self::assertSame([[]], $plain->calls);
        self::assertSame([[], [], []], $container->maps());
        self::assertNotSame($map, $container->resetMap());
    }

    public function testAResetterCanInitializeALaterProxy()
    {
        $target = new ResetRecorder();
        $reflection = new ReflectionClass(ResetRecorder::class);
        $proxy = $reflection->newLazyProxy(static fn () => $target);
        $wake = new class($reflection, $proxy) implements ResetInterface {
            public function __construct(private ReflectionClass $reflection, private object $proxy)
            {
            }

            public function reset(): void
            {
                $this->reflection->initializeLazyObject($this->proxy);
            }
        };

        $container = new ResetSnapshot([$proxy, $wake, $proxy]);
        $container->reset(true);

        self::assertSame([[true]], $target->calls);
        self::assertFalse($reflection->isUninitializedLazyObject($proxy));
    }

    public function testSuspensionKeepsReferencesAndDoesNotRetainAnOldDecision()
    {
        $pause = new class implements ResetInterface {
            public function reset(): void
            {
                Fiber::suspend();
            }
        };
        $old = $entry = new ResetRecorder();
        $replacement = new ResetRecorder();
        $container = new ResetSnapshot([$pause, &$entry]);
        $fiber = new Fiber($container->reset(...));
        $fiber->start(true);
        self::assertTrue($fiber->isSuspended());
        $entry = $replacement;
        $other = new ResetSnapshot([$old]);
        $other->reset();
        $fiber->resume();

        self::assertTrue($fiber->isTerminated());
        self::assertSame([[]], $old->calls);
        self::assertSame([[true]], $replacement->calls);
        self::assertSame([[], [], []], $container->maps());
    }

    public function testDedicatedResetterBypassesCustomLazyChecks()
    {
        $custom = new class extends ResetRecorder implements LazyObjectInterface {
            public array $checks = [];

            public function isLazyObjectInitialized(bool $partial = false): bool
            {
                $this->checks[] = $partial;

                return false;
            }

            public function initializeLazyObject(): object
            {
                throw new LogicException('Unexpected initialization.');
            }

            public function resetLazyObject(): bool
            {
                throw new LogicException('Unexpected lazy reset.');
            }
        };
        $other = new ResetRecorder();
        (new ResetSnapshot([$custom, $other]))->reset(true);
        self::assertSame([true], $custom->checks);
        self::assertSame([], $custom->calls);
        $container = new ResetSnapshot(['services_resetter' => $custom, 'other' => $other]);
        $container->reset(true);

        self::assertSame([true], $custom->checks);
        self::assertSame([[true]], $custom->calls);
        self::assertSame([[true]], $other->calls);
        self::assertSame([[], [], []], $container->maps());
    }

    public function testFailedDedicatedResetterLeavesAnEmptyReusableContainer()
    {
        $failure = new LogicException('dedicated');
        $resetter = new ResetRecorder($failure);
        $ignored = new ResetRecorder();
        $container = new ResetSnapshot(['services_resetter' => $resetter], ['ignored' => $ignored]);
        $container->reset();
        self::assertSame([[], [], []], $container->maps());
        $container->set('services_resetter', $resetter);

        try {
            $container->reset(true);
            self::fail('Shutdown must report the dedicated failure.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame([[], [true]], $resetter->calls);
        self::assertSame([], $ignored->calls);
        self::assertSame([[], [], []], $container->maps());
    }
}

class ResetRecorder implements ShutdownInterface
{
    public array $calls = [];

    public function __construct(private ?Throwable $failure = null)
    {
    }

    public function reset(bool $shutdown = false): void
    {
        $this->calls[] = func_get_args();
        if ($this->failure) {
            throw $this->failure;
        }
    }
}

final class ResetSnapshot extends Container
{
    public function __construct(array $services, array $privates = [])
    {
        parent::__construct();

        $this->services = $services;
        $this->privates = $privates;
        $this->factories['unused'] = static fn () => new stdClass();
    }

    public function maps(): array
    {
        return [$this->services, $this->privates, $this->factories];
    }

    public function resetMap(): WeakMap
    {
        return $this->getResetMap();
    }
}
