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

$data = ['row' => ['id' => 42], 'empty' => null, '01' => 'code', 1 => 'value'];
$parameters = new ParameterBag($data);
$derived = new class($data) extends ParameterBag {
    public bool $enabled = true;
};
$input = new InputBag($data);
$server = new ServerBag(['SERVER_PORT' => '443']);

$cases = [
    'parameterMap' => [static fn () => $parameters->all(), $data],
    'parameterPresentNull' => [static fn () => $parameters->has('empty'), true],
    'parameterMissing' => [static fn () => $parameters->has('missing'), false],
    'parameterNullArray' => [static fn () => $parameters->all('empty'), []],
    'inheritedBagGet' => [static fn () => $derived->get('01'), 'code'],
    'inheritedBagHas' => [static fn () => $derived->has('1'), true],
    'inheritedBagAll' => [static fn () => $derived->all('row'), $data['row']],
    'inputPresentNull' => [static fn () => $input->has('empty'), true],
    'inputMissing' => [static fn () => $input->has('missing'), false],
    'serverMissing' => [static fn () => $server->get('HTTP_HOST', 'none'), 'none'],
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
