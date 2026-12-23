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
function lock_cli_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_lock_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_lock_'))] = true;
            $GLOBALS['sensitive'] = $GLOBALS['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}
function lock_cli_write($handler, string $property, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
}
function lock_cli_magic($handler, string $property, mixed $value): void
{
    Closure::bind(static function () use ($handler, $property) { unset($handler->$property); }, null, PdoSessionHandler::class)();
    $handler->values[$property] = $value;
}
function lock_cli_normalize(mixed $value): mixed
{
    if (is_string($value) && !preg_match('//u', $value)) {
        return ['hex' => bin2hex($value)];
    }
    if (is_array($value)) {
        return array_map(lock_cli_normalize(...), $value);
    }
    if (is_object($value)) {
        return $value::class;
    }

    return $value;
}
class LockCliValue
{
    public function __destruct()
    {
        lock_cli_event('drop', 'value');
    }
}
class LockCliClient extends PDO
{
    public function __construct(private string $label = 'initial')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : 'mysql';
    }

    public function beginTransaction(): bool
    {
        lock_cli_event('begin', $this->label);
        if ('select-begin-driver' === $GLOBALS['mode']) {
            lock_cli_write($GLOBALS['weak']->get(), 'driver', 'sqlsrv');
        }

        return false;
    }

    public function rollBack(): bool
    {
        lock_cli_event('rollback', $this->label);

        return false;
    }

    public function exec(string $statement): int|false
    {
        lock_cli_event('exec', $this->label, $statement);

        return false;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        lock_cli_event('prepare', $this->label, $query);
        if ('advisory-client-replacement' === $GLOBALS['mode'] && str_contains($query, 'GET_LOCK')) {
            lock_cli_write($GLOBALS['weak']->get(), 'pdo', new self('replacement'));
        }
        if ('advisory-prepare-error' === $GLOBALS['mode'] && str_contains($query, 'RELEASE')) {
            throw new PDOException(message: 'release prepare failed');
        }

        return new LockCliStatement($query);
    }

    public function __destruct()
    {
        lock_cli_event('drop', $this->label);
    }
}
class LockCliStatement extends PDOStatement
{
    public function __construct(private string $sql)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        lock_cli_event('bind', $this->sql, $param, lock_cli_normalize($value), $type);
        if ('advisory-bind-error' === $GLOBALS['mode']) {
            throw new PDOException(message: 'bind failed');
        }

        return false;
    }

    public function execute(?array $params = null): bool
    {
        lock_cli_event('execute', $this->sql);
        if (in_array($GLOBALS['mode'], ['advisory-execute-error', 'advisory-key-error'], true)) {
            throw new PDOException(message: 'acquire failed');
        }

        return false;
    }

    public function __destruct()
    {
        lock_cli_event('drop', $this->sql);
    }
}
class LockCliHandler extends PdoSessionHandler
{
    public array $values = [];

    public function __get(string $name): mixed
    {
        lock_cli_event('get', $name);
        $value = $this->values[$name];

        return $value instanceof Closure ? $value() : $value;
    }

    public function __destruct()
    {
        lock_cli_event('drop', 'handler');
    }
}
$handler = new LockCliHandler(new LockCliClient());
$weak = WeakReference::create($handler);
$error = $result = $escaped = null;
set_error_handler(static function ($level, $message) use (&$warnings) {
    $warnings[] = [$level, $message];
    lock_cli_event('warning');
    if ('integer-warning-throw' === $GLOBALS['mode']) {
        throw new LogicException(message: 'offset warning');
    }

    return true;
});
try {
    if (str_starts_with($mode, 'select-')) {
        if (in_array($mode, ['select-unlocked', 'select-coerced-mode'], true)) {
            lock_cli_magic($handler, 'lockMode', 'select-unlocked' === $mode ? 0 : '2');
            lock_cli_magic($handler, 'driver', static fn () => throw new LogicException(message: 'driver must stay unread'));
        } elseif ('select-mixed-driver' === $mode) {
            lock_cli_write($handler, 'inTransaction', true);
            lock_cli_magic($handler, 'driver', true);
        } elseif ('select-unsupported' === $mode) {
            lock_cli_write($handler, 'inTransaction', true);
            $count = 0;
            lock_cli_magic($handler, 'driver', static function () use (&$count) { return 1 === ++$count ? 'unknown' : 'reported'; });
        }
        foreach (['dataCol' => 'payload', 'lifetimeCol' => 'expiry', 'table' => "tenant\0\xff", 'idCol' => 'id'] as $name => $value) {
            lock_cli_magic($handler, $name, $value);
        }
        if (in_array($mode, ['select-field-error', 'select-field-direct'], true)) {
            $handler->values['lifetimeCol'] = static fn () => throw new PDOException(message: 'field read failed');
        }
        $result = 'select-field-direct' === $mode ? $handler->read('id') : new ReflectionMethod(PdoSessionHandler::class, 'getSelectSql')->invoke($handler);
    } elseif (str_starts_with($mode, 'integer-')) {
        $id = match ($mode) {
            'integer-empty' => '', 'integer-seven' => 'abcdefg', 'integer-warning-throw' => 'a', default => "\xff\0\x80\xff\0\x80\xff\x80",
        };
        $result = new ReflectionMethod(PdoSessionHandler::class, 'convertStringToInt')->invoke($handler, $id);
    } elseif (str_starts_with($mode, 'advisory-')) {
        if ('advisory-pg-short' === $mode) {
            lock_cli_write($handler, 'driver', 'pgsql');
        } elseif ('advisory-mixed-driver' === $mode) {
            lock_cli_magic($handler, 'driver', true);
        }
        if (in_array($mode, ['advisory-substr-alias', 'advisory-bind-error', 'advisory-key-error'], true)) {
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function substr(&$id, $start, $length) { \\lock_cli_event("substr", $id, $start, $length); $id = "changed"; $GLOBALS["escaped"] = &$id; return new \\LockCliValue(); }');
        }
        $method = new ReflectionMethod(PdoSessionHandler::class, 'doAdvisoryLock');
        if ('advisory-late-substr' === $mode) {
            $first = $method->invoke($handler, 'first');
            unset($first);
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function substr($id, $start, $length) { \\lock_cli_event("late-substr"); return "intercepted"; }');
        }
        $release = $method->invoke($handler, 'advisory-pg-short' === $mode ? 'a' : "id\0\xff".str_repeat('x', 64));
        unset($release);
    } else {
        throw new LogicException('Unknown scenario.');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    lock_cli_event('caught');
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
unset($handler);
gc_collect_cycles();
restore_error_handler();
$native = array_keys($observed);
sort($native);
echo json_encode(lock_cli_normalize(['native' => extension_loaded('symfony_rust'), 'observed' => $native, 'sensitive' => $sensitive, 'events' => $events, 'error' => $error, 'warnings' => $warnings, 'result' => $result, 'active' => $active, 'released' => null === $weak->get(), 'escaped' => $escaped]), \JSON_THROW_ON_ERROR);
