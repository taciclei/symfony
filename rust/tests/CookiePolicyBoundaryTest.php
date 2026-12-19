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
use Symfony\Component\HttpFoundation\Cookie;

final class CookiePolicyBoundaryTest extends TestCase
{
    #[DataProvider('provideInvalid')]
    public function testValidationOrderAndNativePolicy(array $arguments, string $message, string $operation)
    {
        try {
            new Cookie(...$arguments);
            self::fail('Construction must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_cookie_'.$operation, array_column($error->getTrace(), 'function'), true));
        }
    }

    public static function provideInvalid(): array
    {
        return [
            [['x y', null, 'bad', 'bad path', 'bad domain', false, false, true, 'bad'], 'The cookie name "x y" contains invalid characters.', 'name'],
            [['', null, 'bad', 'bad path'], 'The cookie name cannot be empty.', 'init'],
            [['__Host-x', null, 'bad', 'bad path', 'bad domain', false], 'The cookie path "bad path" contains invalid characters.', 'attribute'],
            [['__Host-x', null, 'bad', '/', 'bad domain', false], 'The cookie domain "bad domain" contains invalid characters.', 'attribute'],
            [['__Host-Http-x', null, 'bad', '/other', 'domain', false, false], 'The cookie name "__Host-Http-x" uses a reserved prefix, which requires the "secure" flag to be enabled.', 'prefix'],
            [['__Host-Http-x', null, 'bad', '/other', 'domain', null, false], 'The cookie name "__Host-Http-x" uses a reserved prefix, which requires the "httpOnly" flag to be enabled.', 'prefix'],
            [['__Host-x', null, 'bad', '/other', '0'], 'The cookie name "__Host-x" uses the "__Host-" prefix, which requires the cookie to have no "domain" attribute.', 'prefix'],
            [['__Host-x', null, 'bad', '/other'], 'The cookie name "__Host-x" uses the "__Host-" prefix, which requires the cookie path to be "/".', 'prefix'],
            [['x', null, 'bad', '/', null, null, true, false, 'bad'], 'The cookie expiration time is not valid.', 'expires'],
            [['x', null, 0, '/', null, null, true, false, 'bad'], 'The "sameSite" parameter value is not valid.', 'same_site'],
        ];
    }

    public function testConstructorPublishesExpirationAndPathBeforeVirtualSameSiteFailure()
    {
        $cookie = new class('initial', 'v', 12, '/first') extends Cookie {
            public bool $fail = false;
            public array $seen = [];

            public function withSameSite(?string $sameSite): static
            {
                if ($this->fail) {
                    $this->seen = [$this->getName(), $this->getValue(), $this->getExpiresTime(), $this->getPath(), in_array('symfony_rust_cookie_init', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];
                    throw new RuntimeException('SameSite failed.');
                }

                return parent::withSameSite($sameSite);
            }
        };
        $cookie->fail = true;
        try {
            $cookie->__construct('replacement', 'new', 34, '0', 'domain', true, false, false, 'strict');
            self::fail('The virtual method must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('SameSite failed.', $error->getMessage());
        }
        self::assertSame(['replacement', 'new', 34, '/', extension_loaded('symfony_rust')], $cookie->seen);
        self::assertSame('lax', $cookie->getSameSite());
    }

    public function testCloneOperationsKeepHookOrderAndDifferentZeroPathRules()
    {
        $cookie = new class('name', 'value', 1, '0') extends Cookie {
            public array $calls = [];

            public function __clone()
            {
                $this->calls[] = 'clone';
            }
            protected int $expire { set { $this->calls[] = ['expire', $value]; $this->expire = $value; } }
            protected string $path { set { $this->calls[] = ['path', $value]; $this->path = $value; } }
        };
        self::assertSame('/', $cookie->getPath());
        self::assertSame([['expire', 1], ['path', '/']], $cookie->calls);
        $cookie->calls = [];
        $path = $cookie->withPath('0');
        self::assertSame('0', $path->getPath());
        self::assertSame(['clone', ['path', '0']], $path->calls);
        $expires = $cookie->withExpires('12.75');
        self::assertSame(['clone', ['expire', 12]], $expires->calls);
        self::assertSame([], $cookie->calls);
        self::assertSame('name=value; httponly; samesite=lax', (string) $path->withExpires(0));
    }

    public function testConstructorKeepsSameSiteWhenTemporaryCloneDestructionFails()
    {
        $cookie = new class extends Cookie {
            private bool $temporary = false;

            public function __construct()
            {
            }

            public function initialize(): void
            {
                parent::__construct('x', 'v', 12, '/path', sameSite: 'STRICT');
            }

            public function __clone()
            {
                $this->temporary = true;
            }

            public function __destruct()
            {
                if ($this->temporary) {
                    throw new RuntimeException('Clone release failed.');
                }
            }
        };
        try {
            $cookie->initialize();
            self::fail('Clone destruction must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Clone release failed.', $error->getMessage());
        }
        self::assertNull($cookie->getSameSite());
        self::assertSame(12, $cookie->getExpiresTime());
        self::assertSame('/path', $cookie->getPath());
    }

    public function testValidationRunsBeforeCloneAndExpirationParsingAfterClone()
    {
        $clones = 0;
        $cookie = new class('__Host-Http-name', $clones) extends Cookie {
            public function __construct(string $name, public int &$clones)
            {
                parent::__construct($name, 'v');
            }

            public function __clone()
            {
                ++$this->clones;
            }
        };
        $clones = 0;
        foreach ([['withPath', '/other'], ['withDomain', 'domain'], ['withSecure', false], ['withHttpOnly', false], ['withSameSite', 'unknown']] as [$method, $value]) {
            try {
                $cookie->$method($value);
                self::fail('Validation must fail.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $clones);
            }
        }
        try {
            $cookie->withExpires('invalid');
            self::fail('Expiration must fail.');
        } catch (InvalidArgumentException) {
            self::assertSame(1, $clones);
        }
        self::assertSame(0, $cookie->getExpiresTime());
    }

    #[DataProvider('provideExpirations')]
    public function testNumericAndDateExpirationKeepsPhpConversion(int|string|DateTimeInterface $value, int $expected)
    {
        self::assertSame($expected, (new Cookie('x', 'v', $value))->getExpiresTime());
        self::assertSame($expected, (new Cookie('x'))->withExpires($value)->getExpiresTime());
    }

    public static function provideExpirations(): array
    {
        return [[\PHP_INT_MIN, 0], [\PHP_INT_MAX, \PHP_INT_MAX], ['1.9', 1], [' -1 ', 0], ['1e3', 1000], ['99999999999999999999999999', \PHP_INT_MAX], [new DateTimeImmutable('@12'), 12], [new DateTimeImmutable('@-12'), 0]];
    }

    #[DataProvider('provideSameSites')]
    public function testSameSiteNormalizationAndCloneIdentity(?string $value, ?string $expected)
    {
        $cookie = new Cookie('x');
        $changed = $cookie->withSameSite($value);
        self::assertNotSame($cookie, $changed);
        self::assertSame($expected, $changed->getSameSite());
        self::assertSame('lax', $cookie->getSameSite());
    }

    public static function provideSameSites(): array
    {
        return [[null, null], ['', null], ['LaX', 'lax'], ['NONE', 'none'], ['Strict', 'strict']];
    }

    public function testBinaryNamesAndAttributesKeepOriginalAllowedBytes()
    {
        $cookie = new Cookie("a\0\xff=", "0\0\xff", 0, "/a=\0\xff", "d=\0\xff", true, true, false, 'none', true);
        self::assertSame("a\0\xff%3D=0%00%FF; path=/a=\0\xff; domain=d=\0\xff; secure; httponly; samesite=none; partitioned", (string) $cookie);
        self::assertSame("a\0\xff=0\0\xff; path=/; httponly; samesite=lax", (string) new Cookie("a\0\xff", "0\0\xff", raw: true));
    }

    public function testLateStaticParserAndFinalFactoryHaveDifferentConstructionRules()
    {
        $class = new class('x') extends Cookie {
            public array $frames;

            public function __construct(...$args)
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                parent::__construct(...$args);
            }
        };
        $parsed = $class::fromString('name=value; Path=0; Secure=0; HttpOnly=false; Partitioned=no; SameSite=Strict; RAW=0');
        self::assertInstanceOf($class::class, $parsed);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_cookie_parse', $parsed->frames, true));
        self::assertSame(['/', true, true, true, true, 'strict'], [$parsed->getPath(), $parsed->isSecure(), $parsed->isHttpOnly(), $parsed->isPartitioned(), $parsed->isRaw(), $parsed->getSameSite()]);
        self::assertSame(Cookie::class, $class::create('name')::class);
    }

    #[DataProvider('provideHeaders')]
    public function testParsingPreservesTrimmingDecodingAndValidDuplicates(string $header, bool $decode, array $expected)
    {
        $cookie = Cookie::fromString($header, $decode);
        self::assertSame($expected, [$cookie->getName(), $cookie->getValue(), $cookie->getPath(), $cookie->getDomain(), $cookie->getExpiresTime(), $cookie->getSameSite()]);
    }

    public static function provideHeaders(): array
    {
        return [
            ["\0\tfoo\v = \0value\v ; Path=/a=b; Domain=0", false, ['foo', 'value', '/a=b', '0', 0, null]],
            ['a+b=x+y%00%FF; Path=/a%20b; Expires=12; Expires=bad; SameSite=NONE; SameSite=bad', true, ['a b', "x y\0\xff", '/a%20b', null, 12, 'none']],
            ['name; path; expires="0"', false, ['name', null, '/', null, 0, null]],
            ['name=; expires=Thu, 01 Jan 1970 00:00:00 GMT', false, ['name', '', '/', null, 1, null]],
            ['name=0; expires=0; max-age=-0; max-age=invalid', false, ['name', '0', '/', null, 1, null]],
            ['name=a=b=c; path="/one; samesite=none"', false, ['name', 'a=b=c', '"/one', null, 0, null]],
        ];
    }

    public function testParserKeepsConfiguredPcreFailureAndEarlierExpiration()
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '0');
        try {
            $cookie = Cookie::fromString('name=value; expires=12; max-age=100');
            self::assertSame(12, $cookie->getExpiresTime());
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testRenderingKeepsVirtualGetterOrderAndRepeatedReads()
    {
        $cookie = new class('x', 'v') extends Cookie {
            public array $calls = [];
            private array $counts = [];

            private function record(string $name): int
            {
                $this->calls[] = $name;

                return $this->counts[$name] = ($this->counts[$name] ?? 0) + 1;
            }

            public function isRaw(): bool
            {
                $this->record('raw');

                return false;
            }

            public function getName(): string
            {
                $this->record('name');

                return 'a=b';
            }

            public function getValue(): ?string
            {
                return 1 === $this->record('value') ? 'first' : 'second';
            }

            public function getExpiresTime(): int
            {
                return 1 === $this->record('expires') ? 1 : 0;
            }

            public function getMaxAge(): int
            {
                $this->record('age');

                return 9;
            }

            public function getPath(): string
            {
                return 1 === $this->record('path') ? '/' : '/second';
            }

            public function getDomain(): ?string
            {
                return 1 === $this->record('domain') ? 'present' : null;
            }

            public function isSecure(): bool
            {
                $this->record('secure');

                return true;
            }

            public function isHttpOnly(): bool
            {
                $this->record('http');

                return false;
            }

            public function getSameSite(): ?string
            {
                return 1 === $this->record('same') ? 'lax' : null;
            }

            public function isPartitioned(): bool
            {
                $this->record('partitioned');

                return true;
            }
        };
        self::assertSame('a%3Db=second; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=9; path=/second; domain=; secure; samesite=; partitioned', (string) $cookie);
        self::assertSame(['raw', 'name', 'value', 'raw', 'value', 'expires', 'expires', 'age', 'path', 'path', 'domain', 'domain', 'secure', 'http', 'same', 'same', 'partitioned'], $cookie->calls);
    }

    public function testRenderingAndDateSelectionEnterNativePolicy()
    {
        $date = new class('@12') extends DateTimeImmutable {
            public array $frames = [];

            public function getTimestamp(): int
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::getTimestamp();
            }
        };
        $cookie = new class('x', 'v', $date) extends Cookie {
            public array $frames = [];

            public function getName(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::getName();
            }
        };
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_cookie_expires', $date->frames, true));
        self::assertStringStartsWith('x=v; expires=', (string) $cookie);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_cookie_render', $cookie->frames, true));
    }
}
