<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $mode = $argv[1];
    $events = [];
    $observed = false;
    $sensitive = null;
    $target = 'symfony_rust_memcached_handler_'.strtok($mode, '-');
    ini_set('zend.exception_ignore_args', str_contains($mode, 'args') ? '0' : '1');
    function memcached_cli_value(mixed $value): mixed
    {
        if (is_object($value)) {
            return ['class' => $value::class];
        }
        if (is_float($value) && !is_finite($value)) {
            return (string) $value;
        }
        if (is_string($value) && !preg_match('//u', $value)) {
            return ['hex' => bin2hex($value)];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = memcached_cli_value($item);
            }

            return $result;
        }

        return $value;
    }
    function memcached_cli_event(string $name, mixed ...$arguments): void
    {
        $GLOBALS['events'][] = [$name, memcached_cli_value($arguments)];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class MemcachedCliValue
    {
        public function __construct(private string $label)
        {
        }

        public function __toString(): string
        {
            memcached_cli_event('string', $this->label);

            return 'value';
        }

        public function __destruct()
        {
            memcached_cli_event('drop', $this->label);
        }
    }
    class Memcached
    {
        public const RES_NOTFOUND = 16;
        public array $responses = [];

        public function __call($method, $arguments)
        {
            memcached_cli_event($method, ...$arguments);
            $value = $this->responses[$method] ?? null;

            return $value instanceof Closure ? $value(...$arguments) : $value;
        }
    }
    class MemcachedCliDropping extends Memcached
    {
        public function __destruct()
        {
            memcached_cli_event('drop', 'client');
        }
    }
    class MemcachedCliByReference extends Memcached
    {
        public function get(&$key)
        {
            memcached_cli_event('reference', $key);

            return 'body';
        }
    }
    class MemcachedCliHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\MemcachedSessionHandler
    {
        public function readRaw(string $id): string|false
        {
            return $this->doRead($id);
        }

        public function destroyRaw(string $id): bool
        {
            return $this->doDestroy($id);
        }

        public function ttlRaw(): int
        {
            return new ReflectionMethod(parent::class, 'getCompatibleTtl')->invoke($this);
        }

        public function destroy(#[SensitiveParameter] string $sessionId): bool
        {
            memcached_cli_event('destroy', $sessionId);

            return false;
        }
    }
    if (str_starts_with($mode, 'timestamp-codec-')) {
        function igbinary_serialize($value)
        {
            memcached_cli_event('encode', $value);

            return 'encoded';
        }
    }
}

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    if (str_starts_with($GLOBALS['mode'], 'ttl-') && !str_contains($GLOBALS['mode'], 'late-time')) {
        function time()
        {
            memcached_cli_event('clock');

            return $GLOBALS['clock'] instanceof \Closure ? ($GLOBALS['clock'])() : $GLOBALS['clock'];
        }
    }
    if (str_contains($GLOBALS['mode'], 'override') || str_contains($GLOBALS['mode'], 'lifetime')) {
        if (str_starts_with($GLOBALS['mode'], 'construct-')) {
            if ('construct-override' === $GLOBALS['mode']) {
                function array_keys(&$options)
                {
                    memcached_cli_event('keys', $options);
                    $GLOBALS['options_alias'] = &$options;
                    $options['prefix'] = 'changed';

                    return ('array_keys')($options);
                }
            }
            function array_diff($keys, $allowed)
            {
                memcached_cli_event('difference', $keys, $allowed);
                if (str_starts_with($GLOBALS['mode'], 'construct-lifetime')) {
                    $frame = ('array_values')(('array_filter')(debug_backtrace(), static fn ($frame) => '__construct' === $frame['function']))[0];
                    new \ReflectionProperty(MemcachedSessionHandler::class, 'memcached')->setValue($frame['object'], new \Memcached());
                    throw new \LogicException(message: 'difference failed');
                }

                return [];
            }
        } else {
            function min($value, $cap)
            {
                memcached_cli_event('minimum', $value, $cap);
                if ('ttl-override-throw-args' === $GLOBALS['mode']) {
                    throw new \LogicException(message: 'minimum failed');
                }

                return 42;
            }
        }
    }
    if ('ttl-min-reference-args' === $GLOBALS['mode']) {
        function min(&$value, $cap)
        {
            memcached_cli_event('minimum-reference', $value, $cap);

            return 42;
        }
    }
}

