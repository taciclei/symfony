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
use Symfony\Component\HttpFoundation\Exception\LogicException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\UriSigner;

/** The children of the HTTP classes behave like in PHP, whatever they override. */
final class InheritedHttpClassesTest extends TestCase
{
    public function testAnEmptyChildReadsAndWritesLikeItsParent()
    {
        foreach ([new class(['A_b' => 'c']) extends HeaderBag {}, new class(['A_b' => 'c']) extends ResponseHeaderBag {}] as $bag) {
            $bag->set('X-List', ['k' => 'a', 'b']);
            $bag->set('X-List', 'c', false);
            $bag->set('Cache-Control', 'max-age=10, public');
            $bag->set('X-Gone', '1');
            $bag->remove('x_gone');
            self::assertSame('c', $bag->get('a-B'));
            self::assertSame(['a', 'b', 'c'], $bag->all('x_list'));
            self::assertTrue($bag->contains('x-list', 'b'));
            self::assertFalse($bag->has('X-Gone'));
            self::assertSame('10', $bag->getCacheControlDirective('max-age'));
            self::assertSame('max-age=10, public', $bag->get('cache-control'));
        }
        self::assertSame('A_b', array_key_first($bag->allPreserveCase()));
    }

    /** @param class-string<HeaderBag> $parent */
    #[DataProvider('provideHeaderBags')]
    public function testEachReaderCallsTheOverriddenOnesOnce(string $parent)
    {
        $bag = HeaderBag::class === $parent
            ? new class(['X-A' => ['1', '2']]) extends HeaderBag {
                public array $calls = [];

                public function all(?string $key = null): array
                {
                    $this->calls[] = ['all', \func_get_args()];

                    return 'throw' === $key ? throw new DomainException('No list.') : parent::all($key);
                }
            }
            : new class(['X-A' => ['1', '2']]) extends ResponseHeaderBag {
                public array $calls = [];

                public function all(?string $key = null): array
                {
                    $this->calls[] = ['all', \func_get_args()];

                    return 'throw' === $key ? throw new DomainException('No list.') : parent::all($key);
                }
            };
        $bag->calls = [];
        self::assertSame('1', $bag->get('X-A'));
        self::assertSame('d', $bag->get('X-B', 'd'));
        self::assertTrue($bag->contains('X-A', '2'));
        self::assertTrue($bag->has('x_a'));
        self::assertSame([['all', ['X-A']], ['all', ['X-B']], ['all', ['X-A']], ['all', []]], $bag->calls);

        $bag->calls = [];
        foreach (['get' => [], 'contains' => ['1']] as $method => $arguments) {
            try {
                $bag->$method('throw', ...$arguments);
                self::fail('The exception of the child must leave the reader.');
            } catch (DomainException $e) {
                self::assertSame('No list.', $e->getMessage());
            }
        }
        self::assertSame([['all', ['throw']], ['all', ['throw']]], $bag->calls);
    }

    public static function provideHeaderBags(): iterable
    {
        yield [HeaderBag::class];
        yield [ResponseHeaderBag::class];
    }

