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
require __DIR__.'/../tests/Fixtures/PdoIoClient.php';
$mode = $argv[1];
ini_set('zend.exception_ignore_args', '0');
ini_set('session.use_strict_mode', '0');
$GLOBALS['pdo_io'] = ['events' => [], 'observed' => [], 'sensitive' => true];
$warnings = [];
$clock = 100;
$escaped = null;
$failureCode = '23505';
$failures = 0;
$rows = [];
$reads = 0;
function io_cli_set($handler, string $name, mixed $value): void
{
    new ReflectionProperty(PdoSessionHandler::class, $name)->setValue($handler, $value);
}
class IoCliClient extends PDO
{
    public function __construct()
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_SERVER_VERSION => '9.4', default => 'pgsql',
        };
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $kind = str_starts_with($query, 'SELECT') ? 'select' : (str_starts_with($query, 'UPDATE') ? 'update' : 'insert');
        pdo_io_event('prepare:'.$kind);

        return new IoCliStatement($kind);
    }

    public function beginTransaction(): bool
    {
        pdo_io_event('begin');

        return false;
    }

    public function rollBack(): bool
    {
        pdo_io_event('rollback');

        return false;
    }

    public function __destruct()
    {
        pdo_io_event('drop:client');
    }
}
class IoCliStatement extends PDOStatement
{
    public function __construct(private string $kind)
    {
    }

    public function bindParam(string|int $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        return false;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if (':expiry' === $param) {
            pdo_io_event('expiry:'.$value);
        }

        return false;
    }

    public function execute(?array $params = null): bool
    {
        pdo_io_event('execute:'.$this->kind);
        if ('insert' === $this->kind && 0 < $GLOBALS['failures']) {
            --$GLOBALS['failures'];
            throw new PdoIoFailure($GLOBALS['failureCode']);
        }

        return false;
    }

    public function rowCount(): int
    {
        pdo_io_event('count');

        return 0;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        pdo_io_event('fetch');

        return array_shift($GLOBALS['rows']) ?? [];
    }

    public function __destruct()
    {
        pdo_io_event('drop:'.$this->kind);
    }
}
class IoCliText implements Stringable
{
    public function __toString(): string
    {
        pdo_io_event('text');

        return 'text';
    }

    public function __destruct()
    {
        pdo_io_event('drop:text');
    }
}
class IoCliRow implements ArrayAccess
{
    public function offsetGet(mixed $offset): mixed
    {
        pdo_io_event('offset:'.$offset);
        if (1 === $offset) {
            return 100;
        }
        if ('read-changing-row' === $GLOBALS['mode']) {
            return 1 === ++$GLOBALS['reads'] ? 'first' : 'second';
        }

        return new IoCliText();
    }

    public function offsetExists(mixed $offset): bool
    {
        return true;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    public function offsetUnset(mixed $offset): void
    {
    }

    public function __destruct()
    {
        pdo_io_event('drop:row');
    }
}
eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function time() { \\pdo_io_event("time"); return $GLOBALS["clock"]; }');
set_error_handler(static function ($level, $message) use (&$warnings) {
    $warnings[] = [$level, $message];

    return true;
});
$handler = new PdoSessionHandler(new IoCliClient(), ['ttl' => static function () {
    pdo_io_event('ttl');

    return 3;
}]);
$weak = WeakReference::create($handler);
$error = $result = null;
try {
    if (str_starts_with($mode, 'read-')) {
        $payload = "data\0\xff";
        $expiry = 100;
        if ('read-expired' === $mode) {
            $expiry = 99;
        } elseif ('read-integer' === $mode) {
            $payload = 17;
        } elseif ('read-null' === $mode) {
            $payload = null;
        } elseif (in_array($mode, ['read-stream', 'read-stream-alias', 'read-closed'], true)) {
            $payload = fopen('php://temp', 'r+');
            fwrite($payload, "data\0\xff");
            fseek($payload, 2);
            if ('read-closed' === $mode) {
                fclose($payload);
            } elseif ('read-stream-alias' === $mode) {
                eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function stream_get_contents(&$data) { \\pdo_io_event("stream"); $data = "changed"; $GLOBALS["escaped"] = &$data; return "hook"; }');
            }
        } elseif ('read-mixed-clock' === $mode) {
            $clock = '99';
        }
        $rows = in_array($mode, ['read-text-row', 'read-changing-row'], true) ? [[new IoCliRow()]] : [[[$payload, $expiry]]];
        unset($payload);
        if (in_array($mode, ['read-collision', 'read-missing', 'read-failure', 'read-strict-hook'], true)) {
            $rows = 'read-collision' === $mode ? [[], [["other\0\xff", 101]]] : [[], []];
            $failures = 1;
            if ('read-failure' === $mode) {
                $failureCode = '40001';
            } elseif ('read-strict-hook' === $mode) {
                eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function filter_var($value, $filter) { \\pdo_io_event("strict"); return new \\IoCliText(); }');
            }
        }
        $result = $handler->read('id');
    } else {
        $failures = 1;
        io_cli_set($handler, 'inTransaction', true);
        if ('write-hook' === $mode) {
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function str_starts_with(&$code, $prefix) { \\pdo_io_event("prefix:".$code); $code = "alias"; $GLOBALS["escaped"] = &$code; return new \\IoCliText(); }');
        } elseif ('write-prefix-error' === $mode) {
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function str_starts_with($code, $prefix) { \\pdo_io_event("prefix"); throw new \\LogicException(message: "prefix failed"); }');
        } elseif ('write-float-code' === $mode) {
            $failureCode = 23000.5;
        } elseif ('write-array-code' === $mode) {
            $failureCode = [];
        } elseif ('write-text-code' === $mode) {
            $failureCode = new IoCliText();
        } elseif ('write-ttl-error' === $mode) {
            io_cli_set($handler, 'ttl', static function () {
                pdo_io_event('ttl');
                throw new PdoIoFailure(code: '23505');
            });
        } elseif ('write-ttl-object' === $mode) {
            io_cli_set($handler, 'ttl', static function () {
                pdo_io_event('ttl');

                return new IoCliText();
            });
        }
        if ('write-late-prefix' === $mode) {
            $handler->write('warm', 'data');
            eval('namespace Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler; function str_starts_with($code, $prefix) { \\pdo_io_event("late-prefix"); return \\str_starts_with($code, $prefix); }');
            $failures = 1;
            $failureCode = 23000.5;
        }
        $result = $handler->write('id', 'data');
        if ('write-late-prefix' === $mode) {
            $rows = [[], [['next', 100]]];
            $failures = 1;
            $result = $handler->read('cold');
        }
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
    pdo_io_event('caught');
}
$active = new ReflectionProperty(PdoSessionHandler::class, 'inTransaction')->getValue($handler);
$expired = $handler->isSessionExpired();
unset($handler);
gc_collect_cycles();
restore_error_handler();
$observed = array_keys($GLOBALS['pdo_io']['observed']);
sort($observed);
echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'sensitive' => $GLOBALS['pdo_io']['sensitive'], 'events' => $GLOBALS['pdo_io']['events'], 'warnings' => $warnings, 'error' => $error, 'result' => is_string($result) ? bin2hex($result) : $result, 'active' => $active, 'expired' => $expired, 'released' => null === $weak->get(), 'escaped' => $escaped], \JSON_THROW_ON_ERROR);
