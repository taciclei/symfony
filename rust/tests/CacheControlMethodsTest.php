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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class CacheControlMethodsTest extends TestCase
{
    public function testTheDeclaringBagSelectsTheMap()
    {
        $bag = new class extends ResponseHeaderBag {
            public function __construct()
            {
                $this->cacheControl = ['raw' => true, 'both' => 'input'];
                $this->computedCacheControl = ['computed' => false, 'both' => 'output'];
            }
        };
        $has = new ReflectionMethod(HeaderBag::class, 'hasCacheControlDirective');
        $get = new ReflectionMethod(HeaderBag::class, 'getCacheControlDirective');
        self::assertTrue($bag->hasCacheControlDirective('computed'));
        self::assertFalse($bag->getCacheControlDirective('computed'));
        self::assertFalse($bag->hasCacheControlDirective('raw'));
        self::assertTrue($has->invoke($bag, 'raw'));
        self::assertFalse($has->invoke($bag, 'computed'));
        self::assertSame('input', $get->invoke($bag, 'both'));
        self::assertSame('output', $bag->getCacheControlDirective(key: 'both'));
    }

    public function testReferencedMapsAndNullValuesStayLive()
    {
        $bag = new class extends ResponseHeaderBag {
            public function bind(array &$map): void
            {
                $this->computedCacheControl = &$map;
            }
        };
        $value = null;
        $map = ['immutable' => &$value, 1 => 'one', '01' => 'padded', "n\0\xff" => 'binary'];
        $bag->bind($map);
        self::assertTrue($bag->hasCacheControlDirective('immutable'));
        self::assertNull($bag->getCacheControlDirective('immutable'));
        self::assertFalse($bag->hasCacheControlDirective('Immutable'));
        $value = false;
        self::assertFalse($bag->getCacheControlDirective('immutable'));
        $key = 1;
        self::assertSame('one', $bag->getCacheControlDirective(...[&$key]));
        self::assertSame(1, $key);
        self::assertSame('padded', $bag->getCacheControlDirective('01', 'extra'));
        self::assertSame('binary', $bag->getCacheControlDirective("n\0\xff"));
        $map = ['proxy-revalidate' => null];
        self::assertFalse($bag->hasCacheControlDirective('immutable'));
        self::assertTrue($bag->hasCacheControlDirective('proxy-revalidate'));
    }

    public function testConversionCanReplaceTheMapBeforeAndAfterLookup()
    {
        $bag = new class extends HeaderBag {
            public function replaceMap(array $map): void
            {
                $this->cacheControl = $map;
            }
        };
        $key = new class($bag) {
            public function __construct(private HeaderBag $bag)
            {
            }

            public function __toString(): string
            {
                $this->bag->replaceMap(['key' => new class($this->bag) {
                    public function __construct(private HeaderBag $bag)
                    {
                    }

                    public function __toString(): string
                    {
                        $this->bag->replaceMap(['key' => 42]);

                        return 'first';
                    }
                }]);

                return 'key';
            }
        };
        self::assertSame('first', $bag->getCacheControlDirective($key));
        self::assertSame('42', $bag->getCacheControlDirective('key'));
        $bag->replaceMap(['key' => []]);
        try {
            $bag->getCacheControlDirective('key');
            self::fail('An array is not a valid directive value.');
        } catch (TypeError $e) {
            self::assertStringContainsString('HeaderBag::getCacheControlDirective(): Return value must be of type', $e->getMessage());
        }
    }

    public function testFailedStringConversionIsChainedToThePublicReturnError()
    {
        $failure = new RuntimeException('conversion failed');
        $value = new class($failure) implements Stringable {
            public function __construct(private Throwable $failure)
            {
            }

            public function __toString(): string
            {
                throw $this->failure;
            }
        };
        foreach ([new HeaderBag(), new ResponseHeaderBag()] as $bag) {
            $field = $bag instanceof ResponseHeaderBag ? 'computedCacheControl' : 'cacheControl';
            (new ReflectionProperty($bag, $field))->setValue($bag, ['key' => $value]);
            try {
                $bag->getCacheControlDirective('key');
                self::fail('A failed conversion must raise a return type error.');
            } catch (TypeError $e) {
                self::assertStringContainsString($bag::class.'::getCacheControlDirective()', $e->getMessage());
                self::assertSame($failure, $e->getPrevious());
            }
        }
    }

    public function testHooksKeepTheirScopeAndSingleRead()
    {
        $bag = new class extends ResponseHeaderBag {
            public int $reads = 0;
            protected array $computedCacheControl {
                get => match (++$this->reads) {
                    1 => ['key' => null],
                    2 => ['key' => 'second'],
                    default => [],
                };
            }

            public function __construct()
            {
            }

            private function readDirectiveScoped(): never
            {
                throw new LogicException('A parent read reached the private method of its child.');
            }
        };
        self::assertTrue($bag->hasCacheControlDirective('key'));
        self::assertSame('second', $bag->getCacheControlDirective('key'));
        self::assertNull($bag->getCacheControlDirective('key'));
        self::assertSame(3, $bag->reads);
    }

    public function testUnsetPropertiesKeepTheDifferenceBetweenPresenceAndCoalescing()
    {
        $bag = new class extends HeaderBag {
            public function __construct()
            {
                unset($this->cacheControl);
            }
        };
        self::assertNull($bag->getCacheControlDirective('missing'));
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$cacheControl must not be accessed before initialization');
        $bag->hasCacheControlDirective('missing');
    }

    public function testFlagsReadComputedValuesByPresenceAcrossReplacements()
    {
        $response = new Response();
        $map = new ReflectionProperty(ResponseHeaderBag::class, 'computedCacheControl');
        $map->setValue($response->headers, ['immutable' => null, 'must-revalidate' => false]);
        self::assertTrue($response->isImmutable());
        self::assertTrue($response->mustRevalidate());
        $map->setValue($response->headers, []);
        self::assertFalse($response->isImmutable());
        self::assertFalse($response->mustRevalidate());
        $map->setValue($response->headers, ['proxy-revalidate' => null]);
        self::assertTrue($response->mustRevalidate());
    }

    public function testRevalidationSelectsTheSecondReceiverAfterAnOverride()
    {
        $first = new class extends ResponseHeaderBag {
            public Response $response;
            public array $calls = [];

            public function hasCacheControlDirective(string $key): bool
            {
                $this->calls[] = $key;
                (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this->response, new ResponseHeaderBag(['Cache-Control' => 'proxy-revalidate']));

                return false;
            }
        };
        $response = $first->response = new Response('', 200, $first);
        self::assertTrue($response->mustRevalidate());
        self::assertSame(['must-revalidate'], $first->calls);
        self::assertNotSame($first, $response->headers);
    }

    public function testLazyBagAndShortCircuitAfterAPlainResponse()
    {
        self::assertFalse((new Response())->isImmutable());
        $calls = [];
        $bag = new class extends ResponseHeaderBag {
            public array $checks = [];

            public function hasCacheControlDirective(string $key): bool
            {
                $this->checks[] = $key;

                return true;
            }
        };
        $proxy = (new ReflectionClass(ResponseHeaderBag::class))->newLazyGhost(static function (ResponseHeaderBag $proxy) use (&$calls) {
            $calls[] = 'init';
            $proxy->__construct(['Cache-Control' => 'proxy-revalidate, immutable']);
        });
        $response = new Response('', 200, $proxy);
        self::assertSame([], $calls);
        self::assertTrue($response->mustRevalidate());
        self::assertTrue($response->isImmutable());
        self::assertSame(['init'], $calls);
        $response = new Response('', 200, $bag);
        self::assertTrue($response->mustRevalidate());
        self::assertTrue($response->isImmutable());
        self::assertSame(['must-revalidate', 'immutable'], $bag->checks);
    }
}
