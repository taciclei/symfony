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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class RequestRenderBoundaryTest extends TestCase
{
    #[DataProvider('provideCookies')]
    public function testCookieRenderingRetainsPhpEncodingAndBinaryStrings(array $cookies, string $expected)
    {
        $request = new Request(cookies: $cookies, server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SERVER_PROTOCOL' => 'HTTP/1.1'], content: "body\xff");
        self::assertSame("GET / HTTP/1.1\r\n".$expected."\r\nbody\xff", (string) $request);
    }

    public static function provideCookies(): array
    {
        return [
            [[], ''],
            [['name' => 'a b'], "Cookie: name=a b\r\n"],
            [['null' => null, 'false' => false, 'true' => true, 7 => 1.5], "Cookie: null=; false=; true=1; 7=1.5\r\n"],
            [['foo.bar' => [1, null, false, 'x y']], "Cookie: foo.bar%5B0%5D=1; foo.bar%5B2%5D=0; foo.bar%5B3%5D=x%20y\r\n"],
            [["x\xff" => "v\0"], "Cookie: x\xff=v\0\r\n"],
            [['empty' => []], "Cookie: \r\n"],
        ];
    }

    public function testRenderPreservesCallOrderAndLivePrintfReferences()
    {
        $calls = [];
        $method = 'GET';
        $uri = '/before';
        $request = new class($calls, $method, $uri) extends Request {
            public array $frames = [];
            public InputBag $cookies {
                get {
                    $this->calls[] = 'cookies';

                    return $this->cookies;
                }
            }

            public function __construct(private array &$calls, private string &$verb, private string &$uri)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                $this->calls[] = ['body', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'body';
            }

            public function &getMethod(): string
            {
                $this->calls[] = 'method';

                return $this->verb;
            }

            public function &getRequestUri(): string
            {
                $this->calls[] = 'uri';
                $this->verb = 'POST';

                return $this->uri;
            }
        };
        $server = new class($calls, $uri) extends ServerBag {
            public function __construct(private array &$calls, private string &$uri)
            {
                parent::__construct();
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->calls[] = ['server', func_get_args()];
                $this->uri = '/after';

                return 'HTTP/1.1';
            }
        };
        $headers = new class($calls) extends HeaderBag {
            public function __construct(private array &$calls)
            {
                parent::__construct();
            }

            public function __toString(): string
            {
                $this->calls[] = 'headers';

                return "X-Trace: value\r\n";
            }
        };
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertSame("POST /after HTTP/1.1\r\nX-Trace: value\r\n\r\nbody", (string) $request);
        self::assertSame([['body', []], 'cookies', 'method', 'uri', ['server', ['SERVER_PROTOCOL']], 'headers'], $calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_render', $request->frames, true));
    }

    public function testBodyReferenceIsCopiedBeforeHeaderConversionChangesIt()
    {
        $body = 'before';
        $request = new class($body) extends Request {
            public function __construct(private string &$body)
            {
                parent::__construct();
            }

            public function &getContent(bool $asResource = false)
            {
                return $this->body;
            }
        };
        $headers = new class($body) extends HeaderBag {
            public function __construct(private string &$body)
            {
                parent::__construct();
            }

            public function __toString(): string
            {
                $this->body = 'after';

                return '';
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertStringEndsWith("\r\nbefore", (string) $request);
        self::assertSame('after', $body);
    }

    public function testLastCookieLivesThroughBodyConversion()
    {
        $calls = [];
        $request = new class($calls) extends Request {
            public function __construct(private array &$calls)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                return new class($this->calls) implements Stringable {
                    public function __construct(private array &$calls)
                    {
                    }

                    public function __toString(): string
                    {
                        $this->calls[] = 'body';

                        return 'body';
                    }

                    public function __destruct()
                    {
                        $this->calls[] = 'release body';
                    }
                };
            }
        };
        $request->cookies->set('last', new class($request, $calls) implements Stringable {
            public function __construct(private Request $request, private array &$calls)
            {
            }

            public function __toString(): string
            {
                $this->calls[] = 'cookie';
                $this->request->cookies->remove('last');

                return 'value';
            }

            public function __destruct()
            {
                $this->calls[] = 'release cookie';
            }
        });
        self::assertStringContainsString("Cookie: last=value\r\n\r\nbody", (string) $request);
        self::assertSame(['cookie', 'body', 'release body', 'release cookie'], $calls);
    }

    public function testInvalidCookieKeepsConversionError()
    {
        $request = new Request(cookies: ['bad' => new stdClass()]);
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Object of class stdClass could not be converted to string');
        (string) $request;
    }

    public function testBodyIsReleasedBeforeConversionFailureReachesCaller()
    {
        $released = [];
        $failure = new RuntimeException('Body conversion failed.');
        $request = new class($failure, $released) extends Request {
            public function __construct(private RuntimeException $failure, private array &$released)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                return new class($this->failure, $this->released) implements Stringable {
                    public function __construct(private RuntimeException $failure, private array &$released)
                    {
                    }

                    public function __toString(): string
                    {
                        throw new RuntimeException('Wrapped body failure.', 0, $this->failure);
                    }

                    public function __destruct()
                    {
                        $this->released[] = true;
                    }
                };
            }
        };
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            (string) $request;
            self::fail('Body conversion must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error->getPrevious());
            self::assertSame([true], $released);
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
        }
    }
}
