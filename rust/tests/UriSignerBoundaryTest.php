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
use Symfony\Component\HttpFoundation\Exception\ExpiredSignedUriException;
use Symfony\Component\HttpFoundation\Exception\LogicException as UriConflict;
use Symfony\Component\HttpFoundation\Exception\UnsignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;
use Symfony\Component\HttpFoundation\UriSigner;

final class UriBoundaryClock implements ClockInterface
{
    public array $reads = [];

    public function __construct(public int $timestamp = 100)
    {
    }

    public function now(): DateTimeImmutable
    {
        $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        $this->reads[] = array_values(array_intersect($frames, ['symfony_rust_uri_sign', 'symfony_rust_uri_verify']));

        return DateTimeImmutable::createFromTimestamp($this->timestamp);
    }
}

final class UriSignerBoundaryTest extends TestCase
{
    public static function provideCanonicalUris(): iterable
    {
        yield 'empty' => ['', '', '', ''];
        yield 'path' => ['/a%2fb+0', '/a%2fb+0', '', ''];
        yield 'user and password' => ['https://u:0@host:0/0#0', 'https://u:0@host:0/0', '', '#0'];
        yield 'empty user' => ['http://:pw@host/', 'http://:pw@host/', '', ''];
        yield 'empty password' => ['//u:@host', '//u:@host', '', ''];
        yield 'empty fragment' => ['/p#', '/p', '', '#'];
        yield 'network path' => ['//example.org?z=2&a=1', '//example.org', '&a=1&z=2', ''];
        yield 'IPv6' => ['https://[::1]:8443/x?', 'https://[::1]:8443/x', '', ''];
        yield 'nested order' => ['/x?z[]=2&z[]=1&a[b]=c', '/x', '&a%5Bb%5D=c&z%5B0%5D=2&z%5B1%5D=1', ''];
        yield 'query normalization' => ['/?z=last&x.y=a%20b&z=final&y=%2B#f?x', '/', '&x_y=a+b&y=%2B&z=final', '#f?x'];
        yield 'binary' => ["/\xFF?raw=%FF%00#\xFE", "/\xFF", '&raw=%FF%00', "#\xFE"];
        yield 'relative' => ['../a?x#0', '../a', '&x=', '#0'];
        yield 'encoded separator' => ['/?zz=%26%3D%23', '/', '&zz=%26%3D%23', ''];
    }

