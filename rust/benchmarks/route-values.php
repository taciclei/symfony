<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Routing\Route;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\Routing\\';
        if (str_starts_with($class, $prefix)) {
            require $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(Route::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected routing source.');
}

$timings = [];
$large = [];
for ($i = 0; $i < 32; ++$i) {
    $large['field'.$i] = $i;
}
foreach ([
    'empty' => [],
    'single' => ['_controller' => 'blog.post'],
    'named' => ['_controller' => 'blog.post', 'id' => null, 'page' => 1, 'show' => true],
    'mixed' => [3 => 'three', 'name' => false, -1 => null, 'a' => [1, 2]],
    'packed' => [false, 'value', null, 3],
    'wide' => $large,
] as $label => $values) {
    $route = new Route('/blog');
    $expected = $route->getOptions();
    foreach ($values as $key => $value) {
        $expected[$key] = $value;
    }
    $count = max(1, intdiv($iterations, 'wide' === $label ? 4 : 1));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->setDefaults($values);
    }
    $timings['set defaults '.$label] = (hrtime(true) - $start) / $count;
    if ($values !== $route->getDefaults()) {
        throw new LogicException('Unexpected defaults.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->addDefaults($values);
    }
    $timings['add defaults '.$label] = (hrtime(true) - $start) / $count;
    if ($values !== $route->getDefaults()) {
        throw new LogicException('Unexpected merged defaults.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->setOptions($values);
    }
    $timings['set options '.$label] = (hrtime(true) - $start) / $count;
    if ($expected !== $route->getOptions()) {
        throw new LogicException('Unexpected options.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->addOptions($values);
    }
    $timings['add options '.$label] = (hrtime(true) - $start) / $count;
    if ($expected !== $route->getOptions()) {
        throw new LogicException('Unexpected merged options.');
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $instance = new Route('/blog', $values, [], $values);
    }
    $timings['construct '.$label] = (hrtime(true) - $start) / $count;
    if ($expected !== $instance->getOptions() || $values !== $instance->getDefaults()) {
        throw new LogicException('Unexpected constructed values.');
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
