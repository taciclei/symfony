<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

function proxy_record(string $kind, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$kind, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_proxy_')) {
            $GLOBALS['observed'] = true;
        }
    }
}

class ProxyCliBag extends AttributeBag
{
    public function __construct()
    {
        parent::__construct('probe');
    }

    public function getStorageKey(): string
    {
        proxy_record('key');
        if ('key-throw-empty' === $GLOBALS['mode']) {
            throw new RuntimeException('Key failed.');
        }

        return parent::getStorageKey();
    }

    public function initialize(array &$array): void
    {
        proxy_record('initialize');
        parent::initialize($array);
    }
}

class ProxyCliReporter
{
    public function __call(string $method, array $arguments): void
    {
        proxy_record('magic', [$method, $arguments]);
    }

    public function callback(): Closure
    {
        return $this->report(...);
    }

    private function report(): void
    {
        proxy_record('private', func_num_args());
    }
}

class ProxyCliCounter
{
    public int $index = 0;
}

class ProxyCliResult
{
    public function __destruct()
    {
        proxy_record('drop');
        throw new RuntimeException('Result release failed.');
    }
}

$mode = $argv[1];
$calls = [];
$observed = false;
$data = ['probe' => ['stored' => true]];
$array = ['input' => true];
$index = str_starts_with($mode, 'overflow-') ? \PHP_INT_MAX : 0;
$result = $error = null;
ini_set('zend.exception_ignore_args', '0');
if ('typed-index' === $mode) {
    $holder = new ProxyCliCounter();
    $index = &$holder->index;
}
$reporter = static function () use (&$index, $mode) {
    proxy_record('report', [$index, func_num_args()]);
    if ('reporter-throw' === $mode) {
        throw new RuntimeException('Report failed.');
    }
    if ('report-result-throw' === $mode) {
        return new ProxyCliResult();
    }
    if ('typed-index' === $mode) {
        $index = null;
    }
};
if ('magic-reporter' === $mode) {
    $reporter = [new ProxyCliReporter(), 'missing'];
}
if ('private-reporter' === $mode) {
    $reporter = (new ProxyCliReporter())->callback();
}
if ('null-reporter' === $mode) {
    $reporter = null;
}
$bag = new ProxyCliBag();
$proxy = new SessionBagProxy($bag, $data, $index, $reporter);
if (str_starts_with($mode, 'missing-')) {
    $field = explode('-', $mode)[1];
    $property = match ($field) {
        'index' => 'usageIndex', 'reporter' => 'usageReporter', default => $field,
    };
    Closure::bind(static function ($proxy, $property): void { unset($proxy->$property); }, null, SessionBagProxy::class)($proxy, $property);
}
if ('initialize-binding-throw' === $mode) {
    $data['probe'] = new class {
        public function __destruct()
        {
            proxy_record('drop');
            $GLOBALS['data'] = [];
            throw new RuntimeException('Binding release failed.');
        }
    };
}
$method = str_ends_with($mode, '-empty') ? 'isEmpty' : (str_contains($mode, 'initialize') ? 'initialize' : 'getBag');
try {
    $result = 'initialize' === $method ? $proxy->initialize($array) : $proxy->$method();
    if ($result instanceof AttributeBag) {
        $result = $result === $bag;
    }
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    foreach ($exception->getTrace() as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_proxy_')) {
            $observed = true;
        }
    }
}
echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'index' => $index, 'data' => $data, 'input' => $array, 'calls' => $calls], \JSON_THROW_ON_ERROR);