    #[DataProvider('provideCanonicalUris')]
    public function testCanonicalBytesAndVersionBinding(string $uri, string $prefix, string $query, string $suffix)
    {
        $key = "k\0\xFF";
        $version = "v\0\xFF";
        $signer = new UriSigner($key, clock: new UriBoundaryClock());
        $canonical = $prefix.'?_expiration=101'.$query.$suffix;
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $canonical."\0".$version, $key, true)), '+/', '-_'), '=');
        $signed = $signer->sign($uri, 101, $version);
        self::assertSame($prefix.'?_expiration=101&_hash='.$expected.$query.$suffix, $signed);
        self::assertTrue($signer->check($signed, $version));
        self::assertFalse($signer->check($signed));
        self::assertFalse($signer->check($signed, 'v'));
    }

    public function testEmptyVersionDiffersFromNoVersion()
    {
        $signer = new UriSigner('0', clock: new UriBoundaryClock());
        $plain = $signer->sign('/', 101);
        $versioned = $signer->sign('/', 101, '');
        self::assertNotSame($plain, $versioned);
        self::assertTrue($signer->check($versioned, ''));
        self::assertFalse($signer->check($plain, ''));
        self::assertFalse($signer->check($versioned));
    }

    public function testLexicalKeysAndCustomParameterNames()
    {
        $signer = new UriSigner('secret', 'h', 'exp', new UriBoundaryClock());
        $uri = $signer->sign('/p?2=two&10=ten&01=one', 120);
        self::assertStringStartsWith('/p?01=one&10=ten&2=two&exp=120&h=', $uri);
        self::assertTrue($signer->check($uri));
        self::assertFalse($signer->check(str_replace('ten', 'TEN', $uri)));
    }

    public static function provideConflicts(): iterable
    {
        yield 'both' => ['_expiration=4&_hash=2', '_hash'];
        yield 'array' => ['_hash[]=1', '_hash'];
        yield 'encoded' => ['%5Fexpiration=', '_expiration'];
        yield 'zero' => ['_hash=0', '_hash'];
    }

    #[DataProvider('provideConflicts')]
    public function testReservedNamesPrecedeTheClock(string $query, string $name)
    {
        $signer = new UriSigner('secret', clock: $clock = new UriBoundaryClock(), defaultExpiration: 1);
        try {
            $signer->sign('/?'.$query);
            self::fail('Expected a reserved query parameter.');
        } catch (UriConflict $e) {
            self::assertSame('URI query parameter conflict: parameter name "'.$name.'" is reserved.', $e->getMessage());
        }
        self::assertSame([], $clock->reads);
    }

    public static function provideFailures(): iterable
    {
        yield 'missing' => ['/foo', UnsignedUriException::class];
        yield 'empty' => ['/?_hash=', UnsignedUriException::class];
        yield 'array' => ['/?_hash[]=bad', UnsignedUriException::class];
        yield 'associative' => ['/?_hash[x]=bad', UnsignedUriException::class];
        yield 'zero' => ['/?_hash=0', UnverifiedSignedUriException::class];
        yield 'invalid before expiration' => ['/?_hash=bad&_expiration=0', UnverifiedSignedUriException::class];
        yield 'only padding' => ['/?_hash====', UnverifiedSignedUriException::class];
        yield 'invalid URL' => ['http://host:99999/', UnsignedUriException::class];
    }

    #[DataProvider('provideFailures')]
    public function testRejectedUrisDoNotReadTheClock(string $uri, string $expected)
    {
        $signer = new UriSigner(['new', 'old'], clock: $clock = new UriBoundaryClock());
        self::assertFalse($signer->check($uri));
        try {
            $signer->verify($uri);
            self::fail('Expected a verification failure.');
        } catch (Throwable $e) {
            self::assertSame($expected, $e::class);
        }
        self::assertSame([], $clock->reads);
    }

    public function testRotatedSecretAndExactExpiration()
    {
        $clock = new UriBoundaryClock();
        $old = new UriSigner('old', clock: $clock, defaultExpiration: 2);
        $signer = new UriSigner(['primary' => 'new', 'secondary' => 'old'], clock: $clock);
        $uri = $old->sign('/p#f', null, 'v');
        self::assertTrue($signer->check($uri, 'v'));
        $clock->timestamp = 102;
        try {
            $signer->verify($uri, 'v');
            self::fail('The signature must expire at the exact deadline.');
        } catch (ExpiredSignedUriException) {
            self::assertFalse($signer->check($uri, 'v'));
        }
        $routes = extension_loaded('symfony_rust') ? [['symfony_rust_uri_sign'], ['symfony_rust_uri_verify'], ['symfony_rust_uri_verify'], ['symfony_rust_uri_verify']] : [[], [], [], []];
        self::assertSame($routes, $clock->reads);
    }

    public function testSecretListKeepsReferencesAndStopsOnSuccess()
    {
        $secret = 'before';
        $clock = new UriBoundaryClock();
        $signer = new UriSigner([&$secret, new stdClass()], clock: $clock);
        $secret = 'after';
        $signed = (new UriSigner('after'))->sign('/x', 101);
        self::assertSame($signed, $signer->sign('/x', 101));
        self::assertTrue($signer->check($signed));
        $this->expectException(TypeError::class);
        $signer->check($signed, 'different');
    }

    public static function provideExpiration(): iterable
    {
        yield 'epoch' => [0, '0', false];
        yield 'negative' => [-1, '-1', false];
        yield 'instant' => [new DateTimeImmutable('@100'), '100', false];
        yield 'mutable date' => [new DateTime('@101'), '101', true];
        yield 'interval' => [new DateInterval('PT1S'), '101', true];
        yield 'integer limit' => [\PHP_INT_MAX, (string) \PHP_INT_MAX, true];
    }

    #[DataProvider('provideExpiration')]
    public function testExpirationInputs($expiration, string $seconds, bool $valid)
    {
        $signer = new UriSigner('s', clock: new UriBoundaryClock(), defaultExpiration: 60);
        $uri = $signer->sign('/', $expiration);
        self::assertStringStartsWith('/?_expiration='.$seconds.'&_hash=', $uri);
        self::assertSame($valid, $signer->check($uri));
    }

    public function testRequestUsesRawQueryAndVirtualGetters()
    {
        $signer = new UriSigner('key', clock: new UriBoundaryClock());
        $uri = $signer->sign('https://host/base/path?a=1', 101);
        $request = new class extends Request {
            public array $reads = [];
            public string $host = 'before';

            public function &getSchemeAndHttpHost(): string
            {
                $this->reads[] = in_array('symfony_rust_uri_request', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                return $this->host;
            }

            public function getBaseUrl(): string
            {
                $this->host = 'https://host';

                return '/base';
            }

            public function getPathInfo(): string
            {
                $this->host = 'after';

                return '/path';
            }
        };
        $request->server = new ServerBag(['QUERY_STRING' => parse_url($uri, \PHP_URL_QUERY)]);
        self::assertTrue($signer->checkRequest($request));
        $signer->verify($request);
        self::assertSame(array_fill(0, 2, extension_loaded('symfony_rust')), $request->reads);
    }

    public function testEmptySecretsAreRejectedAfterPublication()
    {
        $signer = new UriSigner('key');
        $property = new ReflectionProperty(UriSigner::class, 'secrets');
        foreach ([[], ['a', ''], ['0', '']] as $invalid) {
            try {
                $signer->__construct($invalid);
                self::fail('An empty secret must be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('A non-empty secret is required.', $e->getMessage());
            }
            self::assertSame($invalid, $property->getValue($signer));
        }
    }

    public function testVerificationReleasesTheSignerAndClock()
    {
        foreach (['first', 'second'] as $key) {
            $signer = new UriSigner($key, clock: $clock = new UriBoundaryClock());
            $weakClock = WeakReference::create($clock);
            $weakSigner = WeakReference::create($signer);
            $uri = $signer->sign('/p', 101);
            self::assertTrue($signer->check($uri));
            self::assertFalse($signer->check($uri, 'other'));
            unset($signer, $clock);
            self::assertNull($weakSigner->get());
            self::assertNull($weakClock->get());
        }
    }

    public function testFailedSecretConversionReleasesTheCandidate()
    {
        $failure = new LogicException('Secret conversion failed.');
        $key = new class($failure) implements Stringable {
            public function __construct(private Throwable $failure)
            {
            }

            public function __toString(): string
            {
                throw $this->failure;
            }
        };
        $weak = WeakReference::create($key);
        $signer = new UriSigner(['other', $key], clock: new UriBoundaryClock());
        $uri = (new UriSigner('valid'))->sign('/p', 101);
        try {
            $signer->check($uri);
            self::fail('Expected a failed conversion.');
        } catch (LogicException $caught) {
            self::assertSame($failure, $caught);
        }
        unset($signer, $key);
        self::assertNull($weak->get());
    }

    public function testLegacyPaddingAndBothBase64Alphabets()
    {
        $signer = new UriSigner('foobar');
        $digest = 'rIOcC/F3DoEGo/vnESjSp7uU9zA9S/+OLhxgMexoPUM';
        foreach ([$digest, strtr($digest, '+/', '-_')] as $value) {
            foreach (['', '=', '==='] as $padding) {
                self::assertTrue($signer->check('http://example.com/foo?_hash='.rawurlencode($value.$padding).'&baz=bay&foo=bar'));
            }
        }
    }

    public function testMalformedUriKeepsTheTypedBuildError()
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('UriSigner::buildUrl(): Argument #1 ($url) must be of type array, false given');
        (new UriSigner('secret'))->sign('http://host:99999/', 123);
    }

    public function testMissingOrEmptyQueryDoesNotAddAQuestionMark()
    {
        $normalize = new ReflectionMethod(UriSigner::class, 'normalize');
        $request = Request::create('https://host/path');
        foreach ([null, '', '0', 0, false] as $empty) {
            $request->server->set('QUERY_STRING', $empty);
            self::assertSame('https://host/path', $normalize->invoke(null, $request));
        }
    }
}
