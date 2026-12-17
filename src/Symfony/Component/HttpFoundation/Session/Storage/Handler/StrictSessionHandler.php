<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

/**
 * Adds basic `SessionUpdateTimestampHandlerInterface` behaviors to another `SessionHandlerInterface`.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class StrictSessionHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
    private bool $doDestroy;

    public function __construct(
        private \SessionHandlerInterface $handler,
    ) {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'updater' => static function () use (&$handler) { return $handler instanceof \SessionUpdateTimestampHandlerInterface; },
                'error' => static function () use (&$handler) { throw new \LogicException(\sprintf('"%s" is already an instance of "SessionUpdateTimestampHandlerInterface", you cannot wrap it with "%s".', get_debug_type($handler), self::class)); },
            ];
            try {
                symfony_rust_core_handler_strict_construct([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if ($handler instanceof \SessionUpdateTimestampHandlerInterface) {
            throw new \LogicException(\sprintf('"%s" is already an instance of "SessionUpdateTimestampHandlerInterface", you cannot wrap it with "%s".', get_debug_type($handler), self::class));
        }
    }

    /**
     * Returns true if this handler wraps an internal PHP session save handler using \SessionHandler.
     *
     * @internal
     */
    public function isWrapper(): bool
    {
        return $this->handler instanceof \SessionHandler;
    }

    public function open(string $savePath, string $sessionName): bool
    {
        parent::open($savePath, $sessionName);

        return $this->handler->open($savePath, $sessionName);
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string|false
    {
        return $this->handler->read($sessionId);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->write($sessionId, $data);
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->handler->write($sessionId, $data);
    }

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $destroyed = null;
            $state = [&$destroyed];
            $calls = [
                'mark' => function () { $this->doDestroy = true; },
                'parent' => function () use (&$sessionId, &$destroyed) { $destroyed = parent::destroy($sessionId); },
                'pending' => fn () => $this->doDestroy,
                'destroy' => function () use (&$sessionId) { return $this->doDestroy($sessionId); },
                'result' => static function () use (&$destroyed) { return $destroyed; },
            ];
            try {
                return symfony_rust_core_handler_strict_destroy([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($destroyed);
            }
        }

        $this->doDestroy = true;
        $destroyed = parent::destroy($sessionId);

        return $this->doDestroy ? $this->doDestroy($sessionId) : $destroyed;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        $this->doDestroy = false;

        return $this->handler->destroy($sessionId);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function gc(int $maxlifetime): int|false
    {
        return $this->handler->gc($maxlifetime);
    }

    public function clear(): void
    {
        if (\extension_loaded('symfony_rust')) {
            $handler = $this->readHandler();
            $calls = [
                'clearable' => static fn () => $handler() instanceof ClearableSessionHandlerInterface,
                'clear' => static function () use ($handler) { $handler()->clear(); },
                'error' => fn () => throw new \LogicException(\sprintf('The session handler "%s" does not support clearing all sessions.', get_debug_type($this->handler))),
            ];
            try {
                symfony_rust_core_handler_clear(false, [&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if ($this->handler instanceof ClearableSessionHandlerInterface) {
            $this->handler->clear();

            return;
        }

        throw new \LogicException(\sprintf('The session handler "%s" does not support clearing all sessions.', get_debug_type($this->handler)));
    }

    private function readHandler(): \Closure
    {
        return fn () => $this->handler;
    }
}
