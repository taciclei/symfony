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
use Symfony\Component\HttpFoundation\UriSigner;

final class UriCanonicalTest extends TestCase
{
    private const KEY = "k\0\xff";
    private const VERSION = "v\0\xfe";

    private static function signature(string $uri): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $uri."\0".self::VERSION, self::KEY, true)), '+/', '-_'), '=');
    }

    private static function signer(string $hash = 'h', string $expiry = 'e'): UriSigner
    {
        $signer = new UriSigner(self::KEY, $hash, $expiry);
        // Exercise the same call sites both before and after function resolution.
        $signer->verify($signer->sign('/warm?x=1', \PHP_INT_MAX, self::VERSION), self::VERSION);

        return $signer;
    }

    public static function provideQueries(): iterable
    {
        yield 'first' => ['a', 'z', 'b=1', 'b=1&z=120', 'a={signature}&b=1&z=120'];
        yield 'last' => ['z', 'a', 'b=1', 'a=120&b=1', 'a=120&b=1&z={signature}'];
        yield 'between' => ['h', 'e', 'z=2&a=1', 'a=1&e=120&z=2', 'a=1&e=120&h={signature}&z=2'];
        yield 'duplicates and encoded delimiters' => ['h', 'e', 'x=0&x=%3D%26%2b+%7e%00%ff', 'e=120&x=%3D%26%2B+%7E%00%FF', 'e=120&h={signature}&x=%3D%26%2B+%7E%00%FF'];
        yield 'case and byte order' => ['h', 'e', '%FF=&Z=z&z=Z', 'Z=z&e=120&z=Z&%FF=', 'Z=z&e=120&h={signature}&z=Z&%FF='];
        yield 'numeric keys' => ['h', 'e', '2=x&10=y', '10=y&2=x&e=120', '10=y&2=x&e=120&h={signature}'];
        yield 'nested values' => ['h', 'e', 'b[y]=0&b[x]=1', 'b%5By%5D=0&b%5Bx%5D=1&e=120', 'b%5By%5D=0&b%5Bx%5D=1&e=120&h={signature}'];
    }

    #[DataProvider('provideQueries')]
    public function testSignatureCoversTheSortedQueryAndFragment(string $hash, string $expiry, string $query, string $canonical, string $result)
    {
        $signer = self::signer($hash, $expiry);
        $prefix = '//0:pass@host:0/path?';
        $fragment = '#?h=foo';
        $signature = self::signature($prefix.$canonical.$fragment);
        $actual = $signer->sign($prefix.$query.$fragment, 120, self::VERSION);
        self::assertSame($prefix.str_replace('{signature}', $signature, $result).$fragment, $actual);
        self::assertFalse($signer->check($actual.'x', self::VERSION));
        $this->expectException(ExpiredSignedUriException::class);
        $signer->verify($actual, self::VERSION);
    }

    public function testAllByteValuesAndBoundarySizes()
    {
        $signer = self::signer();
        $value = implode('', array_map(chr(...), range(0, 255)));
        foreach ([0, 1, 62, 63, 64, 65, 128] as $count) {
            $params = $count ? array_fill_keys(array_map(static fn ($n) => 'k'.$n, range($count, 1)), $value) : [];
            $uri = '/?'.http_build_query($params, '', '&');
            $params['e'] = (string) \PHP_INT_MAX;
            ksort($params, \SORT_STRING);
            $params['h'] = self::signature('/?'.http_build_query($params, '', '&'));
            ksort($params, \SORT_STRING);
            $signed = $signer->sign($uri, \PHP_INT_MAX, self::VERSION);
            self::assertSame('/?'.http_build_query($params, '', '&'), $signed);
            self::assertTrue($signer->check($signed, self::VERSION));
        }
    }

    public function testKeyReferencesAndLegacyAlphabets()
    {
        $old = self::signer();
        $key = 'before';
        $signer = new UriSigner(['new', &$key], 'h', 'e');
        $signature = self::signature('/?a=1');
        $legacy = '/?h='.rawurlencode(strtr($signature, '-_', '+/').'===').'&a=1';
        self::assertFalse($signer->check($legacy, self::VERSION));
        $key = self::KEY;
        self::assertTrue($signer->check($legacy, self::VERSION));
        self::assertTrue($old->check($legacy, self::VERSION));
        self::assertFalse($signer->check($legacy, ''));
        $key = 'after';
        self::assertFalse($signer->check($legacy, self::VERSION));
        self::assertFalse($old->check(str_replace('%3D', '%00', $legacy), self::VERSION));
    }

    public function testTheClockCanSuspendWithoutRetainingASecretBetweenCalls()
    {
        self::signer();
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return DateTimeImmutable::createFromTimestamp(Fiber::suspend('verified'));
            }
        };
        $secret = self::KEY;
        $signer = new UriSigner([&$secret], 'h', 'e', $clock);
        $uri = $signer->sign('/?z=2', 120, self::VERSION);
        $fiber = new Fiber(static fn () => $signer->check($uri, self::VERSION));
        self::assertSame('verified', $fiber->start());
        $secret = 'replaced';
        self::assertFalse($signer->check($uri, self::VERSION));
        $fiber->resume(119);
        self::assertTrue($fiber->getReturn());
        $weak = WeakReference::create($signer);
        unset($signer, $fiber);
        self::assertNull($weak->get());
    }

    public function testConflictAndMalformedUrlStillUseTheOriginalErrors()
    {
        $signer = self::signer();
        try {
            $signer->sign('/?e=1&h=2', 120);
            self::fail('Both reserved names were accepted.');
        } catch (UriConflict $e) {
            self::assertSame('URI query parameter conflict: parameter name "h" is reserved.', $e->getMessage());
        }
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('UriSigner::buildUrl(): Argument #1 ($url) must be of type array, false given');
        $signer->sign('http://host:99999/', 120);
    }

    public function testTheNativeAdapterDoesNotPublishPartialResults()
    {
        $native = extension_loaded('symfony_rust');
        self::assertSame($native, function_exists('symfony_rust_uri_signed'));
        self::assertSame($native, $native && symfony_rust_uri_builtin_query());
        $signature = self::signature('/?e=123');
        $expected = '/?e=123&h='.$signature;
        $slots = [['path' => '/'], [], [self::KEY], 'h', 'e', 123, self::VERSION];
        self::assertSame($expected, $native ? symfony_rust_uri_signed($slots) : self::signer()->sign('/', 123, self::VERSION));
        foreach ([['e' => '0'], ['h' => ''], ['a' => ['b']], [0 => 'abc']] as $query) {
            $slots[1] = $query;
            self::assertNull($native ? symfony_rust_uri_signed($slots) : null);
        }
        $attributes = $native ? (new ReflectionFunction('symfony_rust_uri_signed'))->getParameters()[0]->getAttributes(SensitiveParameter::class) : [];
        self::assertCount((int) $native, $attributes);
    }
}