    public function testAnOverriddenWriterReceivesEachHeaderOnce()
    {
        $bag = new class(['A' => '1', 'B' => ['2', '3']]) extends HeaderBag {
            public array $calls = [];

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                $this->calls[] = \func_get_args();
                parent::set($key, \is_string($values) ? $values.'!' : $values, $replace);
            }
        };
        $bag->add(['C' => '4']);
        self::assertSame([['A', '1'], ['B', ['2', '3']], ['C', '4']], $bag->calls);
        self::assertSame(['a' => ['1!'], 'b' => ['2', '3'], 'c' => ['4!']], $bag->all());
        self::assertSame('4!', $bag->get('c'));
    }

    public function testARedeclaredPropertyKeepsItsHooks()
    {
        $bag = new class(['A' => '1']) extends HeaderBag {
            public int $reads = 0;
            protected array $headers = [] {
                &get {
                    ++$this->reads;

                    return $this->headers;
                }
            }
        };
        $before = $bag->reads;
        self::assertSame('1', $bag->get('a'));
        self::assertGreaterThan($before, $bag->reads);
    }

    public function testAnEmptyRequestChildReadsLikeItsParent()
    {
        $server = ['HTTP_HOST' => 'a.test:8080', 'REQUEST_URI' => '/p/i?b=2&a=1', 'QUERY_STRING' => 'b=2&a=1', 'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '10.0.0.1', 'HTTP_ACCEPT_LANGUAGE' => 'fr;q=0.8,en'];
        $read = static fn (Request $request): array => [
            $request->getUri(), $request->getSchemeAndHttpHost(), $request->getUriForPath('/x'), $request->getClientIp(), $request->getPort(),
            $request->getMethod(), $request->getRealMethod(), $request->isMethod('post'), $request->isMethodSafe(), $request->isMethodCacheable(),
            $request->getPreferredLanguage(['fr', 'en']), $request->getContent(), $request->getPayload()->all(), $request->isNoCache(), (string) $request,
        ];
        $child = new class([], ['k' => 'v'], [], [], [], $server, 'body') extends Request {};
        self::assertSame($read(new Request([], ['k' => 'v'], [], [], [], $server, 'body')), $read($child));
    }

    public function testAnOverriddenMethodIsCalledOnceByEachPredicate()
    {
        $request = new class(server: ['REQUEST_METHOD' => 'POST']) extends Request {
            public int $calls = 0;
            public ?string $forced = null;

            public function getMethod(): string
            {
                ++$this->calls;

                return $this->forced ?? parent::getMethod();
            }
        };
        self::assertTrue($request->isMethod('post'));
        self::assertFalse($request->isMethodSafe());
        self::assertFalse($request->isMethodIdempotent());
        self::assertFalse($request->isMethodCacheable());
        self::assertSame(4, $request->calls);
        $request->forced = 'GET';
        self::assertTrue($request->isMethod('get'));
        self::assertTrue($request->isMethodSafe());
        self::assertTrue($request->isMethodCacheable());
        self::assertSame('POST', $request->getRealMethod());
        self::assertSame(7, $request->calls);
    }

    public function testAnUriUsesTheOverriddenParts()
    {
        $request = new class(server: ['HTTP_HOST' => 'a.test', 'REQUEST_URI' => '/p']) extends Request {
            public array $calls = [];

            public function getHost(): string
            {
                $this->calls[] = 'host';

                return 'b.test';
            }

            public function getScheme(): string
            {
                $this->calls[] = 'scheme';

                return 'https';
            }
        };
        self::assertSame('https://b.test', $request->getSchemeAndHttpHost());
        self::assertSame(['scheme', 'scheme', 'scheme', 'host'], $request->calls);
        self::assertSame('https://b.test/x', $request->getUriForPath('/x'));
        self::assertSame(['scheme', 'scheme', 'scheme', 'host', 'scheme', 'scheme', 'scheme', 'host'], $request->calls);
    }

    public function testManyClassesKeepTheirOwnMethods()
    {
        for ($i = 0; $i < 80; ++$i) {
            $body = $i % 2 ? "public function all(?string \$key = null): array { return ['$i']; }" : '';
            $bags[$i] = eval("return new class(['a' => 'own']) extends \\".HeaderBag::class." { $body };");
        }
        for ($round = 0; $round < 2; ++$round) {
            foreach ($bags as $i => $bag) {
                self::assertSame($i % 2 ? "$i" : 'own', $bag->get('a'));
            }
        }
    }

    public function testAChildOfParameterBagKeepsItsReaders()
    {
        $empty = new class(['n' => '12']) extends ParameterBag {};
        $override = new class(['n' => '12']) extends ParameterBag {
            public function get(string $key, mixed $default = null): mixed
            {
                return '7';
            }
        };
        self::assertSame(12, $empty->getInt('n'));
        self::assertSame(3, $empty->getInt('absent', 3));
        self::assertSame(7, $override->getInt('n'));
    }

    #[DataProvider('provideReservedParameters')]
    public function testAReservedParameterIsRefusedBeforeTheExpiration(string $url, string $name, mixed $expiration)
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('URI query parameter conflict: parameter name "%s" is reserved.', $name));
        (new UriSigner('secret'))->sign($url, $expiration);
    }

    public static function provideReservedParameters(): iterable
    {
        yield ['http://a.test/?_hash=1', '_hash', 60];
        yield ['http://a.test/?_expiration=1&_hash=1', '_hash', 10];
        yield ['http://a.test/?_expiration=1', '_expiration', new DateTimeImmutable('+1 hour')];
        yield ['http://a.test/?a=1&_expiration=1', '_expiration', new DateInterval('PT1H')];
    }
}
