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
    $target = str_starts_with($mode, 'path-') ? 'symfony_rust_native_file_construct' : (str_starts_with($mode, 'clear-') ? 'symfony_rust_native_file_clear' : 'symfony_rust_handler_factory_create');
    ini_set('zend.exception_ignore_args', str_contains($mode, 'args') ? '0' : '1');
    ini_set('session.save_path', 'configured');
    function factory_cli_value(mixed $value): mixed
    {
        if (is_string($value) && isset($GLOBALS['directory'])) {
            $value = $GLOBALS['file_labels'][$value] ?? str_replace($GLOBALS['directory'], '<directory>', $value);
        }
        if (is_object($value)) {
            return ['class' => $value::class];
        }
        if (is_string($value) && !preg_match('//u', $value)) {
            return ['hex' => bin2hex($value)];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = factory_cli_value($item);
            }

            return $result;
        }

        return $value;
    }
    function factory_cli_event(string $name, mixed $value = null): void
    {
        $GLOBALS['events'][] = [$name, factory_cli_value($value)];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $GLOBALS['target']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['sensitive'] = ($GLOBALS['sensitive'] ?? true) && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class FactoryCliValue
    {
        public function __construct(private string $label)
        {
        }

        public function __destruct()
        {
            factory_cli_event('drop', $this->label);
        }

        public function __toString(): string
        {
            factory_cli_event('string', $this->label);

            return $this->label;
        }
    }
    class FactoryCliHolder
    {
        public mixed $value = 'before';
    }
    if (!class_exists('Redis', false)) {
        class Redis
        {
        }
    }
    if (!class_exists('Memcached', false)) {
        class Memcached
        {
        }
    }
    $holder = new FactoryCliHolder();
}

namespace Symfony\Component\Cache\Adapter {
    abstract class AbstractAdapter
    {
        public static function createConnection($dsn, array $options)
        {
            factory_cli_event('connect', [$dsn, $options]);
            if ('cache-connect-throw-args' === $GLOBALS['mode']) {
                throw new \RuntimeException('Connection failed.');
            }

            return new \stdClass();
        }
    }
}

namespace Doctrine\DBAL\Tools {
    class DsnParser
    {
        public function parse($dsn): array
        {
            factory_cli_event('oci-parse', $dsn);

            return ['dsn' => $dsn, 'temporary' => new \FactoryCliValue('params')];
        }
    }
}

namespace Doctrine\DBAL\Schema { class DefaultSchemaManagerFactory
{
} }

namespace Doctrine\DBAL {
    class Configuration
    {
        public function __construct()
        {
            factory_cli_event('configuration');
        }

        public function setSchemaManagerFactory($factory): void
        {
            factory_cli_event('schema', $factory);
        }

