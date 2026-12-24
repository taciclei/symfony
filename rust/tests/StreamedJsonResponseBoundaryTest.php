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
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

final class StreamedJsonResponseBoundaryTest extends TestCase
{
    #[DataProvider('provideFirstKeys')]
    public function testFirstKeyAloneSelectsListOrMap(mixed $key, string $expected)
    {
        $iterator = (static function () use ($key): Generator {
            yield $key => 'first';
            yield 3 => 'second';
        })();
        self::assertSame($expected, $this->render(new StreamedJsonResponse($iterator)));
    }

    public static function provideFirstKeys(): array
    {
        return [[0, '["first","second"]'], ['0', '{"0":"first","3":"second"}'], [false, '{"":"first","3":"second"}'], [1, '{"1":"first","3":"second"}']];
    }

    #[DataProvider('providePlaceholders')]
    public function testArrayPlaceholderExpansionKeepsOriginalTokenOrder(array $structure, string $expected)
    {
        self::assertSame($expected, $this->render(new StreamedJsonResponse($structure)));
    }

    public static function providePlaceholders(): array
    {
        return [
            [['__symfony_json__' => '__symfony_json__'], '{"__symfony_json__":"__symfony_json__"}'],
            [['value' => '__symfony_json__', 'object' => (object) ['key' => 'value']], '{"value":"__symfony_json__","object":{"key":"value"}}'],
            [['__symfony_json__' => ['nested' => 'value']], ':{"nested":"value"}}'],
        ];
    }

    public function testArrayWalkKeepsReferencedObjectReplacementVisible()
    {
        $value = (object) ['value' => 1];
        $structure = ['entry' => &$value];
        self::assertSame('{"entry":{"value":1}}', $this->render(new StreamedJsonResponse($structure)));
        self::assertSame('__symfony_json__', $value);
        self::assertSame(['entry' => '__symfony_json__'], $structure);
    }

    public function testTypedObjectReferenceFailsBeforeAnyOutput()
    {
        $owner = new class {
            public object $value;
        };
        $owner->value = (object) ['value' => 1];
        $response = new StreamedJsonResponse(['entry' => &$owner->value]);
        ob_start();
        try {
            try {
                $response->sendContent();
                self::fail('Replacing the typed reference must fail.');
            } catch (TypeError $error) {
                self::assertStringContainsString('of type object', $error->getMessage());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_json_leaf', array_column($error->getTrace(), 'function'), true));
            }
            self::assertSame('', ob_get_contents());
            self::assertSame($response, $response->sendContent());
        } finally {
            ob_end_clean();
        }
        self::assertSame(1, $owner->value->value);
    }

