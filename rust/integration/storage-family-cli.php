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
    function sys_get_temp_dir()
    {
        storage_family_cli_event('temp');

        return '/virtual';
    }
    function is_dir($path)
    {
        storage_family_cli_event('directory', $path);

        return array_shift($GLOBALS['directories']) ?? true;
    }
    function mkdir($path, $mode, $recursive)
    {
        storage_family_cli_event('mkdir', [$path, $mode, $recursive, 0 === (error_reporting() & \E_USER_WARNING)]);

        return $GLOBALS['mkdir'];
    }
    function preg_match($pattern, $value)
    {
        storage_family_cli_event('match', [$pattern, $value]);

        return $GLOBALS['match'] ?? ('preg_match')($pattern, $value);
    }
    function random_bytes($length)
    {
        storage_family_cli_event('random', $length);

        return str_repeat('x', $length);
    }
    function bin2hex($bytes)
    {
        storage_family_cli_event('hex', \strlen($bytes));

        return ('bin2hex')($bytes);
    }
    function set_error_handler($callback)
    {
        storage_family_cli_event('handler-set');

        return ('set_error_handler')($callback);
    }
    function restore_error_handler()
    {
        storage_family_cli_event('handler-restore');

        return ('restore_error_handler')();
    }
    function file_get_contents($path)
    {
        storage_family_cli_event('read', $path);
        if ('read-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Read failed.');
        }

        return $GLOBALS['input'];
    }
    function unserialize($data, $options)
    {
        storage_family_cli_event('decode', $options);

        return ('unserialize')($data, $options);
    }
    function serialize($data)
    {
        storage_family_cli_event('encode', ('array_keys')($data));
        if (str_starts_with($GLOBALS['mode'], 'encode-throw')) {
            throw new \RuntimeException('Encode failed.');
        }

        return ('serialize')($data);
    }
    function file_put_contents(&$path, $data)
    {
        storage_family_cli_event('write', [$path, $data]);
        $GLOBALS['escapedPath'] = &$path;
        if ('write-reference' === $GLOBALS['mode']) {
            $path = '/changed';
        }
        if (str_starts_with($GLOBALS['mode'], 'write-throw')) {
            throw new \RuntimeException('Write failed.');
        }

        return false;
    }
    function rename($source, $target)
    {
        storage_family_cli_event('rename', [$source, $target]);
        if (str_starts_with($GLOBALS['mode'], 'rename-throw')) {
            throw new \RuntimeException('Rename failed.');
        }

        return false;
    }
    function unlink($path)
    {
        storage_family_cli_event('unlink', $path);
        if ('destroy-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Destroy failed.');
        }

        return false;
    }
    function array_keys(&$data)
    {
        storage_family_cli_event('keys');
        $GLOBALS['escapedData'] = &$data;

        return ('array_keys')($data);
    }
    function array_merge($bags, $metadata)
    {
        storage_family_cli_event('merge');
        if (str_starts_with($GLOBALS['mode'], 'load-iterator')) {
            return new \StorageFamilyCliIterator($bags);
        }

        return ('array_merge')($bags, $metadata);
    }
    function headers_sent()
    {
        storage_family_cli_event('headers');
        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['object'] ?? null) instanceof NativeSessionStorage) {
                $GLOBALS['storageWeak'] = \WeakReference::create($frame['object']);
                break;
            }
        }

        return true;
    }
    function session_register_shutdown()
    {
        storage_family_cli_event('shutdown');
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
    use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
    use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;
    use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorageFactory;
    use Symfony\Component\HttpFoundation\Session\Storage\PhpBridgeSessionStorageFactory;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    function storage_family_cli_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, $value];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class StorageFamilyCliMetadata extends MetadataBag
    {
        public function getStorageKey(): string
        {
            storage_family_cli_event('metadata-key');

            return 'numeric-metadata' === $GLOBALS['mode'] ? '7' : 'meta';
        }

        public function initialize(array &$array): void
        {
            storage_family_cli_event('metadata-initialize');
            $array = ['marker' => true];
        }

        public function stampNew(?int $lifetime = null): void
        {
            storage_family_cli_event('stamp', $lifetime);
        }
    }
    class StorageFamilyCliBag implements SessionBagInterface
    {
        public function __construct(private string $name)
        {
        }

        public function getName(): string
        {
            return $this->name;
        }

        public function getStorageKey(): string
        {
            storage_family_cli_event('key', $this->name);
            if ('prune-throw' === $GLOBALS['mode'] && 'bad' === $this->name) {
                throw new RuntimeException('Prune failed.');
            }
            if ('release-bag-args' === $GLOBALS['mode']) {
                $GLOBALS['storage']->bags([]);
            }

            return $this->name;
        }

        public function initialize(array &$array): void
        {
            storage_family_cli_event('initialize', $this->name);
            $array['loaded'] = true;
        }

        public function clear(): mixed
        {
            storage_family_cli_event('clear', $this->name);

            return null;
        }

        public function __destruct()
        {
            storage_family_cli_event('bag-drop', $this->name);
        }
    }
    class StorageFamilyCliIterator implements Iterator
    {
        public function __construct(private array $bags)
        {
        }

        public function rewind(): void
        {
            storage_family_cli_event('rewind');
            reset($this->bags);
        }

        public function valid(): bool
        {
            return null !== key($this->bags);
        }

        public function current(): mixed
        {
            storage_family_cli_event('current');

            return current($this->bags);
        }

        public function key(): mixed
        {
            throw new RuntimeException('Iterator keys must not be read.');
        }

        public function next(): void
        {
            storage_family_cli_event('next');
            if ('load-iterator-throw-args' === $GLOBALS['mode']) {
                throw new RuntimeException('Iterator failed.');
            } next($this->bags);
        }

        public function __destruct()
        {
            storage_family_cli_event('iterator-drop');
        }
    }
    class StorageFamilyCliString
    {
        public function __construct(private string $value)
        {
        }

        public function __toString(): string
        {
            storage_family_cli_event('string', $this->value);

            return $this->value;
        }

        public function __destruct()
        {
            storage_family_cli_event('string-drop', $this->value);
        }
    }
    class StorageFamilyCliFile extends MockFileSessionStorage
    {
        public function magicPath(bool $id): void
        {
            if ($id) {
                unset($this->id);
            } else {
                (Closure::bind(function () { unset($this->savePath); }, $this, MockFileSessionStorage::class))();
            }
        }

        public function __get(string $name): mixed
        {
            storage_family_cli_event('magic', $name);

            return new StorageFamilyCliString('id' === $name ? 'magic-id' : '/magic');
        }

        public function snapshot(): array
        {
            $property = new ReflectionProperty(MockFileSessionStorage::class, 'savePath');

            return ['id' => $this->id, 'started' => $this->started, 'closed' => $this->closed, 'data' => $this->data, 'path' => $property->isInitialized($this) ? $property->getValue($this) : null];
        }

        public function flags(bool $started, bool $closed = false): void
        {
            $this->started = $started;
            $this->closed = $closed;
        }

        public function bags(array $bags): void
        {
            $this->bags = $bags;
        }

        public function setMetadataBag(?MetadataBag $bag): void
        {
            storage_family_cli_event('metadata');
            parent::setMetadataBag($bag);
        }

        protected function loadSession(): void
        {
            storage_family_cli_event('load');
            if ('start-virtual' !== $GLOBALS['mode']) {
                parent::loadSession();
            }
        }
    }
    class StorageFamilyCliArray extends MockArraySessionStorage
    {
        public function start(): bool
        {
            storage_family_cli_event('start');

            return 'bag-lookup' === $GLOBALS['mode'] ? false : parent::start();
        }

        public function actualLoad(): void
        {
            parent::loadSession();
        }

        public function bags(array $bags): void
        {
            $this->bags = $bags;
        }

        public function snapshot(): array
        {
            return ['id' => $this->id, 'started' => $this->started, 'closed' => $this->closed, 'data' => $this->data];
        }
    }
    class StorageFamilyCliRequest extends Request
    {
        public function isSecure(): bool
        {
            storage_family_cli_event('https');
            if (str_contains($GLOBALS['mode'], 'throw')) {
                throw new RuntimeException('HTTPS failed.');
            }

            return !str_contains($GLOBALS['mode'], 'http');
        }
    }
    $mode = $argv[1];
    $target = match (true) {
        str_starts_with($mode, 'factory-') => 'symfony_rust_factory_storage_create',
        str_starts_with($mode, 'construct-') => 'symfony_rust_mock_file_construct',
        str_starts_with($mode, 'id-') => 'symfony_rust_mock_file_id',
        str_starts_with($mode, 'path-magic') => 'symfony_rust_mock_file_path',
        str_starts_with($mode, 'regenerate-') => 'symfony_rust_mock_file_regenerate',
        'bag-lookup' === $mode => 'symfony_rust_mock_storage_bag',
        str_starts_with($mode, 'read-') => 'symfony_rust_mock_file_read',
        'start-virtual' === $mode => 'symfony_rust_mock_storage_start',
        str_starts_with($mode, 'load-iterator') => 'symfony_rust_mock_storage_load',
        default => 'symfony_rust_mock_file_save',
    };
    $events = [];
    $observed = false;
    $sensitive = null;
    $error = null;
    $arguments = null;
    $result = null;
    $directories = [true];
    $mkdir = true;
    $input = serialize(['bag' => ['old' => 1]]);
    $escapedData = null;
    $escapedPath = null;
    $storage = null;
    ini_set('zend.exception_ignore_args', str_ends_with($mode, '-args') ? '0' : '1');
    try {
        if (str_starts_with($mode, 'factory-')) {
            $factory = str_contains($mode, 'bridge') ? new PhpBridgeSessionStorageFactory(null, new StorageFamilyCliMetadata(), !str_contains($mode, 'disabled')) : new NativeSessionStorageFactory([], null, new StorageFamilyCliMetadata(), !str_contains($mode, 'disabled'));
            $storage = $factory->createStorage(str_contains($mode, 'null') ? null : new StorageFamilyCliRequest());
            $result = $storage::class;
        } elseif (str_starts_with($mode, 'construct-')) {
            $storage = (new ReflectionClass(StorageFamilyCliFile::class))->newInstanceWithoutConstructor();
            if ('construct-default' === $mode) {
                $directories = [true];
            }
            if ('construct-mkdir' === $mode) {
                $directories = [false];
            }
            if ('construct-race' === $mode) {
                $directories = [false, true];
                $mkdir = false;
            }
            if ('construct-fail-args' === $mode) {
                $directories = [false, false];
                $mkdir = false;
            }
            $storage->__construct('construct-default' === $mode ? null : '/virtual', 'MOCK', new StorageFamilyCliMetadata());
        } elseif ('bag-lookup' === $mode) {
            $storage = new StorageFamilyCliArray('MOCK', new StorageFamilyCliMetadata());
            $storage->bags(['bag' => new StorageFamilyCliBag('bag')]);
            $result = $storage->getBag('bag')->getName();
        } elseif (str_starts_with($mode, 'load-iterator')) {
            $storage = new StorageFamilyCliArray('MOCK', new StorageFamilyCliMetadata());
            $storage->bags([new StorageFamilyCliBag('bag')]);
            $storage->actualLoad();
        } else {
            $storage = new StorageFamilyCliFile('/virtual', 'MOCK', new StorageFamilyCliMetadata());
            $storage->setId('known');
            $events = [];
            $observed = false;
            $sensitive = null;
            if (str_starts_with($mode, 'regenerate-')) {
                $storage->flags(true);
                $storage->regenerate('regenerate-destroy' === $mode, 0);
            } elseif (str_starts_with($mode, 'id-')) {
                if ('id-active-args' === $mode) {
                    $storage->flags(true);
                }
                $storage->setId('id-empty' === $mode ? '' : ('id-valid' === $mode ? 'abc,-' : '../bad'));
            } elseif (str_starts_with($mode, 'read-') || 'start-virtual' === $mode) {
                $input = match ($mode) {
                    'read-empty' => '', 'read-zero' => '0', 'read-false' => 'b:0;', default => $input,
                };
                $storage->bags([new StorageFamilyCliBag('bag')]);
                $storage->start();
            } else {
                $storage->flags(true, true);
                $storage->bags([new StorageFamilyCliBag('empty'), new StorageFamilyCliBag('bad')]);
                $storage->setSessionData(in_array($mode, ['empty-save', 'destroy-throw'], true) ? ['empty' => [], 'meta' => ['marker' => true]] : ('numeric-metadata' === $mode ? [7 => ['marker' => true]] : ['empty' => [], 'payload' => ['value' => 42], 'meta' => ['marker' => true]]));
                if (str_starts_with($mode, 'path-magic')) {
                    $storage->magicPath('path-magic-id' === $mode);
                }
                $storage->save();
            }
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, explode(', called in ', $exception->getMessage())[0]];
        foreach ($exception->getTrace() as $frame) {
            if ('id-active-args' === $mode && 'setId' === $frame['function'] && ($frame['class'] ?? null) === MockFileSessionStorage::class) {
                $arguments = $frame['args'] ?? null;
            }
        }
        unset($frame);
    }
    $state = $storage instanceof StorageFamilyCliFile || $storage instanceof StorageFamilyCliArray ? $storage->snapshot() : null;
    $aliveBefore = isset($storageWeak) && null !== $storageWeak->get();
    $before = $events;
    unset($exception, $storage);
    $after = $events;
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false, 'result' => $result, 'error' => $error, 'arguments' => $arguments, 'state' => $state, 'escapedData' => $escapedData, 'escapedPath' => $escapedPath, 'events' => $before, 'released' => $after, 'storage_alive_before' => $aliveBefore, 'storage_alive' => isset($storageWeak) && null !== $storageWeak->get()], \JSON_THROW_ON_ERROR);
}