        public function __destruct()
        {
            factory_cli_event('drop', 'configuration');
        }
    }
    class DriverManager
    {
        public static function getConnection($params, $config)
        {
            factory_cli_event('oci-connect', [$params, $config]);
            if ('oci-throw-args' === $GLOBALS['mode']) {
                throw new \RuntimeException('OCI connection failed.');
            }

            return new class {
                public function getNativeConnection(): \PDO
                {
                    factory_cli_event('oci-native');

                    return new \PDO('sqlite::memory:');
                }
            };
        }
    }
}

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    abstract class FactoryCliHandler extends AbstractSessionHandler
    {
        public array $snapshot;

        public function __construct($connection, array $options = [])
        {
            factory_cli_event('construct', [static::class, $connection, $options, \func_num_args()]);
            $references = [];
            foreach ($options as $key => $value) {
                $references[$key] = null !== \ReflectionReference::fromArrayElement($options, $key);
            }
            $this->snapshot = [factory_cli_value($connection), factory_cli_value($options), $references];
        }

        public function close(): bool
        {
            return true;
        }

        public function gc(int $lifetime): int|false
        {
            return 0;
        }

        protected function doRead(string $id): string|false
        {
            return '';
        }

        protected function doWrite(string $id, string $data): bool
        {
            return true;
        }

        protected function doDestroy(string $id): bool
        {
            return true;
        }
    }
    class RedisSessionHandler extends FactoryCliHandler
    {
    }
    class MemcachedSessionHandler extends FactoryCliHandler
    {
    }
    class PdoSessionHandler extends FactoryCliHandler
    {
    }

    function is_dir(&$path)
    {
        factory_cli_event('directory', $path);
        if ('path-directory-reference' === $GLOBALS['mode']) {
            $GLOBALS['holder']->value = &$path;
            $path = 'escaped-directory';
        }
        if (str_starts_with($GLOBALS['mode'], 'path-mkdir')) {
            return 'path-mkdir-race' === $GLOBALS['mode'] && 1 < ++$GLOBALS['directory_calls'];
        }

        return true;
    }
    function mkdir($path, $permissions, $recursive)
    {
        factory_cli_event('mkdir', [$path, $permissions, $recursive]);
        if ('path-mkdir-throw-args' === $GLOBALS['mode']) {
            throw new \RuntimeException('Mkdir failed.');
        }

        return 'path-mkdir-success' === $GLOBALS['mode'];
    }
    function ini_set($name, &$value)
    {
        factory_cli_event('ini', [$name, $value]);
        if ('path-ini-reference' === $GLOBALS['mode']) {
            $GLOBALS['holder']->value = &$value;
            $value = 'escaped-path';
        }
        if ('path-ini-throw-args' === $GLOBALS['mode']) {
            throw new \RuntimeException('INI failed.');
        }

        return false;
    }
    if (str_starts_with($GLOBALS['mode'], 'path-count')) {
        function substr_count(&$path, $needle)
        {
            factory_cli_event('count', $path);
            if ('path-count-reference' === $GLOBALS['mode']) {
                $GLOBALS['holder']->value = &$path;
                $path = 'changed-path';

                return 0;
            }

            return 'path-count-too-many' === $GLOBALS['mode'] ? '3' : 1;
        }
    }
    if ('path-tail-object' === $GLOBALS['mode']) {
        function ltrim($value, $characters)
        {
            factory_cli_event('trim', $value);

            return new \FactoryCliValue('directory');
        }
    }
    if ('clear-late-prefix' === $GLOBALS['mode']) {
        function unlink($path)
        {
            factory_cli_event('unlink', $path);
            if (!\function_exists(__NAMESPACE__.'\\str_starts_with')) {
                eval(<<<'FUNCTIONS'
                    namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;
                    function str_starts_with($value, $prefix) { \factory_cli_event('late-prefix', $prefix); return false; }
                    FUNCTIONS);
            }

            return ('unlink')($path);
        }
    }
    function parse_url(&$connection, $component = -1)
    {
        factory_cli_event('url', $connection);
        if ('query-connection-reference' === $GLOBALS['mode']) {
            $GLOBALS['holder']->value = &$connection;
            $connection = 'sqlite://localhost/changed';
        }
        if ('query-url-false' === $GLOBALS['mode']) {
            return false;
        }

        return ['query' => 'prefix=from_query&ttl=9&ignored=value'];
    }
    function parse_str($input, &$result)
    {
        factory_cli_event('query', $input);
        if (str_starts_with($GLOBALS['mode'], 'query-')) {
            $GLOBALS['holder']->value = &$result;
            $result = match ($GLOBALS['mode']) {
                'query-false' => false,
                'query-zero' => '0',
                'query-invalid-args' => 'invalid',
                'query-array' => ['prefix' => 'query', 2 => 'two', '01' => 'leading'],
                'query-ephemeral' => ['prefix' => 'query'],
                'query-references' => ['prefix' => &$GLOBALS['prefix'], 'ttl' => &$GLOBALS['ttl']],
                default => [],
            };
        } else {
            ('parse_str')($input, $result);
        }
    }
    function preg_replace($pattern, $replacement, $subject, $limit = -1, &$count = null)
    {
        factory_cli_event('strip', [$pattern, $replacement, $subject]);
        if ('cache-strip-throw-args' === $GLOBALS['mode']) {
            throw new \RuntimeException('Prefix removal failed.');
        }

        return ('preg_replace')($pattern, $replacement, $subject, $limit, $count);
    }
    function class_exists($class, $autoload = true)
    {
        factory_cli_event('available', $class);
        if (str_contains($GLOBALS['mode'], 'missing')) {
            return false;
        }

        return ('class_exists')($class, $autoload);
    }
    if ('cache-filter-override' === $GLOBALS['mode']) {
        function array_intersect_key(&$options, $allowed)
        {
            if (\extension_loaded('symfony_rust') && !\in_array('symfony_rust_handler_factory_filter', array_column(debug_backtrace(), 'function'), true)) {
                throw new \RuntimeException('Missing native option filter.');
            }
            factory_cli_event('filter', [$options, $allowed]);
            $GLOBALS['holder']->value = &$options;
            $options['escaped'] = true;

            return ['ttl' => 17, 'prefix' => 'override'];
        }
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory;

    $directory_calls = 0;
    $prefix = 'live-prefix';
    $ttl = 19;
    $error = $result = $exception = $arguments = null;
    $warnings = [];
    set_error_handler(static function ($severity, $message) use (&$warnings) {
        $warnings[] = [$severity, $message];

        return true;
    });
    try {
        if ('path-late-functions' === $mode) {
            new NativeFileSessionHandler('/warm');
            eval(<<<'FUNCTIONS'
                namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;
                function substr_count($value, $needle) { \factory_cli_event('late-count'); return 0; }
                function strrchr($value, $needle) { \factory_cli_event('late-tail'); return ('strrchr')($value, $needle); }
                function ltrim($value, $characters) { \factory_cli_event('late-trim'); return ('ltrim')($value, $characters); }
                FUNCTIONS);
        }
        if ('cache-late-prefix' === $mode) {
            SessionHandlerFactory::createHandler('file:///warm');
            eval(<<<'FUNCTIONS'
                namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;
                function str_starts_with($value, $prefix) { \factory_cli_event('late-prefix', $prefix); return 'file://' !== $prefix && ('str_starts_with')($value, $prefix); }
                FUNCTIONS);
        }
        if ('clear-late-prefix' === $mode) {
            $directory = sys_get_temp_dir().'/sf_factory_clear_'.bin2hex(random_bytes(6));
            mkdir($directory);
            file_put_contents($directory.'/sess_one', 'one');
            file_put_contents($directory.'/sess_two', 'two');
            $file_labels = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
                $file_labels[$file->getRealPath()] = '<file-'.count($file_labels).'>';
            }
            ini_set('session.save_path', '0;0600;'.$directory);
            (new NativeFileSessionHandler())->clear();
            $result = array_values(array_diff(scandir($directory), ['.', '..']));
        } elseif (str_starts_with($mode, 'path-')) {
            $path = match ($mode) {
                'path-default' => null,
                'path-zero' => '0',
                'path-count-reference' => 'original',
                'path-invalid-args' => '1;2;3;/invalid',
                'path-tail-object', 'path-count-tail', 'path-late-functions', 'path-prefixed' => '2;0600;/virtual',
                default => '/virtual',
            };
            new NativeFileSessionHandler($path);
            $result = ini_get('session.save_path');
        } else {
            $options = ['prefix' => 'explicit', 'ttl' => 31, 'extra' => 'kept'];
            if ('query-references' === $mode) {
                $options = ['prefix' => 'explicit', 'ttl' => 31, 'extra' => &$ttl];
            }
            if ('query-array' === $mode) {
                $options = ['prefix' => 'explicit', 'ttl' => 31, 2 => 'old', '01' => 'old', 4 => 'four'];
            }
            if ('query-ttl-closure' === $mode) {
                $options['ttl'] = static fn () => 17;
            }
            $connection = match (true) {
                'object-redis' === $mode => new Redis(),
                'object-memcached' === $mode => new Memcached(),
                'object-pdo' === $mode => new PDO('sqlite::memory:'),
                'object-invalid-args' === $mode => new stdClass(),
                str_starts_with($mode, 'oci-') => 'pdo_oci://user:secret@localhost/db?ttl=9',
                'file-default' === $mode => 'file://',
                'file-bytes' === $mode => "file:///raw\xff",
                str_starts_with($mode, 'query-') => 'sqlite://localhost/data',
                'dsn-unknown-args' === $mode => 'unsupported://user:secret@localhost',
                'cache-memcached' === $mode => 'memcached://localhost?prefix=first&ttl=9',
                'cache-rediss' === $mode => 'rediss://localhost?prefix=first&ttl=9',
                'cache-valkey' === $mode => 'valkey://localhost?prefix=first&ttl=9',
                'cache-valkeys' === $mode => 'valkeys://localhost?prefix=first&ttl=9',
                default => 'redis://localhost?prefix=first&ttl=9&prefix=second',
            };
            $handler = 'query-ephemeral' === $mode ? SessionHandlerFactory::createHandler($connection, ['prefix' => new FactoryCliValue('replaced'), 'ttl' => 19]) : SessionHandlerFactory::createHandler($connection, $options);
            $result = [$handler::class, $handler->snapshot ?? null];
            if ('cache-late-prefix' === $mode) {
                $result[] = SessionHandlerFactory::createHandler('file:///cold')::class;
            }
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
    }
    restore_error_handler();
    if ($exception && str_contains($mode, 'args')) {
        foreach ($exception->getTrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_native_file_') || str_starts_with($frame['function'], 'symfony_rust_handler_factory_')) {
                if ($frame['function'] === $target) {
                    $observed = true;
                    $sensitive = end($frame['args']) instanceof SensitiveParameterValue;
                }
                $slots = end($frame['args'])->getValue();
                if ($slots !== array_fill(0, count($slots), [])) {
                    throw new RuntimeException('Native frame retained private state.');
                }
            }
            if (($frame['class'] ?? null) === NativeFileSessionHandler::class && '__construct' === $frame['function']) {
                $arguments = factory_cli_value($frame['args']);
            }
        }
    }
    $before = $events;
    unset($handler, $exception);
    gc_collect_cycles();
    if (isset($directory)) {
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        } rmdir($directory);
    }
    echo json_encode(['result' => $result, 'error' => $error, 'arguments' => $arguments, 'warnings' => $warnings, 'escaped' => factory_cli_value($holder->value), 'events' => $before, 'released' => $events, 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $sensitive ?? false], \JSON_THROW_ON_ERROR);
}