    public function testSerializableIterableUsesEncoderWithoutIterating()
    {
        $frames = [];
        $value = new class($frames) implements IteratorAggregate, JsonSerializable {
            public function __construct(private array &$frames)
            {
            }

            public function getIterator(): Traversable
            {
                throw new LogicException('JsonSerializable must win.');
            }

            public function jsonSerialize(): mixed
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return ['encoded' => true];
            }
        };
        self::assertSame('{"encoded":true}', $this->render(new StreamedJsonResponse($value)));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_json_data', $frames, true));
        self::assertSame('{"entry":{"encoded":true}}', $this->render(new StreamedJsonResponse(['entry' => $value])));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_json_array', $frames, true));
    }

    #[DataProvider('provideEncoding')]
    public function testEncodingFlagsKeepKeysAsStringsAndEmptyIterablesAsLists(int $flags, string $expected)
    {
        $value = (static function (): Generator { yield '12' => '12'; })();
        self::assertSame($expected, $this->render(new StreamedJsonResponse($value, 200, [], $flags)));
        self::assertSame('[]', $this->render(new StreamedJsonResponse(new ArrayIterator([]), 200, [], $flags)));
    }

    public static function provideEncoding(): array
    {
        return [[\JSON_NUMERIC_CHECK, '{"12":12}'], [\JSON_FORCE_OBJECT, '{"12":"12"}']];
    }

    #[DataProvider('provideFailures')]
    public function testStreamFailureKeepsEmittedPrefixAndDoesNotRetry(string $failure, string $prefix, string $errorClass)
    {
        $value = (static function () use ($failure): Generator {
            yield 0 => 1;
            if ('next' === $failure) {
                throw new RuntimeException('Iterator failed.');
            }
            yield 1 => \INF;
        })();
        $response = new StreamedJsonResponse($value);
        ob_start();
        try {
            try {
                $response->sendContent();
                self::fail('The stream must fail.');
            } catch (Throwable $error) {
                self::assertSame($errorClass, $error::class);
            }
            self::assertSame($prefix, ob_get_contents());
            self::assertSame($response, $response->sendContent());
            self::assertSame($prefix, ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public static function provideFailures(): array
    {
        return [['next', '[1', RuntimeException::class], ['encoding', '[1,', JsonException::class]];
    }

    public function testIteratorReadsCurrentBeforeKeyAndKeepsLiveReferences()
    {
        $calls = [];
        $iterator = new class($calls) implements Iterator {
            private bool $valid = true;
            private mixed $value = 'before';

            public function __construct(private array &$calls)
            {
            }

            public function rewind(): void
            {
                $this->calls[] = 'rewind';
            }

            public function valid(): bool
            {
                $this->calls[] = 'valid';

                return $this->valid;
            }

            public function &current(): mixed
            {
                $this->calls[] = 'current';

                return $this->value;
            }

            public function key(): mixed
            {
                $this->calls[] = 'key';
                $this->value = 'after';

                return 'name';
            }

            public function next(): void
            {
                $this->calls[] = 'next';
                $this->valid = false;
            }
        };
        self::assertSame('{"name":"after"}', $this->render(new StreamedJsonResponse($iterator)));
        self::assertSame(['rewind', 'valid', 'current', 'key', 'next', 'valid'], $calls);
    }

    public function testIteratorIsDestroyedBeforeClosingDelimiter()
    {
        $iterator = new class implements IteratorAggregate {
            public function getIterator(): Traversable
            {
                return new class implements Iterator {
                    private bool $valid = true;

                    public function rewind(): void
                    {
                    }

                    public function valid(): bool
                    {
                        return $this->valid;
                    }

                    public function current(): mixed
                    {
                        return 'item';
                    }

                    public function key(): mixed
                    {
                        return 0;
                    }

                    public function next(): void
                    {
                        $this->valid = false;
                    }

                    public function __destruct()
                    {
                        echo 'destroy';
                    }
                };
            }
        };
        self::assertSame('["item"destroy]', $this->render(new StreamedJsonResponse($iterator)));
    }

    public function testUnvisitedPlaceholderObjectIsReleasedBeforeExceptionReachesCaller()
    {
        $first = new class implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('Encoding failed.');
            }
        };
        $second = new stdClass();
        $weak = WeakReference::create($second);
        $response = new StreamedJsonResponse(['first' => &$first, 'second' => &$second]);
        $setting = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        ob_start();
        try {
            try {
                $response->sendContent();
                self::fail('Encoding must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Encoding failed.', $error->getMessage());
                self::assertNull($weak->get());
            }
            self::assertSame('{"first":', ob_get_contents());
            self::assertSame(['__symfony_json__', '__symfony_json__'], [$first, $second]);
        } finally {
            ob_end_clean();
            ini_set('zend.exception_ignore_args', $setting);
        }
    }

    #[DataProvider('provideContentTypes')]
    public function testDefaultMediaTypeUsesPhpTruthiness(?string $type, string $expected)
    {
        $response = new StreamedJsonResponse([], 200, null === $type ? [] : ['Content-Type' => $type]);
        self::assertSame($expected, $response->headers->get('Content-Type'));
    }

    public static function provideContentTypes(): array
    {
        return [[null, 'application/json'], ['', 'application/json'], ['0', 'application/json'], ['application/custom', 'application/custom']];
    }

    private function render(StreamedJsonResponse $response): string
    {
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
