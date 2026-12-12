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
    function connection_aborted(): int
    {
        \SseCli::mark();
        \SseCli::$steps[] = 'aborted';
        if ('aborted-error' === \SseCli::$mode) {
            throw new \RuntimeException('Connection failed.');
        }

        return str_starts_with(\SseCli::$mode, 'abort-') ? 1 : 0;
    }
    function is_iterable(mixed $value): bool
    {
        \SseCli::mark();

        return $value instanceof \SseCliData ? false : ('is_iterable')($value);
    }
    function preg_split(...$arguments): array|false
    {
        \SseCli::mark();

        return ('preg_split')(...$arguments);
    }
    function str_replace(...$arguments): string|array
    {
        \SseCli::mark();

        return ('str_replace')(...$arguments);
    }
    function flush(): void
    {
        \SseCli::$steps[] = 'flush';
    }
}

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';

    use Symfony\Component\HttpFoundation\EventStreamResponse;
    use Symfony\Component\HttpFoundation\ServerEvent;

    final class SseCli
    {
        public static string $mode;
        public static array $steps = [];
        public static array $frames = [];

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }
    class SseCliData extends ArrayIterator implements Stringable
    {
        public function __toString(): string
        {
            return 'coerced';
        }
    }
    class SseCliEvent extends ServerEvent
    {
        public function getRetry(): ?int
        {
            SseCli::mark();

            return parent::getRetry();
        }
    }
    class SseCliResponse extends EventStreamResponse
    {
        public function sendEvent(ServerEvent $event): static
        {
            SseCli::mark();
            SseCli::$steps[] = 'send';
            if ('send-error' === SseCli::$mode) {
                throw new RuntimeException('Send failed.');
            }

            return parent::sendEvent($event);
        }

        public static function closeOutputBuffers(int $targetLevel, bool $flush): void
        {
            SseCli::$steps[] = 'close';
        }
    }
    SseCli::$mode = $argv[1];
    $callback = static function (EventStreamResponse $response): mixed {
        SseCli::$steps[] = 'callback';
        $first = new SseCliEvent('forced-data' === SseCli::$mode ? new SseCliData([]) : 'one', 'notice', null, "a\nb", 'note');
        $second = new SseCliEvent('two');
        if ('noniterable' === SseCli::$mode) {
            return false;
        }
        if ('invalid-event' === SseCli::$mode) {
            return [42];
        }
        if (in_array(SseCli::$mode, ['current-error', 'unused-key'], true)) {
            return new class($first) implements Iterator {
                private bool $valid = true;

                public function __construct(private ServerEvent $event)
                {
                }

                public function rewind(): void
                {
                    SseCli::$steps[] = 'rewind';
                }

                public function valid(): bool
                {
                    SseCli::$steps[] = 'valid';

                    return $this->valid;
                }

                public function current(): mixed
                {
                    SseCli::$steps[] = 'current';
                    if ('current-error' === SseCli::$mode) {
                        throw new RuntimeException('Current failed.');
                    }

                    return $this->event;
                }

                public function key(): mixed
                {
                    throw new LogicException('Unused key.');
                }

                public function next(): void
                {
                    SseCli::$steps[] = 'next';
                    $this->valid = false;
                }
            };
        }
        if (in_array(SseCli::$mode, ['continue', 'abort-generator', 'aborted-error'], true)) {
            return (static function () use ($first, $second): Generator {
                try {
                    SseCli::$steps[] = 'first';
                    yield $first;
                    SseCli::$steps[] = 'second';
                    yield $second;
                    SseCli::$steps[] = 'done';
                } finally {
                    SseCli::$steps[] = 'closed';
                }
            })();
        }

        return [$first, $second];
    };
    $response = new SseCliResponse($callback, 200, [], 50);
    ob_start();
    $error = null;
    try {
        $response->sendContent();
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught instanceof TypeError ? 'type' : $caught->getMessage()];
    }
    $response->sendContent();
    $output = ob_get_clean();
    $paths = [];
    foreach (['events', 'send', 'head', 'data'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_http_sse_'.$operation, SseCli::$frames, true);
    }
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'paths' => $paths, 'steps' => SseCli::$steps, 'error' => $error, 'output' => base64_encode($output)], \JSON_THROW_ON_ERROR);
}
