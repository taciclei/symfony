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
        \StreamCliRecorder::record(['sent']);
        if (\StreamCliRecorder::$fail) {
            throw new \RuntimeException('Headers failed.');
        }

        return false;
    }

    function header(string $line, bool $replace = true, int $status = 0): void
    {
        \StreamCliRecorder::record(['header', $line, $replace, $status]);
    }

    function ob_flush(): bool
    {
        \StreamCliRecorder::record(['ob', 0 === (error_reporting() & \E_USER_WARNING)]);
        if (\StreamCliRecorder::$fail) {
            throw new \RuntimeException('Flush failed.');
        }
        trigger_error('Expected flush warning.', \E_USER_WARNING);

        return false;
    }

    function flush(): void
    {
        \StreamCliRecorder::record(['flush']);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\ResponseHeaderBag;
    use Symfony\Component\HttpFoundation\StreamedResponse;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class StreamCliRecorder
    {
        public static array $calls = [];
        public static array $frames = [];
        public static bool $fail = false;

        public static function record(array $call): void
        {
            self::$calls[] = $call;
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }

    function headers_send(int $status): void
    {
        StreamCliRecorder::record(['information', $status]);
    }

    $mode = $argv[1];
    $response = new StreamedResponse();
    $response->headers = new class extends ResponseHeaderBag {
        public function allPreserveCaseWithoutCookies(): array
        {
            return [];
        }

        public function getCookies(string $format = self::COOKIES_FLAT): array
        {
            return [];
        }
    };
    $errors = $warnings = $states = $steps = [];
    $flag = new ReflectionProperty(StreamedResponse::class, 'headersSent');
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, 0 === (error_reporting() & $severity), $message];

        return true;
    });
    ob_start();
    try {
        if (str_starts_with($mode, 'chunks')) {
            StreamCliRecorder::$fail = 'chunks-fail' === $mode;
            $response->setChunks((static function () use (&$steps): Generator {
                $steps[] = 'first';
                yield "one\xff\0";
                $steps[] = 'second';
                yield 'two';
            })());
            try {
                $response->sendContent();
            } catch (Throwable $error) {
                $errors[] = [$error::class, $error->getMessage()];
            }
            $response->sendContent();
        } else {
            $codes = match ($mode) {
                'information' => [103, 103, null, 103, 200],
                'failed-final' => [null, 103],
                'failed-information' => [103, 103, 200],
                'out-of-range' => [99, 103, 500],
            };
            foreach ($codes as $index => $code) {
                StreamCliRecorder::$fail = 0 === $index && str_starts_with($mode, 'failed-');
                try {
                    $response->sendHeaders($code);
                } catch (Throwable $error) {
                    $errors[] = [$error::class, $error->getMessage()];
                }
                $states[] = $flag->getValue($response);
            }
        }
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
        restore_error_handler();
    }
    $paths = [];
    foreach (['headers', 'content', 'chunks'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_http_stream_'.$operation, StreamCliRecorder::$frames, true);
    }
    echo json_encode([
        'native' => extension_loaded('symfony_rust'), 'paths' => $paths, 'calls' => StreamCliRecorder::$calls,
        'states' => $states, 'errors' => $errors, 'warnings' => $warnings, 'steps' => $steps, 'output' => base64_encode($output),
    ], \JSON_THROW_ON_ERROR);
}
