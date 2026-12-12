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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class JsonResponseBoundaryTest extends TestCase
{
    #[DataProvider('provideConstruction')]
    public function testConstructionKeepsDefaultObjectRawValidationAndVirtualSelection(mixed $data, bool $raw, string $method, mixed $expected)
    {
        $response = new class($data, 202, [], $raw) extends JsonResponse {
            public array $calls = [];
            public array $frames = [];

            public function setData(mixed $data = []): static
            {
                $this->calls[] = ['data', $data instanceof ArrayObject ? 'default object' : $data, func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }

            public function setJson(string $json): static
            {
                $this->calls[] = ['json', $json, func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }
        };
        self::assertSame([[$method, $expected, 1]], $response->calls);
        self::assertSame(202, $response->getStatusCode());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_json_initialize', $response->frames, true));
    }

    public static function provideConstruction(): array
    {
        return [[null, false, 'data', 'default object'], [false, false, 'data', false], [42, true, 'json', '42'], ["raw\xff\0", true, 'json', "raw\xff\0"]];
    }

    #[DataProvider('provideInvalidRaw')]
    public function testInvalidRawInputFailsAfterParentInitialization(mixed $data, string $type)
    {
        $response = new class extends JsonResponse {
            public function __construct()
            {
            }

            public function initialize(mixed $data): void
            {
                parent::__construct($data, 202, ['X-Before' => 'yes'], true);
            }
        };
        try {
            $response->initialize($data);
            self::fail('Invalid raw data must fail.');
        } catch (TypeError $error) {
            self::assertSame('"Symfony\\Component\\HttpFoundation\\JsonResponse::__construct": If $json is set to true, argument $data must be a string or object implementing __toString(), "'.$type.'" given.', $error->getMessage());
        }
        self::assertSame([202, '', 'yes'], [$response->getStatusCode(), $response->getContent(), $response->headers->get('X-Before')]);
    }

    public static function provideInvalidRaw(): array
    {
        return [[null, 'null'], [true, 'bool'], [[], 'array'], [new stdClass(), 'stdClass']];
    }

    #[DataProvider('provideCallbacks')]
    public function testCallbackValidationKeepsUnicodeReservedNamesAndPriorState(?string $callback, bool $valid)
    {
        $response = new class(['value' => 1]) extends JsonResponse {
            public array $frames = [];

            protected function update(): static
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::update();
            }
        };
        $response->setCallback('before');
        if (!$valid) {
            try {
                $response->setCallback($callback);
                self::fail('Invalid callback must fail.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('The callback name is not valid.', $error->getMessage());
            }
            self::assertSame('/**/before({"value":1});', $response->getContent());

            return;
        }
        self::assertSame($response, $response->setCallback($callback));
        self::assertSame(null === $callback ? '{"value":1}' : '/**/'.$callback.'({"value":1});', $response->getContent());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_json_callback', $response->frames, true));
    }

    public static function provideCallbacks(): array
    {
        return [[null, true], ['foo.bar[0]', true], ['ಠ_ಠ["foo"].bar[0]', true], ["name\n", true], ['$value', true], ['false', false], ['yield', false], ['foo..bar', false], ['foo["a.b"]', false], ["bad\xff", false], ['', false]];
    }

    public function testCallbackRetainsPcreLimitsAndFailedValidationDoesNotWrite()
    {
        $response = new JsonResponse();
        $response->setCallback('before');
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '0');
            try {
                $response->setCallback('otherwiseValid');
                self::fail('PCRE limit must reject the callback.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('The callback name is not valid.', $error->getMessage());
            }
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            self::assertSame('/**/before({});', $response->getContent());
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testSerializationRereadsOptionsAfterUserCallback()
    {
        $response = new class extends JsonResponse {
            public array $frames = [];

            public function options(int $options): void
            {
                $this->encodingOptions = $options;
            }

            public function setJson(string $json): static
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::setJson($json);
            }

            public function getEncodingOptions(): int
            {
                throw new LogicException('The virtual getter must not be called.');
            }
        };
        $response->options(0);
        $value = new class($response) implements JsonSerializable {
            public function __construct(private object $response)
            {
            }

            public function jsonSerialize(): mixed
            {
                $this->response->options(\JSON_THROW_ON_ERROR);

                return \INF;
            }
        };
        self::assertSame($response, $response->setData($value));
        self::assertSame('', $response->getContent());
        self::assertSame(\JSON_ERROR_INF_OR_NAN, json_last_error());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_json_data', $response->frames, true));
    }

    #[DataProvider('provideSerializationErrors')]
    public function testSerializationKeepsErrorFlagsAndPartialOutput(int $options, ?string $errorClass, ?string $content)
    {
        $response = new class extends JsonResponse {
            public function options(int $options): void
            {
                $this->encodingOptions = $options;
            }
        };
        $response->options($options);
        try {
            $response->setData(\INF);
            self::assertNull($errorClass);
        } catch (Throwable $error) {
            self::assertSame($errorClass, $error::class);
            self::assertSame('Inf and NaN cannot be JSON encoded', $error->getMessage());
        }
        self::assertSame($content ?? '{}', $response->getContent());
    }

    public static function provideSerializationErrors(): array
    {
        return [[0, InvalidArgumentException::class, null], [\JSON_THROW_ON_ERROR, JsonException::class, null], [\JSON_PARTIAL_OUTPUT_ON_ERROR, InvalidArgumentException::class, null], [\JSON_THROW_ON_ERROR | \JSON_PARTIAL_OUTPUT_ON_ERROR, null, '0']];
    }

    #[DataProvider('provideExceptions')]
    public function testSerializerExceptionUnwrappingKeepsExactClassPrefixAndIdentity(string $kind)
    {
        $previous = new Error('Previous failure.');
        $error = match ($kind) {
            'unwrap' => new Exception('Failed calling serializer.', 0, $previous),
            'subclass' => new RuntimeException('Failed calling serializer.', 0, $previous),
            'prefix' => new Exception('Other failure.', 0, $previous),
            'absent' => new Exception('Failed calling serializer.'),
            'error' => new Error('Failed calling serializer.', 0, $previous),
        };
        $response = new JsonResponse();
        try {
            $response->setData(new class($error) implements JsonSerializable {
                public function __construct(private Throwable $error)
                {
                }

                public function jsonSerialize(): mixed
                {
                    throw $this->error;
                }
            });
            self::fail('Serialization must fail.');
        } catch (Throwable $caught) {
            self::assertSame('unwrap' === $kind ? $previous : $error, $caught);
        }
        self::assertSame('{}', $response->getContent());
    }

    public static function provideExceptions(): array
    {
        return [['unwrap'], ['subclass'], ['prefix'], ['absent'], ['error']];
    }

    #[DataProvider('provideContentTypes')]
    public function testUpdateKeepsExactContentTypeSelectionAndLiveHeaders(?string $type, string $expected)
    {
        $response = new JsonResponse();
        $headers = new class extends ResponseHeaderBag {
            public array $frames = [];

            public function has(string $key): bool
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::has($key);
            }
        };
        if (null !== $type) {
            $headers->set('Content-Type', $type);
        }
        $response->headers = $headers;
        $response->setJson('{"raw":true}');
        self::assertSame($expected, $headers->get('Content-Type'));
        self::assertSame('{"raw":true}', $response->getContent());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_json_update', $headers->frames, true));
    }

    public static function provideContentTypes(): array
    {
        return [[null, 'application/json'], ['text/javascript', 'application/json'], ['text/javascript; charset=utf-8', 'text/javascript; charset=utf-8'], ['application/custom', 'application/custom']];
    }

    public function testJsonpReadsChangedCallbackAndDataAfterHeaderMutation()
    {
        $response = new class extends JsonResponse {
            public function apply(): static
            {
                return $this->update();
            }

            public function raw(?string $callback, mixed $data): void
            {
                $this->callback = $callback;
                $this->data = $data;
            }
        };
        $headers = new class($response) extends ResponseHeaderBag {
            public function __construct(private object $response)
            {
                parent::__construct();
            }

            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                parent::set($key, $values, $replace);
                if ('Content-Type' === $key) {
                    $this->response->raw('after', "raw\xff\0");
                }
            }
        };
        $response->headers = $headers;
        $response->raw('0', 'before');
        self::assertSame($response, $response->apply());
        self::assertSame("/**/after(raw\xff\0);", $response->getContent());
    }

    #[DataProvider('provideTemporaryData')]
    public function testTemporaryDataIsReleasedBeforeTypedContentCall(bool $fail)
    {
        $response = new class extends JsonResponse {
            public bool $armed = false;
            public bool $fail = false;
            public array $calls = [];
            protected mixed $data {
                get {
                    if (!$this->armed) {
                        return $this->data;
                    }

                    return new class($this) implements Stringable {
                        public function __construct(private object $response)
                        {
                        }

                        public function __toString(): string
                        {
                            $this->response->calls[] = 'string';

                            return 'value';
                        }

                        public function __destruct()
                        {
                            $this->response->calls[] = 'destroy';
                            if ($this->response->fail) {
                                throw new RuntimeException('Temporary data failed.');
                            }
                        }
                    };
                }
            }

            public function setContent(?string $content): static
            {
                $this->calls[] = 'content';

                return parent::setContent($content);
            }

            public function apply(): static
            {
                return $this->update();
            }
        };
        $response->calls = [];
        $response->armed = true;
        $response->fail = $fail;
        try {
            $response->apply();
            self::assertFalse($fail);
        } catch (RuntimeException $error) {
            self::assertTrue($fail);
            self::assertSame('Temporary data failed.', $error->getMessage());
        }
        self::assertSame(['string', 'destroy', 'content'], $response->calls);
        self::assertSame('value', $response->getContent());
    }

    public static function provideTemporaryData(): array
    {
        return [[false], [true]];
    }

    public function testHeaderReceiverIsReleasedBeforeContentTypeMutation()
    {
        $calls = [];
        $response = new JsonResponse();
        $response->headers = new class($response, $calls) extends ResponseHeaderBag {
            public function __construct(private JsonResponse $response, private array &$calls)
            {
                parent::__construct();
            }

            public function has(string $key): bool
            {
                $this->calls[] = 'has';
                $this->response->headers = new ResponseHeaderBag();

                return false;
            }

            public function __destruct()
            {
                $this->calls[] = 'destroy';
                throw new RuntimeException('Header receiver failed.');
            }
        };
        try {
            $response->setJson('after');
            self::fail('The header destructor must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Header receiver failed.', $error->getMessage());
        }
        self::assertSame(['has', 'destroy'], $calls);
        self::assertSame('{}', $response->getContent());
        self::assertFalse($response->headers->has('Content-Type'));
    }
}
