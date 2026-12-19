<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function pdo_lock_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['pdo_lock']['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_lock_')) {
            $GLOBALS['pdo_lock']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_lock_'))] = true;
            $GLOBALS['pdo_lock']['sensitive'] = $GLOBALS['pdo_lock']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}

class PdoLockClient extends PDO
{
    public array $actions = [];
    public array $statements = [];

    public function __construct(private string $driver = 'mysql')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : $this->driver;
    }

    public function exec(string $statement): int|false
    {
        return $this->act('exec', $statement) ?? 0;
    }

    public function beginTransaction(): bool
    {
        return $this->act('begin') ?? true;
    }

    public function commit(): bool
    {
        return $this->act('commit') ?? true;
    }

    public function rollBack(): bool
    {
        return $this->act('rollback') ?? true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->act('prepare', $query);

        return $this->statements[] = new PdoLockStatement($query, $this->act(...));
    }

    public function act(string $name, mixed ...$arguments): mixed
    {
        pdo_lock_event($name, ...$arguments);

        return isset($this->actions[$name]) ? ($this->actions[$name])(...$arguments) : null;
    }
}

class PdoLockStatement extends PDOStatement
{
    public array $values = [];
    public array $rows = [];

    public function __construct(public string $query, private Closure $act)
    {
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        ($this->act)('bind', $this->query, $param, $value, $type);
        $this->values[$param] = [$value, $type];

        return false;
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        ($this->act)('reference', $this->query, $param, $var, $type);

        return true;
    }

    public function execute(?array $params = null): bool
    {
        return ($this->act)('execute', $this->query) ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        ($this->act)('fetch', $this->query, $mode);

        return $this->rows;
    }
}

class PdoLockHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
{
    public array $values = [];

    public function __get(string $name): mixed
    {
        pdo_lock_event('get', $name);
        $value = $this->values[$name];

        return $value instanceof Closure ? $value() : $value;
    }
}
