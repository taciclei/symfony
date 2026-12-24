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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class ResponseConditionalBoundaryTest extends TestCase
{
    #[DataProvider('provideMatches')]
    public function testConditionalSelectionKeepsValidatorAndDatePrecedence(array $tags, ?string $etag, bool $expected, bool $dates)
    {
        $request = new class extends Request {
            public array $tags;
            public array $frames = [];

            public function getETags(): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->tags;
            }
        };
        $request->tags = $tags;
        $request->headers->set('If-Modified-Since', 'Wed, 21 Oct 2015 07:28:00 GMT');
        $response = new class('body', 200, ['Last-Modified' => 'Tue, 20 Oct 2015 07:28:00 GMT']) extends Response {
            public ?string $etag;
            public int $dates = 0;
            public int $modified = 0;

            public function getEtag(): ?string
            {
                return $this->etag;
            }

            public function getLastModified(): ?DateTimeImmutable
            {
                ++$this->dates;

                return parent::getLastModified();
            }

            public function setNotModified(): static
            {
                ++$this->modified;

                return $this;
            }
        };
        $response->etag = $etag;
        self::assertSame($expected, $response->isNotModified($request));
        self::assertSame($expected ? 1 : 0, $response->modified);
        self::assertSame($dates ? 1 : 0, $response->dates);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_not_modified', $request->frames, true));
    }

    public static function provideMatches(): array
    {
        return [
            [['W/"tag"'], '"tag"', true, false], [['"tag"'], 'W/"tag"', true, false],
            [['w/"tag"'], '"tag"', false, false], [['*'], '"tag"', true, false],
            [['"other"'], '"tag"', false, false], [[], '"tag"', true, true],
            [['"other"'], null, true, true], [['0'], '0', true, false], [[0], '0', false, false],
            [["W/\xff\0"], "\xff\0", true, false],
        ];
    }

    public function testUncacheableMethodSkipsAllValidatorReads()
    {
        $request = Request::create('/', 'POST');
        $response = new class extends Response {
            public ResponseHeaderBag $headers {
                get => throw new LogicException('Headers must not be read.');
            }
        };
        self::assertFalse($response->isNotModified($request));
    }

    #[DataProvider('provideStringableTags')]
    public function testWeakStringableTagIsConvertedAgainOnlyWhenPrefixMatches(array $values, bool $expected, int $calls)
    {
        $tag = new class($values) implements Stringable {
            public int $calls = 0;

            public function __construct(private array $values)
            {
            }

            public function __toString(): string
            {
                return $this->values[$this->calls++];
            }
        };
        $request = new class extends Request {
            public array $tags;

            public function getETags(): array
            {
                return $this->tags;
            }
        };
        $request->tags = [$tag];
        $response = new Response('body');
        $response->setEtag('tag');
        self::assertSame($expected, $response->isNotModified($request));
        self::assertSame($calls, $tag->calls);
    }

    public static function provideStringableTags(): array
    {
        return [[['"tag"'], false, 1], [['*'], false, 1], [['W/first', 'W/"tag"'], true, 2]];
    }

    public function testNullTagPreservesStrncmpDeprecation()
    {
        $request = new class extends Request {
            public function getETags(): array
            {
                return [null];
            }
        };
        $response = new Response('body');
        $response->setEtag('tag');
        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings): bool {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            self::assertFalse($response->isNotModified($request));
            self::assertSame([[\E_DEPRECATED, 'strncmp(): Passing null to parameter #1 ($string1) of type string is deprecated']], $warnings);
        } finally {
            restore_error_handler();
        }
    }

    #[DataProvider('provideDateErrors')]
    public function testDateComparisonCatchesOnlyRuntimeException(string $type, bool $caught)
    {
        $response = new class('body', 200, ['Last-Modified' => 'Tue, 20 Oct 2015 07:28:00 GMT']) extends Response {
            public string $type;

            public function getLastModified(): ?DateTimeImmutable
            {
                throw new $this->type('Date failed.');
            }
        };
        $response->type = $type;
        $request = Request::create('/');
        $request->headers->set('If-Modified-Since', 'Wed, 21 Oct 2015 07:28:00 GMT');
        try {
            self::assertFalse($response->isNotModified($request));
            self::assertTrue($caught);
        } catch (Throwable $error) {
            self::assertSame($type, $error::class);
            self::assertSame('Date failed.', $error->getMessage());
            self::assertFalse($caught);
        }
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('body', $response->getContent());
    }

    public static function provideDateErrors(): array
    {
        return [[RuntimeException::class, true], [LogicException::class, false], [Error::class, false]];
    }

    public function testNotModifiedKeepsSetterOrderAndRereadsHeaderProperty()
    {
        $calls = [];
        $replacement = new class($calls) extends ResponseHeaderBag {
            public function __construct(public array &$calls)
            {
                parent::__construct();
            }

            public function remove(string $key): void
            {
                $this->calls[] = $key;
                parent::remove($key);
            }
        };
        $headers = new class($calls, $replacement) extends ResponseHeaderBag {
            public ?Response $response = null;

            public function __construct(public array &$calls, public ResponseHeaderBag $replacement)
            {
                parent::__construct();
            }

            public function remove(string $key): void
            {
                $this->calls[] = $key;
                (new ReflectionProperty(Response::class, 'headers'))->setRawValue($this->response, $this->replacement);
            }
        };
        $response = new class('body', 200, $headers) extends Response {
            public array $calls = [];
            public array $frames = [];

            public function setStatusCode(int $code, ?string $text = null): static
            {
                $this->calls[] = ['status', func_get_args()];

                return parent::setStatusCode($code, $text);
            }

            public function setContent(?string $content): static
            {
                $this->calls[] = ['content', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::setContent($content);
            }
        };
        $response->calls = [];
        $calls = [];
        $headers->response = $response;
        self::assertSame($response, $response->setNotModified());
        self::assertSame([['status', [304]], ['content', [null]]], $response->calls);
        self::assertSame(['Allow', 'Content-Encoding', 'Content-Language', 'Content-Length', 'Content-MD5', 'Content-Type', 'Last-Modified'], $calls);
        self::assertSame($replacement, $response->headers);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_make_not_modified', $response->frames, true));
    }
}
