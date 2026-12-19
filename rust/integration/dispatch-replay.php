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

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

// A traced catch block must resume the caller exactly once. Alternate event
// names, receiver classes and listener counts to exercise different exits.
function exerciseDispatch(int $index): void
{
    $dispatcher = $index % 7 ? new EventDispatcher() : new class extends EventDispatcher {};
    $event = $index % 2 ? new stdClass() : new Event();
    $name = ['42', '042', -123, '', "\x00\xFF", 'test', \PHP_INT_MAX][($index >> 3) % 7];
    $throw = false;
    $visits = [];
    $width = [1, 2, 4, 8, 12, 16, 31, 32, 33, 40][($index >> 2) % 10];
    for ($i = 0; $i < $width; ++$i) {
        $listener = static function ($event, $name, $dispatcher) use (&$visits, &$throw, $i, $index, $width) {
            $visits[] = [$name, $i];
            if ($throw && $i === ($width >> 1) && 2 === $index % 3) {
                $throw = false;
                throw new LogicException('Second dispatch.');
            }
        };
        $dispatcher->addListener($name, $listener, $i % 4);
    }
    for ($i = 0; $i < 3; ++$i) {
        $throw = 1 === $i;
        try {
            if ($event !== $dispatcher->dispatch($event, $name)) {
                throw new RuntimeException('Identity changed.');
            }
        } catch (LogicException $e) {
            $visits[] = $e->getMessage();
        }
        $visits[] = count($dispatcher->getListeners($name));
    }
    if ((int) (2 === $index % 3) !== count(array_keys($visits, 'Second dispatch.', true))) {
        throw new RuntimeException('Unexpected exception count at '.$index);
    }
}

for ($index = 0; $index < 4096; ++$index) {
    exerciseDispatch($index);
}

echo "Dispatch replay checks passed 4096 iterations.\n";
