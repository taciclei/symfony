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

use Symfony\Component\HttpFoundation\Session\SessionUtils;

/**
 * This abstract session handler provides a generic implementation
 * of the PHP 7.0 SessionUpdateTimestampHandlerInterface,
 * enabling strict and lazy session handling.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
abstract class AbstractSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface
{
    private string $sessionName;
    private string $prefetchId;
    private string|false $prefetchData;
    private ?\Throwable $prefetchError = null;
    private ?string $newSessionId = null;
    private ?string $readSessionId = null;
    private string $igbinaryEmptyData;

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.static::class);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.static::class);
    }

    public function open(string $savePath, string $sessionName): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'name' => function () use (&$sessionName) { $this->sessionName = $sessionName; },
                'headers' => static fn () => headers_sent(),
                'limiter' => static fn () => \ini_get('session.cache_limiter'),
                'header' => static function () { header(\sprintf('Cache-Control: max-age=%d, private, must-revalidate', 60 * (int) \ini_get('session.cache_expire'))); },
            ];
            try {
                return symfony_rust_core_handler_open([&$calls]);
            } finally {
                $calls = [];
            }
        }

        $this->sessionName = $sessionName;
        if (!headers_sent() && !\ini_get('session.cache_limiter') && '0' !== \ini_get('session.cache_limiter')) {
            header(\sprintf('Cache-Control: max-age=%d, private, must-revalidate', 60 * (int) \ini_get('session.cache_expire')));
        }

        return true;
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

    abstract protected function doRead(#[\SensitiveParameter] string $sessionId): string|false;

    abstract protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool;

    abstract protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool;

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $e = null;
            $state = [&$e];
            $calls = [
                'prefetch' => function () use (&$sessionId, &$e) {
                    try {
                        $this->prefetchData = $this->read($sessionId);
                    } catch (\Throwable $e) {
                        $this->prefetchData = false;
                        $this->prefetchError = $e;
                    }
                },
                'publish' => function () use (&$sessionId) { $this->prefetchId = $sessionId; },
                'data' => fn () => $this->prefetchData,
            ];
            try {
                return symfony_rust_core_handler_validate([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($e);
            }
        }

        // Reporting a failed read as an invalid ID would make PHP issue a new ID and cookie, orphaning the session.
        // Keep the ID instead and let the failure surface from read().
        try {
            $this->prefetchData = $this->read($sessionId);
        } catch (\Throwable $e) {
            $this->prefetchData = false;
            $this->prefetchError = $e;
        }
        $this->prefetchId = $sessionId;

        return '' !== $this->prefetchData;
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        if (\extension_loaded('symfony_rust')) {
            $prefetchId = $prefetchData = $prefetchError = $data = null;
            $state = [&$prefetchId, &$prefetchData, &$prefetchError, &$data];
            $calls = [
                'mark' => function () use (&$sessionId) { $this->readSessionId = $sessionId; },
                'prefetched' => fn () => isset($this->prefetchId),
                'take' => function () use (&$prefetchId, &$prefetchData, &$prefetchError) {
                    $prefetchId = $this->prefetchId;
                    $prefetchData = $this->prefetchData;
                    $prefetchError = $this->prefetchError;
                    unset($this->prefetchId, $this->prefetchData);
                    $this->prefetchError = null;
                },
                'prefetch_id' => static function () use (&$prefetchId) { return $prefetchId; },
                'id' => static function () use (&$sessionId) { return $sessionId; },
                'prefetch_data' => static function () use (&$prefetchData) { return $prefetchData; },
                'prefetch_error' => static function () use (&$prefetchError) { return $prefetchError; },
                'throw' => static function () use (&$prefetchError) { throw $prefetchError; },
                'new' => function () use (&$sessionId) { $this->newSessionId = $sessionId; },
                'existing' => function () { $this->newSessionId = null; },
                'read' => function () use (&$sessionId, &$data) { $data = $this->doRead($sessionId); },
                'data' => static function () use (&$data) { return $data; },
            ];
            try {
                return symfony_rust_core_handler_read([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($prefetchId);
                } finally {
                    try {
                        unset($prefetchData);
                    } finally {
                        try {
                            unset($prefetchError);
                        } finally {
                            unset($data);
                        }
                    }
                }
            }
        }

        $this->readSessionId = $sessionId;

        if (isset($this->prefetchId)) {
            $prefetchId = $this->prefetchId;
            $prefetchData = $this->prefetchData;
            $prefetchError = $this->prefetchError;
            unset($this->prefetchId, $this->prefetchData);
            $this->prefetchError = null;

            if ($prefetchId === $sessionId || '' === $prefetchData) {
                if ($prefetchError) {
                    throw $prefetchError;
                }
                $this->newSessionId = '' === $prefetchData ? $sessionId : null;

                return $prefetchData;
            }
        }

        $data = $this->doRead($sessionId);
        $this->newSessionId = '' === $data ? $sessionId : null;

        return $data;
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'cached' => fn () => $this->igbinaryEmptyData ?? null,
                'igbinary' => static fn () => \function_exists('igbinary_serialize'),
                'encode' => function () { $this->igbinaryEmptyData = igbinary_serialize([]); },
                'empty' => function () { $this->igbinaryEmptyData = ''; },
                'data' => static function () use (&$data) { return $data; },
                'encoded' => fn () => $this->igbinaryEmptyData,
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'existing' => function () { $this->newSessionId = null; },
                'write' => function () use (&$sessionId, &$data) { return $this->doWrite($sessionId, $data); },
            ];
            try {
                return symfony_rust_core_handler_write(true, [&$calls]);
            } finally {
                $calls = [];
            }
        }

        $this->igbinaryEmptyData ??= \function_exists('igbinary_serialize') ? igbinary_serialize([]) : '';
        if ('' === $data || $this->igbinaryEmptyData === $data) {
            return $this->destroy($sessionId);
        }

        return true;
    }

    public function write(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $calls = [
                'cached' => fn () => $this->igbinaryEmptyData ?? null,
                'igbinary' => static fn () => \function_exists('igbinary_serialize'),
                'encode' => function () { $this->igbinaryEmptyData = igbinary_serialize([]); },
                'empty' => function () { $this->igbinaryEmptyData = ''; },
                'data' => static function () use (&$data) { return $data; },
                'encoded' => fn () => $this->igbinaryEmptyData,
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'existing' => function () { $this->newSessionId = null; },
                'write' => function () use (&$sessionId, &$data) { return $this->doWrite($sessionId, $data); },
            ];
            try {
                return symfony_rust_core_handler_write(false, [&$calls]);
            } finally {
                $calls = [];
            }
        }

        // see https://github.com/igbinary/igbinary/issues/146
        $this->igbinaryEmptyData ??= \function_exists('igbinary_serialize') ? igbinary_serialize([]) : '';
        if ('' === $data || $this->igbinaryEmptyData === $data) {
            return $this->destroy($sessionId);
        }
        $this->newSessionId = null;

        return $this->doWrite($sessionId, $data);
    }

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $cookie = $params = null;
            $state = [&$cookie, &$params];
            $calls = [
                'read_id' => fn () => $this->readSessionId,
                'id' => static function () use (&$sessionId) { return $sessionId; },
                'headers' => static fn () => headers_sent(),
                'cookies' => static fn () => filter_var(\ini_get('session.use_cookies'), \FILTER_VALIDATE_BOOL),
                'named' => fn () => isset($this->sessionName),
                'name_error' => static fn () => throw new \LogicException(\sprintf('Session name cannot be empty, did you forget to call "parent::open()" in "%s"?.', static::class)),
                'pop' => function () use (&$cookie, &$sessionId) { $cookie = SessionUtils::popSessionCookie($this->sessionName, $sessionId); },
                'cookie' => static function () use (&$cookie) { return $cookie; },
                'client' => fn () => isset($_COOKIE[$this->sessionName]),
                'invalidate' => function () use (&$params) {
                    $params = session_get_cookie_params();
                    unset($params['lifetime']);
                    setcookie($this->sessionName, '', $params);
                },
                'new_id' => fn () => $this->newSessionId,
                'destroy' => function () use (&$sessionId) { return $this->doDestroy($sessionId); },
            ];
            try {
                return symfony_rust_core_handler_destroy([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($cookie);
                } finally {
                    unset($params);
                }
            }
        }

        // only the handler that read the session manages its cookie, e.g. not the write-only handler of MigratingSessionHandler
        if ($this->readSessionId === $sessionId && !headers_sent() && filter_var(\ini_get('session.use_cookies'), \FILTER_VALIDATE_BOOL)) {
            if (!isset($this->sessionName)) {
                throw new \LogicException(\sprintf('Session name cannot be empty, did you forget to call "parent::open()" in "%s"?.', static::class));
            }
            $cookie = SessionUtils::popSessionCookie($this->sessionName, $sessionId);

            /*
             * We send an invalidation Set-Cookie header (zero lifetime)
             * when either the session was started or a cookie with
             * the session name was sent by the client (in which case
             * we know it's invalid as a valid session cookie would've
             * started the session).
             */
            if (null === $cookie || isset($_COOKIE[$this->sessionName])) {
                $params = session_get_cookie_params();
                unset($params['lifetime']);
                setcookie($this->sessionName, '', $params);
            }
        }

        return $this->newSessionId === $sessionId || $this->doDestroy($sessionId);
    }
}
