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
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\HostRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\ServerBag;

final class MatcherCacheBoundaryTest extends TestCase
{
    public static function providePatterns(): iterable
    {
        yield 'empty' => [''];
        yield 'decimal' => ['12'];
        yield 'leading zero' => ['012'];
        yield 'negative' => ['-45'];
        yield 'negative zero' => ['-0'];
        yield 'binary' => ["\x00\xff"];
        yield 'metacharacters' => ['^a{2,3}\.example$'];
        yield 'long' => [str_repeat('x', 4096)];
    }

    #[DataProvider('providePatterns')]
    public function testFrameStorage(string $source)
    {
        foreach ([true, false] as $host) {
            $frame = '{'.$source.($host ? '}i' : '}sD');
            $expected = strlen($frame) <= 4096 ? [$source => $frame] : [];
            $cache = [];
            $actual = $frame;
            if (extension_loaded('symfony_rust')) {
                $actual = symfony_rust_matcher_cache($source, $host, [&$cache]);
            }
            self::assertSame($frame, $actual);
            self::assertSame(extension_loaded('symfony_rust') ? $expected : [], $cache);
        }
    }

    public function testCacheIsBoundedAndDoesNotMutateCopies()
    {
        $cache = $snapshot = [];
        for ($i = 0; $i <= 64; ++$i) {
            if (64 === $i) {
                $snapshot = $cache;
            }
            if (extension_loaded('symfony_rust')) {
                symfony_rust_matcher_cache('pattern'.$i, false, [&$cache]);
            }
        }
        self::assertCount(extension_loaded('symfony_rust') ? 64 : 0, $snapshot);
        self::assertSame(extension_loaded('symfony_rust') ? ['pattern64' => '{pattern64}sD'] : [], $cache);
    }

