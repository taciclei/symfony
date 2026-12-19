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
        return 'legacy' !== $GLOBALS['mode'] && ('method_exists')($object, $method);
    }
}

namespace {
    use Doctrine\DBAL\Platforms\SQLitePlatform;
    use Doctrine\DBAL\Schema\Schema;
    use Doctrine\DBAL\Schema\Table;
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function schema_fpm_observe(): void
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_pdo_schema_')) {
                $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_schema_'))] = true;
            }
        }
    }
    class SchemaFpmHandler extends PdoSessionHandler
    {
        public array $fields = [];

        public function __get(string $name): mixed
        {
            schema_fpm_observe();

            return $this->fields[$name];
        }

        protected function getConnection(): PDO
        {
            schema_fpm_observe();

            return parent::getConnection();
        }
    }
    class SchemaFpmSchema extends Schema
    {
        public function hasTable(string $name): bool
        {
            schema_fpm_observe();

            return parent::hasTable($name);
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $pdo = new PDO('sqlite:'.$_SERVER['SYMFONY_PDO_SCHEMA_DIR'].'/schema.db');
    $table = match ($mode) {
        'exists' => 'schema_modern',
        'duplicate' => 'schema_direct',
        'index-failure', 'recovery' => 'schema_partial',
        default => 'schema_'.$mode,
    };
    if ('index-failure' === $mode) {
        $pdo->exec('CREATE INDEX schema_partial_expires_idx ON schema_direct (sid)');
    } elseif ('recovery' === $mode) {
        $pdo->exec('DROP TABLE schema_partial');
        $pdo->exec('DROP INDEX schema_partial_expires_idx');
    }
    $handler = new SchemaFpmHandler($pdo, ['db_table' => $table, 'db_id_col' => 'sid', 'db_data_col' => 'payload', 'db_lifetime_col' => $table.'_expires', 'db_time_col' => 'touched']);
    $handler->fields = ['idCol' => 'sid', 'lifetimeCol' => $table.'_expires'];
    Closure::bind(static function () use ($handler) { unset($handler->idCol, $handler->lifetimeCol); }, null, PdoSessionHandler::class)();
    $observed = [];
    $error = $same = $probe = null;
    try {
        if (in_array($mode, ['modern', 'legacy', 'exists', 'different'], true)) {
            $schema = new SchemaFpmSchema('exists' === $mode ? [new Table($table)] : []);
            $callback = 'different' === $mode ? static function ($exec) use (&$probe) {
                $probe = $exec('SELECT 1');

                return false;
            } : null;
            $configured = $handler->configureSchema($schema, $callback);
            $same = $configured === $schema;
            if (in_array($mode, ['modern', 'legacy'], true)) {
                foreach ($configured->toSql(new SQLitePlatform()) as $sql) {
                    $pdo->exec($sql);
                }
            }
        } else {
            $handler->createTable();
        }
        if ('different' !== $mode) {
            $handler->write('id', 'payload-'.$mode);
            $handler->close();
        }
    } catch (PDOException $exception) {
        $error = $exception->getMessage();
    }
    $exists = false !== $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ".$pdo->quote($table))->fetchColumn();
    $rows = $exists ? $pdo->query('SELECT sid, payload FROM '.$table)->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    $columns = $exists ? $pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC) : [];
    $columns = array_map(static fn ($column) => [$column['name'], $column['type'], $column['notnull'], $column['pk']], $columns);
    $indexes = $exists ? array_column($pdo->query('PRAGMA index_list('.$table.')')->fetchAll(PDO::FETCH_ASSOC), 'name') : [];
    sort($indexes);
    $native = array_keys($observed);
    sort($native);
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'same' => $same, 'probe' => $probe, 'error' => $error, 'exists' => $exists, 'rows' => (object) $rows, 'columns' => $columns, 'indexes' => $indexes], \JSON_THROW_ON_ERROR);
}
