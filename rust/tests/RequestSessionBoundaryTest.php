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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class RequestSessionBoundaryTest extends TestCase
{
    public function testFactoryResultIsReturnedEvenWhenSetterStoresAnotherSession()
    {
        $session = new Session(new MockArraySessionStorage());
        $stored = new Session(new MockArraySessionStorage());
        $request = new class($stored) extends Request {
            public array $frames = [];
            public array $arguments = [];

            public function __construct(private SessionInterface $stored)
            {
                parent::__construct();
            }

            public function setSession(SessionInterface $session): void
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments[] = $session;
                parent::setSession($this->stored);
            }
        };
        $calls = 0;
        $request->setSessionFactory(static function &() use (&$session, &$calls) {
            ++$calls;

            return $session;
        });
        self::assertSame($session, $request->getSession());
        self::assertSame([$session], $request->arguments);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_session', $request->frames, true));
        self::assertSame($stored, $request->getSession());
        self::assertSame(1, $calls);
    }

    public function testAbsentSessionKeepsException()
    {
        $this->expectException(SessionNotFoundException::class);
        $this->expectExceptionMessage('Session has not been set.');
        (new Request())->getSession();
    }

    #[DataProvider('provideInvalidFactoryResults')]
    public function testInvalidFactoryResultReachesOriginalSetterTypeCheck(mixed $value)
    {
        $request = new Request();
        $request->setSessionFactory(static fn () => $value);
        try {
            $request->getSession();
            self::fail('The setter must reject the factory result.');
        } catch (TypeError $error) {
            self::assertStringContainsString('Request::setSession(): Argument #1 ($session) must be of type', $error->getMessage());
        }
        self::assertTrue($request->hasSession());
        self::assertFalse($request->hasSession(true));
    }

    public static function provideInvalidFactoryResults(): array
    {
        return [[null], [false], [new stdClass()]];
    }

    public function testFactoryFailurePreservesExceptionAndRetry()
    {
        $request = new Request();
        $failure = new RuntimeException('Factory failed.');
        $session = new Session(new MockArraySessionStorage());
        $calls = 0;
        $request->setSessionFactory(static function () use (&$calls, $failure, $session) { if (1 === ++$calls) { throw $failure; }

return $session; });
        try {
            $request->getSession();
            self::fail('The first factory call must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse($request->hasSession(true));
        self::assertSame($session, $request->getSession());
        self::assertSame(2, $calls);
    }

    public function testFactoryIsReleasedBeforeCallingSetter()
    {
        $seen = [];
        $request = new class($seen) extends Request {
            public function __construct(private array &$seen)
            {
                parent::__construct();
            }

            public function setSession(SessionInterface $session): void
            {
                $this->seen[] = 'set';
                parent::setSession($session);
            }
        };
        $request->setSessionFactory(new class($request, $seen) {
            public function __construct(private Request $request, private array &$seen)
            {
            }

            public function __invoke(): SessionInterface
            {
                (new ReflectionProperty(Request::class, 'session'))->setValue($this->request, null);

                return new Session(new MockArraySessionStorage());
            }

            public function __destruct()
            {
                $this->seen[] = 'release';
            }
        });
        self::assertInstanceOf(SessionInterface::class, $request->getSession());
        self::assertSame(['release', 'set'], $seen);
    }

    public function testPresenceReadsHookAgainOnlyWhenInitializationIsRequired()
    {
        $request = new class extends Request {
            public int $reads = 0;
            public array $frames = [];
            protected SessionInterface|Closure|null $session = null {
                get {
                    ++$this->reads;
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return 1 === $this->reads ? static fn () => null : new Session(new MockArraySessionStorage());
                }
            }
        };
        self::assertTrue($request->hasSession(true));
        self::assertSame(2, $request->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_has_session', $request->frames, true));
        $request->reads = 0;
        self::assertTrue($request->hasSession());
        self::assertSame(1, $request->reads);
    }

    #[DataProvider('providePreviousSessionChecks')]
    public function testPreviousSessionShortCircuitsBeforeInitializingFactory(bool $present, int $count, array $expected)
    {
        $calls = [];
        $request = new class($present, $calls, $count) extends Request {
            public array $frames = [];

            public InputBag $cookies {
                get {
                    $this->calls[] = 'cookies';

                    return $this->cookies;
                }
            }

            public function __construct(private bool $present, private array &$calls, int $count)
            {
                parent::__construct(cookies: $count ? ['MOCKSESSID' => 'id'] : []);
            }

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                $this->calls[] = ['hasSession', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->present;
            }

            public function getSession(): SessionInterface
            {
                $this->calls[] = 'session';

                return new Session(new MockArraySessionStorage());
            }
        };
        self::assertSame($present && 0 !== $count, $request->hasPreviousSession());
        self::assertSame($expected, $calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_previous_session', $request->frames, true));
    }

    public static function providePreviousSessionChecks(): array
    {
        return [[false, 1, [['hasSession', []]]], [true, 0, [['hasSession', []], 'cookies']], [true, 1, [['hasSession', []], 'cookies', 'cookies', 'session']]];
    }

    public function testPreviousSessionRetainsCookieReceiverAcrossSessionLookup()
    {
        $request = new class([], [], [], ['MOCKSESSID' => 'yes']) extends Request {
            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                return true;
            }

            public function getSession(): SessionInterface
            {
                (new ReflectionProperty(Request::class, 'cookies'))->setRawValue($this, new InputBag());

                return new Session(new MockArraySessionStorage());
            }
        };
        self::assertTrue($request->hasPreviousSession());
        self::assertCount(0, $request->cookies);
    }

    public function testSessionNameReferenceSurvivesTemporarySessionDestruction()
    {
        $name = 'before';
        $request = new class($name) extends Request {
            public function __construct(private string &$name)
            {
                parent::__construct(cookies: ['after' => 'id']);
            }

            public function hasSession(bool $skipIfUninitialized = false): bool
            {
                return true;
            }

            public function getSession(): SessionInterface
            {
                return new class($this->name) extends Session {
                    public function __construct(private string &$name)
                    {
                        parent::__construct(new MockArraySessionStorage());
                    }

                    public function &getName(): string
                    {
                        return $this->name;
                    }

                    public function __destruct()
                    {
                        $this->name = 'after';
                    }
                };
            }
        };
        self::assertTrue($request->hasPreviousSession());
        self::assertSame('after', $name);
    }
}
