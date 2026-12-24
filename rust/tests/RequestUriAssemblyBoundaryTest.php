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

final class RequestUriAssemblyBoundaryTest extends TestCase
{
    #[DataProvider('provideRelativePaths')]
    public function testRelativePathsPreserveByteSegmentsAndBrowserGuards(string $base, string $path, string $expected, bool $called)
    {
        $request = new class($base) extends Request {
            public array $frames = [];
            public int $calls = 0;

            public function __construct(private string $base)
            {
                parent::__construct();
            }

            public function &getPathInfo(): string
            {
                ++$this->calls;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->base;
            }
        };
        self::assertSame($expected, $request->getRelativeUriForPath($path));
        self::assertSame((int) $called, $request->calls);
        self::assertSame($called && extension_loaded('symfony_rust'), in_array('symfony_rust_request_relative_uri', $request->frames, true));
    }

    public static function provideRelativePaths(): array
    {
        return [['/a/b', '/a/b', '', true], ['/a/b', '/a/', './', true], ['/a/b', '/', '../', true], ['/a/b', '/a/c:d', './c:d', true], ['/a/b', '/a/x/c:d', 'x/c:d', true], ['/a/b', '/a//host', './/host', true], ['/a/b', '/a/\\host', './\\host', true], ['/a/b', "/a/\0file", "./\0file", true], ['/a/b', "/a/\xfffile", "\xfffile", true], ['a/b', '/a/c', 'c', true], ['', '/a', 'a', true], ['/a', '', '', false], ['/a', 'relative', 'relative', false]];
    }

    public function testUriAssemblyConsumesReferenceOperandsInVirtualCallOrder()
    {
        $request = new class extends Request {
            private string $host = 'https://original.test';
            private string $base = '/base';
            public array $calls = [];
            public array $frames = [];

            public function getQueryString(): ?string
            {
                $this->calls[] = 'query';
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '';
            }

            public function &getSchemeAndHttpHost(): string
            {
                $this->calls[] = 'authority';

                return $this->host;
            }

            public function &getBaseUrl(): string
            {
                $this->calls[] = 'base';
                $this->host = 'https://changed.test';

                return $this->base;
            }

            public function getPathInfo(): string
            {
                $this->calls[] = 'path';
                $this->base = '/changed';

                return "/file\xff";
            }
        };
        self::assertSame("https://changed.test/base/file\xff?", $request->getUri());
        self::assertSame(['query', 'authority', 'base', 'path'], $request->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_assemble_uri', $request->frames, true));
    }

    public function testUriForPathDoesNotReadQueryOrPathInfo()
    {
        $request = new class extends Request {
            public array $frames = [];

            public function getSchemeAndHttpHost(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'http://example.test';
            }

            public function getBaseUrl(): string
            {
                return '/base';
            }

            public function getQueryString(): ?string
            {
                throw new LogicException('Unexpected query access.');
            }

            public function getPathInfo(): string
            {
                throw new LogicException('Unexpected path access.');
            }
        };
        self::assertSame('http://example.test/base/target', $request->getUriForPath('/target'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_assemble_uri', $request->frames, true));
    }

    public function testQueryNormalizationKeepsLateStaticBinding()
    {
        $request = new class([], [], [], [], [], ['QUERY_STRING' => 'source']) extends Request {
            public static array $seen = [];
            public static array $frames = [];

            public static function normalizeQueryString(?string $qs): string
            {
                self::$seen[] = $qs;
                self::$frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'source' === $qs ? '' : "raw=\xff";
            }
        };
        self::assertNull($request->getQueryString());
        $request->server->set('QUERY_STRING', null);
        self::assertSame("raw=\xff", $request->getQueryString());
        self::assertSame(['source', null], $request::$seen);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_query', $request::$frames, true));
    }

    public function testAuthoritySnapshotsSchemeBeforeHttpHost()
    {
        $request = new class extends Request {
            private string $scheme = 'https';
            public array $frames = [];

            public function &getScheme(): string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->scheme;
            }

            public function getHttpHost(): string
            {
                $this->scheme = 'http';

                return 'example.test:8443';
            }
        };
        self::assertSame('https://example.test:8443', $request->getSchemeAndHttpHost());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_assemble_uri', $request->frames, true));
    }

    public function testUserInfoSnapshotsVirtualUserBeforePassword()
    {
        $request = new class extends Request {
            private ?string $user = null;
            public array $frames = [];

            public function &getUser(): ?string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->user;
            }

            public function getPassword(): ?string
            {
                $this->user = 'changed';

                return '0';
            }
        };
        self::assertSame(':0', $request->getUserInfo());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_user_info', $request->frames, true));
    }
}
