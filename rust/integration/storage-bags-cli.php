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
    function array_merge(...$arrays)
    {
        storage_bags_event('merge');

        return isset($GLOBALS['merge']) ? ($GLOBALS['merge'])() : ('array_merge')(...$arrays);
    }
    function array_keys($array)
    {
        storage_bags_event('keys');

        return isset($GLOBALS['keys']) ? ($GLOBALS['keys'])() : ('array_keys')($array);
    }
    function session_write_close()
    {
        storage_bags_event('write', $_SESSION);
        if (isset($GLOBALS['write'])) {
            ($GLOBALS['write'])();
        }

        return true;
    }
    function restore_error_handler()
    {
        storage_bags_event('restore-handler');
        ('restore_error_handler')();
        if ('restore-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Restore failed.');
        }

        return true;
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
    use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    function storage_bags_event(string $name, mixed $value = null): void
    {
        $normalize = static function ($value) use (&$normalize) { return is_array($value) ? array_map($normalize, $value) : (is_object($value) ? get_debug_type($value) : $value); };
        $GLOBALS['events'][] = [$name, $normalize($value)];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_bag_storage_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }

    class StorageBagsCliStorage extends NativeSessionStorage
    {
        public function __construct()
        {
            $this->metadataBag = new StorageBagsCliMetadata('meta');
            $this->saveHandler = new SessionHandlerProxy(new SessionHandler());
        }

        public function bags(array $bags): void
        {
            $this->bags = $bags;
        }

        public function flags(bool $started, bool $closed): void
        {
            $this->started = $started;
            $this->closed = $closed;
        }

        public function state(): array
        {
            return [$this->started, $this->closed];
        }

        public function load(?array &$data = null): void
        {
            parent::loadSession($data);
        }

        public function forget(string $property): void
        {
            unset($this->$property);
        }
    }
    class StorageBagsCliMagicStorage extends StorageBagsCliStorage
    {
        public function __get(string $name): mixed
        {
            return [new StorageBagsCliBag()];
        }
    }

    class StorageBagsCliMetadata extends MetadataBag
    {
        public function initialize(array &$array): void
        {
            storage_bags_event('meta');
        }
    }
    class StorageBagsCliBag
    {
        public function __construct(public mixed $key = 'data', public bool $fail = false)
        {
        }

        public function getStorageKey(): mixed
        {
            storage_bags_event('key', is_scalar($this->key) ? $this->key : get_debug_type($this->key));

            return $this->key;
        }

        public function initialize(array &$data): void
        {
            storage_bags_event('initialize', $data);
            if ($this->fail) {
                throw new RuntimeException('Initialize failed.');
            } $data['written'] = true;
        }

        public function clear(): void
        {
            storage_bags_event('clear');
        }

        public function __destruct()
        {
            if (isset($GLOBALS['storage'])) {
                storage_bags_event('bag-drop', $GLOBALS['storage']->state());
            }
        }
    }
    class StorageBagsCliIterator implements Iterator
    {
        private int $position = 0;

        public function rewind(): void
        {
            storage_bags_event('rewind');
            $this->position = 0;
        }

        public function valid(): bool
        {
            return $this->position < 1;
        }

        public function current(): mixed
        {
            storage_bags_event('current');

            return new StorageBagsCliBag();
        }

        public function key(): mixed
        {
            throw new RuntimeException('Iterator key must not be read.');
        }

        public function next(): void
        {
            storage_bags_event('next');
            ++$this->position;
            if ('iterator-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Advance failed.');
            }
        }

        public function __destruct()
        {
            storage_bags_event('iterator-drop', $GLOBALS['storage']->state());
        }
    }
    class StorageBagsCliValue
    {
        public function __destruct()
        {
            storage_bags_event('value-drop', $GLOBALS['storage']->state());
            if ('value-drop-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Value release failed.');
            }
        }
    }

    $mode = $argv[1];
    $events = $warnings = [];
    $observed = false;
    $error = null;
    ini_set('zend.exception_ignore_args', str_ends_with($mode, '-args') ? '0' : '1');
    $storage = str_starts_with($mode, 'save-temporary') ? new StorageBagsCliMagicStorage() : new StorageBagsCliStorage();
    $storage->flags(false, true);
    $_SESSION = [];
    set_error_handler(static function ($type, $message) use (&$warnings) {
        $warnings[] = [$type, $message];

        return true;
    });
    $data = [];
    $action = static function () use ($storage, &$data) { $storage->load($data); };
    if (str_starts_with($mode, 'iterator')) {
        $merge = static fn () => new StorageBagsCliIterator();
    } elseif ('merge-object' === $mode) {
        $merge = static fn () => (object) ['bag' => new StorageBagsCliBag()];
    } elseif ('merge-scalar' === $mode) {
        $merge = static fn () => false;
    } elseif (str_starts_with($mode, 'load-fail')) {
        $merge = static fn () => [new StorageBagsCliBag('data', true)];
    } elseif ('temporary-bags' === $mode) {
        $merge = static fn () => [new StorageBagsCliBag()];
    } elseif ('missing-bags' === $mode) {
        $storage->forget('bags');
    } elseif ('key-float' === $mode) {
        $storage->bags([new StorageBagsCliBag(1.5)]);
    } elseif ('key-array' === $mode) {
        $storage->bags([new StorageBagsCliBag([])]);
    } elseif ('key-null' === $mode) {
        $storage->bags([new StorageBagsCliBag(null)]);
    } elseif ('global-string' === $mode) {
        $_SESSION = 'not-an-array';
        $action = static fn () => $storage->load();
        $storage->bags([new StorageBagsCliBag()]);
    } elseif ('global-object' === $mode) {
        $_SESSION = new stdClass();
        $action = static fn () => $storage->load();
        $storage->bags([new StorageBagsCliBag()]);
    } elseif ('lookup-missing-started' === $mode) {
        $storage->bags(['bad' => true]);
        $storage->forget('started');
        $action = static fn () => $storage->getBag('bad');
    } elseif ('lookup-invalid-result' === $mode) {
        $storage->bags(['bad' => true]);
        $storage->flags(true, false);
        $action = static fn () => $storage->getBag('bad');
    } else {
        $storage->flags(true, false);
        if (str_starts_with($mode, 'save-temporary')) {
            $storage->forget('bags');
        } else {
            $storage->bags([new StorageBagsCliBag()]);
        }
        $_SESSION = ['data' => [], 'keep' => true];
        $action = static fn () => $storage->save();
        if (str_starts_with($mode, 'save-temporary')) {
            $_SESSION['data'] = new StorageBagsCliValue();
            $write = static function () {
                $_SESSION = [];
                if ('save-temporary-args' === $GLOBALS['mode']) {
                    throw new RuntimeException('Write failed.');
                }
            };
        } elseif (str_starts_with($mode, 'save-fail')) {
            $write = static function () {
                $_SESSION['added'] = true;
                throw new RuntimeException('Write failed.');
            };
        } elseif ('save-empty-fail' === $mode) {
            $write = static function () {
                $_SESSION = [];
                throw new RuntimeException('Write failed.');
            };
        } elseif ('restore-throw' === $mode) {
            $write = static function () { $_SESSION['added'] = true; };
        } elseif ('warning' === $mode) {
            $write = static function () {
                $handler = set_error_handler(static fn () => false);
                restore_error_handler();
                $handler(\E_WARNING, 'session_write_close(): original', __FILE__, __LINE__);
                $handler(\E_USER_WARNING, 'unrelated', __FILE__, __LINE__);
            };
        } elseif ('keys-object' === $mode) {
            $keys = static fn () => new StorageBagsCliValue();
        } elseif (str_starts_with($mode, 'value-drop')) {
            $_SESSION['data'] = new StorageBagsCliValue();
            $write = static function () { $_SESSION = []; };
        }
    }
    try {
        $action();
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
    }
    $state = null;
    if ('lookup-missing-started' !== $mode) {
        $state = $storage->state();
    }
    $before = $events;
    unset($exception, $action);
    gc_collect_cycles();
    $session = is_object($_SESSION) ? get_debug_type($_SESSION) : $_SESSION;
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'events' => $before, 'released' => $events, 'warnings' => $warnings, 'error' => $error, 'state' => $state, 'data' => $data, 'session' => $session], \JSON_THROW_ON_ERROR);
    restore_error_handler();
}
