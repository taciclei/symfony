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
    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    $mode = $argv[1];
    $events = [];
    $observed = false;
    $sensitive = null;
    $target = 'symfony_rust_redis_handler_'.match (true) {
        'destroy-unlink-routing' === $mode => 'unlink',
        str_starts_with($mode, 'construct-') => 'construct', str_starts_with($mode, 'read-') => 'read',
        str_starts_with($mode, 'write-') => 'write', str_starts_with($mode, 'destroy-') => 'destroy',
        str_starts_with($mode, 'timestamp-') => 'timestamp', str_starts_with($mode, 'clear-') => 'clear', default => 'shutdown',
    };
    ini_set('zend.exception_ignore_args', str_contains($mode, 'args') ? '0' : '1');
    function redis_cli_value(mixed $value): mixed
    {
        if (is_object($value)) {
            return ['class' => $value::class];
        }
        if (is_string($value) && !preg_match('//u', $value)) {
            return ['hex' => bin2hex($value)];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = redis_cli_value($item);
            }

            return $result;
        }

        return $value;
    }
    function redis_cli_event(string $name, mixed ...$arguments): void
    {
        $GLOBALS['events'][] = [$name, redis_cli_value($arguments)];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class RedisCliValue
    {
        public function __construct(private string $label)
        {
        }

        public function __toString(): string
        {
            redis_cli_event('string', $this->label);

            return 'value';
        }

        public function __destruct()
        {
            redis_cli_event('drop', $this->label);
            if ('throw-drop' === $this->label) {
                throw new LogicException(message: 'drop failed');
            }
        }
    }
    class Redis
    {
        public array $responses = [];

        public function __call($method, $arguments)
        {
            redis_cli_event($method, ...$arguments);
            $value = $this->responses[$method] ?? null;

            return $value instanceof Closure ? $value(...$arguments) : $value;
        }

        public function scan(&$cursor, ...$arguments)
        {
            redis_cli_event('scan', $cursor, ...$arguments);
            $GLOBALS['cursor_alias'] = &$cursor;
            $step = array_shift($this->responses['scan']);
            if ($step instanceof Closure) {
                return $step($cursor);
            }
            [$cursor, $keys] = $step;

            return $keys;
        }
    }
    class RedisCliDropping extends Redis
    {
        public function __destruct()
        {
            redis_cli_event('drop', 'client');
        }
    }
    class RedisCluster extends Redis
    {
    }
    class RedisArray extends Redis
    {
    }
    class RedisCliReset extends Redis implements Symfony\Contracts\Service\ResetInterface
    {
        public function reset(): void
        {
            $this->__call('reset', []);
        }
    }
    class RedisCliByReference extends Redis
    {
        public function get(&$key)
        {
            redis_cli_event('get-reference', $key);

            return 'data';
        }
    }
    if (str_starts_with($mode, 'timestamp-codec-')) {
        function igbinary_serialize($value)
        {
            return 'encoded';
        }
    }
    class RedisCliHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler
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

        public function destroy(#[SensitiveParameter] string $id): bool
        {
            redis_cli_event('destroy', $id);

            return false;
        }
    }
}

namespace Relay { class Relay extends \Redis
{
} }

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    if (str_starts_with($GLOBALS['mode'], 'construct-override')) {
        function array_keys(&$options)
        {
            redis_cli_event('keys', $options);
            $GLOBALS['options_alias'] = &$options;
            $options['prefix'] = 'changed';

            return ['prefix', 'ttl'];
        }
        function array_diff($left, $right)
        {
            redis_cli_event('difference', $left, $right);
            if ('construct-override-throw-args' === $GLOBALS['mode']) {
                throw new \LogicException(message: 'difference failed');
            }

            return [];
        }
    }
    if ('construct-lifetime' === $GLOBALS['mode']) {
        function array_diff($left, $right)
        {
            redis_cli_event('difference', $left, $right);
            (new \ReflectionProperty(RedisSessionHandler::class, 'redis'))->setValue($GLOBALS['handler'], new \Redis());
            throw new \LogicException(message: 'difference failed');
        }
    }
    if (str_starts_with($GLOBALS['mode'], 'timestamp-codec-')) {
        function igbinary_serialize($value)
        {
            redis_cli_event('encode', $value);
            if ('timestamp-codec-throw-args' === $GLOBALS['mode']) {
                throw new \LogicException(message: 'codec failed');
            }

            return 'encoded';
        }
    }
}

