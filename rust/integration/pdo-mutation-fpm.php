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
function mutation_fpm_observe(): void
{
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_mutation_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_mutation_'))] = true;
        }
    }
}
class MutationFpmClient extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        mutation_fpm_observe();
        if (str_starts_with($query, 'UPDATE') || str_starts_with($query, 'DELETE')) {
            $GLOBALS['queries'][] = $query;
        }

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        mutation_fpm_observe();
        if (str_starts_with($statement, 'DELETE')) {
            $GLOBALS['queries'][] = $statement;
        }

        return parent::exec($statement);
    }
}
class MutationFpmHandler extends PdoSessionHandler
{
    public function destroy(#[SensitiveParameter] string $sessionId): bool
    {
        mutation_fpm_observe();

        return parent::destroy($sessionId);
    }

    public function __get(string $name): string
    {
        mutation_fpm_observe();

        return 'mutation_sessions';
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$dsn = 'sqlite:'.$_SERVER['SYMFONY_PDO_MUTATION_DIR'].'/sessions.db';
$client = new MutationFpmClient($dsn);
$reader = new PDO($dsn);
$handler = new MutationFpmHandler($client, ['db_table' => 'mutation_sessions', 'ttl' => static function () {
    mutation_fpm_observe();

    return 180;
}]);
if ('seed' === $mode) {
    $handler->createTable();
}
if (in_array($mode, ['seed', 'restore', 'seed2'], true)) {
    $handler->write('id', "original\0\xff");
    $handler->write('other', "other\0\xff");
} elseif ('gc' === $mode) {
    $reader->exec("UPDATE mutation_sessions SET sess_lifetime = 0 WHERE sess_id = 'other'");
} elseif ('missing' === $mode) {
    $reader->exec("DELETE FROM mutation_sessions WHERE sess_id = 'id'");
} elseif ('empty' === $mode) {
    $reader->exec("UPDATE mutation_sessions SET sess_lifetime = 0 WHERE sess_id = 'id'");
}
Closure::bind(static function () use ($handler) { unset($handler->table); }, null, PdoSessionHandler::class)();
$observed = $queries = [];
$error = $result = $activeAtError = null;
session_set_cookie_params(['path' => '/mutation', 'httponly' => true]);
$handler->open('', 'MUTATIONID');
$initial = bin2hex($handler->read('id'));
try {
    if (str_ends_with($mode, '-error')) {
        $client->exec('ALTER TABLE mutation_sessions RENAME TO unavailable');
    }
    if ('gc' === $mode) {
        $result = $handler->gc(60);
    } elseif (in_array($mode, ['clear', 'clear-error'], true)) {
        $handler->clear();
    } elseif (in_array($mode, ['delete', 'delete-error'], true)) {
        $result = $handler->destroy('id');
    } else {
        $result = $handler->updateTimestamp('id', 'empty' === $mode ? '' : 'ignored data');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    $activeAtError = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
    if ('clear-error' === $mode) {
        $client->exec('ALTER TABLE unavailable RENAME TO mutation_sessions');
    }
}
$handler->close();
$expired = $handler->isSessionExpired();
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
$weak = WeakReference::create($handler);
unset($handler);
gc_collect_cycles();
$rows = [];
foreach ($reader->query('SELECT sess_id, sess_data, sess_lifetime FROM mutation_sessions ORDER BY sess_id')->fetchAll(PDO::FETCH_NUM) as $row) {
    $rows[$row[0]] = [bin2hex($row[1]), $row[2] > time()];
}
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'queries' => $queries, 'error' => $error, 'initial' => $initial, 'result' => $result, 'rows' => (object) $rows, 'active' => $active, 'activeAtError' => $activeAtError, 'expired' => $expired, 'released' => null === $weak->get()], \JSON_THROW_ON_ERROR);
