<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Proxy {
    function session_status()
    {
        storage_proxy_cli_event('status');

        return str_starts_with($GLOBALS['mode'], 'status-') ? new \StorageProxyCliValue('status') : \PHP_SESSION_NONE;
    }
    function session_id(&$id)
    {
        return storage_proxy_cli_set($id);
    }
    function session_name(&$name)
    {
        return storage_proxy_cli_set($name);
    }
    function storage_proxy_cli_set(&$value)
    {
        storage_proxy_cli_event('set', $value);
        $GLOBALS['holder']->value = &$value;
        $value = 42;
        if (str_contains($GLOBALS['mode'], 'setter-throw')) {
            throw new \RuntimeException('Setter failed.');
        }

        return new \StorageProxyCliValue('set-result');
    }
    function session_create_id()
    {
        storage_proxy_cli_event('create');
        if (str_contains($GLOBALS['mode'], 'generated-error')) {
            throw new \RuntimeException('Generation failed.');
        }
        if (str_contains($GLOBALS['mode'], 'generated-empty')) {
            return new \StorageProxyCliEmpty('<root/>');
        }
        if ('generated-object' === $GLOBALS['mode']) {
            return new \StorageProxyCliValue('id');
        }

        return new \StorageProxyCliString('id');
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;
    use Symfony\Component\HttpFoundation\Session\Storage\Proxy\SessionHandlerProxy;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    function storage_proxy_cli_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, $value];
        foreach (debug_backtrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_handler_proxy_')) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class StorageProxyCliValue
    {
        public function __construct(private string $name)
        {
        }

        public function __destruct()
        {
            storage_proxy_cli_event('drop', $this->name);
            if (in_array($GLOBALS['mode'], ['status-result-throw', 'setter-result-throw', 'validation-result-throw', 'validation-result-throw-args'], true)) {
                throw new RuntimeException('Release failed: '.$this->name);
            }
        }
    }
    class StorageProxyCliString extends StorageProxyCliValue
    {
        public function __toString(): string
        {
            storage_proxy_cli_event('string');
            if ('generated-string-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('String conversion failed.');
            }

            return 'created-id';
        }
    }
    class StorageProxyCliEmpty extends SimpleXMLElement
    {
        public function __destruct()
        {
            storage_proxy_cli_event('drop', 'empty');
            if ('generated-empty-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Empty release failed.');
            }
        }
    }
    class StorageProxyCliHandler implements SessionHandlerInterface
    {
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

        public function validateId(string $id): mixed
        {
            storage_proxy_cli_event('validate', $id);

            return new StorageProxyCliValue('validation');
        }

        public function updateTimestamp(string $id, string $data): mixed
        {
            storage_proxy_cli_event('update', [$id, $data]);

            return new StorageProxyCliValue('timestamp');
        }
    }
    class StorageProxyCliUpdater extends StorageProxyCliHandler implements SessionUpdateTimestampHandlerInterface
    {
        public function validateId(string $id): bool
        {
            return true;
        }

        public function updateTimestamp(string $id, string $data): bool
        {
            return true;
        }
    }
    class StorageProxyCliMagic extends SessionHandlerProxy
    {
        private int $reads = 0;

        public function __destruct()
        {
            storage_proxy_cli_event('proxy-drop');
        }

        public function __construct()
        {
            unset($this->handler);
        }

        public function __get(string $name): mixed
        {
            storage_proxy_cli_event('handler', ++$this->reads);

            return 1 === $this->reads ? new StorageProxyCliUpdater() : new StorageProxyCliHandler();
        }
    }
    $mode = $argv[1];
    $events = [];
    $observed = false;
    $sensitive = null;
    $result = null;
    $error = null;
    $arguments = null;
    ini_set('zend.exception_ignore_args', str_ends_with($mode, '-args') ? '0' : '1');
    $holder = new class {
        public string $value = 'before';
    };
    try {
        if (str_starts_with($mode, 'setter-')) {
            $proxy = new class extends AbstractProxy {};
            if ('setter-name' === $mode) {
                $proxy->setName('original');
            } else {
                $proxy->setId('original');
            }
        } elseif (str_starts_with($mode, 'status-')) {
            $result = (new class extends AbstractProxy {})->isActive();
        } elseif (str_starts_with($mode, 'validation-')) {
            $result = (new StorageProxyCliMagic())->validateId('private-id');
        } elseif (str_starts_with($mode, 'update-')) {
            $result = (new StorageProxyCliMagic())->updateTimestamp('private-id', 'data');
        } else {
            $result = (new SessionHandlerProxy(new StorageProxyCliHandler()))->create_sid();
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
        foreach ($exception->getTrace() as $frame) {
            if ('setId' === $frame['function'] && isset($frame['args'])) {
                $arguments = $frame['args'];
            }
        }
        unset($frame);
    }
    $before = $events;
    unset($exception);
    $after = $events;
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false, 'result' => $result, 'error' => $error, 'arguments' => $arguments, 'escaped' => $holder->value, 'events' => $before, 'released' => $after], \JSON_THROW_ON_ERROR);
}
