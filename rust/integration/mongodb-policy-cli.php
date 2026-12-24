<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MongoDB\Driver {
    class Manager
    {
        public function executeBulkWrite(string $namespace, BulkWrite $write): object
        {
            mongo_cli_event('execute', $namespace, $write->operations);
            if ('execute-error' === $GLOBALS['case']) {
                throw new \RuntimeException(message: 'write failed');
            }

            return new class {
                public function getDeletedCount(): ?int
                {
                    mongo_cli_event('count');

                    return 'gc-null' === $GLOBALS['case'] ? null : 3;
                }
            };
        }

        public function executeQuery(string $namespace, Query $query): \Iterator
        {
            mongo_cli_event('query', $namespace, $query->filter, $query->options);

            return new \MongoCliCursor();
        }
    }
    class BulkWrite
    {
        public array $operations = [];

        public function __construct()
        {
            mongo_cli_event('bulk');
        }

        public function delete(array $filter, array $options = []): void
        {
            mongo_cli_event('delete', $filter, $options);
            $this->operations[] = ['delete', $filter, $options];
        }

        public function update(array $filter, array $update, array $options): void
        {
            mongo_cli_event('update', $filter, $update, $options);
            $this->operations[] = ['update', $filter, $update, $options];
        }
    }
    class Query
    {
        public function __construct(public array $filter, public array $options)
        {
            mongo_cli_event('query-create', $filter, $options);
        }
    }
}

namespace MongoDB\BSON {
    class Binary
    {
        public const TYPE_GENERIC = 0;

        public function __construct(public string $data, public int $type)
        {
            mongo_cli_event('binary', $data, $type);
        }

        public function __toString(): string
        {
            return $this->data;
        }
    }
}

namespace {
    use MongoDB\Driver\Manager;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\MongoDbSessionHandler;

    require $argv[2] ?? dirname(__DIR__, 2).'/vendor/autoload.php';
    require __DIR__.'/../tests/Fixtures/MongoDbPolicyTypes.php';
    $case = $argv[1];
    $events = $observed = $warnings = [];
    $clock = 100;
    $sensitive = true;
    ini_set('zend.exception_ignore_args', '0');
    function mongo_cli_normalize(mixed $value): mixed
    {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return ['milliseconds' => (string) $value];
        }
        if ($value instanceof MongoDB\BSON\Binary) {
            return ['binary' => bin2hex($value->data), 'type' => $value->type];
        }
        if (is_string($value) && (str_contains($value, "\0") || !preg_match('//u', $value))) {
            return ['hex' => bin2hex($value)];
        }
        if (is_array($value)) {
            return array_map(mongo_cli_normalize(...), $value);
        }

