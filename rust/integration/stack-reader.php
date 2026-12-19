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

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['jit']['on'] ?? false)) {
    throw new LogicException('Unexpected extension or tracing JIT state.');
}

$main = new Request();
$child = new Request();
$stack = new class([$main, $child]) extends RequestStack {
    public array $requests = [];
};
$pop = new ReflectionMethod(RequestStack::class, 'pop');
$current = $stack->getCurrentRequest(...);
$parent = $stack->getParentRequest(...);

if ($native) {
    $adapter = new ReflectionFunction('symfony_rust_stack_read');
    if ($adapter->getNumberOfParameters() || '?'.Request::class !== (string) $adapter->getReturnType()) {
        throw new LogicException('Unexpected stack reader signature.');
    }

    $unrelated = new class extends RequestStack {
        public function pop(): ?Request
        {
            return symfony_rust_stack_read();
        }
    };
    $bound = Closure::bind(fn (): ?Request => $this->getMainRequest() ? symfony_rust_stack_read() : null, $stack, RequestStack::class);
    foreach ([$adapter->getClosure(), $unrelated->pop(...), $bound] as $call) {
        try {
            $call();
            throw new LogicException('The reader accepted an unrelated caller.');
        } catch (Error $error) {
            if ('Expected a request stack method.' !== $error->getMessage()) {
                throw $error;
            }
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $copy = clone $stack;
    $read = $copy->getMainRequest(...);
    $remove = $pop->getClosure($copy);
    if ($main !== $read() || $child !== $remove() || $main !== $copy->getCurrentRequest()
        || $main !== $copy->pop() || null !== $read() || null !== $remove()
        || $child !== $current() || $main !== $parent() || $copy->requests) {
        throw new LogicException('Stack methods shared a receiver or used a shadow property.');
    }
    $weak = WeakReference::create($copy);
    unset($copy, $remove, $read);
    if (null !== $weak->get()) {
        throw new LogicException('A stack reader retained its receiver.');
    }
}

echo "Stack readers passed 4096 iterations.\n";
