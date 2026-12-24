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
require __DIR__.'/../tests/Fixtures/PdoMutationClient.php';
$mode = $argv[1];
ini_set('zend.exception_ignore_args', '0');
$GLOBALS['pdo_mutation'] = ['events' => [], 'observed' => [], 'sensitive' => true];
$clock = 100;
$started = time();
$warnings = [];
function mutation_cli_set($handler, string $name, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $name)->setValue($handler, $value);
}
function mutation_cli_field($handler, string $name, mixed $value): void
{
    Closure::bind(static function () use ($handler, $name) { unset($handler->$name); }, null, PdoSessionHandler::class)();
    $handler->columns[$name] = $value;
}
function mutation_cli_normalize(mixed $value): mixed
{
    if (is_string($value) && !preg_match('//u', $value)) {
        return ['hex' => bin2hex($value)];
    }
    if (is_float($value) && !is_finite($value)) {
        return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
    }
    if (is_array($value)) {
        return array_map(mutation_cli_normalize(...), $value);
    }

    return $value;
}
class MutationCliClient extends PdoMutationClient
{
    public function __construct(private string $label)
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        pdo_mutation_event('receiver', $this->label);

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        pdo_mutation_event('receiver', $this->label);

        return parent::exec($statement);
    }

    public function __destruct()
    {
        pdo_mutation_event('drop:client', $this->label);
    }
}
class MutationCliText implements Stringable
{
    public function __toString(): string
    {
        pdo_mutation_event('text');

        return "column\0\xff";
    }

