<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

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

foreach ([Request::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$empty = new Request();
$full = new Request(['q' => 'query'], ['p' => 'body'], ['object' => new stdClass()], ['cookie' => 'value'], [], ['HTTP_EXAMPLE' => 'original'], 'body');
$alias = new Request(['same' => 'value']);
(new ReflectionProperty(Request::class, 'request'))->setRawValue($alias, $alias->query);
$session = new Session(new MockArraySessionStorage());
$full->setSession($session);
$snapshot = (array) $full;
$nested = clone $full;

$cases = [
    'cloneEmpty' => [static fn () => (clone $empty)->query !== $empty->query, true],
    'cloneSharedInput' => [static function () use ($alias) {
        $copy = clone $alias;

        return $copy->query !== $copy->request && $copy->query !== $alias->query;
    }, true],
    'cloneSession' => [static fn () => (clone $full)->getSession(), $session],
    'cloneHeaders' => [static fn () => (clone $nested)->headers->get('Example'), 'original'],
    'cloneThenWrite' => [static function () use ($full) {
        $copy = clone $full;
        $copy->query->set('q', 'changed');

        return $copy->query->get('q');
    }, 'changed'],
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

if ('query' !== $full->query->get('q') || $full->query !== $snapshot['query'] || $alias->query !== $alias->request) {
    throw new LogicException('A clone changed the original request.');
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
