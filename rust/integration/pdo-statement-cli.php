<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
ini_set('zend.exception_ignore_args', '0');
$events = $observed = $warnings = [];
$sensitive = true;
$clock = 100;
function statement_cli_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_statement_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_statement_'))] = true;
            $GLOBALS['sensitive'] = $GLOBALS['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}
function statement_cli_write($handler, string $property, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
}
function statement_cli_value(mixed $value): mixed
{
    if (is_resource($value)) {
        $position = ftell($value);
        rewind($value);
        $data = stream_get_contents($value);
        fseek($value, $position);

        return ['stream' => bin2hex($data), 'position' => $position];
    }
    if (is_string($value) && !preg_match('//u', $value)) {
        return ['hex' => bin2hex($value)];
    }
    if (is_array($value)) {
        return array_map(statement_cli_value(...), $value);
    }
    if (is_float($value) && !is_finite($value)) {
        return (string) $value;
    }

    return $value;
}
class StatementCliText implements Stringable
{
    public function __toString(): string
    {
        statement_cli_event('string');

        return 'temporary';
    }

    public function __destruct()
    {
        statement_cli_event('drop', 'text');
    }
}
class StatementCliClient extends PDO
{
    public function __construct(private string $driver, private string $version = '16')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        if (PDO::ATTR_SERVER_VERSION === $attribute) {
            statement_cli_event('version');

            return $this->version;
        }

        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : $this->driver;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        statement_cli_event('prepare', $query);
        if ('prepare-driver' === $GLOBALS['mode']) {
            statement_cli_write($GLOBALS['weak']->get(), 'driver', 'sqlsrv');
        } elseif ('prepare-failure' === $GLOBALS['mode']) {
            throw new PDOException(message: 'prepare failed');
        }

        return new StatementCliStatement();
    }

    public function __destruct()
    {
        statement_cli_event('drop', 'client');
    }
}
class StatementCliStatement extends PDOStatement
{
    public array $bindings = [];

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        statement_cli_event('reference', $param, statement_cli_value($var), $type);
        if ('direct-bind-failure' === $GLOBALS['mode']) {
            throw new PDOException(message: 'binding failed');
        }
        $this->bindings[$param] = &$var;
        if (':id' === $param || 2 === $param) {
            $var = 'bound-id';
        }

        return false;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        statement_cli_event('value', $param, statement_cli_value($value), $type);
        $this->bindings[$param] = $value;

        return false;
    }

    public function __destruct()
    {
        statement_cli_event('drop', 'statement');
    }
}
class StatementCliHandler extends PdoSessionHandler
{
    public array $values = [];

    public function __get(string $name): mixed
    {
        statement_cli_event('get', $name);
        $value = $this->values[$name];

        return $value instanceof Closure ? $value() : $value;
    }

