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
use Symfony\Component\Routing\RouteCollection;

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

foreach ([RouteCollection::class, Route::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected routing source.');
    }
}

$timings = [];
$large = $plain = $wide = [];
for ($i = 0; $i < 32; ++$i) {
    $plain['p'.$i] = '[a-z]+';
    $large['p'.$i] = $i % 2 ? '\A[a-z]+\z' : '^\d+$';
    $wide['p'.$i] = $i % 2 ? '[a-z]+' : '\d+';
}

foreach ([
    'empty' => [[], []],
    'single' => [['id' => '\d+'], ['id' => '\d+']],
    'anchor' => [['id' => '^\d+$'], ['id' => '\d+']],
    'absolute' => [['id' => '\A\d+\z'], ['id' => '\d+']],
    'packed' => [['^a$', 'b$', '^c', 'd'], ['a', 'b', 'c', 'd']],
    'mixed' => [['name' => '^[a-z]+$', 7 => 'a\zb\z', 'id' => '\A\d+\z'], ['name' => '[a-z]+', 7 => 'a\zb\z', 'id' => '\d+']],
    'plain' => [$plain, $plain],
    'wide' => [$large, $wide],
] as $label => [$input, $expected]) {
    $count = max(1, intdiv($iterations, 32 === count($input) ? 8 : 1));
    $route = new Route('/blog');
    $route->setRequirements($input);
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->setRequirements($input);
    }
    $timings['set requirements '.$label] = (hrtime(true) - $start) / $count;
    if ($expected !== $route->getRequirements()) {
        throw new LogicException('Unexpected requirements for '.$label);
    }
    $route->setRequirement('seed', 'ok');
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route->addRequirements($input);
    }
    $timings['add requirements '.$label] = (hrtime(true) - $start) / $count;
    if ($expected + ['seed' => 'ok'] !== $route->getRequirements()) {
        throw new LogicException('Unexpected merged requirements for '.$label);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $route = new Route('/blog', [], $input);
    }
    $timings['new requirements '.$label] = (hrtime(true) - $start) / $count;
    if ($expected !== $route->getRequirements()) {
        throw new LogicException('Unexpected initial requirements for '.$label);
    }
}

echo json_encode($timings, \JSON_THROW_ON_ERROR);