    public function __destruct()
    {
        pdo_mutation_event('drop:text');
    }
}
if ('timestamp-clock-alias' === $mode) {
    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function &time() { \\pdo_mutation_event("time"); return $GLOBALS["clock"]; }');
} elseif (!in_array($mode, ['timestamp-late-clock', 'timestamp-slow-ttl'], true)) {
    eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\pdo_mutation_event("time"); return $GLOBALS["clock"] instanceof \\Closure ? ($GLOBALS["clock"])() : $GLOBALS["clock"]; }');
}
set_error_handler(static function ($level, $message) use (&$warnings) {
    $warnings[] = [$level, $message];

    return true;
});
$client = new MutationCliClient('initial');
$handler = new PdoMutationEmptyHandler($client, ['ttl' => static function () {
    pdo_mutation_event('ttl');
    if ('timestamp-slow-ttl' === $GLOBALS['mode']) {
        $GLOBALS['delay'] = time();
        do {
            usleep(1000);
        } while (time() === $GLOBALS['delay']);
        $GLOBALS['afterDelay'] = time();
    }
    if ('timestamp-clock-alias' === $GLOBALS['mode']) {
        $GLOBALS['clock'] = 200;
    }

    return 3;
}]);
$weak = WeakReference::create($handler);
$clientWeak = WeakReference::create($client);
mutation_cli_set($handler, 'inTransaction', true);
foreach (['table' => "table\0\xff", 'idCol' => 'key', 'lifetimeCol' => 'expiry', 'timeCol' => 'updated'] as $name => $value) {
    mutation_cli_field($handler, $name, $value);
}
$error = $result = null;
try {
    if (str_starts_with($mode, 'destroy-')) {
        if ('destroy-field-error' === $mode) {
            mutation_cli_field($handler, 'idCol', static fn () => throw new PDOException(message: 'field failed'));
        } elseif (in_array($mode, ['destroy-execute-error', 'destroy-rollback-error'], true)) {
            $client->actions['execute'] = static fn () => throw new PDOException(message: 'delete failed');
            if ('destroy-rollback-error' === $mode) {
                $client->actions['rollback'] = static fn () => throw new PDOException(message: 'rollback failed');
            }
        }
        $result = new ReflectionMethod(PdoSessionHandler::class, 'doDestroy')->invoke($handler, "id\0\xff");
    } elseif (str_starts_with($mode, 'timestamp-')) {
        $clock = match ($mode) {
            'timestamp-overflow' => \PHP_INT_MAX,
            'timestamp-underflow' => \PHP_INT_MIN,
            'timestamp-float' => 100.5,
            'timestamp-nan' => \NAN,
            'timestamp-infinity' => \INF,
            'timestamp-numeric' => '100',
            'timestamp-invalid' => 'bad',
            'timestamp-clock-object' => static fn () => new MutationCliText(),
            default => $clock,
        };
        if ('timestamp-underflow' === $mode) {
            mutation_cli_set($handler, 'ttl', -3);
        } elseif ('timestamp-ttl-object' === $mode) {
            mutation_cli_set($handler, 'ttl', static function () {
                pdo_mutation_event('ttl');

                return new MutationCliText();
            });
        } elseif (in_array($mode, ['timestamp-clock-first', 'timestamp-clock-second'], true)) {
            $count = 0;
            $clock = static function () use (&$count, $mode) {
                if (++$count === ('timestamp-clock-first' === $mode ? 1 : 2)) {
                    throw new PDOException(message: 'clock failed');
                }

                return 100;
            };
        } elseif ('timestamp-receiver' === $mode) {
            mutation_cli_field($handler, 'table', static function () {
                mutation_cli_set($GLOBALS['weak']->get(), 'pdo', new MutationCliClient('replacement'));

                return 'changed';
            });
        } elseif ('timestamp-fields' === $mode) {
            foreach (['table', 'lifetimeCol', 'timeCol', 'idCol'] as $name) {
                mutation_cli_field($handler, $name, static fn () => new MutationCliText());
            }
        }
        $data = 'data';
        if (in_array($mode, ['timestamp-codec', 'timestamp-codec-error', 'timestamp-codec-object', 'timestamp-empty', 'timestamp-codec-late'], true)) {
            eval('function igbinary_serialize($value) { pdo_mutation_event("global-codec"); return "different"; }');
            if ('timestamp-codec-late' !== $mode) {
                eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function igbinary_serialize($value) { \\pdo_mutation_event("codec"); if ("timestamp-codec-error" === $GLOBALS["mode"] || "timestamp-empty" === $GLOBALS["mode"]) { throw new \\PDOException(message: "codec failed"); } return "timestamp-codec-object" === $GLOBALS["mode"] ? new \\MutationCliText() : "data"; }');
            }
            if ('timestamp-empty' === $mode) {
                $data = '';
            } elseif ('timestamp-codec-late' === $mode) {
                $handler->updateTimestamp('warm', 'data');
                eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function igbinary_serialize($value) { \\pdo_mutation_event("late-codec"); return "data"; }');
            }
        }
        if ('timestamp-late-clock' === $mode) {
            $handler->updateTimestamp('warm', 'data');
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\pdo_mutation_event("late-clock"); return 100; }');
        }
        $result = $handler->updateTimestamp('id', $data);
    } elseif (str_starts_with($mode, 'clear-')) {
        if ('clear-receiver' === $mode) {
            $handler->connection = static fn () => new MutationCliClient('temporary');
            mutation_cli_field($handler, 'table', static function () {
                mutation_cli_set($GLOBALS['weak']->get(), 'pdo', new MutationCliClient('replacement'));

                return 'changed';
            });
        } elseif ('clear-field-object' === $mode) {
            mutation_cli_field($handler, 'table', static fn () => new MutationCliText());
        } elseif ('clear-field-error' === $mode) {
            $handler->connection = static fn () => new MutationCliClient('temporary');
            mutation_cli_field($handler, 'table', static fn () => throw new PDOException(message: 'field failed'));
        } elseif ('clear-connection-error' === $mode) {
            $handler->connection = static fn () => throw new PDOException(message: 'connection failed');
        } elseif ('clear-exec-error' === $mode) {
            $client->actions['exec'] = static fn () => throw new PDOException(message: 'exec failed');
        }
        $handler->clear();
    } else {
        throw new LogicException('Unknown scenario.');
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
    pdo_mutation_event('caught');
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
$values = array_map(static fn ($statement) => $statement->values, $client->statements);
unset($handler, $client);
gc_collect_cycles();
restore_error_handler();
if (in_array($mode, ['timestamp-late-clock', 'timestamp-slow-ttl'], true)) {
    $finished = time();
    foreach ($GLOBALS['pdo_mutation']['events'] as &$event) {
        if (in_array($event[0], [':expiry', ':time'], true)) {
            $delta = ':expiry' === $event[0] ? 3 : 0;
            $minimum = 0 === $delta ? ($afterDelay ?? $started) : $started;
            $maximum = 3 === $delta ? ($delay ?? $finished) : $finished;
            $event[1] = $event[1] >= $minimum + $delta && $event[1] <= $maximum + $delta;
        }
    }
    unset($event);
    foreach ($values as &$bindings) {
        foreach ([':expiry' => 3, ':time' => 0] as $name => $delta) {
            $minimum = 0 === $delta ? ($afterDelay ?? $started) : $started;
            $maximum = 3 === $delta ? ($delay ?? $finished) : $finished;
            $bindings[$name] = $bindings[$name] >= $minimum + $delta && $bindings[$name] <= $maximum + $delta;
        }
    }
    unset($bindings);
}
$observed = array_keys($GLOBALS['pdo_mutation']['observed']);
sort($observed);
echo json_encode(mutation_cli_normalize(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $GLOBALS['pdo_mutation']['sensitive'], 'events' => $GLOBALS['pdo_mutation']['events'], 'warnings' => $warnings, 'error' => $error, 'result' => $result, 'active' => $active, 'values' => $values, 'released' => null === $weak->get(), 'clientReleased' => null === $clientWeak->get()]), \JSON_THROW_ON_ERROR);
