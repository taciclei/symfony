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

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}
$expected = $native && !ini_get('opcache.preload');
$dispatcher = new EventDispatcher();
$listener = static fn () => 1;
$dispatcher->addListener('42', $listener);
foreach (['getListeners', 'hasListeners'] as $method) {
    if ($expected !== (new ReflectionMethod($dispatcher, $method))->isInternal()) {
        throw new LogicException('Unexpected listener reader.');
    }
    $name = 42;
    $args = [&$name];
    if (('getListeners' === $method ? [$listener] : true) !== $dispatcher->$method(...$args) || 42 !== $name) {
        throw new LogicException('Weak conversion modified a reference.');
    }
    $failure = new LogicException('Listener conversion failed.');
    $throwing = new class($failure) implements Stringable {
        public function __construct(private Throwable $failure)
        {
        }

        public function __toString(): string
        {
            throw $this->failure;
        }
    };
    try {
        $dispatcher->$method($throwing);
        throw new LogicException('Missing exception.');
    } catch (LogicException $e) {
        if ($e !== $failure) {
            throw $e;
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $key = $i % 2 ? '042' : "foo\0bar";
    $dispatcher->addListener($key, $listener);
    if (!$dispatcher->hasListeners($key) || [$listener] !== $dispatcher->getListeners($key)) {
        throw new LogicException('Missing listener.');
    }
    $snapshot = $dispatcher->getListeners($key);
    $dispatcher->removeListener($key, $listener);
    if ([$listener] !== $snapshot || $dispatcher->hasListeners($key) || [] !== $dispatcher->getListeners($key)) {
        throw new LogicException('Stale listener or changed snapshot.');
    }
}

echo "Listener reads passed.\n";
