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
 * Migrating session handler for migrating from one handler to another. It reads
 * from the current handler and writes both the current and new ones.
 *
 * It ignores errors from the new handler.
 *
 * @author Ross Motley <ross.motley@amara.com>
 * @author Oliver Radwell <oliver.radwell@amara.com>
 */
class MigratingSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface, ClearableSessionHandlerInterface
{
    private \SessionHandlerInterface&\SessionUpdateTimestampHandlerInterface $currentHandler;
    private \SessionHandlerInterface&\SessionUpdateTimestampHandlerInterface $writeOnlyHandler;

    public function __construct(\SessionHandlerInterface $currentHandler, \SessionHandlerInterface $writeOnlyHandler)
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'current_updater' => static function () use (&$currentHandler) { return $currentHandler instanceof \SessionUpdateTimestampHandlerInterface; },
                'wrap_current' => static function () use (&$currentHandler) { $currentHandler = new StrictSessionHandler($currentHandler); },
                'new_updater' => static function () use (&$writeOnlyHandler) { return $writeOnlyHandler instanceof \SessionUpdateTimestampHandlerInterface; },
                'wrap_new' => static function () use (&$writeOnlyHandler) { $writeOnlyHandler = new StrictSessionHandler($writeOnlyHandler); },
                'publish' => function () use (&$currentHandler, &$writeOnlyHandler) {
                    \assert($currentHandler instanceof \SessionUpdateTimestampHandlerInterface);
                    $this->currentHandler = $currentHandler;
                    \assert($writeOnlyHandler instanceof \SessionUpdateTimestampHandlerInterface);
                    $this->writeOnlyHandler = $writeOnlyHandler;
                },
            ];
            try {
                symfony_rust_core_handler_migrate_construct([&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if (!$currentHandler instanceof \SessionUpdateTimestampHandlerInterface) {
            $currentHandler = new StrictSessionHandler($currentHandler);
        }
        if (!$writeOnlyHandler instanceof \SessionUpdateTimestampHandlerInterface) {
            $writeOnlyHandler = new StrictSessionHandler($writeOnlyHandler);
        }

        $this->currentHandler = $currentHandler;
        $this->writeOnlyHandler = $writeOnlyHandler;
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function create_sid(): string
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'create' => static fn () => session_create_id(),
                'error' => static fn () => throw new \RuntimeException('Unable to create a session ID.'),
            ];
            try {
                return symfony_rust_core_handler_id([&$calls]);
            } finally {
                $calls = [];
            }
        }

        return session_create_id() ?: throw new \RuntimeException('Unable to create a session ID.');
    }

    public function close(): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$result) { $result = $this->currentHandler->close(); },
                'new' => function () { $this->writeOnlyHandler->close(); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->close();
        $this->writeOnlyHandler->close();

        return $result;
    }

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$sessionId, &$result) { $result = $this->currentHandler->destroy($sessionId); },
                'new' => function () use (&$sessionId) { $this->writeOnlyHandler->destroy($sessionId); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->destroy($sessionId);
        $this->writeOnlyHandler->destroy($sessionId);

        return $result;
    }

    public function gc(int $maxlifetime): int|false
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$maxlifetime, &$result) { $result = $this->currentHandler->gc($maxlifetime); },
                'new' => function () use (&$maxlifetime) { $this->writeOnlyHandler->gc($maxlifetime); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->gc($maxlifetime);
        $this->writeOnlyHandler->gc($maxlifetime);

        return $result;
    }

    public function open(string $savePath, string $sessionName): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$savePath, &$sessionName, &$result) { $result = $this->currentHandler->open($savePath, $sessionName); },
                'new' => function () use (&$savePath, &$sessionName) { $this->writeOnlyHandler->open($savePath, $sessionName); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->open($savePath, $sessionName);
        $this->writeOnlyHandler->open($savePath, $sessionName);

        return $result;
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        // No reading from new handler until switch-over
        return $this->currentHandler->read($sessionId);
    }

    public function write(#[\SensitiveParameter] string $sessionId, string $sessionData): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$sessionId, &$sessionData, &$result) { $result = $this->currentHandler->write($sessionId, $sessionData); },
                'new' => function () use (&$sessionId, &$sessionData) { $this->writeOnlyHandler->write($sessionId, $sessionData); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->write($sessionId, $sessionData);
        $this->writeOnlyHandler->write($sessionId, $sessionData);

        return $result;
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        // No reading from new handler until switch-over
        return $this->currentHandler->validateId($sessionId);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $sessionData): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$result];
            $calls = [
                'current' => function () use (&$sessionId, &$sessionData, &$result) { $result = $this->currentHandler->updateTimestamp($sessionId, $sessionData); },
                'new' => function () use (&$sessionId, &$sessionData) { $this->writeOnlyHandler->updateTimestamp($sessionId, $sessionData); },
                'result' => static function () use (&$result) { return $result; },
            ];
            try {
                return symfony_rust_core_handler_migrate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($result);
            }
        }

        $result = $this->currentHandler->updateTimestamp($sessionId, $sessionData);
        $this->writeOnlyHandler->updateTimestamp($sessionId, $sessionData);

        return $result;
    }

    public function clear(): void
    {
        if (\extension_loaded('symfony_rust')) {
            $writeOnlyHandler = $this->readWriteOnlyHandler();
            $currentHandler = $this->readCurrentHandler();
            $calls = [
                'clearable' => static fn () => $currentHandler() instanceof ClearableSessionHandlerInterface,
                'clear' => static function () use ($currentHandler) { $currentHandler()->clear(); },
                'error' => fn () => throw new \LogicException(\sprintf('The session handler "%s" does not support clearing all sessions.', get_debug_type($this->currentHandler))),
                'new_clearable' => static fn () => $writeOnlyHandler() instanceof ClearableSessionHandlerInterface,
                'new_clear' => static function () use ($writeOnlyHandler) { $writeOnlyHandler()->clear(); },
            ];
            try {
                symfony_rust_core_handler_clear(true, [&$calls]);
            } finally {
                $calls = [];
            }

            return;
        }

        if ($this->currentHandler instanceof ClearableSessionHandlerInterface) {
            $this->currentHandler->clear();
        } else {
            throw new \LogicException(\sprintf('The session handler "%s" does not support clearing all sessions.', get_debug_type($this->currentHandler)));
        }

        if ($this->writeOnlyHandler instanceof ClearableSessionHandlerInterface) {
            $this->writeOnlyHandler->clear();
        }
    }

    private function readCurrentHandler(): \Closure
    {
        return fn () => $this->currentHandler;
    }

    private function readWriteOnlyHandler(): \Closure
    {
        return fn () => $this->writeOnlyHandler;
    }
}