namespace {
    $warnings = [];
    set_error_handler(static function ($level, $message) use (&$warnings) {
        $warnings[] = [$level, $message];

        return true;
    });
    $client = new Memcached();
    $result = $error = null;
    $clock = 1700000000;
    try {
        if (str_starts_with($mode, 'construct-')) {
            if (str_starts_with($mode, 'construct-lifetime')) {
                $client = null;
                new MemcachedCliHandler(new MemcachedCliDropping(), ['prefix' => new MemcachedCliValue('options')]);
            } else {
                $handler = new MemcachedCliHandler($client, ['prefix' => 'p']);
                $result = new ReflectionProperty(Symfony\Component\HttpFoundation\Session\Storage\Handler\MemcachedSessionHandler::class, 'prefix')->getValue($handler);
            }
        } elseif (str_starts_with($mode, 'ttl-')) {
            $ttl = match ($mode) {
                'ttl-string-args' => '2592001', 'ttl-nonnumeric-args' => 'not-a-number', 'ttl-array-args' => [1],
                'ttl-object-args' => new MemcachedCliValue('ttl'), 'ttl-nan-args' => \NAN, 'ttl-infinity' => \INF,
                'ttl-fraction-args' => 2592001.5, 'ttl-float-cap' => (float) (2147483647 - 1700000000), default => 2592001,
            };
            $handler = new MemcachedCliHandler($client, ['ttl' => static function () use (&$ttl) {
                memcached_cli_event('ttl');

                return $ttl;
            }]);
            $clock = match ($mode) {
                'ttl-clock-object-args' => static fn () => new MemcachedCliValue('clock'),
                'ttl-clock-nan' => \NAN, 'ttl-clock-negative' => -2147483647,
                'ttl-clock-string' => '1700000000', default => 1700000000,
            };
            if ('ttl-late-min' === $mode || 'ttl-late-time' === $mode) {
                $first = $handler->ttlRaw();
                $events = [];
                $observed = false;
                $sensitive = null;
                if ('ttl-late-min' === $mode) {
                    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function min($value, $cap) { \\memcached_cli_event("late-minimum"); return 42; }');
                    $result = [$first, $handler->ttlRaw()];
                } else {
                    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\memcached_cli_event("late-clock"); return 7; }');
                    $second = $handler->ttlRaw();
                    $result = $first > 1700000000 && $second > 1700000000;
                }
            } else {
                $result = $handler->ttlRaw();
            }
            unset($ttl);
        } else {
            if ('read-reference-args' === $mode) {
                $client = new MemcachedCliByReference();
            }
            $handler = new MemcachedCliHandler($client, ['prefix' => "p\xff", 'ttl' => 21]);
            if (str_starts_with($mode, 'read-')) {
                $client->responses = ['get' => match ($mode) {
                    'read-object' => static fn () => new MemcachedCliValue('data'),
                    'read-array-args' => [1], 'read-code-string' => false,
                    'read-throw-args' => static function () { throw new LogicException(message: 'read failed'); }, default => false,
                }, 'getResultCode' => '16'];
                $result = $handler->readRaw('id');
            } elseif (str_starts_with($mode, 'destroy-')) {
                $client->responses = ['delete' => false, 'getResultCode' => match ($mode) {
                    'destroy-code-string' => '16', 'destroy-code-bool' => true, 'destroy-code-other' => 'error', default => 3,
                }];
                $result = $handler->destroyRaw('id');
            } else {
                $client->responses = ['touch' => false];
                $result = $handler->updateTimestamp('id', match ($mode) {
                    'timestamp-empty' => '', 'timestamp-codec-match' => 'encoded', default => 'body',
                });
            }
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
        foreach ($exception->getTrace() as $frame) {
            if (!$observed && $frame['function'] === $target) {
                $observed = true;
                $sensitive = ($sensitive ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
        unset($frame, $exception);
    }
    $before = $events;
    unset($handler, $client, $ttl);
    gc_collect_cycles();
    echo json_encode(['result' => memcached_cli_value($result), 'error' => $error, 'warnings' => $warnings,
        'events' => $before, 'released' => $events, 'options' => memcached_cli_value($options_alias ?? null),
        'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false], \JSON_THROW_ON_ERROR);
}
