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

use Predis\Response\ErrorInterface;
use Relay\Relay;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Redis based session storage handler based on the Redis class
 * provided by the PHP redis extension.
 *
 * @author Dalibor Karlović <dalibor@flexolabs.io>
 */
class RedisSessionHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
    /**
     * Key prefix for shared environments.
     */
    private string $prefix;

    /**
     * Time to live in seconds.
     */
    private int|\Closure|null $ttl;

    /**
     * List of available options:
     *  * prefix: The prefix to use for the keys in order to avoid collision on the Redis server
     *  * ttl: The time to live in seconds.
     *
     * @throws \InvalidArgumentException When unsupported client or options are passed
     */
    public function __construct(
        private \Redis|Relay|\RedisArray|\RedisCluster|\Predis\ClientInterface $redis,
        array $options = [],
    ) {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $native = [null, null];
            $diff = null;
            $state = [&$redis, &$options, &$diff];
            $modes = [&$native[0], &$native[1]];
            $calls = [
                'difference' => static function () use (&$diff, &$options) { $diff = array_diff(array_keys($options), ['prefix', 'ttl']); },
                'difference_outer_global' => static function () use (&$diff, &$options) { $diff = ('array_diff')(array_keys($options), ['prefix', 'ttl']); },
                'difference_inner_global' => static function () use (&$diff, &$options) { $diff = array_diff(('array_keys')($options), ['prefix', 'ttl']); },
                'difference_global' => static function () use (&$diff, &$options) { $diff = ('array_diff')(('array_keys')($options), ['prefix', 'ttl']); },
                'invalid' => static function () use (&$diff) { throw new \InvalidArgumentException(\sprintf('The following options are not supported "%s".', implode(', ', $diff))); },
                'prefix' => function () use (&$options) { $this->prefix = $options['prefix'] ?? 'sf_s'; },
                'ttl' => function () use (&$options) { $this->ttl = $options['ttl'] ?? null; },
            ];
            try {
                symfony_rust_redis_handler_construct([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($redis);
                } finally {
                    try {
                        unset($options);
                    } finally {
                        unset($diff);
                    }
                }
            }

            return;
        }

        if ($diff = array_diff(array_keys($options), ['prefix', 'ttl'])) {
            throw new \InvalidArgumentException(\sprintf('The following options are not supported "%s".', implode(', ', $diff)));
        }

        $this->prefix = $options['prefix'] ?? 'sf_s';
        $this->ttl = $options['ttl'] ?? null;
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string|false
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $data = null;
            $state = [&$sessionId, &$data];
            $calls = [
                'read' => function () use (&$sessionId, &$data) { $data = $this->redis->get($this->prefix.$sessionId); },
                'error' => static function () use (&$data) { return $data instanceof ErrorInterface; },
            ];
            try {
                return symfony_rust_redis_handler_read([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    unset($data);
                }
            }
        }

        $data = $this->redis->get($this->prefix.$sessionId);

        return $data instanceof ErrorInterface ? false : ($data ?: '');
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $ttl = $result = null;
            $state = [&$sessionId, &$data, &$ttl, &$result];
            $calls = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke_ttl' => function () use (&$ttl) { $ttl = ($this->ttl)(); },
                'read_ttl' => function () use (&$ttl) { $ttl = $this->ttl; },
                'default_ttl' => static function () use (&$ttl) { $ttl = \ini_get('session.gc_maxlifetime'); },
                'write' => function () use (&$sessionId, &$data, &$ttl, &$result) { $result = $this->redis->setEx($this->prefix.$sessionId, (int) $ttl, $data); },
                'error' => static function () use (&$result) { return $result instanceof ErrorInterface; },
            ];
            try {
                return symfony_rust_redis_handler_write([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        try {
                            unset($ttl);
                        } finally {
                            unset($result);
                        }
                    }
                }
            }
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');
        $result = $this->redis->setEx($this->prefix.$sessionId, (int) $ttl, $data);

        return $result && !$result instanceof ErrorInterface;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        static $unlink = true;

        if (\defined('SYMFONY_RUST_ABI_1')) {
            $state = [&$sessionId];
            $calls = [
                'enabled' => static function () use (&$unlink) { return $unlink; },
                'attempt' => static function () use (&$unlink, &$calls, &$state) {
                    try {
                        $unlink = symfony_rust_redis_handler_unlink([&$calls, &$state]);
                    } catch (\Throwable) {
                        $unlink = false;
                    }
                },
                'unlink' => function () use (&$sessionId) { return $this->redis->unlink($this->prefix.$sessionId); },
                'delete' => function () use (&$sessionId) { $this->redis->del($this->prefix.$sessionId); },
            ];
            try {
                return symfony_rust_redis_handler_destroy([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                unset($sessionId);
            }
        }

        if ($unlink) {
            try {
                $unlink = false !== $this->redis->unlink($this->prefix.$sessionId);
            } catch (\Throwable) {
                $unlink = false;
            }
        }

        if (!$unlink) {
            $this->redis->del($this->prefix.$sessionId);
        }

        return true;
    }

    #[\ReturnTypeWillChange]
    public function close(): bool
    {
        return true;
    }

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $ttl = null;
            $state = [&$sessionId, &$data, &$ttl];
            $calls = [
                'codec' => static fn () => \function_exists('igbinary_serialize'),
                'encoded' => static fn () => igbinary_serialize([]),
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke_ttl' => function () use (&$ttl) { $ttl = ($this->ttl)(); },
                'read_ttl' => function () use (&$ttl) { $ttl = $this->ttl; },
                'default_ttl' => static function () use (&$ttl) { $ttl = \ini_get('session.gc_maxlifetime'); },
                'expire' => function () use (&$sessionId, &$ttl) { return $this->redis->expire($this->prefix.$sessionId, (int) $ttl); },
            ];
            try {
                return symfony_rust_redis_handler_timestamp([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    try {
                        unset($data);
                    } finally {
                        unset($ttl);
                    }
                }
            }
        }

        // PHP 8.6 calls updateTimestamp() instead of write() for a session that is still empty
        if ('' === $data || (\function_exists('igbinary_serialize') && igbinary_serialize([]) === $data)) {
            return $this->destroy($sessionId);
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');

        return $this->redis->expire($this->prefix.$sessionId, (int) $ttl);
    }

    public function clear(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $cursor = $keys = $master = $host = $instance = $values = null;
            $kind = 0;
            $state = [&$cursor, &$keys, &$master, &$host, &$instance, &$values, &$kind];
            $calls = [
                'predis' => fn () => $this->redis instanceof \Predis\ClientInterface,
                'cluster' => fn () => $this->redis instanceof \RedisCluster,
                'array' => fn () => $this->redis instanceof \RedisArray,
                'predis_scan' => function () use (&$cursor, &$keys) { [$cursor, $keys] = $this->scanPredis($cursor); },
                'predis_delete' => function () use (&$keys) { $this->redis->del($keys); },
                'masters' => function () use (&$values) { $values = $this->redis->_masters(); },
                'hosts' => function () use (&$values) { $values = $this->redis->_hosts(); },
                'instance' => function () use (&$host, &$instance) {
                    /** @var string $host Current RedisArray host selected by the native iterator */
                    $instance = $this->redis->_instance($host);
                },
                'cluster_scan' => function () use (&$cursor, &$master, &$keys) { $keys = $this->redis->scan($cursor, $master, $this->prefix.'*', 1000); },
                'array_scan' => function () use (&$cursor, &$instance, &$keys) { $keys = $instance->scan($cursor, $this->prefix.'*', 1000); },
                'scan' => function () use (&$cursor, &$keys) {
                    // Predis has a different scan signature and uses predis_scan above.
                    \assert(!$this->redis instanceof \Predis\ClientInterface);
                    $keys = $this->redis->scan($cursor, $this->prefix.'*', 1000);
                },
                'delete' => function () use (&$keys) {
                    /** @var list<string> $page Keys from the current nonempty SCAN page */
                    $page = &$keys;
                    $this->redis->del(...$page);
                },
                'array_delete' => static function () use (&$instance, &$keys) { $instance->del(...$keys); },
                'iterate' => static function () use (&$values) {
                    foreach ($values as $value) {
                        yield $value;
                    }
                },
            ];
            try {
                symfony_rust_redis_handler_clear([&$calls, &$state]);
            } finally {
                try {
                    $values = null;
                } finally {
                    $calls = [];
                    $state = [];
                    if (1 === $kind) {
                        try {
                            unset($master);
                        } finally {
                            try {
                                unset($cursor);
                            } finally {
                                unset($keys);
                            }
                        }
                    } elseif (2 === $kind) {
                        try {
                            unset($host);
                        } finally {
                            try {
                                unset($instance);
                            } finally {
                                try {
                                    unset($cursor);
                                } finally {
                                    unset($keys);
                                }
                            }
                        }
                    } else {
                        try {
                            unset($cursor);
                        } finally {
                            unset($keys);
                        }
                    }
                }
            }

            return;
        }

        if ($this->redis instanceof \Predis\ClientInterface) {
            $cursor = 0;
            do {
                [$cursor, $keys] = $this->scanPredis($cursor);
                if ($keys) {
                    $this->redis->del($keys);
                }
            } while ($cursor);

            return;
        }

        if ($this->redis instanceof \RedisCluster) {
            foreach ($this->redis->_masters() as $master) {
                $cursor = null;
                do {
                    $keys = $this->redis->scan($cursor, $master, $this->prefix.'*', 1000);
                    if ($keys) {
                        $this->redis->del(...$keys);
                    }
                } while ($cursor);
            }

            return;
        }

        if ($this->redis instanceof \RedisArray) {
            foreach ($this->redis->_hosts() as $host) {
                $instance = $this->redis->_instance($host);
                $cursor = null;
                do {
                    $keys = $instance->scan($cursor, $this->prefix.'*', 1000);
                    if ($keys) {
                        $instance->del(...$keys);
                    }
                } while ($cursor);
            }

            return;
        }

        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, $this->prefix.'*', 1000);
            if ($keys) {
                $this->redis->del(...$keys);
            }
        } while ($cursor);
    }

    private function scanPredis(&$cursor): mixed
    {
        \assert($this->redis instanceof \Predis\ClientInterface);

        return $this->redis->scan($cursor, 'MATCH', $this->prefix.'*', 'COUNT', 1000);
    }

    /**
     * Closes the connection when it reconnects lazily on next use.
     */
    public function shutdown(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $state = [];
            $calls = [
                'resettable' => fn () => $this->redis instanceof ResetInterface,
                'reset' => function () { $this->redis->reset(); },
            ];
            try {
                symfony_rust_redis_handler_shutdown([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
            }

            return;
        }

        if ($this->redis instanceof ResetInterface) {
            $this->redis->reset();
        }
    }
}
