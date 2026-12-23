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
    $target = 'symfony_rust_pdo_connection_'.strtok($mode, '-');
    ini_set('zend.exception_ignore_args', str_contains($mode, 'args') ? '0' : '1');
    function pdo_cli_value(mixed $value): mixed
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
                $result[$key] = pdo_cli_value($item);
            }

            return $result;
        }

        return $value;
    }
    function pdo_cli_observe(array $trace): void
    {
        foreach ($trace as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && isset($frame['args']) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    function pdo_cli_event(string $name, mixed ...$arguments): void
    {
        $GLOBALS['events'][] = [$name, pdo_cli_value($arguments)];
        pdo_cli_observe(debug_backtrace());
    }
    class PdoCliValue
    {
        public function __construct(private string $label)
        {
        }

        public function __toString(): string
        {
            pdo_cli_event('string', $this->label);

            return 'sqlite';
        }

        public function __destruct()
        {
            pdo_cli_event('drop', $this->label);
        }
    }
    class PdoCliClient extends PDO
    {
        public function __construct()
        {
        }

        public function getAttribute(int $attribute): mixed
        {
            pdo_cli_event('attribute', $attribute);
            if (PDO::ATTR_ERRMODE === $attribute) {
                return 'construct-mode-object' === $GLOBALS['mode'] ? new PdoCliValue('mode') : PDO::ERRMODE_EXCEPTION;
            }

            return new PdoCliValue('driver');
        }

        public function __destruct()
        {
            pdo_cli_event('drop', 'client');
        }
    }
    class PdoCliParameters implements ArrayAccess
    {
        private array $data = ['scheme' => 'mysql', 'user' => 'user', 'pass' => 'secret', 'host' => 'host', 'path' => '/db', 'query' => 'charset=utf8'];

        public function offsetExists(mixed $offset): bool
        {
            pdo_cli_event('exists', $offset);

            return isset($this->data[$offset]);
        }

        public function offsetGet(mixed $offset): mixed
        {
            pdo_cli_event('get', $offset);

            return $this->data[$offset];
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
            $this->data[$offset] = $value;
        }

        public function offsetUnset(mixed $offset): void
        {
            unset($this->data[$offset]);
        }

        public function __destruct()
        {
            pdo_cli_event('drop', 'params');
        }
    }
    class PdoCliHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
    {
        public function connection(): PDO
        {
            return $this->getConnection();
        }

        public function __isset(string $name): bool
        {
            pdo_cli_event('isset', $name);

            return false;
        }

        public function __destruct()
        {
            pdo_cli_event('drop', 'handler');
        }
    }
    function pdo_cli_property($handler, string $name): mixed
    {
        return new ReflectionProperty(Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler::class, $name)->getValue($handler);
    }
}

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function preg_replace($pattern, $replacement, &$subject)
    {
        pdo_cli_event('rewrite', $subject);
        if ('dsn-input-alias' === $GLOBALS['mode']) {
            $GLOBALS['input_alias'] = &$subject;
            $subject = 'mysql://host/changed';
        }

        return ('preg_replace')($pattern, $replacement, $subject);
    }
    if (str_starts_with($GLOBALS['mode'], 'dsn-decode-') || str_starts_with($GLOBALS['mode'], 'dsn-driver-') || 'dsn-object-throw-args' === $GLOBALS['mode']) {
        function array_map($callback, $params)
        {
            pdo_cli_event('decode', $params);

            return match ($GLOBALS['mode']) {
                'dsn-decode-false' => false,
                'dsn-decode-object', 'dsn-object-throw-args' => new \PdoCliParameters(),
                'dsn-driver-boolean' => ['scheme' => true, 'host' => 'host', 'path' => '/db'],
                'dsn-driver-number-args' => ['scheme' => 0],
                'dsn-driver-object-args' => ['scheme' => new \PdoCliValue('scheme')],
                'dsn-driver-underscore' => ['scheme' => 'pdo_mysql', 'host' => 'host', 'path' => '/db'],
            };
        }
    }
    if ('dsn-prefix-override' === $GLOBALS['mode']) {
        function str_starts_with(&$driver, $prefix)
        {
            pdo_cli_event('prefix', $driver, $prefix);
            $GLOBALS['driver_alias'] = &$driver;
            $driver = 'pdo-sqlsrv';

            return ('str_starts_with')($driver, $prefix);
        }
    }
    if (str_starts_with($GLOBALS['mode'], 'dsn-substr-') || 'dsn-object-throw-args' === $GLOBALS['mode']) {
        function substr(&$value, $offset)
        {
            pdo_cli_event('slice', $value, $offset);
            $GLOBALS['path_alias'] = &$value;
            $value = '/changed';
            if (\in_array($GLOBALS['mode'], ['dsn-substr-throw-args', 'dsn-object-throw-args'], true)) {
                throw new \LogicException(message: 'slice failed');
            }

            return ('substr')($value, $offset);
        }
    }
}

