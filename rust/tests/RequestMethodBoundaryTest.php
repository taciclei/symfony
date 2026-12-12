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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class RequestMethodBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setAllowedHttpMethodOverride(null);
        (new ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
    }

    public function testMethodCacheKeepsHooksAndNativeSelection()
    {
        $request = new class([], [], [], [], [], ['REQUEST_METHOD' => 'post', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'patch']) extends Request {
            public array $frames = [];
            public array $writes = [];
            protected ?string $method = null {
                set {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->writes[] = $value;
                    $this->method = $value;
                }
            }
        };
        $request->writes = [];
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame(['POST', 'PATCH'], $request->writes);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_method', $request->frames, true));
        $request->headers->set('X-HTTP-METHOD-OVERRIDE', 'delete');
        self::assertSame('PATCH', $request->getMethod());
        $request->setMethod('post');
        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('POST', $request->getRealMethod());
    }

    public function testCachedMethodIsReadAgainForTheReturnValue()
    {
        $request = new class extends Request {
            public int $reads = 0;
            protected ?string $method = null {
                get => 1 === ++$this->reads ? 'CACHED' : 'SECOND';
            }
        };
        self::assertSame('SECOND', $request->getMethod());
        self::assertSame(2, $request->reads);
    }

    public function testRealMethodKeepsVirtualReferenceReturnsAndDefaultArguments()
    {
        $server = new class extends ServerBag {
            public string $value = 'pAtCh';
            public array $frames = [];
            public array $arguments = [];

            public function &get(string $key, mixed $default = null): mixed
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments = func_get_args();

                return $this->value;
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('PATCH', $request->getRealMethod());
        self::assertSame(['REQUEST_METHOD', 'GET'], $server->arguments);
        self::assertSame('pAtCh', $server->value);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_real_method', $server->frames, true));
    }

    public function testOverrideReadsPolicyAgainAfterTheHeaderCallback()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST']);
        $request->headers = new class extends HeaderBag {
            public function get(string $key, ?string $default = null): ?string
            {
                Request::setAllowedHttpMethodOverride(['PUT']);

                return 'DELETE';
            }
        };
        self::assertSame('POST', $request->getMethod());
    }

    #[DataProvider('provideOverrides')]
    public function testOverrideSelectionAndValidationOrder(?string $header, mixed $parameter, ?array $allowed, bool $enabled, string $expected)
    {
        Request::setAllowedHttpMethodOverride($allowed);
        if ($enabled) {
            Request::enableHttpMethodParameterOverride();
        }
        $request = new Request(['_method' => 'DELETE'], ['_method' => $parameter], [], [], [], ['REQUEST_METHOD' => 'POST']);
        if (null !== $header) {
            $request->headers->set('X-HTTP-METHOD-OVERRIDE', $header);
        }
        self::assertSame($expected, $request->getMethod());
    }

    public static function provideOverrides(): array
    {
        return [
            ['PATCH', 'PUT', null, true, 'PATCH'],
            [null, 'put', null, true, 'PUT'],
            [null, false, null, true, 'POST'],
            [null, 12, null, true, 'POST'],
            ['', 'PUT', null, false, ''],
            ['0', 'PATCH', null, true, 'PATCH'],
            ['GET', 'PUT', null, true, 'POST'],
            ['HEAD', 'PUT', null, true, 'POST'],
            ['CONNECT', 'PUT', null, true, 'POST'],
            ['TRACE', 'PUT', null, true, 'POST'],
            ["BAD\xff", 'PUT', [], true, 'POST'],
            ["BAD\xff", 'PUT', ['PUT'], true, 'POST'],
            ['CUSTOM', null, null, false, 'CUSTOM'],
            ['QUERY', null, ['QUERY'], false, 'QUERY'],
        ];
    }

    public function testInvalidOverrideLeavesThePostMethodCached()
    {
        $request = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST', 'HTTP_X_HTTP_METHOD_OVERRIDE' => "BAD\0METHOD"]);
        try {
            $request->getMethod();
            self::fail('Invalid override must fail.');
        } catch (SuspiciousOperationException $error) {
            self::assertSame('Invalid HTTP method override.', $error->getMessage());
            self::assertSame('POST', $request->getMethod());
            self::assertNull($error->getPrevious());
        }
    }

    public function testAllowListValidationKeepsStringableComparisonAndOldPolicy()
    {
        Request::setAllowedHttpMethodOverride(['PUT']);
        $frames = [];
        $method = new class($frames) implements Stringable {
            public function __construct(private array &$frames)
            {
            }

            public function __toString(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'GET';
            }
        };
        try {
            Request::setAllowedHttpMethodOverride([$method]);
            self::fail('Forbidden method must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The HTTP methods "GET", "HEAD", "CONNECT", and "TRACE" cannot be overridden.', $error->getMessage());
            self::assertSame(['PUT'], Request::getAllowedHttpMethodOverride());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_allowed_methods', $frames, true));
        }
    }

    #[DataProvider('providePredicates')]
    public function testMethodPredicatesKeepVirtualDispatchAndArgumentCounts(string $operation, array $arguments, string $value, bool $expected)
    {
        $request = new class($value) extends Request {
            public array $frames = [];
            public array $arguments = [];

            public function __construct(private string $value)
            {
                parent::__construct();
            }

            public function getMethod(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments[] = func_get_args();

                return $this->value;
            }
        };
        self::assertSame($expected, $request->$operation(...$arguments));
        self::assertSame([[]], $request->arguments);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_method_matches', $request->frames, true));
    }

    public static function providePredicates(): array
    {
        return [
            ['isMethod', ['query'], 'QUERY', true],
            ['isMethod', ["x\xff"], "X\xff", true],
            ['isMethodSafe', [], 'QUERY', true],
            ['isMethodSafe', [], 'POST', false],
            ['isMethodIdempotent', [], 'PURGE', true],
            ['isMethodCacheable', [], 'QUERY', true],
            ['isMethodCacheable', [], 'query', false],
        ];
    }
}