    public function __destruct()
    {
        statement_cli_event('drop', 'handler');
    }
}
eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\statement_cli_event("clock"); return "clock-infinity" === $GLOBALS["mode"] ? INF : $GLOBALS["clock"]++; }');
if (in_array($mode, ['stream-order', 'stream-alias', 'stream-replace', 'open-false', 'merge-stream-alias'], true)) {
    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler;
    function fopen(...$args) { \\statement_cli_event("open", ...$args); return "open-false" === $GLOBALS["mode"] ? false : ("fopen")(...$args); }
    function fwrite(&$stream, &$data) { \\statement_cli_event("write", \\statement_cli_value($stream), \\statement_cli_value($data)); $result = ("fwrite")($stream, $data); $GLOBALS["escapedData"] = &$data; $GLOBALS["escapedStream"] = &$stream; $data = "changed"; return false; }
    function rewind(&$stream) { \\statement_cli_event("rewind"); if ("stream-replace" === $GLOBALS["mode"]) { $stream = ("fopen")("php://memory", "r+"); ("fwrite")($stream, "replacement"); } return ("rewind")($stream); }');
}
$operation = str_starts_with($mode, 'update-') ? 'update' : 'insert';
$driver = match ($mode) {
    'merge-sqlsrv', 'merge-stream-alias', 'version-reentry', 'version-throw', 'late-version' => 'sqlsrv', 'merge-pgsql' => 'pgsql', 'merge-mysql', 'prepare-driver', 'direct-bind-failure' => 'mysql', 'stream-order', 'stream-alias', 'stream-replace', 'open-false', 'update-oracle' => 'oci', default => 'sqlite',
};
if (str_starts_with($mode, 'merge-') || in_array($mode, ['version-reentry', 'version-throw', 'late-version', 'prepare-driver', 'direct-bind-failure'], true)) {
    $operation = 'merge';
}
$handler = new StatementCliHandler(new StatementCliClient($driver), ['db_table' => 'tenant', 'db_id_col' => 'sid', 'db_data_col' => 'payload', 'db_lifetime_col' => 'expires', 'db_time_col' => 'touched']);
$weak = WeakReference::create($handler);
$error = $result = $escapedData = $escapedStream = null;
$read = 0;
foreach (['table' => 'tenant', 'idCol' => 'sid', 'dataCol' => static function () use (&$read) { return 'payload'.++$read; }, 'lifetimeCol' => 'expires', 'timeCol' => 'touched'] as $name => $value) {
    Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
    $handler->values[$name] = $value;
}
if ('insert-bytes' === $mode) {
    $handler->values['table'] = "tenant\0\xff";
} elseif ('field-temporary' === $mode) {
    $handler->values['dataCol'] = static fn () => new StatementCliText();
} elseif ('field-failure' === $mode) {
    $handler->values['lifetimeCol'] = static fn () => throw new PDOException(message: 'field failed');
}
if (in_array($mode, ['version-reentry', 'version-throw'], true)) {
    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function version_compare($version, $target, $operator) { \\statement_cli_event("compare", $version, $target, $operator); if ("version-throw" === $GLOBALS["mode"]) { throw new \\LogicException(message: "version failed"); } \\statement_cli_write($GLOBALS["weak"]->get(), "driver", "sqlite"); return false; }');
}
set_error_handler(static function ($level, $message) use (&$warnings) {
    $warnings[] = [$level, $message];

    return true;
});
try {
    $method = new ReflectionMethod(PdoSessionHandler::class, 'get'.ucfirst($operation).'Statement');
    if ('late-version' === $mode) {
        $first = $method->invoke($handler, 'first', 'warm', 1);
        unset($first);
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function version_compare($version, $target, $operator) { \\statement_cli_event("late-version", $version, $target, $operator); return false; }');
        $second = $method->invoke($handler, 'second', 'warm', 1);
        unset($second);
        statement_cli_write($handler, 'driver', 'pgsql');
    }
    if ('direct-bind-failure' === $mode) {
        $handler->write('id', 'data');
    } else {
        $statement = $method->invoke($handler, "id\0\xff", "data\0\xff", 'expiry-overflow' === $mode ? \PHP_INT_MAX : 5);
        $result = null === $statement ? null : statement_cli_value($statement->bindings);
        if ('merge-stream-alias' === $mode) {
            $result['shared'] = $statement->bindings[3] === $statement->bindings[6] && $statement->bindings[3] === $escapedStream;
        }
        unset($statement);
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    statement_cli_event('caught');
}
unset($handler);
gc_collect_cycles();
restore_error_handler();
$native = array_keys($observed);
sort($native);
echo json_encode(statement_cli_value(['native' => extension_loaded('symfony_rust'), 'observed' => $native, 'sensitive' => $sensitive, 'events' => $events, 'error' => $error, 'warnings' => $warnings, 'result' => $result, 'released' => null === $weak->get(), 'escapedData' => $escapedData, 'escapedStream' => $escapedStream]), \JSON_THROW_ON_ERROR);
