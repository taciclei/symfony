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
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RequestStackBoundaryTest extends TestCase
{
    public function testConstructorUsesVirtualPushAndLiveLaterReferences()
    {
        $first = new Request();
        $later = new Request();
        $replacement = new Request();
        $stack = new class($later, $replacement) extends RequestStack {
            public array $calls = [];

            public function __construct(public Request &$later, public Request $replacement)
            {
            }

            public function push(Request $request): void
            {
                $this->calls[] = [$request, in_array('symfony_rust_stack_initialize', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->later = $this->replacement;
                parent::push($request);
            }
        };
        (new ReflectionMethod(RequestStack::class, '__construct'))->invoke($stack, ['first' => $first, 99 => &$later]);
        self::assertSame([[$first, extension_loaded('symfony_rust')], [$replacement, extension_loaded('symfony_rust')]], $stack->calls);
        self::assertSame($first, $stack->getMainRequest());
        self::assertSame($replacement, $stack->getCurrentRequest());
        $later = new Request();
        self::assertSame($replacement, $stack->getCurrentRequest());
    }

    public function testRepeatedConstructionAppendsAndKeepsPartialWritesOnInvalidEntry()
    {
        $first = new Request();
        $second = new Request();
        $last = new Request();
        $stack = new RequestStack([$first]);
        try {
            $stack->__construct([$second, [], $last]);
            self::fail('The invalid request must be rejected.');
        } catch (TypeError $error) {
            self::assertStringContainsString('RequestStack::push(): Argument #1 ($request) must be of type Symfony\\Component\\HttpFoundation\\Request, array given', $error->getMessage());
        }
        self::assertSame($second, $stack->pop());
        self::assertSame($first, $stack->pop());
        self::assertNull($stack->pop());
    }

    public function testConstructorStopsAfterVirtualPushThrows()
    {
        $first = new Request();
        $second = new Request();
        $last = new Request();
        $stack = new class extends RequestStack {
            public int $calls = 0;

            public function push(Request $request): void
            {
                parent::push($request);
                if (2 === ++$this->calls) {
                    throw new RuntimeException('Push failed.');
                }
            }
        };
        try {
            $stack->__construct([$first, $second, $last]);
            self::fail('Push must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Push failed.', $error->getMessage());
        }
        self::assertSame(2, $stack->calls);
        self::assertSame($second, $stack->getCurrentRequest());
        self::assertSame($first, $stack->getParentRequest());
    }

    public function testSessionKeepsCapturedRequestAcrossReentrantStackChanges()
    {
        $session = new Session(new MockArraySessionStorage());
        $replacement = new Request();
        $stack = new class extends RequestStack {
            public function getCurrentRequest(): ?Request
            {
                throw new LogicException('The virtual getter must not run.');
            }

            public function getMainRequest(): ?Request
            {
                throw new LogicException('The virtual getter must not run.');
            }
        };
        $request = new class($stack, $replacement, $session) extends Request {
            public array $calls = [];

            public function __construct(public RequestStack $stack, public Request $replacement, public SessionInterface $selected)
            {
                parent::__construct();
            }

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                $this->calls[] = ['has', func_num_args(), in_array('symfony_rust_stack_session', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                $this->stack->pop();
                $this->stack->push($this->replacement);

                return true;
            }

            public function getSession(): SessionInterface
            {
                $this->calls[] = ['get'];

                return $this->selected;
            }
        };
        $stack->push($request);
        self::assertSame($session, $stack->getSession());
        self::assertSame([['has', 0, extension_loaded('symfony_rust')], ['get']], $request->calls);
        self::assertSame($replacement, $stack->pop());
    }

    public function testMissingSessionDoesNotCallTheGetter()
    {
        $request = new class extends Request {
            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                return false;
            }

            public function getSession(): SessionInterface
            {
                throw new LogicException('The getter must not run.');
            }
        };
        $stack = new RequestStack([$request]);
        try {
            $stack->getSession();
            self::fail('The session must be missing.');
        } catch (SessionNotFoundException $error) {
            self::assertSame('There is currently no session available.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_stack_session', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame($request, $stack->getCurrentRequest());
    }

    #[DataProvider('provideSessionFailureStage')]
    public function testSessionFailureReleasesPoppedRequestWithExceptionArgumentsVisible(string $stage)
    {
        $stack = new RequestStack();
        $request = new class($stack, $stage) extends Request {
            public function __construct(public RequestStack $stack, public string $stage)
            {
                parent::__construct();
            }

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                if ('has' === $this->stage) {
                    $this->stack->pop();
                    throw new RuntimeException('Session probe failed.');
                }

                return true;
            }

            public function getSession(): SessionInterface
            {
                $this->stack->pop();
                throw new RuntimeException('Session probe failed.');
            }
        };
        $weak = WeakReference::create($request);
        $stack->push($request);
        unset($request);
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $stack->getSession();
                self::fail('The probe must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Session probe failed.', $error->getMessage());
                self::assertNull($stack->getCurrentRequest());
                self::assertNull($weak->get());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }

    public static function provideSessionFailureStage(): array
    {
        return [['has'], ['get']];
    }

    public function testCountTemporaryIsReleasedBeforeTheIndexedPropertyRead()
    {
        $selected = new Request();
        $stack = new class($selected) extends RequestStack {
            public int $reads = 0;
            public bool $released = false;
            public bool $native = false;

            public function __construct(public Request $selected)
            {
                Closure::bind(function () { unset($this->requests); }, $this, RequestStack::class)();
            }

            public function __get(string $name): array
            {
                if (++$this->reads > 1) {
                    return $this->released ? [$this->selected] : [];
                }

                return [new class($this) extends Request {
                    public function __construct(public RequestStack $stack)
                    {
                        parent::__construct();
                    }

                    public function __destruct()
                    {
                        $this->stack->released = true;
                        $this->stack->native = in_array('symfony_rust_stack_offset', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
                    }
                }];
            }
        };
        self::assertSame($selected, $stack->getCurrentRequest());
        self::assertSame(2, $stack->reads);
        self::assertSame(extension_loaded('symfony_rust'), $stack->native);
    }

    public function testLazySessionIsCreatedOnceThroughTheCapturedRequest()
    {
        $session = new Session(new MockArraySessionStorage());
        $calls = 0;
        $request = new Request();
        $request->setSessionFactory(static function () use ($session, &$calls) {
            ++$calls;

            return $session;
        });
        $stack = new RequestStack([$request]);
        self::assertSame($session, $stack->getSession());
        self::assertSame($session, $stack->getSession());
        self::assertSame(1, $calls);
    }

    public function testCloningAndPoppingPreserveIdentityAndArrayIndependence()
    {
        $first = new Request();
        $second = new Request();
        $third = new Request();
        $stack = new RequestStack([$first, $second]);
        $clone = clone $stack;
        self::assertSame($second, $clone->pop());
        $clone->push($third);
        self::assertSame($first, $clone->getMainRequest());
        self::assertSame($third, $clone->getCurrentRequest());
        self::assertSame($second, $stack->getCurrentRequest());
        self::assertSame($first, $stack->getParentRequest());
    }

    public function testLookupUsesCountOffsetsInsteadOfLastInsertedKeys()
    {
        $first = new Request();
        $second = new Request();
        $last = new Request();
        $stack = new RequestStack();
        (new ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [0 => $first, 2 => $second, 9 => $last]);
        self::assertSame($second, $stack->getCurrentRequest());
        self::assertNull($stack->getParentRequest());
        self::assertSame($first, $stack->getMainRequest());
        self::assertSame($last, $stack->pop());
        self::assertNull($stack->getCurrentRequest());
    }

    public function testRequestCyclesRemainVisibleToGarbageCollection()
    {
        $stack = new RequestStack();
        $request = new Request();
        $request->attributes->set('stack', $stack);
        $stack->push($request);
        $weakStack = WeakReference::create($stack);
        $weakRequest = WeakReference::create($request);
        unset($stack, $request);
        gc_collect_cycles();
        self::assertNull($weakStack->get());
        self::assertNull($weakRequest->get());
    }
}
