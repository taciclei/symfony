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
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IpsRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PortRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\QueryParameterRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\SchemeRequestMatcher;

function matcher_runtime_observe(string $event): void
{
    $GLOBALS['matcher_runtime_events'][] = $event;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_matcher_')) {
            $GLOBALS['matcher_runtime_routes'][substr($frame['function'], strlen('symfony_rust_matcher_'))] = true;
        }
    }
}

class MatcherRuntimeRequest extends Request
{
    public mixed $answer = null;
    public ?Closure $action = null;

    public function getMethod(): string
    {
        matcher_runtime_observe('method');
        ($this->action ?? static fn () => null)();

        return $this->answer;
    }

    public function getScheme(): string
    {
        matcher_runtime_observe('scheme');
        ($this->action ?? static fn () => null)();

        return $this->answer;
    }

    public function getPort(): int|string|null
    {
        matcher_runtime_observe('port');
        ($this->action ?? static fn () => null)();

        return $this->answer;
    }

    public function getClientIp(): ?string
    {
        matcher_runtime_observe('ip');
        ($this->action ?? static fn () => null)();

        return $this->answer;
    }
}

class MatcherRuntimeQueryRequest extends Request
{
    public ?Closure $queryAction = null;
    public InputBag $query {
        get {
            matcher_runtime_observe('query');
            ($this->queryAction ?? static fn () => null)();

            return $this->query;
        }
    }

    public function __construct(array $keys)
    {
        parent::__construct(array_fill_keys($keys, true));
    }
}

final class RequestMatcherRuntimeBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['matcher_runtime_events'] = $GLOBALS['matcher_runtime_routes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['matcher_runtime_events'], $GLOBALS['matcher_runtime_routes']);
    }

    public static function provideMembers(): iterable
    {
        foreach ([[MethodRequestMatcher::class, 'methods', 'GET'], [SchemeRequestMatcher::class, 'schemes', 'https']] as [$class, $field, $needle]) {
            foreach ([[$needle], [strtolower($needle).'x', $needle], [true], [0], [null], ['other']] as $values) {
                yield [$class, $field, $needle, $values, in_array($needle, $values, true)];
            }
        }
    }

    #[DataProvider('provideMembers')]
    public function testMembershipUsesStrictValues(string $class, string $field, string $needle, array $values, bool $expected)
    {
        $matcher = new $class([]);
        (new ReflectionProperty($class, $field))->setValue($matcher, $values);
        $request = new MatcherRuntimeRequest();
        $request->answer = $needle;
        self::assertSame($expected, $matcher->matches($request));
        $this->native('member');
    }

    public static function provideLists(): array
    {
        return [[MethodRequestMatcher::class], [SchemeRequestMatcher::class], [HeaderRequestMatcher::class], [QueryParameterRequestMatcher::class], [IpsRequestMatcher::class]];
    }

    #[DataProvider('provideLists')]
    public function testEmptyRulesAvoidRequestAccess(string $class)
    {
        $request = new MatcherRuntimeRequest();
        $request->action = static fn () => throw new LogicException('request must remain untouched');
        self::assertTrue((new $class([]))->matches($request));
        self::assertSame([], $GLOBALS['matcher_runtime_events']);
    }

    public function testMembershipReadsTheListAfterTheVirtualMethod()
    {
        $matcher = new MethodRequestMatcher('GET');
        $request = new MatcherRuntimeRequest();
        $request->answer = 'POST';
        $request->action = static function () use ($matcher) { (new ReflectionProperty($matcher, 'methods'))->setValue($matcher, ['POST']); };
        self::assertTrue($matcher->matches($request));
        self::assertSame(['method'], $GLOBALS['matcher_runtime_events']);
        $this->native('member');
    }

    public static function providePorts(): array
    {
        return [[80, true], ['80', false], [null, false], [443, false]];
    }

    #[DataProvider('providePorts')]
    public function testPortComparisonRetainsTypes(int|string|null $actual, bool $expected)
    {
        $request = new MatcherRuntimeRequest();
        $request->answer = $actual;
        self::assertSame($expected, (new PortRequestMatcher(80))->matches($request));
        $this->native('port');
    }

    public function testPortReadsTheExpectedValueAfterTheVirtualMethod()
    {
        $matcher = new PortRequestMatcher(80);
        $request = new MatcherRuntimeRequest();
        $request->answer = 443;
        $request->action = static function () use ($matcher) { (new ReflectionProperty($matcher, 'port'))->setValue($matcher, 443); };
        self::assertTrue($matcher->matches($request));
        $this->native('port');
    }

    public function testHeadersKeepTheirSnapshotAndLiveElementReferences()
    {
        $second = 'second';
        $matcher = new HeaderRequestMatcher([]);
        (new ReflectionProperty($matcher, 'headers'))->setValue($matcher, ['first', &$second]);
        $request = new Request();
        $replacement = new class extends HeaderBag {
            public function has(string $key): bool
            {
                matcher_runtime_observe($key);

                return 'changed' === $key;
            }
        };
        $request->headers = new class($request, $replacement, $matcher, $second) extends HeaderBag {
            private mixed $second;

            public function __construct(private Request $request, private HeaderBag $replacement, private HeaderRequestMatcher $matcher, mixed &$second)
            {
                $this->second = &$second;
            }

            public function has(string $key): bool
            {
                matcher_runtime_observe($key);
                $this->second = 'changed';
                (new ReflectionProperty($this->matcher, 'headers'))->setValue($this->matcher, ['replacement']);
                $this->request->headers = $this->replacement;

                return true;
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame(['first', 'changed'], $GLOBALS['matcher_runtime_events']);
        $this->native('headers');
    }

    public function testHeaderFailureDoesNotReadTheNextRule()
    {
        $request = new Request();
        $request->headers = new class extends HeaderBag {
            public function has(string $key): bool
            {
                matcher_runtime_observe($key);

                return false;
            }
        };
        self::assertFalse((new HeaderRequestMatcher(['first', 'second']))->matches($request));
        self::assertSame(['first'], $GLOBALS['matcher_runtime_events']);
        $this->native('headers');
    }

    public static function provideQueryValues(): array
    {
        return [[["a\0\xff", '0'], [0, "a\0\xff"], true], [['absent'], ['present'], false], [[false, null], [''], true], [[1.0], [1], true], [['01'], [1], false], [[true], ['1'], true], [['present', 'absent'], ['present'], false], [['KEY'], ['key'], false], [[1], [1], true], [[\PHP_INT_MAX], [\PHP_INT_MAX], true], [["a\xff"], ["a\xfe"], false], [["a\0"], ['a'], false]];
    }

    #[DataProvider('provideQueryValues')]
    public function testQueryComparisonKeepsPhpStringEquality(array $parameters, array $keys, bool $expected)
    {
        $matcher = new QueryParameterRequestMatcher([]);
        (new ReflectionProperty($matcher, 'parameters'))->setValue($matcher, $parameters);
        $request = new MatcherRuntimeQueryRequest($keys);
        self::assertSame($expected, $matcher->matches($request));
        $this->native('query');
    }

    public function testQueryCapturesParametersBeforeReadingKeys()
    {
        $value = 'before';
        $matcher = new QueryParameterRequestMatcher([]);
        (new ReflectionProperty($matcher, 'parameters'))->setValue($matcher, [&$value]);
        $request = new MatcherRuntimeQueryRequest(['after']);
        $request->queryAction = static function () use ($matcher, &$value) {
            (new ReflectionProperty($matcher, 'parameters'))->setValue($matcher, ['replacement']);
            $value = 'after';
        };
        self::assertTrue($matcher->matches($request));
        $this->native('query');
    }

    public static function provideIps(): array
    {
        return [[null, false], ['127.0.0.1', true], ['192.0.2.1', false]];
    }

    #[DataProvider('provideIps')]
    public function testIpSelectionKeepsNullAndMatchingPolicy(?string $ip, bool $expected)
    {
        $request = new MatcherRuntimeRequest();
        $request->answer = $ip;
        self::assertSame($expected, (new IpsRequestMatcher('127.0.0.1'))->matches($request));
        $this->native('ips');
    }

    public function testIpRulesAreReadAfterTheVirtualMethod()
    {
        $matcher = new IpsRequestMatcher('127.0.0.1');
        $request = new MatcherRuntimeRequest();
        $request->answer = '192.0.2.1';
        $request->action = static function () use ($matcher) { (new ReflectionProperty($matcher, 'ips'))->setValue($matcher, ['192.0.2.1']); };
        self::assertTrue($matcher->matches($request));
        $this->native('ips');
    }

    public function testChainStopsBeforeAdvancingItsGenerator()
    {
        $events = [];
        $source = (static function () use (&$events) {
            try {
                $events[] = 'start';
                yield new class {
                    public function matches(Request $request): bool
                    {
                        matcher_runtime_observe('first');

                        return false;
                    }
                };
                $events[] = 'advanced';
                throw new LogicException('advanced past failure');
            } finally {
                $events[] = 'released';
            }
        })();
        $matcher = new ChainRequestMatcher($source);
        self::assertFalse($matcher->matches(new Request()));
        self::assertSame(['start'], $events);
        unset($source, $matcher);
        self::assertSame(['start', 'released'], $events);
        $this->native('chain');
    }

    public function testChainKeepsArraySnapshotAndElementReferences()
    {
        $second = new class {
            public function matches(Request $request): bool
            {
                throw new LogicException('stale element');
            }
        };
        $replacement = new class {
            public function matches(Request $request): bool
            {
                matcher_runtime_observe('second');

                return true;
            }
        };
        $first = new class($second, $replacement) {
            private mixed $second;

            public function __construct(mixed &$second, private object $replacement)
            {
                $this->second = &$second;
            }

            public function matches(Request $request): bool
            {
                matcher_runtime_observe('first');
                $this->second = $this->replacement;

                return true;
            }
        };
        self::assertTrue((new ChainRequestMatcher([$first, &$second]))->matches(new Request()));
        self::assertSame(['first', 'second'], $GLOBALS['matcher_runtime_events']);
        $this->native('chain');
    }

    public function testChainKeepsIteratorExceptionIdentity()
    {
        $error = new LogicException('iterator failed');
        $source = (static function () use ($error) {
            matcher_runtime_observe('rewind');
            throw $error;
            yield;
        })();
        try {
            (new ChainRequestMatcher($source))->matches(new Request());
            self::fail('Expected iterator failure.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
        }
        $this->native('chain');
    }

    public function testEmptyChainMatches()
    {
        self::assertTrue((new ChainRequestMatcher([]))->matches(new Request()));
    }

    public function testPortComparisonRetainsAReferenceReturnedByTheRequest()
    {
        $request = new class extends Request {
            public int $result = 80;

            public function &getPort(): int|string|null
            {
                matcher_runtime_observe('port');

                return $this->result;
            }
        };
        $matcher = new class($request) extends PortRequestMatcher {
            public function __construct(private Request $request)
            {
                parent::__construct(80);
                Closure::bind(function () { unset($this->port); }, $this, PortRequestMatcher::class)();
            }

            public function __get(string $name): mixed
            {
                $this->request->result = 443;

                return 443;
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertSame(443, $request->result);
        $this->native('port');
    }

    public function testHeadersReadTheRulesAgainAfterTheEmptyGuard()
    {
        $matcher = new class([]) extends HeaderRequestMatcher {
            public int $reads = 0;

            public function __construct(array $headers)
            {
                parent::__construct($headers);
                Closure::bind(function () { unset($this->headers); }, $this, HeaderRequestMatcher::class)();
            }

            public function __get(string $name): mixed
            {
                matcher_runtime_observe('rules');

                return 1 === ++$this->reads ? ['missing'] : [];
            }
        };
        self::assertTrue($matcher->matches(new Request()));
        self::assertSame(2, $matcher->reads);
        $this->native('headers');
    }

    private function native(string $name): void
    {
        self::assertSame(extension_loaded('symfony_rust'), isset($GLOBALS['matcher_runtime_routes'][$name]));
    }
}
