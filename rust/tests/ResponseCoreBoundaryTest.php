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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseCoreBoundaryTest extends TestCase
{
    public function testConstructionKeepsHeaderIdentityAndVirtualSetterOrder()
    {
        $headers = new ResponseHeaderBag();
        $response = new class('body', 201, $headers) extends Response {
            public array $calls = [];
            public array $frames = [];

            public function setContent(?string $content): static
            {
                $this->calls[] = ['content', func_get_args(), $this->headers];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::setContent($content);
            }

            public function setStatusCode(int $code, ?string $text = null): static
            {
                $this->calls[] = ['status', func_get_args()];

                return parent::setStatusCode($code, $text);
            }

            public function setProtocolVersion(string $version): static
            {
                $this->calls[] = ['protocol', func_get_args()];

                return parent::setProtocolVersion($version);
            }
        };
        self::assertSame([['content', ['body'], $headers], ['status', [201]], ['protocol', ['1.0']]], $response->calls);
        self::assertSame($headers, $response->headers);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_initialize', $response->frames, true));
    }

    public function testFailedConstructionKeepsWrittenContentAndStatus()
    {
        $response = (new ReflectionClass(Response::class))->newInstanceWithoutConstructor();
        try {
            $response->__construct('body', 700);
            self::fail('The invalid status must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The HTTP status code "700" is not valid.', $error->getMessage());
        }
        self::assertSame('body', $response->getContent());
        self::assertSame(700, $response->getStatusCode());
        self::assertFalse((new ReflectionProperty(Response::class, 'version'))->isInitialized($response));
        self::assertFalse((new ReflectionProperty(Response::class, 'statusText'))->isInitialized($response));
    }

    public function testStatusValidationUsesVirtualPredicateAfterWriting()
    {
        $response = new class extends Response {
            public array $calls = [];
            public array $frames = [];

            public function isInvalid(): bool
            {
                $this->calls[] = $this->statusCode;
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return false;
            }
        };
        $response->calls = [];
        self::assertSame($response, $response->setStatusCode(700));
        self::assertSame([700], $response->calls);
        self::assertSame('unknown status', (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_status', $response->frames, true));
    }

    public function testStatusTextUsesInputCodeAfterHookChangesStoredCode()
    {
        $response = new class extends Response {
            protected int $statusCode {
                set => $this->statusCode = $value + 1;
            }
        };
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('OK', (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
        $response->setStatusCode(99);
        self::assertSame(100, $response->getStatusCode());
        self::assertSame('unknown status', (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
    }

    public function testInvalidStatusPreservesPreviousText()
    {
        $response = new Response();
        try {
            $response->setStatusCode(99, 'rejected');
            self::fail('The invalid status must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('The HTTP status code "99" is not valid.', $error->getMessage());
        }
        self::assertSame(99, $response->getStatusCode());
        self::assertSame('OK', (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
    }

    public function testStatusTableRetainsDeclaringClassScopeAndTypedAssignment()
    {
        $original = Response::$statusTexts;
        try {
            Response::$statusTexts[299] = new class implements Stringable {
                public function __toString(): string
                {
                    return "base\xff";
                }
            };
            $response = new class extends Response {
                public static array $statusTexts = [299 => 'child'];
            };
            $response->setStatusCode(299);
            self::assertSame("base\xff", (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
            Response::$statusTexts[299] = [];
            try {
                $response->setStatusCode(299);
                self::fail('The typed status text must reject an array.');
            } catch (TypeError $error) {
                self::assertStringContainsString('Cannot assign array to property', $error->getMessage());
            }
            self::assertSame("base\xff", (new ReflectionProperty(Response::class, 'statusText'))->getValue($response));
        } finally {
            Response::$statusTexts = $original;
        }
    }

    #[DataProvider('providePredicates')]
    public function testPredicatesKeepRepeatedReadsAndShortCircuit(string $method, array $values, bool $expected)
    {
        $response = new class extends Response {
            public array $values;
            public array $frames = [];
            public int $reads = 0;
            protected int $statusCode {
                get {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return $this->values[$this->reads++];
                }
            }

            public function __construct()
            {
            }
        };
        $response->values = $values;
        self::assertSame($expected, $response->$method());
        self::assertSame(count($values), $response->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_matches', $response->frames, true));
    }

    public static function providePredicates(): array
    {
        return [
            ['isInvalid', [99], true], ['isInvalid', [200, 600], true],
            ['isInformational', [100, 200], false], ['isSuccessful', [199], false],
            ['isRedirection', [300, 399], true], ['isClientError', [400, 500], false],
            ['isServerError', [500, 599], true], ['isOk', [200], true],
            ['isForbidden', [403], true], ['isNotFound', [404], true], ['isEmpty', [205], false],
        ];
    }

    public function testRedirectKeepsLooseComparisonAndNullShortCircuit()
    {
        $headers = new class(['Location' => '0']) extends ResponseHeaderBag {
            public int $reads = 0;
            public array $frames = [];

            public function get(string $key, ?string $default = null): ?string
            {
                if ('Location' === $key) {
                    ++$this->reads;
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                }

                return parent::get($key, $default);
            }
        };
        $response = new Response('', 201, $headers);
        self::assertTrue($response->isRedirect());
        self::assertSame(0, $headers->reads);
        self::assertTrue($response->isRedirect('0e99'));
        self::assertSame(1, $headers->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_redirect', $headers->frames, true));
        $response->setStatusCode(304);
        self::assertFalse($response->isRedirect('0'));
        self::assertSame(1, $headers->reads);
    }

    public function testRenderingKeepsPropertyReadOrderAndFalseContent()
    {
        $response = new class extends Response {
            public array $frames = [];
            protected string $version = '1.0' { &get => $this->version; }
            protected int $statusCode = 200 { &get => $this->statusCode; }
            protected string $statusText = 'custom' {
                get {
                    $this->version = '3';
                    $this->statusCode = 418;

                    return $this->statusText;
                }
            }

            public function __construct()
            {
            }

            public function getContent(): string|false
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return false;
            }
        };
        $headers = new class extends ResponseHeaderBag {
            public function __toString(): string
            {
                return "X-Binary: \xff\r\n";
            }
        };
        (new ReflectionProperty(Response::class, 'headers'))->setRawValue($response, $headers);
        self::assertSame("HTTP/1.0 200 custom\r\nX-Binary: \xff\r\n\r\n", (string) $response);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_render', $response->frames, true));
    }

    public function testFailedHeaderAssignmentKeepsOriginalWritingFlag()
    {
        $flag = new ReflectionProperty(Response::class, 'writingHeaders');
        $original = $flag->getValue();
        try {
            $response = new class extends Response {
                public ResponseHeaderBag $headers {
                    set => throw new RuntimeException('Header assignment failed.');
                }

                public function __construct()
                {
                }

                public function initialize(): void
                {
                    parent::__construct();
                }
            };
            try {
                $response->initialize();
                self::fail('Header assignment must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Header assignment failed.', $error->getMessage());
            }
            self::assertTrue($flag->getValue());
        } finally {
            $flag->setValue(null, $original);
        }
    }
}
