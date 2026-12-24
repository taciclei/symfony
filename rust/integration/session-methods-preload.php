<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['jit']['on'] ?? false)) {
    throw new LogicException('Unexpected extension or tracing JIT state.');
}

$first = new Session(new MockArraySessionStorage());
$second = new Session(new MockArraySessionStorage());
$child = new class extends Request {};
$other = new Request();
$other->setSession($second);
$stack = new RequestStack([$child]);
$read = $child->getSession(...);
$has = (new ReflectionMethod(Request::class, 'hasSession'))->getClosure($child);
$get = $stack->getSession(...);
$default = (new SessionNotFoundException())->getMessage();
$empty = new RequestStack();
$missing = new Request();

if ($native) {
    $unrelated = new class extends Request {
        public function getSession(): SessionInterface
        {
            return symfony_rust_session_get();
        }

        public function hasSession(bool $skipIfUninitialized = false): bool
        {
            return symfony_rust_session_has();
        }
    };
    $bound = Closure::bind(fn () => $this->getCurrentRequest() ? symfony_rust_stack_get_session() : null, $stack, RequestStack::class);
    foreach ([$bound, $unrelated->getSession(...), $unrelated->hasSession(...), symfony_rust_session_get(...), symfony_rust_session_has(...), symfony_rust_stack_get_session(...)] as $call) {
        try {
            $call();
            throw new LogicException('An unrelated method accessed a session.');
        } catch (Error $error) {
            if ('Expected a session method.' !== $error->getMessage()) {
                throw $error;
            }
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $child->setSessionFactory(static fn () => $first);
    if (!$has() || $has(skipIfUninitialized: true) || $read() !== $first || !$has(true) || $get() !== $first) {
        throw new LogicException('A session method lost its receiver or argument.');
    }
    $stack->push($other);
    if ($get() !== $second || $stack->pop() !== $other) {
        throw new LogicException('A stack retained a previous session.');
    }

    $source = $i % 2 ? $empty : $missing;
    try {
        $source->getSession();
        throw new LogicException('A missing session returned a value.');
    } catch (SessionNotFoundException $error) {
        if (($source === $empty ? $default : 'Session has not been set.') !== $error->getMessage()) {
            throw new LogicException('A missing session used the wrong exception message.');
        }
    }
}

echo "Session adapters passed 4096 iterations.\n";
