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

$first = new Request();
$second = new Request();
$third = new Request();
$empty = new RequestStack();
$one = new RequestStack([$first]);
$nested = new RequestStack([$first, $second]);
$deep = new RequestStack(array_fill(0, 32, $second));
$cases = [
    'popEmpty' => [static fn () => $empty->pop(), null],
    'pushPop' => [static function () use ($empty, $first) {
        $empty->push($first);

        return $empty->pop();
    }, $first],
    'pushPopNested' => [static function () use ($one, $second) {
        $one->push($second);

        return $one->pop();
    }, $second],
    'pushPopDeep' => [static function () use ($deep, $third) {
        $deep->push($third);

        return $deep->pop();
    }, $third],
    'stackLifecycle' => [static function () use ($empty, $first, $second) {
        $empty->push($first);
        $empty->push($second);
        if ($first !== $empty->getMainRequest() || $first !== $empty->getParentRequest() || $second !== $empty->getCurrentRequest() || $second !== $empty->pop()) {
            throw new LogicException('Unexpected subrequest stack.');
        }

        return $empty->pop();
    }, $first],
    'stackClone' => [static fn () => (clone $nested)->pop(), $second],
    'stackCreate' => [static fn () => (new RequestStack([$first, $second]))->pop(), $second],
    'stackCreateEmpty' => [static fn () => (new RequestStack())->pop(), null],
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

if (null !== $empty->getCurrentRequest() || $first !== $one->getCurrentRequest() || $second !== $nested->getCurrentRequest() || $second !== $deep->getCurrentRequest()) {
    throw new LogicException('Unexpected stack after measurement.');
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
