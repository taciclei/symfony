<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function memcached_policy_event(string $name, mixed ...$arguments): void
    {
        if (!isset($GLOBALS['memcached_policy'])) {
            return;
        }
        $state = &$GLOBALS['memcached_policy'];
        $state['events'][] = [$name, $arguments];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $state['target']) {
                $state['observed'] = true;
                $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
            }
        }
    }
    function time()
    {
        if (!isset($GLOBALS['memcached_policy'])) {
            return ('time')();
        }
        memcached_policy_event('clock');
        $value = $GLOBALS['memcached_policy']['time'];

        return $value instanceof \Closure ? $value() : $value;
    }
}

namespace {
    if (!class_exists(Memcached::class)) {
        // The isolated boundary runtime does not require the external extension.
        class Memcached
        {
            public const RES_NOTFOUND = 16;
            public const RES_CONNECTION_FAILURE = 3;
        }
    }
    class MemcachedPolicyClient extends Memcached
    {
        public array $responses = [];

        public function __construct()
        {
        }

        public function get(string $key, ?callable $cache_cb = null, int $get_flags = 0): mixed
        {
            return $this->call('get', [$key]);
        }

        public function set(string $key, mixed $value, int $expiration = 0): bool
        {
            return $this->call('set', [$key, $value, $expiration]);
        }

        public function touch(string $key, int $expiration = 0): bool
        {
            return $this->call('touch', [$key, $expiration]);
        }

        public function delete(string $key, int $time = 0): bool
        {
            return $this->call('delete', [$key]);
        }

        public function getResultCode(): int
        {
            return $this->call('code', []);
        }

        public function quit(): bool
        {
            return $this->call('quit', []);
        }

        private function call(string $name, array $arguments): mixed
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\memcached_policy_event($name, ...$arguments);
            $value = $this->responses[$name] ?? null;

            return $value instanceof Closure ? $value(...$arguments) : $value;
        }
    }
    class MemcachedPolicyPrefix
    {
        public function __toString(): string
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\memcached_policy_event('prefix');

            return 'converted';
        }
    }
    class MemcachedPolicyHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\MemcachedSessionHandler
    {
        public function readRaw(string $id): string|false
        {
            return $this->doRead($id);
        }

        public function writeRaw(string $id, string $value): bool
        {
            return $this->doWrite($id, $value);
        }

        public function destroyRaw(string $id): bool
        {
            return $this->doDestroy($id);
        }

        public function ttlRaw(): int
        {
            return (new ReflectionMethod(parent::class, 'getCompatibleTtl'))->invoke($this);
        }

        public function destroy(#[SensitiveParameter] string $id): bool
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\memcached_policy_event('destroy', $id);

            return false;
        }
    }
}
