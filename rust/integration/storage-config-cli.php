<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage {
    function session_register_shutdown()
    {
        storage_config_cli_event('shutdown');

        return new \StorageConfigCliValue('shutdown-result');
    }
    function headers_sent()
    {
        storage_config_cli_event('headers', \func_num_args());

        return $GLOBALS['headers'] ?? false;
    }
    function session_status()
    {
        storage_config_cli_event('status');

        return $GLOBALS['status'] ?? \PHP_SESSION_NONE;
    }
    function session_set_save_handler($handler, $shutdown)
    {
        storage_config_cli_event('register', [$handler::class, $shutdown]);
        if ('register-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Registration failed.');
        }

        return new \StorageConfigCliValue('register-result');
    }
    if ('whitelist-reference-argument' === $GLOBALS['argv'][1]) {
        function array_flip(&$options)
        {
            storage_config_cli_event('reference-flip');

            return ['name' => true];
        }
    } else {
        function array_flip($options)
        {
            storage_config_cli_event('flip', $options);

            return isset($GLOBALS['flip']) ? ($GLOBALS['flip'])() : ('array_flip')($options);
        }
    }
    if ('ini-reference-name' === $GLOBALS['argv'][1]) {
        function ini_set(&$name, $value)
        {
            storage_config_cli_event('reference-ini');

            return false;
        }
    } else {
        function ini_set($name, $value)
        {
            storage_config_cli_event('ini', [$name, \is_object($value) ? $value::class : $value]);
            if (str_starts_with($GLOBALS['mode'], 'ini-throw') || str_starts_with($GLOBALS['mode'], 'whitelist-throw')) {
                throw new \RuntimeException('INI failed.');
            }

            return new \StorageConfigCliValue('ini-result');
        }
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
    use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    function storage_config_cli_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, $value];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_config_storage_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }
    class StorageConfigCliValue
    {
        public function __construct(private string $name)
        {
        }

        public function __destruct()
        {
            storage_config_cli_event('drop', $this->name);
            if ($this->name.'-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Release failed: '.$this->name);
            }
        }
    }
    class StorageConfigCliMap implements ArrayAccess
    {
        public function offsetExists(mixed $key): bool
        {
            storage_config_cli_event('exists', $key);
            $GLOBALS['later'] = 'changed';

            return true;
        }

        public function offsetGet(mixed $key): mixed
        {
            throw new RuntimeException('Whitelist values must not be read.');
        }

        public function offsetSet(mixed $key, mixed $value): void
        {
        }

        public function offsetUnset(mixed $key): void
        {
        }

        public function __destruct()
        {
            storage_config_cli_event('map-drop');
        }
    }
    class StorageConfigCliConstruction extends NativeSessionStorage
    {
        public function setMetadataBag(?MetadataBag $metadata): void
        {
            storage_config_cli_event('metadata');
            if ('metadata-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Metadata failed.');
            }
        }

        public function setOptions(array $options): void
        {
            storage_config_cli_event('options', array_keys($options));
        }

        public function setSaveHandler(AbstractProxy|SessionHandlerInterface|null $handler): void
        {
            storage_config_cli_event('handler');
        }
    }
    class StorageConfigCliStorage extends NativeSessionStorage
    {
        public function __construct()
        {
        }

        public function inject(AbstractProxy|SessionHandlerInterface $handler): void
        {
            $this->saveHandler = $handler;
        }
    }
    class StorageConfigCliHandler implements SessionHandlerInterface
    {
        public function __construct(private bool $report = false)
        {
        }

        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            return '';
        }

        public function write(string $id, string $data): bool
        {
            return true;
        }

        public function destroy(string $id): bool
        {
            return true;
        }

        public function gc(int $lifetime): int|false
        {
            return 0;
        }

        public function __destruct()
        {
            if (!$this->report) {
                return;
            }
            storage_config_cli_event('old-handler-drop', $GLOBALS['storage']->getSaveHandler()::class);
            if ('old-handler-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Handler release failed.');
            }
        }
    }
    $mode = $argv[1];
    $events = $warnings = [];
    $observed = false;
    $error = null;
    ini_set('zend.exception_ignore_args', str_ends_with($mode, '-args') ? '0' : '1');
    set_error_handler(static function ($type, $message) use (&$warnings) {
        $warnings[] = [$type, $message];

        return true;
    });
    $storage = new StorageConfigCliStorage();
    $later = 'before';
    $registered = null;
    try {
        if (str_starts_with($mode, 'constructor') || in_array($mode, ['shutdown-result-throw', 'metadata-throw'], true)) {
            new StorageConfigCliConstruction(['kept' => new StorageConfigCliValue('input')]);
        } elseif (str_starts_with($mode, 'handler') || str_starts_with($mode, 'old-handler') || str_starts_with($mode, 'register')) {
            if (str_starts_with($mode, 'old-handler')) {
                $storage->inject(new StorageConfigCliHandler(true));
            }
            if ('handler-headers' === $mode) {
                $headers = new StorageConfigCliValue('headers');
            }
            $storage->setSaveHandler(new StorageConfigCliHandler());
        } else {
            if (in_array($mode, ['whitelist-object', 'whitelist-input', 'whitelist-throw', 'whitelist-throw-args'], true)) {
                $flip = static fn () => new StorageConfigCliMap();
            } elseif ('whitelist-scalar' === $mode) {
                $flip = static fn () => 'AB';
            } elseif ('whitelist-null' === $mode) {
                $flip = static fn () => null;
            } elseif ('whitelist-invalid' === $mode) {
                $flip = static fn () => new stdClass();
            } elseif ('whitelist-reference' === $mode) {
                $flip = static function () {
                    $map = ['name' => &$GLOBALS['allowed']];

                    return $map;
                };
                $allowed = false;
            } elseif ('status-object' === $mode) {
                $status = new StorageConfigCliValue('status');
            } elseif ('headers-object' === $mode) {
                $headers = new StorageConfigCliValue('headers');
            }
            if (str_starts_with($mode, 'ini-throw') || str_starts_with($mode, 'whitelist-throw')) {
                $storage->setOptions(['name' => new StorageConfigCliValue('input')]);
            } elseif ('whitelist-input' === $mode) {
                $storage->setOptions(['name' => new StorageConfigCliValue('input'), 'cookie_path' => '/']);
            } else {
                $storage->setOptions(['name' => 'SID', 'cookie_path' => &$later, 0 => 'zero']);
            }
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
    }
    $registered = (new ReflectionProperty(NativeSessionStorage::class, 'shutdownRegistered'))->getValue();
    $before = $events;
    unset($exception);
    gc_collect_cycles();
    $handler = (new ReflectionProperty(NativeSessionStorage::class, 'saveHandler'))->isInitialized($storage) ? $storage->getSaveHandler()::class : null;
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'events' => $before, 'released' => $events, 'warnings' => $warnings, 'error' => $error, 'registered' => $registered, 'handler' => $handler, 'later' => $later], \JSON_THROW_ON_ERROR);
    restore_error_handler();
}
