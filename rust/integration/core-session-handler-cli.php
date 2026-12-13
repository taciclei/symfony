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
    function headers_sent()
    {
        core_handler_cli_event('headers');
        if (str_starts_with($GLOBALS['mode'], 'header-result')) {
            return new \CoreHandlerCliValue('header');
        }

        return false;
    }
    function session_create_id()
    {
        core_handler_cli_event('create');
        if (str_contains($GLOBALS['mode'], 'id-empty')) {
            return new \CoreHandlerCliEmpty('<root/>');
        }

        return new \CoreHandlerCliString();
    }
    function igbinary_serialize($values)
    {
        core_handler_cli_event('igbinary');
        if ('igbinary-failure' === $GLOBALS['mode']) {
            throw new \RuntimeException('Empty encoding failed.');
        }

        return "\x00empty";
    }
    function session_get_cookie_params()
    {
        core_handler_cli_event('params');

        return ['lifetime' => 60, 'path' => '/core'];
    }
    function setcookie(&$name, $value, &$params)
    {
        core_handler_cli_event('cookie', [$name, $value, $params]);
        $GLOBALS['holder']->value = &$params;
        $params['escaped'] = 'kept';
        if (str_contains($GLOBALS['mode'], 'cookie-throw')) {
            throw new \RuntimeException('Cookie failed.');
        }

        return new \CoreHandlerCliValue('cookie-result');
    }
}

