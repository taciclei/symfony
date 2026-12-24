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
use Symfony\Component\EventDispatcher\GenericEvent;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

function exerciseEventLookup(int $index): void
{
    $event = $index % 5 ? new GenericEvent() : new class extends GenericEvent {};
    $dispatcher = $index % 7 ? new EventDispatcher() : new class extends EventDispatcher {};
    $name = ['42', '042', -123, '', "\x00\xFF", 'test', \PHP_INT_MAX][($index >> 3) % 7];
    $value = $index % 4 ? $index : null;
    $event->setArguments([$name => &$value]);
    $target = static fn () => null;
    $dispatcher->addListener($name, $target, -1);
    $dispatcher->addListener($name, $target, 7);
    $visits = [];
    for ($i = 0; $i < 3; ++$i) {
        $missing = 1 === $i && 3 === $index % 5;
        try {
            if ($event->getArgument($missing ? "missing\0" : $name) !== $value || !$event->hasArgument($name)) {
                throw new RuntimeException('Unexpected argument.');
            }
            $visits[] = $i;
        } catch (InvalidArgumentException $error) {
            if ("Argument \"missing\0\" not found." !== $error->getMessage()) {
                throw $error;
            }
            $visits[] = 'missing';
        }
        if ([-1, 7, null][$i] !== $dispatcher->getListenerPriority($name, $target)) {
            throw new RuntimeException('Unexpected priority at '.$index);
        }
        if (0 === $i) {
            $dispatcher->getListeners($name);
        } elseif (1 === $i) {
            $dispatcher->removeListener($name, $target);
        }
        $value = $index + $i;
    }
    if ([0, 3 === $index % 5 ? 'missing' : 1, 2] !== $visits) {
        throw new RuntimeException('Unexpected number of reads at '.$index);
    }
}

for ($index = 0; $index < 4096; ++$index) {
    exerciseEventLookup($index);
}

echo "Event lookup checks passed 4096 iterations.\n";
