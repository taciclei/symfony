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
use Symfony\Component\HttpFoundation\Request;

final class RequestPublicationBoundaryTest extends TestCase
{
    private array $globals;

    protected function setUp(): void
    {
        $this->globals = [$_GET, $_POST, $_SERVER, $_COOKIE, $_REQUEST, $_FILES];
    }

    protected function tearDown(): void
    {
        unset($_GET, $_POST, $_SERVER, $_COOKIE, $_REQUEST, $_FILES);
        [$_GET, $_POST, $_SERVER, $_COOKIE, $_REQUEST, $_FILES] = $this->globals;
    }

    public function testPublicationKeepsVirtualNormalizationHeadersAndFiles()
    {
        $request = new class(['b' => 'two words', 'a' => 'value'], ['body' => 'value'], [], ['cookie' => 'value']) extends Request {
            public static array $frames = [];

            public static function normalizeQueryString(?string $qs): string
            {
                self::$frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'normalized:'.$qs;
            }
        };
        $_FILES = ['untouched' => new stdClass()];
        $files = $_FILES;
        $request->headers->set('Content-Type', ['first', 'second']);
        $request->headers->set('X-Test', ['one', 'two']);
        $request->headers->set("X-\xff\0", ['bytes']);
        $request->headers->set('42', ['numeric']);
        $request->overrideGlobals();
        self::assertSame(['b' => 'two words', 'a' => 'value'], $_GET);
        self::assertSame(['body' => 'value'], $_POST);
        self::assertSame(['cookie' => 'value'], $_COOKIE);
        self::assertSame('normalized:b=two+words&a=value', $_SERVER['QUERY_STRING']);
        self::assertSame('first, second', $_SERVER['CONTENT_TYPE']);
        self::assertSame('one, two', $_SERVER['HTTP_X_TEST']);
        self::assertSame('bytes', $_SERVER["HTTP_X_\xff\0"]);
        self::assertSame('numeric', $_SERVER['HTTP_42']);
        self::assertSame($files, $_FILES);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_publish', $request::$frames, true));
    }

    public function testHeaderFailureKeepsEarlierGlobalWritesAndRequestSnapshot()
    {
        $error = new LogicException('Header conversion failed.');
        $value = new class($error) implements Stringable {
            public function __construct(private Throwable $error)
            {
            }

            public function __toString(): string
            {
                throw $this->error;
            }
        };
        $request = new Request(['new' => 'query'], ['new' => 'post']);
        $request->headers = new class($value) extends HeaderBag {
            public function __construct(private Stringable $value)
            {
            }

            public function all(?string $key = null): array
            {
                return ['first' => ['ok'], 'failed' => [$this->value], 'later' => ['missing']];
            }
        };
        $_REQUEST = ['before' => 'request'];
        try {
            $request->overrideGlobals();
            self::fail('Header conversion must fail.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
            self::assertSame(['new' => 'query'], $_GET);
            self::assertSame(['new' => 'post'], $_POST);
            self::assertSame('ok', $_SERVER['HTTP_FIRST']);
            self::assertArrayNotHasKey('HTTP_LATER', $_SERVER);
            self::assertSame(['before' => 'request'], $_REQUEST);
        }
    }

    public function testGlobalReferencesObservePublicationOrder()
    {
        $shared = [];
        $_GET = &$shared;
        $_POST = &$shared;
        $_COOKIE = &$shared;
        $request = new Request(['q' => 'value'], ['p' => 'value'], [], ['c' => 'value']);
        $request->overrideGlobals();
        self::assertSame(['c' => 'value'], $shared);
        self::assertSame(['c' => 'value'], $_GET);
        self::assertSame(['c' => 'value'], $_POST);
        self::assertSame(['c' => 'value'], $_REQUEST);
    }

    public function testRequestRowsStayVisibleWhenFinalAssignmentFails()
    {
        $holder = new class {
            public array $request = [];
        };
        $_REQUEST = &$holder->request;
        $request = new Request(['g' => 'value'], ['p' => 'value']);
        $request->headers = new class extends HeaderBag {
            public function all(?string $key = null): array
            {
                $_GET = $_POST = $_COOKIE = 'invalid';

                return [];
            }
        };
        try {
            $request->overrideGlobals();
            self::fail('Non-array global must fail merging.');
        } catch (TypeError $error) {
            self::assertStringContainsString('array_merge(): Argument', $error->getMessage());
            self::assertSame([], $_REQUEST[0]);
            self::assertContains('invalid', $_REQUEST);
            self::assertSame($_REQUEST, $holder->request);
        }
    }

    public function testNormalizeQueryPreservesBytesAndNumericKeySorting()
    {
        self::assertSame('', Request::normalizeQueryString(null));
        self::assertSame('', Request::normalizeQueryString(''));
        self::assertSame('2=two&10=ten&a.b=x%20y&z=%FF', Request::normalizeQueryString('z=%FF&10=ten&2=two&a.b=x+y'));
    }

    public function testRequestMergeUsesTheSnapshotTakenBeforeReplacingRequest()
    {
        $request = new Request(['original' => 'query'], ['post' => 'value'], [], ['cookie' => 'value']);
        $_REQUEST = new class {
            public function __destruct()
            {
                $_GET = ['mutated' => 'query'];
                $_POST = ['mutated' => 'post'];
                $_COOKIE = ['mutated' => 'cookie'];
            }
        };
        $request->overrideGlobals();
        self::assertSame(['mutated' => 'query'], $_GET);
        self::assertArrayNotHasKey('mutated', $_REQUEST);
        self::assertNotEmpty($_REQUEST);
    }

    public function testLastHeaderValueIsReleasedAfterRequestPublication()
    {
        $seen = [];
        $row = null;
        $row = [new class($row, $seen) implements Stringable {
            public function __construct(private mixed &$row, private array &$seen)
            {
            }

            public function __toString(): string
            {
                $this->row = [];

                return 'header';
            }

            public function __destruct()
            {
                $this->seen = $_REQUEST;
            }
        }];
        $request = new Request(['query' => 'value'], ['post' => 'value']);
        $request->headers = new class($row) extends HeaderBag {
            public function __construct(array &$row)
            {
                $this->headers = ['last' => &$row];
            }
        };
        $_REQUEST = ['old' => 'request'];
        $request->overrideGlobals();
        self::assertSame($_REQUEST, $seen);
        self::assertArrayNotHasKey('old', $seen);
    }

    public function testHeaderRowIsCopiedBeforeThePreviousRowDestructorRuns()
    {
        $first = null;
        $second = ['original'];
        $first = [new class($first, $second) implements Stringable {
            public function __construct(private mixed &$first, private array &$second)
            {
            }

            public function __toString(): string
            {
                $this->first = [];

                return 'first';
            }

            public function __destruct()
            {
                $this->second = ['changed'];
            }
        }];
        $request = new Request();
        $request->headers = new class($first, $second) extends HeaderBag {
            public function __construct(array &$first, array &$second)
            {
                $this->headers = ['first' => &$first, 'second' => &$second];
            }
        };
        $request->overrideGlobals();
        self::assertSame('first', $_SERVER['HTTP_FIRST']);
        self::assertSame('original', $_SERVER['HTTP_SECOND']);
        self::assertSame(['changed'], $second);
    }
}
