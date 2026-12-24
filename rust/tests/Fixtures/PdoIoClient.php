<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function pdo_io_event(string $name): void
{
    $GLOBALS['pdo_io']['events'][] = $name;
    foreach (debug_backtrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_io_')) {
            $GLOBALS['pdo_io']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_io_'))] = true;
            $GLOBALS['pdo_io']['sensitive'] = $GLOBALS['pdo_io']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
        }
    }
}

class PdoIoClient extends PDO
{
    public array $actions = [];
    public array $rows = [];
    public array $statements = [];
    public int $affected = 0;

    public function __construct(private string $driver = 'pgsql', private string $version = '9.4')
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_SERVER_VERSION => $this->version, default => $this->driver,
        };
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $kind = match (true) {
            str_contains($query, 'RELEASE_LOCK'), str_contains($query, 'pg_advisory_unlock') => 'release',
            str_contains($query, 'GET_LOCK'), str_contains($query, 'pg_advisory_lock') => 'acquire',
            str_starts_with($query, 'SELECT') => 'select',
            str_starts_with($query, 'UPDATE') => 'update',
            str_contains($query, 'DUPLICATE KEY'), str_contains($query, 'OR REPLACE'), str_contains($query, 'ON CONFLICT'), str_starts_with($query, 'MERGE') => 'merge',
            default => 'insert',
        };
        $this->act('prepare:'.$kind);

        return $this->statements[] = new PdoIoStatement($kind, $this);
    }

    public function beginTransaction(): bool
    {
        $this->act('begin');

        return false;
    }

    public function rollBack(): bool
    {
        $this->act('rollback');

        return false;
    }

    public function commit(): bool
    {
        $this->act('commit');

        return false;
    }

    public function exec(string $statement): int|false
    {
        $this->act($statement);

        return false;
    }

    public function act(string $stage): void
    {
        pdo_io_event($stage);
        $action = isset($this->actions[$stage]) ? array_shift($this->actions[$stage]) : null;
        if ($action instanceof Throwable) {
            throw $action;
        }
        if ($action instanceof Closure) {
            $action();
        }
    }
}

class PdoIoStatement extends PDOStatement
{
    public array $bindings = [];

    public function __construct(public string $kind, private PdoIoClient $client)
    {
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->bindings[$param] = &$var;

        return false;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = $value;

        return false;
    }

    public function execute(?array $params = null): bool
    {
        $this->client->act('execute:'.$this->kind);

        return false;
    }

    public function rowCount(): int
    {
        $this->client->act('count');

        return $this->client->affected;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $this->client->act('fetch');

        return array_shift($this->client->rows) ?? [];
    }
}

class PdoIoFailure extends PDOException
{
    public function __construct(mixed $code)
    {
        parent::__construct('database failed');
        $this->code = $code;
    }
}
