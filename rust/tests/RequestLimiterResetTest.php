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
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;

final class RequestLimiterResetTest extends TestCase
{
    public function testSignatureAndVirtualGetter(): void
    {
        $method = new ReflectionMethod(AbstractRequestRateLimiter::class, 'reset');
        self::assertTrue($method->isPublic());
        self::assertFalse($method->isStatic());
        self::assertFalse($method->isFinal());
        self::assertSame(AbstractRequestRateLimiter::class, $method->getDeclaringClass()->getName());
        self::assertSame('void', (string) $method->getReturnType());
        self::assertSame(1, $method->getNumberOfRequiredParameters());
        self::assertSame('request', $method->getParameters()[0]->getName());
        self::assertSame(Request::class, (string) $method->getParameters()[0]->getType());
        $chain = $this->chain([]);
        $request = new class extends Request {};
        $chain->reset(request: $request);
        $chain->reset($request, 'extra');
        self::assertSame([$request, $request], $chain->reads);
    }

    public function testInvalidRequestStopsBeforeGetter(): void
    {
        $chain = $this->chain([]);
        foreach ([null, new stdClass(), false] as $request) {
            try {
                $chain->reset($request);
                self::fail('Expected a type error.');
            } catch (TypeError $error) {
                self::assertStringContainsString('::reset(): Argument #1 ($request) must be of type '.Request::class, $error->getMessage());
            }
        }
        try {
            $chain->reset();
            self::fail('Expected a missing argument error.');
        } catch (ArgumentCountError) {
            self::assertSame([], $chain->reads);
        }
    }

    public function testDuplicateObjectsAndHolesKeepInsertionOrder(): void
    {
        $log = [];
        $a = $this->record($log, 'a');
        $b = $this->record($log, 'b');
        $values = [$a, $b, $a, $b];
        unset($values[1]);
        $chain = $this->chain($values);
        $chain->reset($request = new Request());
        $chain->sources = ['right' => $b, 9 => $a, 2 => $b, 'left' => $a];
        unset($chain->sources[9]);
        $chain->reset($request);
        self::assertSame(['a', 'a', 'b', 'b', 'b', 'a'], $log);
    }

    public function testCallbackReplacesListAndRebindsNextReference(): void
    {
        $log = [];
        $next = $this->record($log, 'stale');
        $replacement = $this->record($log, 'updated');
        $chain = new class extends AbstractRequestRateLimiter {
            public array $sources;

            protected function &getLimiters(Request $request): array
            {
                return $this->sources;
            }
        };
        $first = $this->source(static function () use ($chain, &$next, $replacement, &$log): void {
            $log[] = 'first';
            $chain->sources = [];
            $next = $replacement;
        });
        $chain->sources = [$first, &$next, $this->record($log, 'tail')];
        $chain->reset($request = new Request());
        $chain->reset($request);
        self::assertSame(['first', 'updated', 'tail'], $log);
        self::assertSame([], $chain->sources);
    }

    public function testExceptionStopsOnceAndTheSameChainCanRecover(): void
    {
        $log = [];
        $failure = new LogicException('Reset failed.');
        $first = $this->record($log, 'first');
        $last = $this->record($log, 'last');
        $throw = $this->source(static fn () => throw $failure);
        $chain = $this->chain([$first, $throw, $last]);
        try {
            $chain->reset($request = new Request());
            self::fail('Expected the original exception.');
        } catch (LogicException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame(['first'], $log);
        $chain->sources = [$last];
        $chain->reset($request);
        self::assertSame(['first', 'last'], $log);
    }

    public function testGetterFailureAndNestedCalls(): void
    {
        $log = [];
        $inner = $this->chain([$this->record($log, 'nested')]);
        $outer = new class($inner) extends AbstractRequestRateLimiter {
            public int $calls = 0;

            public function __construct(private AbstractRequestRateLimiter $inner)
            {
            }

            protected function getLimiters(Request $request): array
            {
                $this->inner->reset($request);
                if (1 === ++$this->calls) {
                    throw new RuntimeException('Getter failed.');
                }

                return [];
            }
        };
        try {
            $outer->reset($request = new Request());
            self::fail('Expected the getter to throw.');
        } catch (RuntimeException $error) {
            self::assertSame('Getter failed.', $error->getMessage());
        }
        $outer->reset($request);
        self::assertSame(2, $outer->calls);
        self::assertSame(['nested', 'nested'], $log);
    }

    public function testSuspendedResetRetainsOnlyItsSnapshot(): void
    {
        $log = [];
        $end = $this->record($log, 'end');
        $weak = WeakReference::create($end);
        $chain = $this->chain([$this->source(static fn () => Fiber::suspend('pause')), $end]);
        unset($end);
        $fiber = new Fiber(static fn () => $chain->reset(new Request()));
        self::assertSame('pause', $fiber->start());
        $chain->sources = [$this->record($log, 'next')];
        $chain->reset(new Request());
        self::assertNotNull($weak->get());
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        self::assertSame(['next', 'end'], $log);
        self::assertNull($weak->get());
    }

    public function testMagicMethodsAndOptionalArguments(): void
    {
        $log = [];
        $magic = new class($log) {
            public function __construct(private array &$log)
            {
            }

            public function __call(string $name, array $args): void
            {
                $this->log[] = [$name, $args];
            }
        };
        $optional = new class($log) {
            public function __construct(private array &$log)
            {
            }

            public function reset(int $count = 42): void
            {
                $this->log[] = $count;
            }
        };
        $this->chain([$magic, $optional, $magic, $optional])->reset(new Request());
        self::assertSame([['reset', []], 42, ['reset', []], 42], $log);
    }

    public function testInvalidEntryIsDiagnosedOnlyWhenReached(): void
    {
        $log = [];
        $before = $this->record($log, 'before');
        $after = $this->record($log, 'after');
        foreach ([null, new stdClass(), new class {
            public function reset(int $n): void
            {
            }
        }] as $invalid) {
            $log = [];
            try {
                $this->chain([$before, $invalid, $after])->reset(new Request());
                self::fail('Expected an invalid method call.');
            } catch (Error $error) {
                self::assertStringContainsString('reset()', $error->getMessage());
            }
            self::assertSame(['before'], $log);
        }
    }

    public function testCallbackReturnIsReleasedBeforeTheNextReceiver(): void
    {
        $log = [];
        $source = new class($log) {
            public function __construct(private array &$log)
            {
            }

            public function reset(): object
            {
                $this->log[] = 'invoke';

                return new class($this->log) {
                    public function __construct(private array &$log)
                    {
                    }

                    public function __destruct()
                    {
                        $this->log[] = 'release';
                    }
                };
            }
        };
        $this->chain([$source, $source])->reset(new Request());
        self::assertSame(['invoke', 'release', 'invoke', 'release'], $log);
    }

    private function record(array &$log, string $value): object
    {
        return $this->source(static function () use (&$log, $value): void {
            $log[] = $value;
        });
    }

    private function source(Closure $callback): object
    {
        return new class($callback) {
            public function __construct(private Closure $callback)
            {
            }

            public function reset(): void
            {
                ($this->callback)();
            }
        };
    }

    private function chain(array $sources): AbstractRequestRateLimiter
    {
        return new class($sources) extends AbstractRequestRateLimiter {
            public array $reads = [];

            public function __construct(public array $sources)
            {
            }

            protected function getLimiters(Request $request): array
            {
                $this->reads[] = $request;

                return $this->sources;
            }
        };
    }
}
