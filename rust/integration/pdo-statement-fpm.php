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

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
class StatementFpmClient extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $GLOBALS['queries'][] = $query;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_pdo_statement_')) {
                $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_statement_'))] = true;
            }
        }

        return parent::prepare($query, $options);
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$dsn = 'sqlite:'.$_SERVER['SYMFONY_PDO_STATEMENT_DIR'].'/sessions.db';
$client = new StatementFpmClient($dsn);
$handler = new PdoSessionHandler($client, ['db_table' => 'statement_sessions']);
$weak = WeakReference::create($handler);
if ('insert' === $mode) {
    $handler->createTable();
} elseif ('missing' === $mode) {
    $client->exec('ALTER TABLE statement_sessions RENAME TO unavailable');
}
$operation = match ($mode) {
    'insert', 'duplicate', 'deferred' => 'Insert', 'update', 'expired', 'missing' => 'Update', default => 'Merge',
};
$queries = $observed = [];
$error = $executed = $affected = null;
$id = 'deferred' === $mode ? 'second' : 'id';
try {
    $statement = new ReflectionMethod(PdoSessionHandler::class, 'get'.$operation.'Statement')->invoke($handler, $id, $mode."\0\xff", 'expired' === $mode ? -1 : 120);
    unset($handler);
    gc_collect_cycles();
    $executed = $statement->execute();
    $affected = $statement->rowCount();
    unset($statement);
} catch (PDOException $exception) {
    $error = $exception->getMessage();
    unset($exception, $handler, $statement);
    if ('missing' === $mode) {
        $client->exec('ALTER TABLE unavailable RENAME TO statement_sessions');
    }
}
gc_collect_cycles();
$rows = [];
foreach ($client->query('SELECT sess_id, sess_data, sess_lifetime FROM statement_sessions ORDER BY sess_id')->fetchAll(PDO::FETCH_NUM) as [$key, $data, $expiry]) {
    $rows[$key] = [bin2hex($data), $expiry < time()];
}
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'queries' => $queries, 'error' => $error, 'executed' => $executed, 'affected' => $affected, 'rows' => $rows, 'released' => null === $weak->get()], \JSON_THROW_ON_ERROR);
