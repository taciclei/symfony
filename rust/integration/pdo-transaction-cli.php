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

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Fixtures/PdoTransactionClient.php';

$mode = $argv[1];
ini_set('zend.exception_ignore_args', '0');
$GLOBALS['pdo_transaction'] = ['events' => [], 'observed' => [], 'sensitive' => true];
function transaction_write($handler, string $property, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $property)->setValue($handler, $value);
}
function transaction_call($handler, string $method): void
{
    new ReflectionMethod(PdoSessionHandler::class, $method)->invoke($handler);
}
class TransactionCliHandler extends PdoSessionHandler
{
    public array $gets = [];
    public array $sets = [];

    public function __get(string $name): mixed
    {
        pdo_transaction_event('get', $name);

        return ($this->gets[$name])();
    }

    public function __set(string $name, mixed $value): void
    {
        pdo_transaction_event('set', $name, $value);
        ($this->sets[$name])($value);
    }

    public function __destruct()
    {
        pdo_transaction_event('drop', 'handler');
    }
}
class TransactionCliValue
{
    public function __destruct()
    {
        pdo_transaction_event('drop', 'value');
    }
}
class TransactionCliStatement extends PdoTransactionStatement
{
    public function __construct(private string $name, ?Closure $execute = null, private ?Closure $drop = null)
    {
        parent::__construct($name, $execute);
    }

    public function __destruct()
    {
        pdo_transaction_event('drop', $this->name);
        if ($this->drop) {
            ($this->drop)();
        }
    }
}
$handler = new TransactionCliHandler(new PdoTransactionClient('pgsql'));
$weak = WeakReference::create($handler);
$error = $state = null;
$warning = [];
set_error_handler(static function ($level, $message) use (&$warning) {
    $warning[] = [$level, $message];

    return true;
});
try {
    if (str_contains($mode, 'guard-error')) {
        Closure::bind(static function ($handler) { unset($handler->inTransaction); }, null, PdoSessionHandler::class)($handler);
        $handler->gets['inTransaction'] = static fn () => throw new PDOException(message: 'guard failed');
        transaction_call($handler, str_replace('-guard-error', '', $mode));
    } elseif (str_starts_with($mode, 'begin-driver')) {
        Closure::bind(static function ($handler) { unset($handler->driver); }, null, PdoSessionHandler::class)($handler);
        $count = 0;
        $handler->gets['driver'] = static function () use (&$count, $mode) {
            if (1 === ++$count) {
                return 'begin-driver-object' === $mode ? new TransactionCliValue() : 'pgsql';
            }

            return 'mysql';
        };
        transaction_call($handler, 'beginTransaction');
    } elseif ('begin-publish-hook' === $mode || 'commit-reset-hook' === $mode) {
        Closure::bind(static function ($handler) { unset($handler->inTransaction); }, null, PdoSessionHandler::class)($handler);
        $handler->gets['inTransaction'] = static fn () => 'commit-reset-hook' === $mode;
        $count = 0;
        $handler->sets['inTransaction'] = static function () use (&$count) {
            if (1 === ++$count) {
                throw new PDOException(message: 'publication failed');
            }
        };
        transaction_call($handler, 'begin-publish-hook' === $mode ? 'beginTransaction' : 'commit');
    } elseif ('close-late-shift' === $mode) {
        $handler->close();
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function array_shift(&$array) { \\pdo_transaction_event("late-shift"); return ("array_shift")($array); }');
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('unlock')]);
        $handler->close();
    } elseif ('close-shift-alias' === $mode) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function array_shift(&$array) { $GLOBALS["escaped"] = &$array; \\pdo_transaction_event("shift"); return ("array_shift")($array); }');
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('unlock')]);
        $handler->close();
        $GLOBALS['escaped'][] = 'retained';
        $state = new ReflectionProperty(PdoSessionHandler::class, 'unlockStatements')->getValue($handler);
    } elseif ('close-lifetime' === $mode) {
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('first'), new TransactionCliStatement('second')]);
        $handler->close();
    } elseif ('close-destructor-reentry' === $mode) {
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('first', null, static function () use ($weak) { transaction_write($weak->get(), 'unlockStatements', [new TransactionCliStatement('added')]); }), new TransactionCliStatement('second')]);
        $handler->close();
    } elseif ('close-reentry' === $mode) {
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('first', static fn () => $weak->get()->close()), new TransactionCliStatement('second')]);
        $handler->close();
    } elseif ('close-unlock-throw' === $mode) {
        transaction_write($handler, 'unlockStatements', [new TransactionCliStatement('first', static fn () => throw new PDOException(message: 'unlock failed')), new TransactionCliStatement('second')]);
        $handler->close();
    } elseif ('close-prepare-throw' === $mode) {
        $pdo = new ReflectionProperty(PdoSessionHandler::class, 'pdo')->getValue($handler);
        $pdo->actions['prepare'] = static fn () => throw new PDOException(message: 'prepare failed');
        unset($pdo);
        $handler->gc(1);
        $handler->close();
    } elseif ('close-clock' === $mode) {
        eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\pdo_transaction_event("clock", (new \\ReflectionProperty(\\Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\PdoSessionHandler::class, "gcCalled"))->getValue($GLOBALS["weak"]->get())); return 123; }');
        $handler->gc(1);
        $handler->close();
    } else {
        throw new LogicException('Unknown scenario.');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
    pdo_transaction_event('caught');
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction');
$active = $active->isInitialized($handler) ? $active->getValue($handler) : 'unset';
$gc = new ReflectionProperty(PdoSessionHandler::class, 'gcCalled')->getValue($handler);
unset($handler);
gc_collect_cycles();
restore_error_handler();
$events = $GLOBALS['pdo_transaction']['events'];
$observed = array_keys($GLOBALS['pdo_transaction']['observed']);
sort($observed);
echo json_encode(['events' => $events, 'error' => $error, 'warnings' => $warning, 'state' => $state, 'active' => $active, 'gc' => $gc, 'released' => null === $weak->get(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $GLOBALS['pdo_transaction']['sensitive']], \JSON_THROW_ON_ERROR);
