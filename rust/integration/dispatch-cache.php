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
use Symfony\Contracts\EventDispatcher\Event;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || ($native && !ini_get('opcache.preload')) !== (new ReflectionMethod(EventDispatcher::class, 'dispatchNative'))->isInternal()) {
    throw new LogicException('Unexpected dispatch method.');
}

$dispatcher = new EventDispatcher();
$first = new Event();
$last = null;
$count = 0;
$error = new LogicException('Dispatch failed.');
$throw = false;
$dispatcher->addListener('42', static function ($event, $name, $current) use ($dispatcher, &$count, &$throw, $error) {
    if ('42' !== $name || $dispatcher !== $current) {
        throw new LogicException('Incorrect dispatch arguments.');
    }
    ++$count;
    if ($throw) {
        throw $error;
    }
});
$dispatcher->addListener('42', static function ($event) use (&$last) {
    $last = $event;
});
for ($i = 0; $i < 4096; ++$i) {
    $event = $i % 2 ? new stdClass() : $first;
    $name = 42;
    $args = [&$event, &$name];
    $last = null;
    $throw = 3 === $i % 7;
    try {
        $actual = $dispatcher->dispatch(...$args);
        if ($actual !== $event || $last !== $event || $throw) {
            throw new LogicException('Changed result or skipped listener.');
        }
    } catch (LogicException $e) {
        if ($error !== $e || !$throw || null !== $last) {
            throw $e;
        }
    }
    if (42 !== $name || $count !== $i + 1) {
        throw new LogicException('Changed a reference or replayed a listener.');
    }
}

$first->stopPropagation();
if ($dispatcher->dispatch($first, '42') !== $first || 4096 !== $count) {
    throw new LogicException('Stopped event reached a listener.');
}

echo "Dispatch cache passed 4096 iterations.\n";
