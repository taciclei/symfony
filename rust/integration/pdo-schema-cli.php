<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaEditor;
use Doctrine\DBAL\Schema\Table;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
ini_set('zend.exception_ignore_args', '0');
$events = $observed = [];
$sensitive = true;
function schema_cli_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_schema_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_schema_'))] = true;
            $GLOBALS['sensitive'] = $GLOBALS['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}
function schema_cli_write($handler, string $property, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
}
function schema_cli_value(mixed $value): mixed
{
    if (is_string($value) && !preg_match('//u', $value)) {
        return ['hex' => bin2hex($value)];
    }
    if (is_array($value)) {
        return array_map(schema_cli_value(...), $value);
    }

    return $value;
}
class SchemaCliClient extends PDO
{
    public function __construct(private string $label = 'initial')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : 'mysql';
    }

    public function exec(string $statement): int|false
    {
        schema_cli_event('exec', $this->label, $statement);
        if ('create-index-failure-args' === $GLOBALS['mode'] && str_starts_with($statement, 'CREATE INDEX')) {
            throw new PDOException(message: 'index failed');
        }

        return false;
    }

    public function rollBack(): bool
    {
        schema_cli_event('rollback', $this->label);

        return true;
    }

    public function __destruct()
    {
        schema_cli_event('drop', $this->label);
    }
}
class SchemaCliHandler extends PdoSessionHandler
{
    public array $values = [];

    public function __get(string $name): mixed
    {
        schema_cli_event('get', $name);
        $value = $this->values[$name];

        return $value instanceof Closure ? $value() : $value;
    }

    protected function getConnection(): PDO
    {
        schema_cli_event('connection');

        return 'create-temporary-connection' === $GLOBALS['mode'] ? new SchemaCliClient('temporary') : parent::getConnection();
    }

    public function __destruct()
    {
        schema_cli_event('drop', 'handler');
    }
}
class SchemaCliSchema extends Schema
{
    public function hasTable(string $name): bool
    {
        schema_cli_event('has', $name);

        return parent::hasTable($name);
    }

    public function edit(): SchemaEditor
    {
        schema_cli_event('edit');
        if ('configure-edit-order' === $GLOBALS['mode']) {
            schema_cli_write($GLOBALS['weak']->get(), 'driver', 'sqlite');
        }

        return parent::edit();
    }

    public function __destruct()
    {
        schema_cli_event('drop', 'schema');
    }
}
class SchemaCliTable extends Table
{
    public function addColumn(string $name, string $typeName, array $options = []): Column
    {
        schema_cli_event('column', $name, $typeName, $options);
        if ('sid' === $name) {
            schema_cli_write($GLOBALS['weak']->get(), 'dataCol', 'changed');
            schema_cli_write($GLOBALS['weak']->get(), 'driver', 'sqlite');
        }
        if ('legacy-partial-throw' === $GLOBALS['mode'] && 'changed' === $name) {
            throw new LogicException(message: 'column failed');
        }

        return parent::addColumn($name, $typeName, $options);
    }
}
$handler = new SchemaCliHandler(new SchemaCliClient(), ['db_table' => 'tenant', 'db_id_col' => 'sid', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expires', 'db_time_col' => 'touched']);
$weak = WeakReference::create($handler);
$error = $result = $escaped = null;
$warnings = [];
set_error_handler(static function ($level, $message) use (&$warnings) {
    $warnings[] = [$level, $message];

    return true;
});
try {
    if (str_starts_with($mode, 'create-')) {
        if ('create-bytes' === $mode) {
            schema_cli_write($handler, 'table', "table\0\xff");
            schema_cli_write($handler, 'idCol', 'quoted"id');
        }
        if (in_array($mode, ['create-read-order', 'create-field-error', 'create-index-error', 'create-driver-reread', 'create-client-replacement'], true)) {
            foreach (['driver' => 'mysql', 'table' => 'tenant', 'idCol' => 'sid', 'dataCol' => 'payload', 'lifetimeCol' => 'expires', 'timeCol' => 'touched'] as $name => $value) {
                Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
                $handler->values[$name] = $value;
            }
            $count = 0;
            if ('create-driver-reread' === $mode) {
                $handler->values['driver'] = static function () use (&$count) { return 1 === ++$count ? 'unknown' : 'reported'; };
            } elseif ('create-field-error' === $mode) {
                $handler->values['table'] = static fn () => throw new PDOException(message: 'table read failed');
            } else {
                $handler->values['lifetimeCol'] = static function () use (&$count, $mode, $weak) {
                    ++$count;
                    if (2 === $count && 'create-index-error' === $mode) {
                        throw new PDOException(message: 'index read failed');
                    }
                    if (2 === $count && 'create-client-replacement' === $mode) {
                        schema_cli_write($weak->get(), 'pdo', new SchemaCliClient('replacement'));
                    }

                    return 'expiry'.$count;
                };
            }
        }
        schema_cli_write($handler, 'inTransaction', true);
        $handler->createTable();
    } elseif ('configure-schema-alias' === $mode) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function method_exists(&$schema, $method) { \\schema_cli_event("method", $method); $schema = new \\SchemaCliSchema(); $GLOBALS["escaped"] = &$schema; return false; }');
        $schema = $handler->configureSchema(new SchemaCliSchema());
        $result = [$schema === $GLOBALS['escaped'], $schema->hasTable('tenant')];
        unset($schema);
    } elseif ('configure-late-method' === $mode) {
        $handler->configureSchema(new SchemaCliSchema());
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function method_exists($schema, $method) { \\schema_cli_event("late-method", $method); return false; }');
        $schema = $handler->configureSchema(new SchemaCliSchema());
        $result = $schema->hasTable('tenant');
        unset($schema);
    } elseif ('configure-callback-throw' === $mode) {
        $handler->configureSchema(new SchemaCliSchema(), static function ($exec) {
            schema_cli_event('database');
            throw new LogicException(message: 'database failed');
        });
    } elseif ('configure-edit-order' === $mode) {
        $schema = $handler->configureSchema(new SchemaCliSchema());
        $result = Doctrine\DBAL\Types\Type::lookupName($schema->getTable('tenant')->getColumn('sid')->getType());
        unset($schema);
    } elseif ('build-invalid-name' === $mode) {
        Closure::bind(static function () use ($handler) { unset($handler->table); }, null, PdoSessionHandler::class)();
        $handler->values['table'] = '';
        new ReflectionMethod(PdoSessionHandler::class, 'buildSchemaTable')->invoke($handler);
    } elseif (str_starts_with($mode, 'legacy-')) {
        $table = new SchemaCliTable('tenant');
        new ReflectionMethod(PdoSessionHandler::class, 'configureSchemaTable')->invoke($handler, $table);
        $result = array_map(static fn ($column) => [$column->getName(), Doctrine\DBAL\Types\Type::lookupName($column->getType()), $column->getUnsigned()], array_values($table->getColumns()));
        unset($table);
    } else {
        throw new LogicException('Unknown scenario.');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    schema_cli_event('caught');
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
unset($handler);
gc_collect_cycles();
$alias = $escaped instanceof Schema && $escaped->hasTable('tenant');
restore_error_handler();
$native = array_keys($observed);
sort($native);
echo json_encode(schema_cli_value(['native' => extension_loaded('symfony_rust'), 'observed' => $native, 'sensitive' => $sensitive, 'events' => $events, 'error' => $error, 'warnings' => $warnings, 'result' => $result, 'active' => $active, 'released' => null === $weak->get(), 'alias' => $alias]), \JSON_THROW_ON_ERROR);
