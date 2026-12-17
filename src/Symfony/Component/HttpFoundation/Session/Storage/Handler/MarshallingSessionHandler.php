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

use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * @author Ahmed TAILOULOUTE <ahmed.tailouloute@gmail.com>
 */
class MarshallingSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface, ClearableSessionHandlerInterface
{
    public function __construct(
        private AbstractSessionHandler $handler,
        private MarshallerInterface $marshaller,
    ) {
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function open(string $savePath, string $name): bool
    {
        return $this->handler->open($savePath, $name);
    }

    public function close(): bool
    {
        return $this->handler->close();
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

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        return $this->handler->destroy($sessionId);
    }

    public function gc(int $maxlifetime): int|false
    {
        return $this->handler->gc($maxlifetime);
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        if (\extension_loaded('symfony_rust')) {
            $data = $e = null;
            $state = [&$data, &$e];
            $calls = [
                'read' => function () use (&$data, &$sessionId) { $data = $this->handler->read($sessionId); },
                'data' => static function () use (&$data) { return $data; },
                'decode' => function () use (&$data, &$e) {
                    try {
                        return $this->marshaller->unmarshall($data);
                    } catch (\DomainException $e) {
                        return '';
                    }
                },
            ];
            try {
                return symfony_rust_core_handler_decode([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($data);
                } finally {
                    unset($e);
                }
            }
        }

        if (false === $data = $this->handler->read($sessionId)) {
            return false;
        }

        try {
            return $this->marshaller->unmarshall($data);
        } catch (\DomainException $e) {
            // data that cannot be unmarshalled is treated as a missing session, as PHP does with data it cannot decode
            return '';
        }
    }

    public function write(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $failed = $marshalledData = null;
            $state = [&$failed, &$marshalledData];
            $calls = [
                'data' => static function () use (&$data) { return $data; },
                'igbinary' => static fn () => \function_exists('igbinary_serialize'),
                'empty_encoded' => static fn () => igbinary_serialize([]),
                'write_empty' => function () use (&$sessionId, &$data) { return $this->handler->write($sessionId, $data); },
                'encode' => function () use (&$failed, &$marshalledData, &$data) {
                    $failed = [];
                    $marshalledData = $this->marshaller->marshall(['data' => $data], $failed);
                },
                'failed' => static function () use (&$failed) { return isset($failed['data']); },
                'write' => function () use (&$sessionId, &$marshalledData) { return $this->handler->write($sessionId, $marshalledData['data']); },
            ];
            try {
                return symfony_rust_core_handler_encode([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($failed);
                } finally {
                    unset($marshalledData);
                }
            }
        }

        // empty data must reach the inner handler unchanged so that it destroys the session
        if ('' === $data || (\function_exists('igbinary_serialize') && igbinary_serialize([]) === $data)) {
            return $this->handler->write($sessionId, $data);
        }

        $failed = [];
        $marshalledData = $this->marshaller->marshall(['data' => $data], $failed);

        if (isset($failed['data'])) {
            return false;
        }

        return $this->handler->write($sessionId, $marshalledData['data']);
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        return $this->handler->validateId($sessionId);
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->handler->updateTimestamp($sessionId, $data);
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