namespace {
    $warnings = [];
    set_error_handler(static function ($level, $message) use (&$warnings) {
        $warnings[] = [$level, $message];

        return true;
    });
    $result = $error = null;
    try {
        if (str_starts_with($mode, 'construct-') && 'construct-late-contains' !== $mode) {
            $handler = new PdoCliHandler(new PdoCliClient(), 'construct-option-error-args' === $mode ? ['db_table' => [], 'db_id_col' => new PdoCliValue('option')] : []);
            $result = pdo_cli_property($handler, 'driver');
        } elseif ('open-failure-args' === $mode) {
            (new PdoCliHandler())->open('unknown-driver:missing', 'PDOID');
        } elseif ('connection-failure-args' === $mode) {
            (new PdoCliHandler('unknown-driver:missing'))->connection();
        } else {
            $url = match ($mode) {
                'dsn-array-query' => 'mysql://host/db?charset[]=utf8&unix_socket[]=socket',
                'dsn-missing-path' => 'sqlite://localhost',
                'dsn-invalid-query-args' => 'mysql://host/db?charset[a]=b&unix_socket=0',
                'dsn-binary' => 'sqlsrv://user%00:pass%FF@host/db%00%FF', default => 'mysql://host/db',
            };
            if (str_contains($mode, 'late-')) {
                $warm = new PdoCliHandler('construct-late-contains' === $mode ? 'sqlite::memory:' : $url);
                unset($warm);
                $events = [];
                $observed = false;
                $sensitive = null;
                if ('dsn-late-prefix' === $mode) {
                    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function str_starts_with($value, $prefix) { \\pdo_cli_event("late-prefix"); return true; }');
                } elseif ('dsn-late-substr' === $mode) {
                    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function substr($value, $offset) { \\pdo_cli_event("late-slice", $value, $offset); return "late"; }');
                } else {
                    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function str_contains($value, $needle) { \\pdo_cli_event("late-contains"); return false; }');
                }
            }
            $handler = new PdoCliHandler($url);
            $result = [pdo_cli_property($handler, 'dsn'), pdo_cli_property($handler, 'username'), pdo_cli_property($handler, 'password')];
            if ('dsn-late-substr' === $mode) {
                $other = new PdoCliHandler('sqlite://localhost/file');
                $result[] = pdo_cli_property($other, 'dsn');
                unset($other);
            }
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
        if (!$observed) {
            pdo_cli_observe($exception->getTrace());
        }
        pdo_cli_event('caught');
        unset($exception);
    }
    $before = $events;
    unset($handler);
    gc_collect_cycles();
    echo json_encode(['result' => pdo_cli_value($result), 'error' => $error, 'warnings' => $warnings, 'events' => $before, 'released' => $events,
        'input' => pdo_cli_value($input_alias ?? null), 'driver' => pdo_cli_value($driver_alias ?? null), 'path' => pdo_cli_value($path_alias ?? null),
        'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false], \JSON_THROW_ON_ERROR);
}
