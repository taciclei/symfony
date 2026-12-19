<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation {
    function headers_sent(): bool
    {
        \ResponseTransportRecorder::record(['sent']);

        return 'sent' === \ResponseTransportRecorder::$mode;
    }

    function header(string $value, bool $replace = true, int $code = 0): void
    {
        \ResponseTransportRecorder::record(['header', base64_encode($value), $replace, $code]);
    }

    function header_remove(string $name): void
    {
        \ResponseTransportRecorder::record(['remove', $name]);
    }

    function ob_get_status(bool $full = false): array
    {
        \ResponseTransportRecorder::record(['buffers', $full]);

        return \ResponseTransportRecorder::$buffers;
    }

    function ob_end_flush(): bool
    {
        \ResponseTransportRecorder::record(['end', 'flush']);

        return true;
    }

    function ob_end_clean(): bool
    {
        \ResponseTransportRecorder::record(['end', 'clean']);

        return true;
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Cookie;
    use Symfony\Component\HttpFoundation\Response;
    use Symfony\Component\HttpFoundation\ResponseHeaderBag;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class ResponseTransportRecorder
    {
        public static string $mode;
        public static array $calls = [];
        public static array $frames = [];
        public static array $buffers = [];
        public static ?WeakReference $weak = null;

        public static function record(array $call): void
        {
            self::$calls[] = $call;
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }

    $mode = ResponseTransportRecorder::$mode = $argv[1];
    if ('unsupported' !== $mode) {
        function headers_send(int $code): void
        {
            ResponseTransportRecorder::record(['information', $code]);
        }
    }
    if (in_array($mode, ['fastcgi', 'both', 'no-flush'], true)) {
        function fastcgi_finish_request(): bool
        {
            ResponseTransportRecorder::record(['fastcgi']);

            return true;
        }
    }
    if (in_array($mode, ['litespeed', 'both'], true)) {
        function litespeed_finish_request(): bool
        {
            ResponseTransportRecorder::record(['litespeed']);

            return true;
        }
    }
    $headers = new class extends ResponseHeaderBag {
        public array $rows = ['X-Multi' => ['a', 'b'], 'content-TYPE' => ['text/plain'], 'X-Empty' => []];
        public array $cookieRows = [];

        public function allPreserveCaseWithoutCookies(): array
        {
            ResponseTransportRecorder::record(['all', func_get_args()]);
            if ('throw' === ResponseTransportRecorder::$mode) {
                $value = new class implements Stringable {
                    public function __toString(): string
                    {
                        throw new RuntimeException('Conversion failed.');
                    }
                };
                ResponseTransportRecorder::$weak = WeakReference::create($value);

                return ['X-First' => ['one'], 'X-Fail' => [$value]];
            }

            return $this->rows;
        }

        public function getCookies(string $format = self::COOKIES_FLAT): array
        {
            ResponseTransportRecorder::record(['cookies', func_get_args()]);

            return $this->cookieRows;
        }
    };
    $response = new Response('body', 200, $headers);
    $headers->cookieRows = [Cookie::create('sid', 'value')];
    ResponseTransportRecorder::$calls = ResponseTransportRecorder::$frames = [];
    $error = null;
    $warnings = [];
    set_error_handler(static function (int $number, string $message) use (&$warnings): bool {
        $warnings[] = [$number, $message];

        return true;
    });
    try {
        if (in_array($mode, ['fastcgi', 'litespeed', 'both', 'no-flush'], true)) {
            $response = new class extends Response {
                public function sendHeaders(?int $statusCode = null): static
                {
                    ResponseTransportRecorder::record(['send_headers', func_get_args()]);

                    return $this;
                }

                public function sendContent(): static
                {
                    ResponseTransportRecorder::record(['send_content', func_get_args()]);

                    return $this;
                }
            };
            $response->send('no-flush' !== $mode);
        } elseif (str_starts_with($mode, 'buffers-')) {
            ResponseTransportRecorder::$buffers = match ($mode) {
                'buffers-flags' => [['flags' => 112], ['flags' => 64], ['flags' => 112]],
                'buffers-legacy' => [['del' => false], ['del' => true, 'flags' => 0], ['flags' => 112]],
                'buffers-clean' => [['flags' => 80], ['flags' => 80]],
                'buffers-sparse' => [8 => ['flags' => 112]],
                'buffers-empty' => [],
            };
            Response::closeOutputBuffers('buffers-empty' === $mode ? -1 : 0, 'buffers-clean' !== $mode);
        } elseif ('information' === $mode) {
            $response->sendHeaders(103);
            $response->sendHeaders(103);
            $headers->rows['X-Multi'] = ['b', 'c'];
            $headers->rows['content-TYPE'] = ['text/html'];
            $response->sendHeaders(103);
            $response->sendHeaders(201);
        } elseif ('addition' === $mode) {
            $headers->rows = ['X-Multi' => ['a']];
            $response->sendHeaders(103);
            $headers->rows['X-Multi'][] = 'b';
            $response->sendHeaders(103);
        } elseif ('convert' === $mode) {
            $headers->rows = ['X-Value' => [new class($response) implements Stringable {
                public function __construct(private Response $response)
                {
                }

                public function __toString(): string
                {
                    $this->response->setStatusCode(202);

                    return "value\xff\0";
                }
            }]];
            $response->sendHeaders();
        } elseif ('iterator' === $mode) {
            $headers->rows = [7 => new ArrayIterator(['one', 'two'])];
            $response->sendHeaders();
        } elseif ('scalar' === $mode) {
            $headers->rows = ['X-Scalar' => 42];
            $response->sendHeaders();
        } else {
            $response->sendHeaders('unsupported' === $mode ? 103 : null);
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
    } finally {
        restore_error_handler();
    }
    $sent = new ReflectionProperty(Response::class, 'sentHeaders');
    $paths = [];
    foreach (['headers', 'send', 'close_buffers'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_http_response_'.$operation, ResponseTransportRecorder::$frames, true);
    }
    echo json_encode([
        'native' => extension_loaded('symfony_rust'), 'paths' => $paths, 'calls' => ResponseTransportRecorder::$calls,
        'sent' => $sent->isInitialized($response) ? $sent->getValue($response) : [], 'warnings' => $warnings, 'error' => $error,
        'collected' => null === ResponseTransportRecorder::$weak || null === ResponseTransportRecorder::$weak->get(),
    ], \JSON_THROW_ON_ERROR);
}