    public function testAlternatingRulesUseCurrentSourceAndSubject()
    {
        $request = Request::create('https://Example.test/Example.test');
        $host = new HostRequestMatcher('example');
        $path = new PathRequestMatcher('example');
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($host->matches($request));
            self::assertFalse($path->matches($request));
            self::assertFalse((new HostRequestMatcher('other'))->matches($request));
            self::assertTrue((new PathRequestMatcher('Example'))->matches($request));
        }
        $host->__construct('^other');
        $path->__construct('^/Other');
        self::assertFalse($host->matches($request));
        self::assertFalse($path->matches($request));
        $request->headers->set('Host', 'OTHER.test:8080');
        self::assertTrue($host->matches($request));
        self::assertTrue($path->matches(Request::create('/%4Fther')));
    }

    public function testInvalidPatternWarnsOnEveryUse()
    {
        $matcher = new PathRequestMatcher('[');
        $request = Request::create('/');
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            for ($i = 0; $i < 2; ++$i) {
                self::assertFalse($matcher->matches($request));
                self::assertSame(\PREG_INTERNAL_ERROR, preg_last_error());
            }
        } finally {
            restore_error_handler();
        }
        self::assertCount(2, $warnings);
        self::assertSame($warnings[0], $warnings[1]);
    }

    public function testAttributeMapUsesCurrentValuesAndStringRulesOnly()
    {
        $rules = ["\xff\0" => '^abc$', -42 => '^0$'];
        $values = ["\xff\0" => 'abc', -42 => '0'];
        $request = new Request(attributes: $values);
        $matcher = new AttributesRequestMatcher($rules);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));
        $request->attributes->set('-42', 0);
        self::assertFalse($matcher->matches($request));
        $request->attributes->remove('-42');
        self::assertFalse($matcher->matches($request));
        $request->attributes = new ParameterBag($values);
        self::assertTrue($matcher->matches($request));
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_matcher_attribute_map'));
        $frames = $native ? symfony_rust_matcher_prepare($rules, null, null, null) : [];
        self::assertTrue(!$native || symfony_rust_matcher_attribute_map($frames, $values));
        self::assertSame($native ? ["\xff\0" => '{^abc$}sD', -42 => '{^0$}sD'] : [], $frames);
        $source = '^abc$';
        foreach ([['a' => 42], ['a' => &$source], array_fill(0, 65, 'abc'), [str_repeat('k', 4097) => 'abc'], [str_repeat('z', 4093)]] as $uncacheable) {
            self::assertNull($native ? symfony_rust_matcher_prepare($uncacheable, null, null, null) : null);
        }
    }

    public function testPackedAndSparseKeysAreNotRenumbered()
    {
        $frames = ['{^zero$}sD', '{^one$}sD', '{^two$}sD'];
        $values = ['zero', 'one', 'two'];
        $native = extension_loaded('symfony_rust');
        self::assertTrue(!$native || symfony_rust_matcher_attribute_map($frames, $values));
        unset($frames[1], $values[1]);
        self::assertTrue(!$native || symfony_rust_matcher_attribute_map($frames, $values));
        $frames["\0\xff"] = '{^end$}sD';
        $values["\0\xff"] = 'end';
        self::assertTrue(!$native || symfony_rust_matcher_attribute_map($frames, $values));
        unset($frames[0], $values[2]);
        self::assertFalse($native && symfony_rust_matcher_attribute_map($frames, $values));
        $values[2] = [];
        self::assertFalse($native && symfony_rust_matcher_attribute_map($frames, $values));
    }

    public function testWarmAttributeMatcherStillReadsTheCurrentBagForEachRule()
    {
        $request = new Request(attributes: ['first' => 'one', 'second' => 'two']);
        $matcher = new AttributesRequestMatcher(['first' => 'one', 'second' => 'two']);
        self::assertTrue($matcher->matches($request));
        $request->attributes = new class($request) extends ParameterBag {
            public function __construct(private Request $request)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->request->attributes = new ParameterBag(['second' => 'two']);

                return 'one';
            }
        };
        self::assertTrue($matcher->matches($request));
        self::assertFalse($matcher->matches($request));
    }

    public function testRuleObjectCanChangeTheBagAfterWarmup()
    {
        $request = new Request(attributes: ['first' => 'one', 'second' => 'two']);
        $matcher = new AttributesRequestMatcher(['first' => 'one', 'second' => 'two']);
        self::assertTrue($matcher->matches($request));
        $pattern = new class($request) implements Stringable {
            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->request->attributes->set('second', 'changed');

                return 'one';
            }
        };
        $matcher->__construct(['first' => $pattern, 'second' => 'changed']);
        self::assertTrue($matcher->matches($request));
    }

    public function testFrameCacheDoesNotRetainRequestsOrMatchers()
    {
        $request = Request::create('https://example.test/a');
        $matcher = new HostRequestMatcher('^example');
        $objects = [WeakReference::create($request), WeakReference::create($matcher)];
        self::assertTrue($matcher->matches($request));
        unset($matcher, $request);
        self::assertNull($objects[0]->get());
        self::assertNull($objects[1]->get());
    }

    public static function provideHosts(): iterable
    {
        yield 'lowercase' => ['example.test', 'example.test', true];
        yield 'mixed case' => ['Example.TEST', 'example.test', true];
        yield 'port' => ['ABC.Example:8080', 'abc.example', true];
        yield 'underscore' => ['a_B.test', 'a_b.test', true];
        yield 'padding' => [' example.test:80 ', 'example.test', false];
        yield 'IPv4' => ['192.0.2.1:8080', '192.0.2.1', false];
        yield 'IPv6' => ['[2001:DB8::2]:443', '[2001:db8::2]', false];
        yield 'trailing dot' => ['Example.test.', 'example.test.', false];
        yield 'port zero' => ['Example.test:0', 'example.test', false];
    }

    #[DataProvider('provideHosts')]
    public function testHostNormalization(string $input, string $expected, bool $direct)
    {
        $request = Request::create('https://host.test/foo');
        $request->headers->set('Host', $input);
        self::assertSame($expected, $request->getHost());
        self::assertSame($direct && extension_loaded('symfony_rust') ? $expected : null, extension_loaded('symfony_rust') ? symfony_rust_request_direct_host($input) : null);
    }

    public function testTrustPolicyChangesOnTheSameRequest()
    {
        $request = Request::create('https://site.test/a');
        $matcher = new HostRequestMatcher('^site\.test$');
        self::assertTrue($matcher->matches($request));
        $request->headers->set('X-Forwarded-Host', 'proxy.test');
        $request->headers->set('X-Forwarded-For', '192.0.2.10');
        $mask = Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_FOR;
        $request->server->set(Request::SUB_REQUEST_TRUSTED_HEADER_SET, $mask);
        self::assertFalse($matcher->matches($request));
        self::assertSame('192.0.2.10', $request->getClientIp());
        $request->server->remove(Request::SUB_REQUEST_TRUSTED_HEADER_SET);
        self::assertTrue($matcher->matches($request));
        self::assertSame('127.0.0.1', $request->getClientIp());

        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        $hosts = array_map(static fn ($pattern) => substr($pattern, 1, -2), Request::getTrustedHosts());
        try {
            Request::setTrustedProxies(['127.0.0.1'], $mask);
            self::assertFalse($matcher->matches($request));
            self::assertSame('192.0.2.10', $request->getClientIp());
            Request::setTrustedHosts(['^site\.test$']);
            $this->expectException(SuspiciousOperationException::class);
            $matcher->matches($request);
        } finally {
            Request::setTrustedHosts($hosts);
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public static function provideHostReaders(): iterable
    {
        yield ['getHost'];
        yield ['getSchemeAndHttpHost'];
    }

    #[DataProvider('provideHostReaders')]
    public function testHeaderInitializationCanTightenHostPolicy(string $method)
    {
        $hosts = array_map(static fn ($pattern) => substr($pattern, 1, -2), Request::getTrustedHosts());
        try {
            $request = Request::create('https://untrusted.test');
            $request->headers = (new ReflectionClass(HeaderBag::class))->newLazyGhost(static function (HeaderBag $headers) {
                Request::setTrustedHosts(['^safe\.test$']);
                $headers->__construct(['host' => 'untrusted.test']);
            });
            $this->expectException(SuspiciousOperationException::class);
            $request->$method();
        } finally {
            Request::setTrustedHosts($hosts);
        }
    }

    public function testServerInitializationCanConfigureProxies()
    {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        try {
            $request = Request::create('https://host.test');
            $request->headers->set('X-Forwarded-For', '192.0.2.10');
            $request->server = (new ReflectionClass(ServerBag::class))->newLazyGhost(static function (ServerBag $server) {
                Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
                $server->__construct(['REMOTE_ADDR' => '127.0.0.1']);
            });
            self::assertSame('192.0.2.10', $request->getClientIp());
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public function testEqualRuleValuesWithNewReferencesAreReadLive()
    {
        $request = new Request(attributes: ['first' => 'one', 'second' => 'two']);
        $matcher = new AttributesRequestMatcher(['first' => 'one', 'second' => 'two']);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));
        $second = 'two';
        $matcher->__construct(['first' => 'one', 'second' => &$second]);
        $request->attributes = (new ReflectionClass(ParameterBag::class))->newLazyGhost(static function (ParameterBag $bag) use (&$second) {
            $second = 'changed';
            $bag->__construct(['first' => 'one', 'second' => 'changed']);
        });
        self::assertTrue($matcher->matches($request));
    }

    public function testSingleRuleSnapshotSurvivesReentrantInitialization()
    {
        $request = new Request(attributes: ['key' => 'yes']);
        $matcher = new AttributesRequestMatcher(['key' => '^yes$']);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));
        $request->attributes = (new ReflectionClass(ParameterBag::class))->newLazyGhost(static function (ParameterBag $bag) {
            $other = new AttributesRequestMatcher(['other' => '^no$']);
            self::assertTrue($other->matches(new Request(attributes: ['other' => 'no'])));
            $bag->__construct(['key' => 'yes']);
        });
        self::assertTrue($matcher->matches($request));
        $request->attributes->set('key', ['yes']);
        self::assertFalse($matcher->matches($request));
        $request->attributes->remove('key');
        self::assertFalse($matcher->matches($request));
    }

    public function testWarmSingleRuleCallsTheVirtualGetterOnceAndReleasesTheBag()
    {
        $request = new Request(attributes: ['key' => 'yes']);
        $matcher = new AttributesRequestMatcher(['key' => '^yes$']);
        self::assertTrue($matcher->matches($request));
        self::assertTrue($matcher->matches($request));
        $reads = [];
        $request->attributes = new class($request, $reads) extends ParameterBag {
            public function __construct(private Request $request, private array &$reads)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;
                $this->request->attributes = new ParameterBag(['key' => 'no']);
                $nested = new AttributesRequestMatcher(['other' => 'no']);
                if (!$nested->matches(new Request(attributes: ['other' => 'no']))) {
                    throw new LogicException('Unexpected result of nested match.');
                }

                return 'yes';
            }
        };
        $bag = WeakReference::create($request->attributes);
        self::assertTrue($matcher->matches($request));
        self::assertSame(['key'], $reads);
        self::assertNull($bag->get());
        self::assertFalse($matcher->matches($request));
    }

    public function testCustomHeadersAreReadOnEachMatch()
    {
        $request = Request::create('https://example.test');
        $request->headers = new class extends HeaderBag {
            public int $calls = 0;

            public function get(string $key, ?string $default = null): ?string
            {
                return ++$this->calls % 2 ? 'First.test' : 'Second.test';
            }
        };
        $matcher = new HostRequestMatcher('first');
        self::assertTrue($matcher->matches($request));
        self::assertFalse($matcher->matches($request));
        self::assertSame(2, $request->headers->calls);
    }
}
