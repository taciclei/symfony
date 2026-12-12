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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class BinaryFilePrepareBoundaryTest extends TestCase
{
    private bool $trust;

    protected function setUp(): void
    {
        $property = new ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $this->trust = $property->getValue();
        $property->setValue(null, false);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader'))->setValue(null, $this->trust);
    }

    #[DataProvider('provideRanges')]
    public function testRangePolicyKeepsStrictGrammarClampingAndState(string $range, int $size, int $status, int $offset, int $maxlen, ?string $contentRange, string $length)
    {
        $response = $this->response(new BinaryPrepareFile($size));
        $request = Request::create('/');
        $request->headers->set('Range', $range);
        self::assertSame($response, $response->prepare($request));
        self::assertSame([$status, $offset, $maxlen, $contentRange, $length], [$response->getStatusCode(), ...$response->state(), $response->headers->get('Content-Range'), $response->headers->get('Content-Length')]);
        self::assertContains(extension_loaded('symfony_rust'), $response->native);
    }

    public static function provideRanges(): array
    {
        return [
            ['bytes=0-0', 10, 206, 0, 1, 'bytes 0-0/10', '1'],
            ['bytes=-0', 10, 200, 0, -1, null, '10'],
            ['bytes=-999999999999999999999999', 10, 206, 0, 10, 'bytes 0-9/10', '10'],
            ['bytes=999999999999999999999999-', 10, 200, 0, -1, null, '10'],
            ['bytes=999999999999999999999999-999999999999999999999999', 10, 416, 0, -1, 'bytes */10', '10'],
            ["BYTES=01-03\n", 10, 206, 1, 3, 'bytes 1-3/10', '3'],
            ['bytes=1-2,4-5', 10, 200, 0, -1, null, '10'],
            ['bytes=-', 10, 200, 0, -1, null, '10'],
            ['bytes=0-0', 0, 416, 0, -1, 'bytes */0', '0'],
            ['bytes=0-', 0, 200, 0, -1, null, '0'],
            ['bytes=0-', \PHP_INT_MIN, 200, 0, -1, null, (string) \PHP_INT_MIN],
            ['bytes=0-', \PHP_INT_MAX, 206, 0, \PHP_INT_MAX, 'bytes 0-'.(\PHP_INT_MAX - 1).'/'.\PHP_INT_MAX, (string) \PHP_INT_MAX],
        ];
    }

    public function testFalseSizeReturnsBeforeHeadSuppressionAndKeepsTransferEncoding()
    {
        $response = $this->response(new BinaryPrepareFile(false));
        $response->headers->set('Transfer-Encoding', 'chunked');
        $response->prepare(Request::create('/', 'HEAD'));
        self::assertSame([0, -1], $response->state());
        self::assertSame('chunked', $response->headers->get('Transfer-Encoding'));
        self::assertFalse($response->headers->has('Content-Length'));
    }

    public function testUnsafeMethodDoesNotProcessRangeAndHeadDoesNotReadIt()
    {
        foreach (['POST' => 'none', 'HEAD' => 'bytes'] as $method => $accept) {
            $response = $this->response(new BinaryPrepareFile(10));
            $request = Request::create('/', $method);
            $request->headers->set('Range', 'bytes=1-2');
            $response->prepare($request);
            self::assertSame($accept, $response->headers->get('Accept-Ranges'));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([0, 'HEAD' === $method ? 0 : -1], $response->state());
        }
    }

    public function testAcceptRangesCapturesHeaderReceiverBeforeVirtualRequestCall()
    {
        $response = $this->response(new BinaryPrepareFile(10));
        $old = $response->headers;
        $request = new class($response) extends Request {
            public function __construct(private BinaryFileResponse $response)
            {
                parent::__construct();
            }

            public function isMethodSafe(): bool
            {
                $this->response->headers = new ResponseHeaderBag();

                return true;
            }
        };
        $response->prepare($request);
        self::assertSame('bytes', $old->get('Accept-Ranges'));
        self::assertFalse($response->headers->has('Accept-Ranges'));
    }

    public function testIfRangeNullTagMatchesWithoutReadingModificationDate()
    {
        $response = new class(new BinaryPrepareFile(10), 200, ['Content-Type' => 'application/octet-stream'], false, null, false, false) extends BinaryFileResponse {
            public array $frames = [];

            public function getEtag(): ?string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return null;
            }

            public function getLastModified(): ?DateTimeImmutable
            {
                throw new LogicException('The matching tag must short-circuit.');
            }
        };
        $request = Request::create('/');
        $request->headers->set('Range', 'bytes=0-1');
        $request->headers->set('If-Range', []);
        $response->prepare($request);
        self::assertSame(206, $response->getStatusCode());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_binary_if_range', $response->frames, true));
    }

    #[DataProvider('provideIfRanges')]
    public function testIfRangeKeepsStrictTagAndFormattedDateComparison(?string $tag, ?string $date, string $header, int $status)
    {
        $response = $this->response(new BinaryPrepareFile(10));
        $response->setEtag($tag);
        $response->setLastModified(null === $date ? null : new DateTimeImmutable($date));
        $request = Request::create('/');
        $request->headers->set('Range', 'bytes=0-1');
        $request->headers->set('If-Range', $header);
        $response->prepare($request);
        self::assertSame($status, $response->getStatusCode());
    }

    public static function provideIfRanges(): array
    {
        return [['tag', null, '"tag"', 206], ['tag', null, 'W/"tag"', 200], [null, '2015-10-21 07:28:00 UTC', 'Wed, 21 Oct 2015 07:28:00 GMT', 206], ['tag', '2015-10-21 07:28:00 UTC', 'Wed, 21 Oct 2015 07:28:00 GMT ', 200]];
    }

    #[DataProvider('provideSendfiles')]
    public function testSendfileSelectionKeepsEncodingMappingOrderAndRangePrecedence(string $type, ?string $mapping, ?string $header, ?string $value, int $status, int $maxlen)
    {
        BinaryFileResponse::trustXSendfileTypeHeader();
        $response = $this->response(new BinaryPrepareFile(10));
        $request = Request::create('/');
        $request->headers->set('X-Sendfile-Type', $type);
        if (null !== $mapping) {
            $request->headers->set('X-Accel-Mapping', $mapping);
        }
        $request->headers->set('Range', 'bytes=1-2');
        $response->prepare($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($maxlen, $response->state()[1]);
        self::assertSame($value, null === $header ? null : $response->headers->get($header));
        self::assertFalse($response->headers->has('Location'));
    }

    public static function provideSendfiles(): array
    {
        return [
            ['x-SeNdFiLe', null, 'X-Sendfile', '/root/sub/a%20b%23%FF', 200, 0],
            ['X-LIGHTTPD-send-file', null, 'X-LIGHTTPD-send-file', '/root/sub/a%20b%23%FF', 200, 0],
            ['X-Accel-Redirect', '/root=/virtual,/root/sub=/specific', 'X-Accel-Redirect', '%2Fvirtual%2Fsub%2Fa%20b%23%FF', 200, 0],
            ['X-Accel-Redirect', '/other=/virtual', 'X-Accel-Redirect', null, 200, -1],
            ['Location', null, null, null, 206, 2],
        ];
    }

    public function testMissingAccelMappingFailsAfterLengthAndRangeHeaders()
    {
        BinaryFileResponse::trustXSendfileTypeHeader();
        $response = $this->response(new BinaryPrepareFile(10));
        $request = Request::create('/');
        $request->headers->set('X-Sendfile-Type', 'X-Accel-Redirect');
        try {
            $response->prepare($request);
            self::fail('A mapping is required.');
        } catch (LogicException $error) {
            self::assertStringContainsString('X-Accel-Mapping', $error->getMessage());
        }
        self::assertSame('10', $response->headers->get('Content-Length'));
        self::assertSame('bytes', $response->headers->get('Accept-Ranges'));
        self::assertSame([0, -1], $response->state());
    }

    public function testMalformedMappingRetainsUnpackWarningAndPartialPath()
    {
        BinaryFileResponse::trustXSendfileTypeHeader();
        $response = $this->response(new BinaryPrepareFile(10));
        $request = Request::create('/');
        $request->headers->set('X-Sendfile-Type', 'X-Accel-Redirect');
        $request->headers->set('X-Accel-Mapping', '/root');
        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = [$level, $message];

            return true;
        });
        try {
            $response->prepare($request);
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 1']], $errors);
        self::assertSame('%2Fsub%2Fa%20b%23%FF', $response->headers->get('X-Accel-Redirect'));
    }

    public function testEmptyAndFailedStatusSkipMimeDetectionAndDisableContent()
    {
        foreach ([204, 304, 404] as $status) {
            $file = new class(10) extends BinaryPrepareFile {
                public function getMimeType(): ?string
                {
                    throw new LogicException('MIME lookup must be skipped.');
                }
            };
            $response = $this->response($file);
            $response->headers->remove('Content-Type');
            $response->setStatusCode($status)->prepare(Request::create('/'));
            self::assertSame(0, $response->state()[1]);
        }
    }

    public function testTemporaryStatValueIsReleasedBeforePreparationFailureReachesCaller()
    {
        $weak = null;
        $temporary = new class($weak) extends SplTempFileObject {
            public function __construct(public ?WeakReference &$weak)
            {
                parent::__construct();
            }

            public function fstat(): array
            {
                $value = new class implements Stringable {
                    public function __toString(): string
                    {
                        return '10';
                    }
                };
                $this->weak = WeakReference::create($value);

                return ['size' => $value];
            }
        };
        $response = new BinaryFileResponse($temporary, 200, ['Content-Type' => 'application/octet-stream'], false, null, false, false);
        $request = new class extends Request {
            public function isMethodSafe(): bool
            {
                throw new RuntimeException('Method failed.');
            }
        };
        $setting = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $response->prepare($request);
                self::fail('The method predicate must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Method failed.', $error->getMessage());
                self::assertNull($weak->get());
            }
            self::assertSame('10', $response->headers->get('Content-Length'));
        } finally {
            ini_set('zend.exception_ignore_args', $setting);
        }
    }

    public function testFloatingStatSizeKeepsPhpMinimumTypeAndOverflowFormatting()
    {
        $temporary = new class extends SplTempFileObject {
            public function fstat(): array
            {
                return ['size' => \PHP_INT_MAX + 1.0];
            }
        };
        $response = new BinaryPrepareResponse($temporary, 200, ['Content-Type' => 'application/octet-stream'], false, null, false, false);
        $request = Request::create('/');
        $request->headers->set('Range', 'bytes=0-999999999999999999999999');
        $precision = ini_get('precision');
        ini_set('precision', '14');
        try {
            $response->prepare($request);
            self::assertSame([0, -1], $response->state());
            self::assertSame(206, $response->getStatusCode());
            self::assertSame('bytes 0-9.2233720368548E+18/9.2233720368548E+18', $response->headers->get('Content-Range'));
            self::assertSame('9.2233720368548E+18', $response->headers->get('Content-Length'));
        } finally {
            ini_set('precision', $precision);
        }
    }

    public function testConfiguredPcreLimitKeepsRangeFailureAndErrorState()
    {
        $response = $this->response(new BinaryPrepareFile(10));
        $request = Request::create('/');
        $request->headers->set('Range', 'bytes=0-1');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '0');
        try {
            $response->prepare($request);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame([0, -1], $response->state());
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    private function response(File $file): BinaryPrepareResponse
    {
        return new BinaryPrepareResponse($file, 200, ['Content-Type' => 'application/octet-stream'], false, null, false, false);
    }
}

class BinaryPrepareFile extends File
{
    public function __construct(private int|false $size)
    {
        parent::__construct(__FILE__);
    }

    public function getSize(): int|false
    {
        return $this->size;
    }

    public function getRealPath(): string|false
    {
        return "/root/sub/a b#\xff";
    }
}

class BinaryPrepareResponse extends BinaryFileResponse
{
    public array $native = [];

    public function state(): array
    {
        return [$this->offset, $this->maxlen];
    }

    public function isSuccessful(): bool
    {
        $this->native[] = in_array('symfony_rust_http_binary_prepare', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

        return parent::isSuccessful();
    }
}
