<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Proxy;

use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

/**
 * @author Drak <drak@zikula.org>
 */
class SessionHandlerProxy extends AbstractProxy implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    public function __construct(
        protected \SessionHandlerInterface $handler,
    ) {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'wrapper' => function () use (&$handler) { $this->wrapper = $handler instanceof \SessionHandler; },
                'internal' => fn () => $this->wrapper,
                'strict' => static function () use (&$handler) { return $handler instanceof StrictSessionHandler; },
                'is_wrapper' => static function () use (&$handler) {
                    \assert($handler instanceof StrictSessionHandler);

                    return $handler->isWrapper();
                },
                'engine_name' => function () { $this->saveHandlerName = \ini_get('session.save_handler'); },
                'user_name' => function () { $this->saveHandlerName = 'user'; },
            ];
            try {
                symfony_rust_handler_proxy_construct([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        $this->wrapper = $handler instanceof \SessionHandler;
        $this->saveHandlerName = $this->wrapper || ($handler instanceof StrictSessionHandler && $handler->isWrapper()) ? \ini_get('session.save_handler') : 'user';
    }

    public function getHandler(): \SessionHandlerInterface
    {
        return $this->handler;
    }

    // \SessionHandlerInterface

    public function open(string $savePath, string $sessionName): bool
    {
        return $this->handler->open($savePath, $sessionName);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        return $this->handler->read($sessionId);
    }

    public function write(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->handler->write($sessionId, $data);
    }

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        return $this->handler->destroy($sessionId);
    }

    public function gc(int $maxlifetime): int|false
    {
        return $this->handler->gc($maxlifetime);
    }

    public function create_sid(): string
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'create' => static fn () => session_create_id(),
                'error' => static fn () => throw new \RuntimeException('Unable to create a session ID.'),
            ];
            try {
                return symfony_rust_handler_proxy_id([&$calls]);
            } finally {
                $calls = [];
            }
        }

        return session_create_id() ?: throw new \RuntimeException('Unable to create a session ID.');
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'updater' => fn () => $this->handler instanceof \SessionUpdateTimestampHandlerInterface,
                'validate' => function () use (&$sessionId) { return $this->handler->validateId($sessionId); },
            ];
            try {
                return symfony_rust_handler_proxy_validate([&$calls]);
            } finally {
                $calls = [];
            }
        }

        return !$this->handler instanceof \SessionUpdateTimestampHandlerInterface || $this->handler->validateId($sessionId);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'updater' => fn () => $this->handler instanceof \SessionUpdateTimestampHandlerInterface,
                'update' => function () use (&$sessionId, &$data) { return $this->handler->updateTimestamp($sessionId, $data); },
                'write' => function () use (&$sessionId, &$data) { return $this->write($sessionId, $data); },
            ];
            try {
                return symfony_rust_handler_proxy_update([&$calls]);
            } finally {
                $calls = [];
            }
        }

        return $this->handler instanceof \SessionUpdateTimestampHandlerInterface ? $this->handler->updateTimestamp($sessionId, $data) : $this->write($sessionId, $data);
    }
}
