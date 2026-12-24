<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Driver\Query;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MongoDbSessionHandler;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
function mongo_fpm_observe(): void
{
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_mongodb_')) {
            $GLOBALS['observed'][substr($frame['function'], strlen('symfony_rust_mongodb_'))] = true;
        }
    }
}
function mongo_fpm_normalize(mixed $value): mixed
{
    if ($value instanceof UTCDateTime) {
        $delta = (int) (string) $value - time() * 1000;

        return $delta > 120000 ? 'future' : ($delta >= -3000 ? 'current' : 'expired');
    }
    if ($value instanceof MongoDB\BSON\Binary) {
        return ['binary' => bin2hex((string) $value)];
    }
    if ($value instanceof stdClass) {
        $value = (array) $value;
    }
    if (is_array($value)) {
        return array_map(mongo_fpm_normalize(...), $value);
    }

    return $value;
}
class MongoFpmCommands implements CommandSubscriber
{
    public function commandStarted(CommandStartedEvent $event): void
    {
        mongo_fpm_observe();
        $command = $event->getCommand();
        $entry = match ($event->getCommandName()) {
            'find' => ['find', $command->filter, $command->projection ?? [], $command->limit ?? 0],
            'update' => ['update', $command->updates[0]->q, $command->updates[0]->u, $command->updates[0]->upsert ?? false, $command->updates[0]->multi ?? false],
            'delete' => ['delete', $command->deletes[0]->q, $command->deletes[0]->limit],
            default => null,
        };
        if (null !== $entry) {
            $GLOBALS['commands'][] = mongo_fpm_normalize($entry);
        }
    }

    public function commandSucceeded(CommandSucceededEvent $event): void
    {
    }

    public function commandFailed(CommandFailedEvent $event): void
    {
    }
}
class MongoFpmHandler extends MongoDbSessionHandler
{
    public array $configuration;

    public function __get(string $name): mixed
    {
        mongo_fpm_observe();

        return $this->configuration;
    }

    public function destroy(#[SensitiveParameter] string $sessionId): bool
    {
        mongo_fpm_observe();

        return parent::destroy($sessionId);
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$database = $_SERVER['SYMFONY_MONGODB_DATABASE'];
$namespace = $database.'.sessions';
$manager = new Manager($_SERVER['SYMFONY_MONGODB_URI']);
$observed = $commands = [];
$handler = new MongoFpmHandler($manager, ['database' => new class implements Stringable {
    public function __toString(): string
    {
        mongo_fpm_observe();

        return $GLOBALS['database'];
    }
}, 'collection' => 'sessions', 'id_field' => 'key', 'ttl' => static function () {
    mongo_fpm_observe();
    if ('write-error' === $GLOBALS['mode']) {
        throw new LogicException(message: 'ttl failed');
    }

    return 180;
}]);
$handler->configuration = (new ReflectionProperty(MongoDbSessionHandler::class, 'options'))->getValue($handler);
Closure::bind(static function () use ($handler) { unset($handler->options); }, null, MongoDbSessionHandler::class)();
if (in_array($mode, ['seed', 'restore', 'seed2'], true)) {
    $handler->write('id', "original\0\xff");
    $handler->write('other', "other\0\xff");
} elseif (in_array($mode, ['empty', 'gc', 'missing'], true)) {
    $write = new BulkWrite();
    if ('missing' === $mode) {
        $write->delete(['key' => 'id']);
    } else {
        $write->update(['key' => 'gc' === $mode ? 'other' : 'id'], ['$set' => ['expires_at' => new UTCDateTime(0)]]);
    }
    $manager->executeBulkWrite($namespace, $write);
}
$observed = $commands = [];
$subscriber = new MongoFpmCommands();
\MongoDB\Driver\Monitoring\addSubscriber($subscriber);
$error = $result = null;
session_set_cookie_params(['path' => '/mongodb', 'httponly' => true]);
$handler->open('', 'MONGOID');
$initial = bin2hex($handler->read('id'));
try {
    if ('delete-error' === $mode) {
        $handler->configuration['id_field'] = [];
    } elseif ('clear-error' === $mode) {
        (new ReflectionProperty(MongoDbSessionHandler::class, 'namespace'))->setValue($handler, 'invalid');
    }
    if (str_starts_with($mode, 'session-')) {
        ini_set('session.gc_probability', '0');
        session_name('MONGOENGINE');
        session_id('engine');
        session_set_save_handler($handler, true);
        session_start();
        $result = bin2hex($_SESSION['value'] ?? '');
        if ('session-empty' === $mode) {
            $_SESSION = [];
        } elseif ('session-refresh' !== $mode) {
            $_SESSION['value'] = "engine\0\xff";
        }
        session_write_close();
        session_set_save_handler(new SessionHandler(), true);
    } elseif ('gc' === $mode) {
        $result = $handler->gc(-100);
    } elseif (in_array($mode, ['clear', 'clear-error'], true)) {
        $handler->clear();
    } elseif (in_array($mode, ['delete', 'delete-error'], true)) {
        $result = $handler->destroy('id');
    } elseif (in_array($mode, ['write-error', 'recovery'], true)) {
        $result = $handler->write('id', 'recovered');
    } else {
        $result = $handler->updateTimestamp('id', 'empty' === $mode ? '' : 'ignored data');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
$handler->close();
\MongoDB\Driver\Monitoring\removeSubscriber($subscriber);
$weak = WeakReference::create($handler);
unset($handler);
gc_collect_cycles();
$rows = [];
foreach ($manager->executeQuery($namespace, new Query([], ['sort' => ['key' => 1]])) as $row) {
    $rows[$row->key] = [bin2hex((string) $row->data), (int) (string) $row->expires_at > time() * 1000];
}
$routes = array_keys($observed);
sort($routes);
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'routes' => $routes, 'commands' => $commands, 'error' => $error, 'initial' => $initial, 'result' => $result, 'rows' => (object) $rows, 'released' => null === $weak->get()], \JSON_THROW_ON_ERROR);
