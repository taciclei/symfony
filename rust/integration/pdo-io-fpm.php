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
function io_fpm_event(string $name): void
{
    $GLOBALS['events'][] = $name;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_pdo_io_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_io_'))] = true;
        }
    }
}
class IoFpmClient extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        io_fpm_event(str_starts_with($query, 'SELECT') ? 'select' : 'merge');

        return parent::prepare($query, $options);
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$dsn = 'sqlite:'.$_SERVER['SYMFONY_PDO_IO_DIR'].'/sessions.db';
$client = new IoFpmClient($dsn);
$reader = new PDO($dsn);
$handler = new PdoSessionHandler($client, ['db_table' => 'io_sessions', 'ttl' => static function () use ($mode) {
    io_fpm_event('ttl');
    if ('ttl-error' === $mode) {
        throw new PDOException(message: 'ttl failed');
    }

    return 180;
}]);
if ('seed' === $mode) {
    $handler->createTable();
} elseif ('expired' === $mode) {
    $reader->exec('UPDATE io_sessions SET sess_lifetime = 0');
} elseif ('constraint' === $mode) {
    $reader->exec("CREATE TRIGGER reject_write BEFORE INSERT ON io_sessions BEGIN SELECT RAISE(ABORT, 'rejected data'); END");
} elseif ('read-missing' === $mode) {
    $reader->exec('ALTER TABLE io_sessions RENAME TO unavailable');
}
$events = $observed = [];
$error = $initial = $written = $activeAtError = null;
$handler->open('', 'IOID');
try {
    $initial = bin2hex($handler->read('id'));
    if (!in_array($mode, ['read', 'expired'], true)) {
        if ('write-missing' === $mode) {
            $client->exec('ALTER TABLE io_sessions RENAME TO unavailable');
        }
        $written = $handler->write('id', $mode."\0\xff");
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    $activeAtError = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
    if ('read-missing' === $mode) {
        $reader->exec('ALTER TABLE unavailable RENAME TO io_sessions');
    }
}
$handler->close();
if ('constraint' === $mode) {
    $reader->exec('DROP TRIGGER reject_write');
}
$expired = $handler->isSessionExpired();
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
$weak = WeakReference::create($handler);
unset($handler);
gc_collect_cycles();
$row = $reader->query('SELECT sess_data, sess_lifetime FROM io_sessions')->fetch(PDO::FETCH_NUM);
$native = array_keys($observed);
sort($native);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'events' => $events, 'error' => $error, 'initial' => $initial, 'written' => $written, 'row' => [bin2hex($row[0]), 0 === $row[1]], 'active' => $active, 'activeAtError' => $activeAtError, 'expired' => $expired, 'released' => null === $weak->get()], \JSON_THROW_ON_ERROR);
