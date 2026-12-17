<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\ServerBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([InputBag::class, ParameterBag::class, ServerBag::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$id = 42;
$filters = ['category' => ['book', 'album']];
$data = ['page' => '3', 'filters' => $filters, 'empty' => null, 'id' => &$id, 1 => false, '01' => 'code', "a\0\xff" => 1.25];
$parameters = new ParameterBag($data);
$input = new InputBag($data);
$server = new ServerBag(['REQUEST_METHOD' => 'GET', 'SERVER_PORT' => '443']);

$cases = [
    'parameterValue' => [static fn () => $parameters->get('page'), '3'],
    'parameterDefault' => [static fn () => $parameters->get('absent', $filters), $filters],
    'parameterNull' => [static fn () => $parameters->get('empty', 5), null],
    'parameterReference' => [static fn () => $parameters->get('id'), 42],
    'parameterArray' => [static fn () => $parameters->all('filters'), $filters],
    'serverValue' => [static fn () => $server->get('REQUEST_METHOD'), 'GET'],
    'serverPresent' => [static fn () => $server->has('SERVER_PORT'), true],
    'inputValue' => [static fn () => $input->get('page'), '3'],
    'inputDefault' => [static fn () => $input->get('absent', 2), 2],
    'inputNull' => [static fn () => $input->get('empty', 'fallback'), null],
    'inputNumeric' => [static fn () => $input->get('1'), false],
    'inputLeadingZero' => [static fn () => $input->get('01'), 'code'],
    'inputBinary' => [static fn () => $input->get("a\0\xff"), 1.25],
    'inputString' => [static fn () => $input->getString('page'), '3'],
    'inputCast' => [static fn () => $input->getString('id'), '42'],
    'inputMap' => [static fn () => $input->all(), $data],
    'inputArray' => [static fn () => $input->all('filters'), $filters],
    'inputMissingArray' => [static fn () => $input->all('absent'), []],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
