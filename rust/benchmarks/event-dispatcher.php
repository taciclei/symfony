<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\EventDispatcher\Event;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

foreach ([EventDispatcherInterface::class, EventDispatcher::class, GenericEvent::class] as $class) {
    $file = $directory.'/'.substr($class, strrpos($class, '\\') + 1).'.php';
    require $file;
    if ((new ReflectionClass($class))->getFileName() !== $file) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$empty = new EventDispatcher();
$event = new stdClass();
$generic = new GenericEvent('value', ['id' => 41]);
$checks = [
    'empty' => [static fn () => $empty->dispatch($event), $event],
    'missing' => [static fn () => $empty->hasListeners('no'), false],
    'absent' => [static fn () => $empty->getListeners('no'), []],
    'argument' => [static fn () => $generic->getArgument('id'), 41],
    'present' => [static fn () => $generic->hasArgument('id'), true],
];

$counters = [];
foreach ([1, 4, 16] as $width) {
    $dispatcher = new EventDispatcher();
    $counter = new stdClass();
    $counter->count = 0;
    $listener = static function (object $event, string $name, EventDispatcher $current) use ($counter): void {
        ++$counter->count;
    };
    for ($i = 0; $i < $width; ++$i) {
        $dispatcher->addListener('foo', $listener, $i % 3);
    }

    $dispatcher->dispatch($event, 'foo');
    if ($width !== $counter->count) {
        throw new LogicException('Lost a listener at initial dispatch.');
    }

    $stoppable = new Event();
    $stopped = new Event();
    $stopped->stopPropagation();
    $checks['dispatch '.$width] = [static fn () => $dispatcher->dispatch($event, 'foo'), $event];
    $checks['stoppable '.$width] = [static fn () => $dispatcher->dispatch($stoppable, 'foo'), $stoppable];
    $checks['stopped '.$width] = [static fn () => $dispatcher->dispatch($stopped, 'foo'), $stopped];
    $checks['has '.$width] = [static fn () => $dispatcher->hasListeners('foo'), true];
    $checks['get '.$width] = [static fn () => $dispatcher->getListeners('foo'), array_fill(0, $width, $listener)];
    $checks['priority '.$width] = [static fn () => $dispatcher->getListenerPriority('foo', $listener), min($width - 1, 2)];
    $counters[$width] = $counter;
}

$measurements = [];
foreach ($checks as $case => [$call, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($expected !== $call()) {
            throw new RuntimeException('Unexpected warmup result for '.$case);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $call();
    }
    $measurements[$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $actual) {
        throw new RuntimeException('Unexpected result for '.$case);
    }
}

foreach ($counters as $width => $counter) {
    if ($width * (1 + 2 * ($iterations + 100)) !== $counter->count) {
        throw new LogicException('Incorrect number of listener invocations.');
    }
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
