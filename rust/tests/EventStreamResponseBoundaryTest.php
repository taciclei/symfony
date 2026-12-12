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
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;

final class EventStreamResponseBoundaryTest extends TestCase
{
    #[DataProvider('provideHeaders')]
    public function testDefaultHeadersUseExactCaseUnionAndKeepExplicitNull(array $headers, ?string $type, string $connection)
    {
        $original = $headers;
        $response = new EventStreamResponse(null, 201, $headers, 0);
        self::assertSame($type, $response->headers->get('Content-Type'));
        self::assertSame($connection, $response->headers->get('Connection'));
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(0, $response->getRetry());
        self::assertSame($original, $headers);
    }

    public static function provideHeaders(): array
    {
        return [[[], 'text/event-stream', 'keep-alive'], [['Content-Type' => null, 'Connection' => 'close'], null, 'close'], [['content-type' => 'custom', 'connection' => 'close'], 'text/event-stream', 'keep-alive']];
    }

    public function testFirstCallbackReceivesResponseAndReplacementUsesParentCallable()
    {
        $calls = [];
        $first = static function (...$arguments) use (&$calls) {
            $calls[] = $arguments;

            return 'ignored';
        };
        $response = new EventStreamResponse($first);
        $response->getCallback()();
        $response->getCallback()();
        self::assertSame([[$response], [$response]], $calls);
        $second = static function (...$arguments) use (&$calls) { $calls[] = $arguments; };
        self::assertSame($response, $response->setCallback($second));
        self::assertSame($second, $response->getCallback());
        $response->sendContent();
        self::assertSame([], $calls[2]);
        $response->sendContent();
        self::assertCount(3, $calls);
    }

    public function testCallbackSelectionKeepsHookAndNativePolicy()
    {
        $frames = [];
        $response = new class($frames) extends EventStreamResponse {
            protected ?Closure $callback = null {
                get {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return $this->callback;
                }
            }

            public function __construct(public array &$frames)
            {
                parent::__construct();
            }
        };
        $response->setCallback(static fn () => null);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_sse_callback', $frames, true));
    }

    public function testFallbackTracksExplicitRetryAndSubsequentResponseChanges()
    {
        $response = new EventStreamResponse(null, 200, [], 100);
        $events = [new ServerEvent('a'), new ServerEvent('b'), new ServerEvent('c', null, 20), new ServerEvent('d', null, 0), new ServerEvent('e', null, -3)];
        ob_start();
        try {
            foreach ($events as $event) {
                self::assertSame($response, $response->sendEvent($event));
            }
            $response->setRetry(200);
            $last = new ServerEvent('f');
            $response->sendEvent($last);
            self::assertSame("retry: 100\ndata: a\n\ndata: b\n\nretry: 20\ndata: c\n\nretry: 100\ndata: d\n\ndata: e\n\nretry: 200\ndata: f\n\n", ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame([100, null, 20, 100, -3, 200], array_map(static fn ($event) => $event->getRetry(), [...$events, $last]));
    }

    public function testLastRetryIsWrittenBeforeVirtualSetterFailure()
    {
        $response = new EventStreamResponse(null, 200, [], 25);
        $event = new class('first') extends ServerEvent {
            public function setRetry(?int $retry): static
            {
                throw new RuntimeException('Rejected retry.');
            }
        };
        ob_start();
        try {
            try {
                $response->sendEvent($event);
                self::fail('The virtual setter must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Rejected retry.', $error->getMessage());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_sse_send', array_column($error->getTrace(), 'function'), true));
            }
            self::assertSame('', ob_get_contents());
            $next = new ServerEvent('next');
            $response->sendEvent($next);
            self::assertNull($next->getRetry());
            self::assertSame("data: next\n\n", ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testEventIteratorDoesNotReadKeysAndKeepsBinaryParts()
    {
        $event = new class('unused') extends ServerEvent {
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
                        return "raw\xff\0";
                    }

                    public function key(): mixed
                    {
                        throw new LogicException('Unused key.');
                    }

                    public function next(): void
                    {
                        $this->valid = false;
                    }
                };
            }
        };
        ob_start();
        try {
            (new EventStreamResponse())->sendEvent($event);
            self::assertSame("raw\xff\0", ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testSendFailureDoesNotAdvanceEventsAndReleasesUnvisitedObjects()
    {
        $event = new class('first') extends ServerEvent {};
        $second = new ServerEvent('second');
        $weak = WeakReference::create($second);
        $response = new class extends EventStreamResponse {
            public function sendEvent(ServerEvent $event): static
            {
                throw new RuntimeException('Send failed.');
            }
        };
        $response->setCallback(static function () use (&$event, &$second): array {
            $events = [$event, $second];
            $event = $second = null;

            return $events;
        });
        $setting = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $response->sendContent();
                self::fail('Sending must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Send failed.', $error->getMessage());
                self::assertNull($weak->get());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_sse_events', array_column($error->getTrace(), 'function'), true));
            }
            self::assertSame($response, $response->sendContent());
        } finally {
            ini_set('zend.exception_ignore_args', $setting);
        }
    }
}