        return $value;
    }
    function mongo_cli_event(string $name, mixed ...$arguments): void
    {
        $GLOBALS['events'][] = [$name, mongo_cli_normalize($arguments)];
        foreach (debug_backtrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_mongodb_')) {
                $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_mongodb_'))] = true;
                $GLOBALS['sensitive'] = $GLOBALS['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class MongoCliCursor implements Iterator
    {
        private int $index = 0;

        public function rewind(): void
        {
            mongo_cli_event('rewind');
            $this->index = 0;
        }

        public function valid(): bool
        {
            mongo_cli_event('valid');

            return 'read-empty' !== $GLOBALS['case'] && $this->index < 2;
        }

        public function current(): mixed
        {
            mongo_cli_event('current');
            if ('read-error' === $GLOBALS['case']) {
                throw new LogicException(message: 'cursor failed');
            }

            return new class {
                public function __get(string $name): mixed
                {
                    mongo_cli_event('field', $name);

                    return new class {
                        public function __toString(): string
                        {
                            mongo_cli_event('text');

                            return "stored\0\xff";
                        }

                        public function __destruct()
                        {
                            mongo_cli_event('drop:text');
                        }
                    };
                }

                public function __destruct()
                {
                    mongo_cli_event('drop:document');
                }
            };
        }

        public function key(): mixed
        {
            mongo_cli_event('key');

            return $this->index;
        }

        public function next(): void
        {
            mongo_cli_event('next');
            ++$this->index;
        }

        public function __destruct()
        {
            mongo_cli_event('drop:cursor');
        }
    }
    class MongoCliClient extends MongoDB\Client
    {
        public function __construct(private Manager $manager)
        {
        }

        public function getManager(): Manager
        {
            mongo_cli_event('manager');

            return $this->manager;
        }

        public function __destruct()
        {
            mongo_cli_event('drop:client');
        }
    }
    class MongoCliHandler extends MongoDbSessionHandler
    {
        public function rawRead(string $id): string
        {
            return $this->doRead($id);
        }

        public function rawWrite(string $id, string $data): bool
        {
            return $this->doWrite($id, $data);
        }

        public function rawDestroy(string $id): bool
        {
            return $this->doDestroy($id);
        }

        public function destroy(#[SensitiveParameter] string $sessionId): bool
        {
            mongo_cli_event('virtual-destroy', $sessionId);

            return false;
        }
    }
    if (!str_starts_with($case, 'clock-global') && 'clock-late' !== $case) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\mongo_cli_event("clock"); return $GLOBALS["clock"]; }');
    }
    class MongoCliCodec
    {
        public function __destruct()
        {
            mongo_cli_event('codec-drop');
            if ('codec-drop-error' === $GLOBALS['case']) {
                throw new LogicException(message: 'codec destructor failed');
            }
        }
    }
    if ('merge-reference' === $case) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function array_merge(&$defaults, $options) { return \\array_merge($defaults, $options); }');
    } elseif ('merge-hook' === $case) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function array_merge($defaults, $options) { \\mongo_cli_event("merge", $defaults); return \\array_merge($defaults, $options, ["data_field" => "hook", "ttl" => 0]); }');
    }
    if (str_starts_with($case, 'codec-')) {
        function igbinary_serialize(mixed $value): string
        {
            return 'encoded-empty';
        }
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function igbinary_serialize($value) { \\mongo_cli_event("codec", $value); if ("codec-error" === $GLOBALS["case"]) { throw new \\LogicException(message: "codec failed"); } return "codec-match" === $GLOBALS["case"] ? "encoded-empty" : new \\MongoCliCodec(); }');
    }
    set_error_handler(static function ($level, $message) use (&$warnings) {
        $warnings[] = [$level, $message];

        return true;
    });
    $ttl = static function () {
        mongo_cli_event('ttl');

        return match ($GLOBALS['case']) {
            'ttl-null' => null,
            'ttl-invalid' => [],
            'ttl-zero' => 0,
            'ttl-fraction' => 1.5,
            default => 7,
        };
    };
    $options = ['database' => 'db', 'collection' => 'sessions', 'id_field' => 'key', 'data_field' => 'payload', 'time_field' => 'updated', 'expiry_field' => 'expires', 'ttl' => $ttl];
    if ('default-fields' === $case) {
        unset($options['id_field'], $options['data_field'], $options['time_field'], $options['expiry_field']);
    } elseif ('fields-collide' === $case) {
        $options['time_field'] = $options['expiry_field'] = $options['data_field'] = 'same';
    } elseif ('read-collide' === $case) {
        $options['expiry_field'] = 'key';
        $options['data_field'] = '_id';
    } elseif ('field-invalid' === $case) {
        $options['time_field'] = [];
    } elseif ('numeric-fields' === $case) {
        $options['id_field'] = '7';
        $options['time_field'] = -4;
        $options['expiry_field'] = null;
        $options['data_field'] = false;
    }
    if (str_starts_with($case, 'construct-')) {
        $reference = 'before';
        $options['custom'] = &$reference;
        if ('construct-orphan' === $case) {
            $options[7] = 'numeric';
            unset($reference);
        } else {
            $options[7] = &$reference;
        }
    }
    $handler = (new ReflectionClass(MongoCliHandler::class))->newInstanceWithoutConstructor();
    $result = $error = $caught = null;
    try {
        $handler->__construct(new MongoCliClient(new Manager()), $options);
        if ('merge-late' === $case) {
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function array_merge($defaults, $options) { \\mongo_cli_event("late-merge"); return ["ttl" => 1]; }');
            $handler->__construct(new MongoCliClient(new Manager()), $options);
            $stored = (new ReflectionProperty(MongoDbSessionHandler::class, 'options'))->getValue($handler);
            unset($stored['ttl']);
            $result = $stored;
        } elseif (str_starts_with($case, 'construct-')) {
            if ('construct-live' === $case) {
                $reference = 'after';
            }
            $stored = (new ReflectionProperty(MongoDbSessionHandler::class, 'options'))->getValue($handler);
            $result = [null !== ReflectionReference::fromArrayElement($options, 'custom'), null !== ReflectionReference::fromArrayElement($stored, 'custom'), $stored['custom'], $stored[0], array_keys($stored)];
        } elseif (str_starts_with($case, 'read-')) {
            $result = $handler->rawRead("id\0\xff");
        } elseif ('destroy' === $case) {
            $result = $handler->rawDestroy("id\0\xff");
        } elseif ('clear' === $case) {
            $result = $handler->clear();
        } elseif (str_starts_with($case, 'gc')) {
            $result = $handler->gc(-55);
        } elseif (str_starts_with($case, 'timestamp') || str_starts_with($case, 'codec-')) {
            $result = $handler->updateTimestamp("id\0\xff", 'timestamp-empty' === $case ? '' : (str_starts_with($case, 'codec-') ? 'encoded-empty' : '0'));
        } elseif (str_starts_with($case, 'clock-global') || 'clock-late' === $case) {
            if ('clock-late' === $case) {
                (new ReflectionMethod(MongoDbSessionHandler::class, 'getUTCDateTime'))->invoke($handler);
                eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\mongo_cli_event("late-clock"); return 1; }');
            }
            $before = time();
            try {
                $result = (string) (new ReflectionMethod(MongoDbSessionHandler::class, 'getUTCDateTime'))->invoke($handler, 'clock-global-overflow' === $case ? \PHP_INT_MAX : ('clock-global-multiply' === $case ? \PHP_INT_MIN : 9));
                $result = preg_match('/^\d+$/D', $result) && (int) $result >= ($before + 9) * 1000 && (int) $result <= (time() + 9) * 1000;
            } catch (MongoDB\Driver\Exception\InvalidArgumentException $exception) {
                $result = ['bson-error', $exception->getMessage()];
            }
        } else {
            $result = $handler->rawWrite("id\0\xff", "body\0\xff");
        }
    } catch (Throwable $exception) {
        $caught = $exception;
        $error = [$exception::class, preg_replace('/, called in .*/s', '', $exception->getMessage())];
    }
    $beforeDrop = $events;
    unset($handler, $caught, $exception);
    restore_error_handler();
    $routes = array_keys($observed);
    sort($routes);
    echo json_encode(['result' => mongo_cli_normalize($result), 'error' => $error, 'warnings' => $warnings, 'events' => $beforeDrop, 'released' => $events, 'routes' => $routes, 'sensitive' => $sensitive, 'native' => extension_loaded('symfony_rust')], \JSON_THROW_ON_ERROR);
}
