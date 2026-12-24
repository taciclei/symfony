<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function pdo_transaction_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['pdo_transaction']['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_transaction_')) {
            $GLOBALS['pdo_transaction']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_transaction_'))] = true;
            $GLOBALS['pdo_transaction']['sensitive'] = $GLOBALS['pdo_transaction']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}

class PdoTransactionClient extends PDO
{
    public array $actions = [];

    public function __construct(private string $driver = 'sqlite')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : $this->driver;
    }

    public function exec(string $statement): int|false
    {
        pdo_transaction_event('exec', $statement);

        return isset($this->actions[$statement]) ? ($this->actions[$statement])() : 0;
    }

    public function beginTransaction(): bool
    {
        pdo_transaction_event('begin');

        return isset($this->actions['begin']) ? ($this->actions['begin'])() : true;
    }

    public function commit(): bool
    {
        pdo_transaction_event('commit');

        return isset($this->actions['commit']) ? ($this->actions['commit'])() : true;
    }

    public function rollBack(): bool
    {
        pdo_transaction_event('rollback');

        return isset($this->actions['rollback']) ? ($this->actions['rollback'])() : true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        pdo_transaction_event('prepare', $query);
        if (isset($this->actions['prepare'])) {
            ($this->actions['prepare'])();
        }

        return new PdoTransactionStatement('gc', $this->actions['execute'] ?? null, $this->actions['bind'] ?? null);
    }
}

class PdoTransactionStatement extends PDOStatement
{
    public function __construct(private string $label, private ?Closure $execute = null, private ?Closure $bind = null)
    {
    }

    public function execute(?array $params = null): bool
    {
        pdo_transaction_event('execute', $this->label);

        return $this->execute ? ($this->execute)() : true;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        pdo_transaction_event('bind', $param, is_int($value) && abs($value - time()) < 2 ? 'clock' : $value, $type);

        return $this->bind ? ($this->bind)() : true;
    }
}
