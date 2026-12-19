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

final class RequestFormatBoundaryTest extends TestCase
{
    private mixed $formats;

    protected function setUp(): void
    {
        $this->formats = (new ReflectionProperty(Request::class, 'formats'))->getValue();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, $this->formats);
    }

    #[DataProvider('provideInitializationOperations')]
    public function testInitializationKeepsLateStaticBindingAndNativeSelection(string $operation, array $arguments, mixed $expected, string $native)
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, null);
        $request = new class extends Request {
            public static array $frames = [];
            public static int $initializations = 0;

            protected static function initializeFormats(): void
            {
                ++self::$initializations;
                self::$frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                static::$formats = ['custom' => ['application/custom']];
            }
        };
        $request::$initializations = 0;
        self::assertSame($expected, $request->$operation(...$arguments));
        self::assertSame(1, $request::$initializations);
        self::assertSame(extension_loaded('symfony_rust'), in_array($native, $request::$frames, true));
        self::assertSame(['application/custom'], $request::getMimeTypes('custom'));
    }

    public static function provideInitializationOperations(): array
    {
        return [['getMimeType', ['custom'], 'application/custom', 'symfony_rust_request_mime'], ['getMimeTypes', ['custom'], ['application/custom'], 'symfony_rust_request_mime'], ['getFormat', ['application/custom'], 'custom', 'symfony_rust_request_format'], ['setFormat', ['new', ['text/new']], null, 'symfony_rust_request_set_format']];
    }

    #[DataProvider('provideFormatResolution')]
    public function testFormatResolutionKeepsStrictMatchesAndLastRegisteredAlias(?string $mime, bool $fallback, ?string $expected)
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, [
            'canonical' => ['application/example'],
            'exact' => ['application/example; p=1'],
            'last' => ['application/example'],
            0 => ['application/zero'],
            7 => ['application/seven'],
            'nullable' => [null],
            'binary' => ["application/x\xff"],
        ]);
        self::assertSame($expected, (new Request())->getFormat($mime, $fallback));
    }

    public static function provideFormatResolution(): array
    {
        return [['application/example; p=1', false, 'exact'], ['application/example; p=2', false, 'last'], ['application/zero', false, null], ['application/zero', true, 'zero'], ['application/seven', false, '7'], [null, false, 'nullable'], ["application/x\xff", true, 'binary'], ['application/problem+json; charset=utf8', false, 'json'], ['Application/problem+json', true, null], ['image/x-custom', true, 'custom'], ['image/x-foo+bar', true, null], ['text/', true, ''], ['0', true, null]];
    }

    public function testSuffixResolutionDoesNotCallAnOverriddenStaticMethod()
    {
        $request = new class extends Request {
            public static function getStructuredSuffixFormat(?string $mimeType): ?string
            {
                throw new LogicException('Unexpected suffix override.');
            }
        };
        self::assertSame('json', $request->getFormat('application/unregistered+json'));
    }

    public function testMimeLookupRetainsOffsetAccessAndReferenceReturn()
    {
        $seen = [];
        $value = new class($seen) implements ArrayAccess {
            private string $mime = 'application/custom';

            public function __construct(private array &$seen)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                return true;
            }

            public function &offsetGet(mixed $offset): mixed
            {
                $this->seen = [$offset, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function')];

                return $this->mime;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, ['custom' => $value]);
        self::assertSame('application/custom', (new Request())->getMimeType('custom'));
        self::assertSame(0, $seen[0]);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_mime', $seen[1], true));
    }

    public function testInvalidRegistryRowKeepsInArrayTypeError()
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, ['broken' => false]);
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('in_array(): Argument #2 ($haystack) must be of type array');
        (new Request())->getFormat('application/json');
    }

    public function testUninitializedRegistryKeepsForeachWarningAndSuffixFallback()
    {
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, null);
        $request = new class extends Request {
            protected static function initializeFormats(): void
            {
            }
        };
        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings) {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            self::assertSame('json', $request->getFormat('application/unknown+json'));
            self::assertSame([[\E_WARNING, 'foreach() argument must be of type array|object, null given']], $warnings);
        } finally {
            restore_error_handler();
        }
    }

    public function testSetFormatKeepsTypedReferenceAssignment()
    {
        $holder = new class {
            public string $value = 'old';
        };
        $formats = ['custom' => &$holder->value];
        (new ReflectionProperty(Request::class, 'formats'))->setValue(null, $formats);
        try {
            (new Request())->setFormat('custom', 'application/custom');
            self::fail('The typed reference must reject the array.');
        } catch (TypeError $error) {
            self::assertStringContainsString('Cannot assign array to reference held by property', $error->getMessage());
        }
        self::assertSame('old', $holder->value);
    }

    public function testPreferredFormatRetainsFalseyCacheAndVirtualCallOrder()
    {
        $request = new class extends Request {
            public array $calls = [];
            public array $frames = [];

            public function getRequestFormat(?string $default = 'html'): ?string
            {
                $this->calls[] = ['request', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '0';
            }

            public function getAcceptableContentTypes(): array
            {
                $this->calls[] = ['accept'];

                return ['first', 'second'];
            }

            public function getFormat(?string $mimeType, bool $subtypeFallback = false): ?string
            {
                $this->calls[] = ['format', func_get_args()];

                return 'first' === $mimeType ? '' : 'chosen';
            }
        };
        self::assertSame('chosen', $request->getPreferredFormat());
        self::assertSame([['request', [null]], ['accept'], ['format', ['first']], ['format', ['second']]], $request->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_preferred_format', $request->frames, true));
        $request->calls = [];
        self::assertSame('chosen', $request->getPreferredFormat('other'));
        self::assertSame([], $request->calls);
    }

    public function testPreferredFormatKeepsPartialCacheWhenAnOverrideThrows()
    {
        $failure = new RuntimeException('Format lookup failed.');
        $request = new class($failure) extends Request {
            public function __construct(private RuntimeException $failure)
            {
                parent::__construct();
            }

            public function getAcceptableContentTypes(): array
            {
                return ['first', 'second'];
            }

            public function getFormat(?string $mimeType, bool $subtypeFallback = false): ?string
            {
                if ('second' === $mimeType) {
                    throw $this->failure;
                }

                return '';
            }
        };
        try {
            $request->getPreferredFormat();
            self::fail('The format override must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame('', (new ReflectionProperty(Request::class, 'preferredFormat'))->getValue($request));
    }
}
