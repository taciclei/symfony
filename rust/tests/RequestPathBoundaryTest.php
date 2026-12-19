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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class RequestPathBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    public function testRequestUriKeepsProtectedDispatchAndCache()
    {
        $request = new class([], [], [], [], [], ['REQUEST_URI' => 'http://example.test/a%20b?q=x#fragment']) extends Request {
            public int $preparations = 0;

            protected function prepareRequestUri(): string
            {
                ++$this->preparations;

                return parent::prepareRequestUri();
            }
        };
        self::assertSame('/a%20b?q=x', $request->getRequestUri());
        self::assertSame('/a%20b?q=x', $request->server->get('REQUEST_URI'));
        $request->server->set('REQUEST_URI', '/changed');
        self::assertSame('/a%20b?q=x', $request->getRequestUri());
        self::assertSame(1, $request->preparations);
    }

    public function testIisConsumesItsMarkerBeforeRepeatedUnencodedReads()
    {
        $server = new class(['IIS_WasUrlRewritten' => 1, 'UNENCODED_URL' => '/a//b', 'REQUEST_URI' => '/ignored']) extends ServerBag {
            public array $calls = [];
            public array $frames = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->calls[] = ['get', ...func_get_args()];

                return parent::get($key, $default);
            }

            public function remove(string $key): void
            {
                $this->calls[] = ['remove', $key];
                $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
                parent::remove($key);
            }

            public function set(string $key, mixed $value): void
            {
                $this->calls[] = ['set', $key, $value];
                parent::set($key, $value);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('/a//b', $request->getRequestUri());
        self::assertSame([['get', 'IIS_WasUrlRewritten', 0], ['remove', 'IIS_WasUrlRewritten'], ['get', 'UNENCODED_URL'], ['get', 'UNENCODED_URL'], ['remove', 'UNENCODED_URL'], ['set', 'REQUEST_URI', '/a//b']], $server->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_iis', $server->frames, true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_prepare_uri', $server->frames, true));
    }

    public function testOriginalPathReadsQueryAgainBeforePublishing()
    {
        $server = new class(['ORIG_PATH_INFO' => '/old']) extends ServerBag {
            private int $queries = 0;
            public array $frames = [];

            public function get(string $key, mixed $default = null): mixed
            {
                if ('QUERY_STRING' === $key) {
                    return 1 === ++$this->queries ? 'first=1' : 'second=2';
                }

                return parent::get($key, $default);
            }

            public function set(string $key, mixed $value): void
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                parent::set($key, $value);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('/old?second=2', $request->getRequestUri());
        self::assertFalse($server->has('ORIG_PATH_INFO'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_prepare_uri', $server->frames, true));
    }

    public function testPublicationFailureKeepsConsumedIisValuesAndUncachedUri()
    {
        $error = new RuntimeException('URI publication failed.');
        $server = new class($error) extends ServerBag {
            public function __construct(private RuntimeException $error)
            {
                parent::__construct(['IIS_WasUrlRewritten' => 1, 'UNENCODED_URL' => '/raw']);
            }

            public function set(string $key, mixed $value): void
            {
                throw $this->error;
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        try {
            $request->getRequestUri();
            self::fail('Publishing the URI must fail.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertFalse($server->has('IIS_WasUrlRewritten'));
        self::assertFalse($server->has('UNENCODED_URL'));
        self::assertNull((new ReflectionProperty(Request::class, 'requestUri'))->getValue($request));
    }

    public function testPathInfoCopiesVirtualReferenceBeforeBasePreparation()
    {
        $request = new class extends Request {
            private string $uri = '/front.php/item?query=1';
            public array $frames = [];

            public function &getRequestUri(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->uri;
            }

            protected function prepareBaseUrl(): string
            {
                $this->uri = '/changed';

                return '/front.php';
            }
        };
        self::assertSame('/item', $request->getPathInfo());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_prepare_path', $request->frames, true));
    }

    public function testBaseUrlReadsScriptAgainAfterBasenameComparison()
    {
        $server = new class(['SCRIPT_FILENAME' => '/srv/index.php', 'REQUEST_URI' => '/actual.php/item']) extends ServerBag {
            private int $scripts = 0;
            public array $frames = [];

            public function get(string $key, mixed $default = null): mixed
            {
                if ('SCRIPT_NAME' === $key) {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return 1 === ++$this->scripts ? '/index.php' : '/actual.php';
                }

                return parent::get($key, $default);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('/actual.php', $request->getBaseUrl());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_prepare_base', $server->frames, true));
    }

    public function testFilenameTemporaryExceptionStopsBeforeScriptReads()
    {
        $seen = [];
        $failure = new RuntimeException('Filename release failed.');
        $server = new class($seen, $failure) extends ServerBag {
            public function __construct(private array &$seen, private RuntimeException $failure)
            {
                parent::__construct();
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->seen[] = $key;
                if ('SCRIPT_FILENAME' !== $key) {
                    return parent::get($key, $default);
                }

                return new class($this->seen, $this->failure) implements Stringable {
                    public function __construct(private array &$seen, private RuntimeException $failure)
                    {
                    }

                    public function __toString(): string
                    {
                        return '/srv/index.php';
                    }

                    public function __destruct()
                    {
                        $this->seen[] = 'released';
                        throw $this->failure;
                    }
                };
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        try {
            (new ReflectionMethod(Request::class, 'prepareBaseUrl'))->invoke($request);
            self::fail('Filename cleanup must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['SCRIPT_FILENAME', 'released'], $seen);
    }

    public function testBacktrackingRetainsFilenameUntilAfterRequestUriRead()
    {
        $seen = [];
        $server = new class($seen) extends ServerBag {
            private int $filenames = 0;

            public function __construct(private array &$seen)
            {
                parent::__construct(['SCRIPT_NAME' => '/wrong', 'PHP_SELF' => '/index.php/tail', 'ORIG_SCRIPT_NAME' => '/wrong']);
            }

            public function get(string $key, mixed $default = null): mixed
            {
                if ('SCRIPT_FILENAME' !== $key) {
                    return parent::get($key, $default);
                }
                if (1 === ++$this->filenames) {
                    return '/srv/index.php';
                }

                return new class($this->seen) implements Stringable {
                    public function __construct(private array &$seen)
                    {
                    }

                    public function __toString(): string
                    {
                        return '/srv/index.php';
                    }

                    public function __destruct()
                    {
                        $this->seen[] = 'released';
                    }
                };
            }
        };
        $request = new class($seen) extends Request {
            public function __construct(private array &$seen)
            {
                parent::__construct();
            }

            public function getRequestUri(): string
            {
                $this->seen[] = 'uri';

                return '/index.php/tail';
            }
        };
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        self::assertSame('/index.php', $request->getBaseUrl());
        self::assertSame(['uri', 'released'], $seen);
    }

    public function testBasePathCallsVirtualBaseUrlAndRetainsCache()
    {
        $request = new class([], [], [], [], [], ['SCRIPT_FILENAME' => '/srv/front.php']) extends Request {
            public array $frames = [];
            public int $reads = 0;

            public function getBaseUrl(): string
            {
                ++$this->reads;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '/prefix/front.php';
            }
        };
        self::assertSame('/prefix', $request->getBasePath());
        self::assertSame('/prefix', $request->getBasePath());
        self::assertSame(1, $request->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_prepare_base_path', $request->frames, true));
    }

    #[DataProvider('provideEncodedPrefixes')]
    public function testEncodedPrefixKeepsOriginalByteSpelling(string $value, string $prefix, bool $iis, ?string $expected)
    {
        $request = new Request([], [], [], [], [], ['IIS_WasUrlRewritten' => (int) $iis]);
        self::assertSame($expected, (new ReflectionMethod(Request::class, 'getUrlencodedPrefix'))->invoke($request, $value, $prefix));
    }

    public static function provideEncodedPrefixes(): array
    {
        return [['/%61%2Fb/end', '/a/b', false, '/%61%2Fb'], ['/%ff%00/end', "/\xff\0", false, '/%ff%00'], ['/a+b/end', '/a+b', false, '/a+b'], ['/bad%2x/end', '/bad%2x', false, '/bad%2x'], ['/INDEX.php/a', '/index.php', true, '/INDEX.php'], ['/INDEX.php/a', '/index.php', false, null], ['/a', '', false, '']];
    }

    public function testEncodedPrefixPreservesPcreLimitFailure()
    {
        $request = new Request();
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            self::assertSame('', (new ReflectionMethod(Request::class, 'getUrlencodedPrefix'))->invoke($request, '/%61', '/a'));
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    #[DataProvider('provideTrustedPrefixes')]
    public function testTrustedPrefixValidationPreservesRealBaseUrl(string $prefix, string $expected)
    {
        Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_X_FORWARDED_PREFIX);
        $request = new class([], [], [], [], [], ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_PREFIX' => $prefix]) extends Request {
            public array $frames = [];

            protected function prepareBaseUrl(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '/front.php';
            }
        };
        self::assertSame($expected, $request->getBaseUrl());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_base_url', $request->frames, true));
    }

    public static function provideTrustedPrefixes(): array
    {
        return [['/edge///', '/edge/front.php'], ['//external.test', '/front.php'], ['/edge?query', '/front.php'], ['/edge\\path', '/front.php'], ["/edge\tpath", '/front.php'], ["/edge\xff", "/edge\xff/front.php"], ['/', '/front.php']];
    }
}