namespace {
    $client = new Redis();
    $result = $error = $exception = null;
    $warnings = [];
    $options_alias = $cursor_alias = null;
    $client->responses = ['get' => static fn () => new RedisCliValue('data'), 'setEx' => true, 'expire' => false, 'unlink' => true];
    $options = ['prefix' => "p\xff", 'ttl' => static fn () => 21];
    $handler = null;
    set_error_handler(static function ($severity, $message) use (&$warnings) {
        $warnings[] = [$severity, $message];

        return true;
    });
    try {
        if ('construct-late-functions' === $mode) {
            new RedisCliHandler($client);
            eval(<<<'FUNCTIONS'
                namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;
                function array_keys($options) { \redis_cli_event('late-keys'); return []; }
                function array_diff($left, $right) { \redis_cli_event('late-difference'); return []; }
                FUNCTIONS);
        }
        if (str_starts_with($mode, 'construct-')) {
            $handler = (new ReflectionClass(RedisCliHandler::class))->newInstanceWithoutConstructor();
            $options = match ($mode) {
                'construct-invalid-args', 'construct-late-functions' => ['prefix' => 'p', 'extra' => 1, 7 => 2], default => ['prefix' => 'p'],
            };
            if ('construct-lifetime' === $mode) {
                $handler->__construct(new RedisCliDropping(), ['prefix' => new RedisCliValue('options')]);
            } else {
                $handler->__construct($client, $options);
            }
            $result = (new ReflectionProperty(Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler::class, 'prefix'))->getValue($handler);
        } elseif (str_starts_with($mode, 'read-')) {
            if ('read-reference-args' === $mode) {
                $client = new RedisCliByReference();
            }
            if ('read-throw-args' === $mode) {
                $client->responses['get'] = static fn () => throw new LogicException(message: 'read failed');
            }
            if ('read-array-args' === $mode) {
                $client->responses['get'] = ['invalid'];
            }
            $handler = new RedisCliHandler($client, $options);
            $result = $handler->readRaw('id');
        } elseif (str_starts_with($mode, 'write-')) {
            if ('write-lifetime' === $mode) {
                $options['ttl'] = static fn () => new RedisCliValue('ttl');
                $client->responses['setEx'] = static fn () => new RedisCliValue('result');
            }
            if ('write-throw-args' === $mode) {
                $client->responses['setEx'] = static fn () => throw new LogicException(message: 'write failed');
            }
            if ('write-ttl-throw-args' === $mode) {
                $options['ttl'] = static function () {
                    redis_cli_event('ttl');
                    throw new LogicException(message: 'ttl failed');
                };
            }
            $handler = new RedisCliHandler($client, $options);
            $result = $handler->writeRaw('id', 'body');
        } elseif (str_starts_with($mode, 'destroy-')) {
            $client->responses['unlink'] = match ($mode) {
                'destroy-zero' => 0, 'destroy-null' => null, 'destroy-false', 'destroy-delete-throw-args' => false,
                'destroy-caught' => static fn () => throw new LogicException(message: 'unlink failed'),
                'destroy-drop-caught' => static fn () => new RedisCliValue('throw-drop'),
                default => true,
            };
            if ('destroy-delete-throw-args' === $mode) {
                $client->responses['del'] = static fn () => throw new LogicException(message: 'delete failed');
            }
            $handler = new RedisCliHandler($client, $options);
            if ('destroy-reentrant' === $mode) {
                $client->responses['unlink'] = static function () use ($handler, $client) {
                    $client->responses['unlink'] = false;
                    $handler->destroyRaw('inner');

                    return true;
                };
            }
            $result = [$handler->destroyRaw('first'), $handler->destroyRaw('second')];
        } elseif (str_starts_with($mode, 'timestamp-')) {
            if ('timestamp-return-args' === $mode) {
                $client->responses['expire'] = [];
            }
            $handler = new RedisCliHandler($client, $options);
            $result = $handler->updateTimestamp('id', str_contains($mode, 'match') ? 'encoded' : ('timestamp-empty' === $mode ? '' : 'body'));
        } elseif (str_starts_with($mode, 'clear-')) {
            $client = str_contains($mode, 'cluster') ? new RedisCluster() : (str_contains($mode, 'array') ? new RedisArray() : (str_contains($mode, 'relay') ? new Relay\Relay() : new Redis()));
            $client->responses['scan'] = [[5, []], ['0', ['one', 'two']], [0, ['last']]];
            $client->responses['_masters'] = ['first', 'second'];
            $client->responses['_hosts'] = ['first', 'second'];
            $client->responses['_instance'] = static fn () => $client;
            if ('clear-cluster-generator' === $mode) {
                $client->responses['_masters'] = static function () {
                    try {
                        yield 'first';
                        yield 'second';
                    } finally {
                        redis_cli_event('iterator-release');
                    }
                };
            }
            if ('clear-cluster-invalid' === $mode) {
                $client->responses['_masters'] = 7;
            }
            if ('clear-scan-throw-args' === $mode) {
                $client->responses['scan'] = [static function (&$cursor) {
                    $cursor = 8;
                    throw new LogicException(message: 'scan failed');
                }];
            }
            if ('clear-delete-throw-args' === $mode) {
                $client->responses['del'] = static fn () => throw new LogicException(message: 'delete failed');
            }
            if ('clear-reference' === $mode) {
                $client->responses['del'] = static function () { $GLOBALS['cursor_alias'] = 0; };
            }
            $handler = new RedisCliHandler($client, $options);
            $handler->clear();
            $result = 'cleared';
        } else {
            $client = new RedisCliReset();
            if ('shutdown-throw-args' === $mode) {
                $client->responses['reset'] = static fn () => throw new LogicException(message: 'reset failed');
            }
            $handler = new RedisCliHandler($client);
            $handler->shutdown();
            $result = 'closed';
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
    }
    restore_error_handler();
    if ($exception && str_contains($mode, 'args')) {
        foreach ($exception->getTrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_redis_handler_')) {
                $sensitive = ($sensitive ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
                if ($frame['function'] === $target) {
                    $observed = true;
                }
                $slots = end($frame['args'])->getValue();
                if ($slots !== array_fill(0, count($slots), [])) {
                    throw new RuntimeException('Native frame retained private state.');
                }
            }
        }
    }
    $before = $events;
    unset($handler, $exception, $client);
    gc_collect_cycles();
    echo json_encode(['result' => redis_cli_value($result), 'error' => redis_cli_value($error), 'warnings' => redis_cli_value($warnings), 'options' => redis_cli_value($options_alias), 'cursor' => redis_cli_value($cursor_alias), 'events' => $before, 'released' => $events, 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false], \JSON_THROW_ON_ERROR);
}
