<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$iterations = (int) ($argv[1] ?? 8192);
if ($iterations < 1 || !extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new LogicException('Use a positive iteration count, the extension and CLI OPcache.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['build_time' => 1234567890]);
$definition = new Definition('Shop\Page');
(new ReflectionMethod($dumper, 'addNewInstance'))->invoke($dumper, $definition);

// Force both binding states on each call, independently of the dumper's cache.
$integers = [42, -1, 0, \PHP_INT_MAX, \PHP_INT_MIN, 314159];
$nested = [1, false, [\PHP_INT_MIN, 7], [true, [0, 2]]];
$cases = [];
foreach (['one' => [42], 'int' => $integers, 'many' => range(1, 64), 'nested' => $nested] as $name => $values) {
    foreach ([0, 63] as $bound) {
        $cases["args-$name-$bound"] = static fn () => symfony_rust_constructor_arguments($dumper, $values, $bound);
    }
}
$single = [['prepare', [42]]];
$multiple = [['prepare', $integers], ['copy', [], true], ['add', $nested]];
foreach (['one' => $single, 'list' => $multiple] as $name => $calls) {
    foreach ([0, 127] as $bound) {
        $cases["set-$name-$bound"] = static fn () => symfony_rust_service_methods($dumper, $calls, 'instance', $bound);
    }
}
$wither = [['copy', [1, 2], true]];
foreach ([0, 255] as $bound) {
    $cases["circular-$bound"] = static fn () => symfony_rust_circular_methods($dumper, $wither, $definition, 'page', $bound);
}

$userTime = static function (): int {
    $usage = getrusage();

    return $usage['ru_utime.tv_sec'] * 1000000000 + $usage['ru_utime.tv_usec'] * 1000;
};

$times = [];
foreach ($cases as $name => $call) {
    $expected = $call();
    if (null === $expected || str_ends_with($name, '-0') !== is_int($expected)) {
        throw new LogicException('Unexpected binding state for '.$name);
    }
    $start = $userTime();
    for ($i = 0; $i < $iterations; ++$i) {
        $result = $call();
    }
    $times[$name] = ($userTime() - $start) / $iterations;
    if ($expected !== $result) {
        throw new LogicException('Result changed for '.$name);
    }
}
echo json_encode($times, \JSON_THROW_ON_ERROR), "\n";
