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
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class HeaderBagConstructorTest extends TestCase
{
    public function testArrayContractAndNamedArgument()
    {
        $constructor = new ReflectionMethod(HeaderBag::class, '__construct');
        self::assertSame(extension_loaded('symfony_rust') && !\PHP_DEBUG && !ini_get('opcache.preload'), $constructor->isInternal());
        self::assertSame(HeaderBag::class, $constructor->getDeclaringClass()->getName());
        self::assertNull($constructor->getReturnType());
        self::assertSame(0, $constructor->getNumberOfRequiredParameters());
        self::assertCount(1, $constructor->getParameters());
        $headers = $constructor->getParameters()[0];
        self::assertSame('headers', $headers->getName());
        self::assertSame('array', (string) $headers->getType());
        self::assertSame([], $headers->getDefaultValue());
        self::assertFalse($headers->isPromoted());
        self::assertSame(['x-demo' => ['ok']], (new HeaderBag(headers: ['X_Demo' => 'ok']))->all());
    }

    public function testRejectedTypeKeepsPreviousHeaders()
    {
        $bag = new HeaderBag(['A' => 'first']);
        try {
            $line = __LINE__ + 1;
            $bag->__construct(headers: false);
            self::fail('Expected an array type error.');
        } catch (TypeError $error) {
            self::assertSame(HeaderBag::class.'::__construct(): Argument #1 ($headers) must be of type array, false given, called in '.__FILE__.' on line '.$line, $error->getMessage());
        }

        self::assertSame(['a' => ['first']], $bag->all());
    }

    public function testEmptyAndRepeatedCallsPreserveFieldOrder()
    {
        $bag = new HeaderBag(['A' => null, 'B_B' => 'second']);
        $bag->__construct();
        $bag->__construct([], 'ignored');
        self::assertSame(['a' => [null], 'b-b' => ['second']], $bag->all());
        $bag->__construct(['b-b' => ['new', 'last'], 'C' => 'third'], true);
        self::assertSame(['a' => [null], 'b-b' => ['new', 'last'], 'c' => ['third']], $bag->all());
        $bag->replace([]);
        self::assertSame('', (string) $bag);
        $bag->__construct(['A_B' => 'first', 'empty' => [], 'a-b' => 'last']);
        self::assertSame(['a-b' => ['last'], 'empty' => []], $bag->all());
        self::assertSame("A-B:   last\r\n", (string) $bag);
    }

    public function testCacheParsingFollowsPublication()
    {
        $bag = new HeaderBag(['Cache_Control' => 'private, max-age=42', 'X_A' => 'value']);
        self::assertTrue($bag->hasCacheControlDirective('private'));
        self::assertSame('42', $bag->getCacheControlDirective('max-age'));
        self::assertSame('value', $bag->get('x-a'));
        $bag->__construct(['Cache-Control' => 'public']);
        self::assertTrue($bag->hasCacheControlDirective('public'));
        self::assertFalse($bag->hasCacheControlDirective('private'));
        self::assertNull($bag->getCacheControlDirective('max-age'));
    }

    public function testFirstParserCanStopAChildBeforeLaterFields()
    {
        $error = new LogicException('Cache parsing stopped.');
        $bag = new class($error) extends HeaderBag {
            public array $seen = [];

            public function __construct(private Throwable $error)
            {
            }

            public function load(array $headers): void
            {
                parent::__construct($headers);
            }

            protected function parseCacheControl(string $header): array
            {
                $this->seen = $this->all();
                throw $this->error;
            }
        };
        try {
            $bag->load(['Before' => 'yes', 'Cache-Control' => 'private', 'After' => 'no']);
            self::fail('Expected the parser to throw.');
        } catch (Throwable $e) {
            self::assertSame($error, $e);
        }
        self::assertSame(['before' => ['yes'], 'cache-control' => ['private']], $bag->seen);
        self::assertSame($bag->seen, $bag->all());
    }

    public function testBackingReferenceSurvivesConstructionAndRemoval()
    {
        $bag = new HeaderBag();
        $bind = Closure::bind(static fn &(HeaderBag $bag): array => $bag->headers, null, HeaderBag::class);
        $headers = &$bind($bag);
        $bag->__construct(['One' => 'value']);
        self::assertSame(['one' => ['value']], $headers);
        $headers['two'] = ['second'];
        self::assertSame('second', $bag->get('Two'));
        $bag->remove('one');
        $bag->remove('two');
        self::assertSame('', (string) $bag);
        $bag->__construct(['Three' => 'last']);
        self::assertSame(['three' => ['last']], $headers);
    }

    public function testEmptyCallDoesNotStartALazyObject()
    {
        $calls = 0;
        $class = new ReflectionClass(HeaderBag::class);
        $bag = $class->newLazyGhost(static function (HeaderBag $bag) use (&$calls) {
            ++$calls;
            $bag->__construct(['Initial' => 'first']);
        });
        $bag->__construct([]);
        self::assertTrue($class->isUninitializedLazyObject($bag));
        $bag->__construct(['Final' => 'last']);
        self::assertSame(1, $calls);
        self::assertSame(['initial' => ['first'], 'final' => ['last']], $bag->all());
    }

    public function testEmptyBackingMapStillUsesOverriddenAll()
    {
        $bag = new class extends HeaderBag {
            public int $calls = 0;

            public function all(?string $key = null): array
            {
                ++$this->calls;

                return ['x-field' => ['from the getter']];
            }
        };
        self::assertSame("X-Field: from the getter\r\n", (string) $bag);
        self::assertSame(1, $bag->calls);
    }

    public function testResponseCookiesRenderWithNoOrdinaryFields()
    {
        $bag = new ResponseHeaderBag();
        $bag->setCookie(new Cookie('name', 'value'));
        (new ReflectionProperty(HeaderBag::class, 'headers'))->setValue($bag, []);
        self::assertStringStartsWith('Set-Cookie: name=value', (string) $bag);
    }
}
