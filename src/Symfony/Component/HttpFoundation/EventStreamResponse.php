<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

/**
 * Represents a streaming HTTP response for sending server events
 * as part of the Server-Sent Events (SSE) streaming technique.
 *
 * To broadcast events to multiple users at once, for long-running
 * connections and for high-traffic websites, prefer using the Mercure
 * Symfony Component, which relies on Software designed for these use
 * cases: https://symfony.com/doc/current/mercure.html
 *
 * @see ServerEvent
 *
 * @author Yonel Ceruto <open@yceruto.dev>
 *
 * Example usage:
 *
 *     return new EventStreamResponse(function () {
 *         yield new ServerEvent(time());
 *
 *         sleep(1);
 *
 *         yield new ServerEvent(time());
 *     });
 */
class EventStreamResponse extends StreamedResponse
{
    private ?int $lastRetry = null;

    /**
     * @param int|null $retry The number of milliseconds the client should wait
     *                        before reconnecting in case of network failure
     */
    public function __construct(?callable $callback = null, int $status = 200, array $headers = [], private ?int $retry = null)
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $headers = symfony_rust_http_sse_headers($headers);
            parent::__construct($callback, $status, $headers);

            return;
        }

        $headers += [
            'Connection' => 'keep-alive',
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate, max-age=0',
            'X-Accel-Buffering' => 'no',
            'Incremental' => '?1',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];

        parent::__construct($callback, $status, $headers);
    }

    public function setCallback(callable $callback): static
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_http_sse_callback([
                'present' => fn () => $this->callback,
                'parent' => fn () => parent::setCallback($callback),
                'wrap' => function () use ($callback): void {
                    $this->callback = function () use ($callback) {
                        $events = null;
                        /** @var ServerEvent|null $event */
                        $event = null;
                        try {
                            symfony_rust_http_sse_events([&$event], [
                                // PHP resolves is_iterable before invoking the application callback.
                                'iterable' => function () use ($callback, &$events) { return is_iterable($events = $callback($this)); },
                                'values' => static function () use (&$events) { return $events; },
                                'send' => function () use (&$event): void { $this->sendEvent($event); },
                                'aborted' => static fn () => connection_aborted(),
                            ]);
                        } finally {
                            $events = null;
                            $event = null;
                        }
                    };
                },
            ]);

            return $this;
        }

        if ($this->callback) {
            return parent::setCallback($callback);
        }

        $this->callback = function () use ($callback) {
            if (is_iterable($events = $callback($this))) {
                foreach ($events as $event) {
                    $this->sendEvent($event);

                    if (connection_aborted()) {
                        break;
                    }
                }
            }
        };

        return $this;
    }

    /**
     * Sends a server event to the client.
     *
     * @return $this
     */
    public function sendEvent(ServerEvent $event): static
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $part = null;
            try {
                symfony_rust_http_sse_send($event, \PHP_SAPI, [&$part], [
                    'retry' => fn () => $this->retry,
                    'last' => fn () => $this->lastRetry,
                    'remember' => function (?int $retry): void { $this->lastRetry = $retry; },
                    'emit' => static function () use (&$part): void { echo $part; },
                    'close' => static fn () => static::closeOutputBuffers(0, true),
                    'flush' => static fn () => flush(),
                ]);
            } finally {
                $part = null;
            }

            return $this;
        }

        if (($retry = $event->getRetry()) > 0) {
            $this->lastRetry = $retry;
        } elseif ($this->retry > 0 && $this->retry !== $this->lastRetry) {
            $event->setRetry($this->lastRetry = $this->retry);
        }

        foreach ($event as $part) {
            echo $part;

            if (!\in_array(\PHP_SAPI, ['cli', 'phpdbg', 'embed'], true)) {
                static::closeOutputBuffers(0, true);
                flush();
            }
        }

        return $this;
    }

    public function getRetry(): ?int
    {
        return $this->retry;
    }

    public function setRetry(int $retry): void
    {
        $this->retry = $retry;
    }
}
