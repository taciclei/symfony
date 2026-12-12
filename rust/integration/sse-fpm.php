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
    function flush(): void
    {
        \SseFpm::$operations[] = 'flush';
        \SseFpm::mark();
        ('flush')();
    }
    function preg_split(...$arguments): array|false
    {
        \SseFpm::mark();

        return ('preg_split')(...$arguments);
    }
    function str_replace(...$arguments): string|array
    {
        \SseFpm::mark();

        return ('str_replace')(...$arguments);
    }
    function is_iterable(mixed $value): bool
    {
        \SseFpm::mark();

        return ('is_iterable')($value);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\EventStreamResponse;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\ServerEvent;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class SseFpm
    {
        public static array $frames = [];
        public static array $steps = [];
        public static array $operations = [];

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }

        public static function acknowledge(string $path): void
        {
            $deadline = microtime(true) + 3;
            while (!is_file($path)) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('The first event was not received before advancing.');
                }
                usleep(1000);
                clearstatcache(true, $path);
            }
            self::$steps[] = 'ack';
        }
    }
    class SseFpmResponse extends EventStreamResponse
    {
        protected ?Closure $callback = null {
            get {
                SseFpm::mark();

                return $this->callback;
            }
        }

        public static function closeOutputBuffers(int $targetLevel, bool $flush): void
        {
            SseFpm::mark();
            SseFpm::$operations[] = 'close';
            parent::closeOutputBuffers($targetLevel, $flush);
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $ack = $_SERVER['SYMFONY_SSE_ACK'];
    $callback = static function () use ($mode, $ack): Generator {
        if ('recovery' === $mode) {
            SseFpm::$steps[] = 'recovery';
            yield new ServerEvent('recovered');
        } elseif ('data' === $mode) {
            yield new ServerEvent((static function () use ($ack): Generator {
                SseFpm::$steps[] = 'first';
                yield 'first';
                SseFpm::acknowledge($ack);
                SseFpm::$steps[] = 'second';
                yield 'second';
            })(), 'tick', null, "i\r\n1", 'start');
        } else {
            SseFpm::$steps[] = 'first';
            yield new ServerEvent('first', 'tick', 'retry' === $mode ? 25 : null, "i\r\n1", 'start');
            SseFpm::acknowledge($ack);
            SseFpm::$steps[] = 'second';
            if ('error' === $mode) {
                throw new RuntimeException('Event production failed.');
            }
            yield 'invalid' === $mode ? 42 : new ServerEvent('second');
            if ('retry' === $mode) {
                SseFpm::$steps[] = 'third';
                yield new ServerEvent('third');
            }
        }
        SseFpm::$steps[] = 'done';
    };
    $response = new SseFpmResponse($callback, 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT'], 50);
    if ('head' === $mode) {
        $response->headers->set('Content-Length', '123');
        $response->prepare(Request::create('/', 'HEAD'));
    } elseif ('empty' === $mode) {
        $response->setStatusCode(204)->prepare(Request::create('/'));
    }
    $error = null;
    try {
        $response->send(false);
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught instanceof TypeError ? 'type' : $caught->getMessage()];
    }
    $response->sendContent();
    $response->sendHeaders();
    $paths = [];
    foreach (['callback', 'events', 'send', 'head', 'data'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_http_sse_'.$operation, SseFpm::$frames, true);
    }
    file_put_contents($_SERVER['SYMFONY_SSE_FILE'], json_encode([
        'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
        'paths' => $paths, 'steps' => SseFpm::$steps, 'operations' => SseFpm::$operations, 'error' => $error, 'ack' => is_file($ack),
    ], \JSON_THROW_ON_ERROR));
}
