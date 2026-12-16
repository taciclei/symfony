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
 * Memcached based session storage handler based on the Memcached class
 * provided by the PHP memcached extension.
 *
 * @see https://php.net/memcached
 *
 * @author Drak <drak@zikula.org>
 */
class MemcachedSessionHandler extends AbstractSessionHandler
{
    /**
     * Time to live in seconds.
     */
    private int|\Closure|null $ttl;

    /**
     * Key prefix for shared environments.
     */
    private string $prefix;

    /**
     * Constructor.
     *
     * List of available options:
     *  * prefix: The prefix to use for the memcached keys in order to avoid collision
     *  * ttl: The time to live in seconds.
     *
     * @throws \InvalidArgumentException When unsupported options are passed
     */
    public function __construct(
        private \Memcached $memcached,
        array $options = [],
    ) {
        if (\extension_loaded('symfony_rust')) {
            static $native = [null, null];
            $diff = null;
            $state = [&$memcached, &$options, &$diff];
            $modes = [&$native[0], &$native[1]];
            $calls = [
                'difference' => static function () use (&$diff, &$options) { $diff = array_diff(array_keys($options), ['prefix', 'expiretime', 'ttl']); },
                'difference_outer_global' => static function () use (&$diff, &$options) { $diff = ('array_diff')(array_keys($options), ['prefix', 'expiretime', 'ttl']); },
                'difference_inner_global' => static function () use (&$diff, &$options) { $diff = array_diff(('array_keys')($options), ['prefix', 'expiretime', 'ttl']); },
                'difference_global' => static function () use (&$diff, &$options) { $diff = ('array_diff')(('array_keys')($options), ['prefix', 'expiretime', 'ttl']); },
                'invalid' => static function () use (&$diff) { throw new \InvalidArgumentException(\sprintf('The following options are not supported "%s".', implode(', ', $diff))); },
                'ttl_expire' => function () use (&$options) { $this->ttl = $options['expiretime']; },
                'ttl_option' => function () use (&$options) { $this->ttl = $options['ttl']; },
                'ttl_default' => function () { $this->ttl = null; },
                'prefix_option' => function () use (&$options) { $this->prefix = $options['prefix']; },
                'prefix_default' => function () { $this->prefix = 'sf2s'; },
            ];
            try {
                symfony_rust_memcached_handler_construct([&$calls, &$state, &$modes]);
            } finally {
                $calls = [];
                $state = [];
                $modes = [];
                try {
                    unset($memcached);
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

        if ($diff = array_diff(array_keys($options), ['prefix', 'expiretime', 'ttl'])) {
            throw new \InvalidArgumentException(\sprintf('The following options are not supported "%s".', implode(', ', $diff)));
        }

        $this->ttl = $options['expiretime'] ?? $options['ttl'] ?? null;
        $this->prefix = $options['prefix'] ?? 'sf2s';
    }

    public function close(): bool
    {
        return $this->memcached->quit();
    }

    protected function doRead(#[\SensitiveParameter] string $sessionId): string|false
    {
        if (\extension_loaded('symfony_rust')) {
            $data = null;
            $state = [&$sessionId, &$data];
            $calls = [
                'read' => function () use (&$sessionId, &$data) { $data = $this->memcached->get($this->prefix.$sessionId); },
                'missing' => static fn () => \Memcached::RES_NOTFOUND,
                'code' => fn () => $this->memcached->getResultCode(),
            ];
            try {
                return symfony_rust_memcached_handler_read([&$calls, &$state]);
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

        $data = $this->memcached->get($this->prefix.$sessionId);

        if (false === $data && \Memcached::RES_NOTFOUND !== $this->memcached->getResultCode()) {
            return false;
        }

        return $data ?: '';
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $state = [&$sessionId, &$data];
            $calls = [
                'codec' => static fn () => \function_exists('igbinary_serialize'),
                'encoded' => static fn () => igbinary_serialize([]),
                'destroy' => function () use (&$sessionId) { return $this->destroy($sessionId); },
                'touch' => function () use (&$sessionId) { $this->memcached->touch($this->prefix.$sessionId, $this->getCompatibleTtl()); },
            ];
            try {
                return symfony_rust_memcached_handler_timestamp([&$calls, &$state]);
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

        // PHP 8.6 calls updateTimestamp() instead of write() for a session that is still empty
        if ('' === $data || (\function_exists('igbinary_serialize') && igbinary_serialize([]) === $data)) {
            return $this->destroy($sessionId);
        }

        $this->memcached->touch($this->prefix.$sessionId, $this->getCompatibleTtl());

        return true;
    }

    protected function doWrite(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->memcached->set($this->prefix.$sessionId, $data, $this->getCompatibleTtl());
    }

    private function getCompatibleTtl(): int
    {
        if (\extension_loaded('symfony_rust')) {
            static $native = null;
            $ttl = $clock = null;
            $state = [&$ttl, &$clock];
            $modes = [&$native];
            $calls = [
                'closure' => fn () => $this->ttl instanceof \Closure,
                'invoke_ttl' => function () use (&$ttl) { $ttl = ($this->ttl)(); },
                'read_ttl' => function () use (&$ttl) { $ttl = $this->ttl; },
                'default_ttl' => static function () use (&$ttl) { $ttl = \ini_get('session.gc_maxlifetime'); },
                'threshold' => static function () use (&$ttl) { return $ttl > 60 * 60 * 24 * 30; },
                'limit' => static function () use (&$ttl) { $ttl = min($ttl + time(), 2147483647); },
                'clock' => static function () use (&$clock) { $clock = time(); },
                'sum' => static function () use (&$ttl, &$clock) { return $ttl + $clock; },
                'release_clock' => static function () use (&$clock) { $clock = null; },
                'minimum' => static fn (#[\SensitiveParameter] $value) => ('min')($value, 2147483647),
            ];
            try {
                return symfony_rust_memcached_handler_ttl([&$calls, &$state, &$modes]);
            } finally {
                try {
                    $clock = null;
                } finally {
                    $calls = [];
                    $state = [];
                    $modes = [];
                    unset($ttl);
                }
            }
        }

        $ttl = ($this->ttl instanceof \Closure ? ($this->ttl)() : $this->ttl) ?? \ini_get('session.gc_maxlifetime');

        // If the relative TTL that is used exceeds 30 days, memcached will treat the value as Unix time.
        // We have to convert it to an absolute Unix time at this point, to make sure the TTL is correct.
        // Memcached's text protocol parses that Unix time as a 32-bit signed integer.
        if ($ttl > 60 * 60 * 24 * 30) {
            $ttl = min($ttl + time(), 2147483647);
        }

        return $ttl;
    }

    protected function doDestroy(#[\SensitiveParameter] string $sessionId): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $result = null;
            $state = [&$sessionId, &$result];
            $calls = [
                'delete' => function () use (&$sessionId, &$result) { $result = $this->memcached->delete($this->prefix.$sessionId); },
                'missing' => static fn () => \Memcached::RES_NOTFOUND,
                'code' => fn () => $this->memcached->getResultCode(),
                'equal' => static fn (#[\SensitiveParameter] $expected, #[\SensitiveParameter] $actual) => $expected == $actual,
            ];
            try {
                return symfony_rust_memcached_handler_destroy([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($sessionId);
                } finally {
                    unset($result);
                }
            }
        }

        $result = $this->memcached->delete($this->prefix.$sessionId);

        return $result || \Memcached::RES_NOTFOUND == $this->memcached->getResultCode();
    }

    public function gc(int $maxlifetime): int|false
    {
        // not required here because memcached will auto expire the records anyhow.
        return 0;
    }

    /**
     * Return a Memcached instance.
     */
    protected function getMemcached(): \Memcached
    {
        return $this->memcached;
    }
}