namespace {
    use Symfony\Component\Cache\Marshaller\MarshallerInterface;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\IdentityMarshaller;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\MarshallingSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\MigratingSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    if (!function_exists('igbinary_serialize')) {
        function igbinary_serialize($values)
        {
            return "\x00empty";
        }
    }
    function core_handler_cli_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, $value];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class CoreHandlerCliValue
    {
        public function __construct(private string $name)
        {
        }

        public function __destruct()
        {
            core_handler_cli_event('drop', $this->name);
            if (str_contains($GLOBALS['mode'], 'result-throw')) {
                throw new RuntimeException('Release failed: '.$this->name);
            }
        }
    }
    class CoreHandlerCliString
    {
        public function __toString(): string
        {
            core_handler_cli_event('string');
            if (str_contains($GLOBALS['mode'], 'string-domain')) {
                throw new DomainException('String failed.');
            }
            if (str_contains($GLOBALS['mode'], 'string-runtime')) {
                throw new RuntimeException('String failed.');
            }

            return 'converted';
        }

        public function __destruct()
        {
            core_handler_cli_event('drop', 'string');
        }
    }
    class CoreHandlerCliEmpty extends SimpleXMLElement
    {
        public function __destruct()
        {
            core_handler_cli_event('drop', 'empty');
            if (str_contains($GLOBALS['mode'], 'throw')) {
                throw new RuntimeException('Empty release failed.');
            }
        }
    }
    class CoreHandlerCliError extends RuntimeException
    {
        public function __destruct()
        {
            core_handler_cli_event('drop', 'read-error');
        }
    }
    class CoreHandlerCliHolder
    {
        public array $value = ['before'];
    }
    class CoreHandlerCliHandler extends AbstractSessionHandler
    {
        public int $reads = 0;

        public function close(): bool
        {
            core_handler_cli_event('close');

            return true;
        }

        public function gc(int $maxlifetime): int|false
        {
            return 0;
        }

        protected function doRead(string $sessionId): string|false
        {
            core_handler_cli_event('read', $sessionId);
            if (str_starts_with($GLOBALS['mode'], 'prefetch-') && 1 === ++$this->reads) {
                throw new CoreHandlerCliError('Read failed.');
            }

            return 'payload';
        }

        protected function doWrite(string $sessionId, string $data): bool
        {
            core_handler_cli_event('write', [$sessionId, $data]);
            if ('encode-write-throw-args' === $GLOBALS['mode']) {
                throw new RuntimeException('Write failed.');
            }

            return true;
        }

        protected function doDestroy(string $sessionId): bool
        {
            core_handler_cli_event('destroy', $sessionId);

            return false;
        }
    }
    class CoreHandlerCliMagic extends CoreHandlerCliHandler
    {
        public function unsetCache(): void
        {
            (function () { unset($this->igbinaryEmptyData); })->bindTo($this, AbstractSessionHandler::class)();
        }

        public function __isset(string $name): bool
        {
            core_handler_cli_event('isset', $name);

            return true;
        }

        public function __get(string $name): mixed
        {
            core_handler_cli_event('get', $name);

            return str_contains($GLOBALS['mode'], 'magic-string') ? 'cached' : (str_contains($GLOBALS['mode'], 'magic-object') ? new CoreHandlerCliValue('cached') : null);
        }

        public function __set(string $name, mixed $value): void
        {
            core_handler_cli_event('set', [$name, $value]);
        }
    }
    class CoreHandlerCliMarshaller implements MarshallerInterface
    {
        public function marshall(array $values, ?array &$failed): array
        {
            core_handler_cli_event('encode', $values);
            $GLOBALS['holder']->value = &$failed;
            $failed = ['escaped' => 'kept'];
            if (str_contains($GLOBALS['mode'], 'encode-throw')) {
                throw new RuntimeException('Encode failed.');
            }
            if ('encode-failure' === $GLOBALS['mode']) {
                $failed['data'] = false;
            }

            return ['data' => 'encoded'];
        }

        public function unmarshall(string $value): mixed
        {
            core_handler_cli_event('decode', $value);
            if (str_contains($GLOBALS['mode'], 'array')) {
                return [];
            }
            if (str_contains($GLOBALS['mode'], 'domain')) {
                if (str_contains($GLOBALS['mode'], 'string')) {
                    return new CoreHandlerCliString();
                }
                throw new DomainException('Decode failed.');
            }
            if (str_contains($GLOBALS['mode'], 'runtime') && !str_contains($GLOBALS['mode'], 'string')) {
                throw new RuntimeException('Decode failed.');
            }

            return new CoreHandlerCliString();
        }
    }
    class CoreHandlerCliPlain implements SessionHandlerInterface
    {
        public function open(string $path, string $name): bool
        {
            core_handler_cli_event('plain-open', [$path, $name]);

            return true;
        }

        public function close(): bool
        {
            core_handler_cli_event('plain-close');
            throw new RuntimeException('Close failed.');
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
            core_handler_cli_event('plain-destroy');
            throw new RuntimeException('Destroy failed.');
        }

        public function gc(int $lifetime): int|false
        {
            return 0;
        }
    }
    $mode = $argv[1];
    ini_set('zend.exception_ignore_args', str_contains($mode, 'args') || 'identity-invalid' === $mode ? '0' : '1');
    ini_set('session.cache_limiter', '0');
    ini_set('session.use_cookies', str_starts_with($mode, 'cookie-') ? '1' : '0');
    $events = [];
    $observed = false;
    $sensitive = null;
    $holder = new CoreHandlerCliHolder();
    $result = $error = $exception = $arguments = null;
    $target = 'symfony_rust_core_handler_'.match (true) {
        str_starts_with($mode, 'id-') => 'id',
        str_starts_with($mode, 'header-') => 'open',
        str_starts_with($mode, 'prefetch-') => 'validate',
        str_starts_with($mode, 'cookie-') => 'destroy',
        str_starts_with($mode, 'igbinary-') => 'write',
        str_starts_with($mode, 'decode-') => 'decode',
        str_starts_with($mode, 'encode-') => 'encode',
        str_starts_with($mode, 'strict-') => 'strict_destroy',
        'migrate-construction' === $mode => 'migrate_construct',
        'identity-invalid' === $mode => 'identity',
        default => 'migrate',
    };
    $handler = str_contains($mode, 'magic') ? new CoreHandlerCliMagic() : new CoreHandlerCliHandler();
    if ($handler instanceof CoreHandlerCliMagic) {
        $handler->unsetCache();
    }
    try {
        if ('migrate-construction' === $mode) {
            spl_autoload_register(static function ($class) {
                if (StrictSessionHandler::class === $class) {
                    core_handler_cli_event('autoload');
                }
            }, true, true);
            $migration = new MigratingSessionHandler(new CoreHandlerCliPlain(), new CoreHandlerCliPlain());
            $result = [get_class((new ReflectionProperty(MigratingSessionHandler::class, 'currentHandler'))->getValue($migration)), get_class((new ReflectionProperty(MigratingSessionHandler::class, 'writeOnlyHandler'))->getValue($migration))];
        } elseif ('identity-invalid' === $mode) {
            $failed = null;
            $result = (new IdentityMarshaller())->marshall(['ok', false], $failed);
        } elseif (str_starts_with($mode, 'id-')) {
            $result = $handler->create_sid();
        } elseif (str_starts_with($mode, 'header-')) {
            $result = $handler->open('', 'CORE');
        } elseif (str_starts_with($mode, 'prefetch-')) {
            $result = [$handler->validateId('old')];
            $result[] = $handler->read(str_contains($mode, 'mismatch') ? 'new' : 'old');
            $events[] = ['after-read', null];
        } elseif (str_starts_with($mode, 'cookie-')) {
            $handler->open('', 'CORE');
            $handler->read('id');
            $result = $handler->destroy('id');
        } elseif (str_starts_with($mode, 'igbinary-')) {
            $result = [$handler->write('id', str_ends_with($mode, '-empty') && str_contains($mode, 'magic') ? '' : "\x00empty"), $handler->updateTimestamp('id', 'payload'), $handler->write('id', 'payload')];
        } elseif (str_starts_with($mode, 'decode-')) {
            $result = (new MarshallingSessionHandler($handler, new CoreHandlerCliMarshaller()))->read('id');
        } elseif (str_starts_with($mode, 'encode-')) {
            $result = (new MarshallingSessionHandler($handler, new CoreHandlerCliMarshaller()))->write('id', 'payload');
        } elseif (str_starts_with($mode, 'strict-')) {
            $result = (new StrictSessionHandler(new CoreHandlerCliPlain()))->destroy('id');
        } else {
            $result = (new MigratingSessionHandler($handler, new CoreHandlerCliPlain()))->close();
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
        if ('identity-invalid' === $mode) {
            foreach ($exception->getTrace() as $frame) {
                if ($frame['function'] === $target) {
                    $observed = true;
                    $sensitive = end($frame['args']) instanceof SensitiveParameterValue;
                }
            }
        }
    }
    if ($exception && str_contains($mode, 'args')) {
        foreach ($exception->getTrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_core_handler_')) {
                $slots = end($frame['args'])->getValue();
                if ($slots !== array_fill(0, count($slots), [])) {
                    throw new RuntimeException('Native slots retained callbacks or private values.');
                }
            }
            if (($frame['class'] ?? null) === MarshallingSessionHandler::class && in_array($frame['function'], ['write', 'read'], true)) {
                $arguments = array_map(static fn ($value) => $value instanceof SensitiveParameterValue ? '<sensitive>' : $value, $frame['args']);
            }
        }
    }
    $before = $events;
    unset($handler, $exception);
    gc_collect_cycles();
    echo json_encode(['result' => $result, 'error' => $error, 'arguments' => $arguments, 'escaped' => $holder->value, 'events' => $before, 'released' => $events, 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false], \JSON_THROW_ON_ERROR);
}
