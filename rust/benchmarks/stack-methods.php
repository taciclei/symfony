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
use Symfony\Component\HttpFoundation\RequestStack;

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

foreach ([Request::class, RequestStack::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$main = new Request();
$child = new class extends Request {};
$grandchild = new Request();
$stack = new class([$main, $child]) extends RequestStack {
    public array $requests = [];
};
$empty = new class extends RequestStack {};
$base = new RequestStack([$main, $child, $grandchild]);
$alias = new RequestStack();
$values = [$main, &$child];
Closure::bind(static function (RequestStack $stack) use (&$values) {
    $stack->requests = &$values;
}, null, RequestStack::class)($alias);
$sparse = new RequestStack();
(new ReflectionProperty(RequestStack::class, 'requests'))->setValue($sparse, [0 => $main, 1 => $child, 8 => $grandchild]);

$cases = [
    'inheritedEmpty' => [static fn () => $empty->getMainRequest(), null],
    'inheritedPopEmpty' => [static fn () => $empty->pop(), null],
    'inheritedCurrent' => [static fn () => $stack->getCurrentRequest(), $child],
    'inheritedMain' => [static fn () => $stack->getMainRequest(), $main],
    'inheritedParent' => [static fn () => $stack->getParentRequest(), $main],
    'inheritedClone' => [static fn () => (clone $stack)->pop(), $child],
    'inheritedSubrequest' => [static function () use ($stack, $grandchild, $child) {
        $stack->push($grandchild);
        if ($child !== $stack->getParentRequest() || $grandchild !== $stack->getCurrentRequest()) {
            throw new LogicException('Incorrect active request.');
        }

        return $stack->pop();
    }, $grandchild],
    'stackRequestSubclass' => [static fn () => $base->getParentRequest(), $child],
    'stackAliasedEntry' => [static fn () => $alias->getCurrentRequest(), $child],
    'stackAliasedArray' => [static fn () => $alias->getMainRequest(), $main],
    'stackAliasedPushPop' => [static function () use ($alias, $grandchild) {
        $alias->push($grandchild);

        return $alias->pop();
    }, $grandchild],
    'stackSparseCurrent' => [static fn () => $sparse->getCurrentRequest(), null],
    'stackSparseParent' => [static fn () => $sparse->getParentRequest(), $child],
    'stackSparseMain' => [static fn () => $sparse->getMainRequest(), $main],
    'stackSparseClone' => [static fn () => (clone $sparse)->pop(), $grandchild],
    'stackAlternating' => [static fn () => $stack->getMainRequest() === $base->getMainRequest() && $base->getParentRequest() === $stack->getCurrentRequest(), true],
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

if ([$main, $child] !== $values || [] !== $stack->requests || $child !== $stack->getCurrentRequest() || $grandchild !== $base->getCurrentRequest()) {
    throw new LogicException('Unexpected stack after measurement.');
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
