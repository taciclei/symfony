<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function pdo_statement_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['pdo_statement']['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_statement_')) {
            $GLOBALS['pdo_statement']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_statement_'))] = true;
            $GLOBALS['pdo_statement']['sensitive'] = $GLOBALS['pdo_statement']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}

class PdoSqlClient extends PDO
{
    public array $actions = [];
    public array $statements = [];

    public function __construct(private string $driver = 'sqlite', private string $version = '16.0')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        if (PDO::ATTR_SERVER_VERSION === $attribute) {
            $this->act('version');

            return $this->version;
        }

        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : $this->driver;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->act('prepare', $query);

        return $this->statements[] = new PdoSqlStatement($query, $this->act(...));
    }

    public function act(string $name, mixed ...$arguments): mixed
    {
        pdo_statement_event($name, ...$arguments);

        return isset($this->actions[$name]) ? ($this->actions[$name])(...$arguments) : null;
    }
}

class PdoSqlStatement extends PDOStatement
{
    public array $bindings = [];
    public array $types = [];

    public function __construct(public string $query, private Closure $act)
    {
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        ($this->act)('reference', $param, $type);
        $this->bindings[$param] = &$var;
        $this->types[$param] = $type;

        return false;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        ($this->act)('value', $param, $type);
        $this->bindings[$param] = $value;
        $this->types[$param] = $type;

        return false;
    }
}

class PdoSqlHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
{
    public array $values = [];

    public function __get(string $name): mixed
    {
        pdo_statement_event('get', $name);
        $value = $this->values[$name];

        return $value instanceof Closure ? $value() : $value;
    }
}
