<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function method_exists($object, $method)
    {
        if (isset($GLOBALS['pdo_schema']) && 'edit' === $method) {
            pdo_schema_event('method', $method);
            if ($GLOBALS['pdo_schema']['legacy']) {
                return false;
            }
        }

        return ('method_exists')($object, $method);
    }
}

namespace {
    function pdo_schema_event(string $name, mixed ...$arguments): void
    {
        $GLOBALS['pdo_schema']['events'][] = [$name, ...$arguments];
        foreach (debug_backtrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_pdo_schema_')) {
                $GLOBALS['pdo_schema']['observed'][substr($frame['function'], strlen('symfony_rust_pdo_schema_'))] = true;
                $GLOBALS['pdo_schema']['sensitive'] = $GLOBALS['pdo_schema']['sensitive'] && end($frame['args']) instanceof SensitiveParameterValue;
            }
        }
    }
    class PdoSchemaClient extends PDO
    {
        public ?Closure $execute = null;

        public function __construct(private string $driver = 'sqlite')
        {
        }

        public function getAttribute(int $attribute): mixed
        {
            return PDO::ATTR_ERRMODE === $attribute ? PDO::ERRMODE_EXCEPTION : $this->driver;
        }

        public function exec(string $statement): int|false
        {
            pdo_schema_event('exec', $statement);

            return $this->execute ? ($this->execute)($statement) : 0;
        }

        public function rollBack(): bool
        {
            pdo_schema_event('rollback');

            return true;
        }
    }
    class PdoSchemaHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
    {
        public array $values = [];

        public function __get(string $name): mixed
        {
            pdo_schema_event('get', $name);
            $value = $this->values[$name];

            return $value instanceof Closure ? $value() : $value;
        }

        protected function getConnection(): PDO
        {
            pdo_schema_event('connection');

            return parent::getConnection();
        }
    }
    class PdoSchemaSchema extends Doctrine\DBAL\Schema\Schema
    {
        public function hasTable(string $name): bool
        {
            pdo_schema_event('has', $name);

            return parent::hasTable($name);
        }

        public function edit(): Doctrine\DBAL\Schema\SchemaEditor
        {
            pdo_schema_event('edit');

            return parent::edit();
        }

        public function createTable(string $name): Doctrine\DBAL\Schema\Table
        {
            pdo_schema_event('create', $name);

            return parent::createTable($name);
        }
    }
    class PdoSchemaTable extends Doctrine\DBAL\Schema\Table
    {
        public ?Closure $column = null;

        public function addColumn(string $name, string $typeName, array $options = []): Doctrine\DBAL\Schema\Column
        {
            pdo_schema_event('column', $name, $typeName, $options);
            if ($this->column) {
                ($this->column)($name);
            }

            return parent::addColumn($name, $typeName, $options);
        }
    }
}
