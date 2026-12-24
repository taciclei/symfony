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
function lock_fpm_observe(array $trace): void
{
    foreach ($trace as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_lock_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_lock_'))] = true;
        }
    }
}
function lock_fpm_event(string $name): void
{
    $GLOBALS['events'][] = $name;
    lock_fpm_observe(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));
}
class LockFpmClient extends PDO
{
    public function exec(string $statement): int|false
    {
        lock_fpm_event($statement);

        return parent::exec($statement);
    }
}
class LockFpmHandler extends PdoSessionHandler
{
    public function __get(string $name): string
    {
        lock_fpm_event($name);

        return 'sess_data';
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$dsn = 'sqlite:'.$_SERVER['SYMFONY_PDO_LOCK_DIR'].'/sessions.db';
$reader = new PDO($dsn);
$client = new LockFpmClient($dsn, options: [PDO::ATTR_TIMEOUT => 0]);
$handler = new LockFpmHandler($client, ['db_table' => 'lock_sessions', 'lock_mode' => 'none' === $mode ? 0 : ('advisory' === $mode ? 1 : 2), 'ttl' => 180]);
if ('seed' === $mode) {
    $handler->createTable();
    $handler->write('id', "seed\0\xff");
} elseif ('busy' === $mode) {
    $reader->exec('BEGIN IMMEDIATE TRANSACTION');
} elseif ('expired' === $mode) {
    $reader->exec('UPDATE lock_sessions SET sess_lifetime = 0');
} elseif ('missing' === $mode) {
    $reader->exec('ALTER TABLE lock_sessions RENAME TO unavailable');
}
Closure::bind(static function () use ($handler) { unset($handler->dataCol); }, null, PdoSessionHandler::class)();
$events = $observed = [];
$error = $initial = null;
$handler->open('', 'LOCKID');
try {
    $initial = bin2hex($handler->read('id'));
    if (!in_array($mode, ['seed', 'expired'], true)) {
        $handler->write('id', $mode."\0\xff");
    }
    $handler->close();
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    lock_fpm_observe($exception->getTrace());
    if ('busy' === $mode) {
        $reader->exec('ROLLBACK');
    } elseif ('missing' === $mode) {
        $reader->exec('ALTER TABLE unavailable RENAME TO lock_sessions');
    }
    $handler->close();
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
$rows = $reader->query('SELECT sess_id, sess_data FROM lock_sessions')->fetchAll(PDO::FETCH_KEY_PAIR);
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'events' => $events, 'error' => $error, 'initial' => $initial, 'rows' => array_map(bin2hex(...), $rows), 'active' => $active, 'expired' => $handler->isSessionExpired()], \JSON_THROW_ON_ERROR);
