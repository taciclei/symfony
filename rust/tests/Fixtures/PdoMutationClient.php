<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function pdo_mutation_event(string $name, mixed ...$arguments): void
{
    $GLOBALS['pdo_mutation']['events'][] = [$name, ...$arguments];
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_mutation_')) {
            $GLOBALS['pdo_mutation']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_mutation_'))] = true;
            $GLOBALS['pdo_mutation']['sensitive'] = $GLOBALS['pdo_mutation']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}
class PdoMutationClient extends PDO
{
    public array $actions = [];
    public array $statements = [];

    public function __construct()
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : 'pgsql';
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->act('prepare', $query);

        return $this->statements[] = new PdoMutationStatement($this->act(...));
    }

    public function exec(string $statement): int|false
    {
        $this->act('exec', $statement);

        return false;
    }

    public function rollBack(): bool
    {
        $this->act('rollback');

        return false;
    }

    public function act(string $name, mixed ...$arguments): void
    {
        pdo_mutation_event($name, ...$arguments);
        if (isset($this->actions[$name])) {
            ($this->actions[$name])(...$arguments);
        }
    }
}
class PdoMutationStatement extends PDOStatement
{
    public array $values = [];
    public array $types = [];

    public function __construct(private Closure $act)
    {
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        ($this->act)('reference', $param, $type);
        $this->values[$param] = &$var;
        $this->types[$param] = $type;

        return false;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        ($this->act)($param, $value, $type);
        $this->values[$param] = $value;
        $this->types[$param] = $type;

        return false;
    }

    public function execute(?array $params = null): bool
    {
        ($this->act)('execute');

        return false;
    }
}
class PdoMutationHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
{
    public array $columns = [];
    public ?Closure $connection = null;

    public function __get(string $name): mixed
    {
        pdo_mutation_event('field', $name);
        $value = $this->columns[$name];

        return $value instanceof Closure ? $value() : $value;
    }

    protected function getConnection(): PDO
    {
        pdo_mutation_event('connection');

        return $this->connection ? ($this->connection)() : parent::getConnection();
    }
}
class PdoMutationEmptyHandler extends PdoMutationHandler
{
    public bool $deleted = false;

    public function destroy(#[SensitiveParameter] string $sessionId): bool
    {
        pdo_mutation_event('destroy', $sessionId);

        return $this->deleted;
    }
}
