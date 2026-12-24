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
    function array_shift(&$array)
    {
        transaction_fpm_event('shift');

        return ('array_shift')($array);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    function transaction_fpm_event(string $name): void
    {
        $GLOBALS['events'][] = $name;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_pdo_transaction_')) {
                $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_pdo_transaction_'))] = true;
            }
        }
    }
    class TransactionFpmPdo extends PDO
    {
        public bool $failCommit = false;

        public function exec(string $statement): int|false
        {
            transaction_fpm_event($statement);
            if ('COMMIT' === $statement && $this->failCommit) {
                $this->failCommit = false;
                throw new PDOException(message: 'commit failed');
            }

            return parent::exec($statement);
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if ('DELETE FROM txn_sessions WHERE sess_lifetime < :time' === $query) {
                transaction_fpm_event('gc');
            }

            return parent::prepare($query, $options);
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $dsn = 'sqlite:'.$_SERVER['SYMFONY_PDO_TRANSACTION_DIR'].'/sessions.db';
    $reader = new PDO($dsn);
    $client = new TransactionFpmPdo($dsn);
    session_set_cookie_params(['path' => '/transaction', 'httponly' => true]);
    $handler = new PdoSessionHandler($client, ['db_table' => 'txn_sessions', 'ttl' => 180]);
    $handler->open('', 'TRANSACTIONID');
    if ('seed' === $mode) {
        $handler->createTable();
    } elseif ('gc' === $mode) {
        $reader->exec("INSERT INTO txn_sessions VALUES ('expired', 'old', 0, 0)");
    } elseif ('failed-read' === $mode) {
        $reader->exec('ALTER TABLE txn_sessions RENAME TO unavailable');
    }
    $events = $observed = [];
    $error = $initial = null;
    $id = 'transaction-session';
    try {
        $initial = (int) $handler->read($id);
        if ('destroy' === $mode) {
            $handler->destroy($id);
        } else {
            $handler->write($id, (string) ($initial + 1));
        }
        if ('gc' === $mode) {
            $handler->gc(1);
        }
        $client->failCommit = 'rollback' === $mode;
        $handler->close();
    } catch (PDOException $exception) {
        $error = $exception->getMessage();
        if ('failed-read' === $mode) {
            $reader->exec('ALTER TABLE unavailable RENAME TO txn_sessions');
            $handler->close();
        }
    }
    $rows = $reader->query('SELECT sess_id, sess_data FROM txn_sessions ORDER BY sess_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
    $gc = new ReflectionProperty(PdoSessionHandler::class, 'gcCalled')->getValue($handler);
    $native = array_keys($observed);
    sort($native);
    echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $native, 'events' => $events, 'error' => $error, 'initial' => $initial, 'rows' => (object) $rows, 'active' => $active, 'gc' => $gc], \JSON_THROW_ON_ERROR);
}
