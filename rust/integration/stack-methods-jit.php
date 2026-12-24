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
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (!(opcache_get_status(false)['jit']['on'] ?? false) || ('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new RuntimeException('Unexpected extension or tracing JIT state.');
}

$main = new Request();
$child = new Request();
$other = new Request();
$child->setSession($session = new Session(new MockArraySessionStorage()));
$stack = new class extends RequestStack {
    public array $requests = [];
};
$stack->requests = [$other];
$property = new ReflectionProperty(RequestStack::class, 'requests');
$warnings = 0;
set_error_handler(static function ($level, $message) use (&$warnings) {
    if (\E_WARNING !== $level || 'Undefined array key 0' !== $message) {
        throw new RuntimeException($message);
    }
    ++$warnings;

    return true;
});

try {
    for ($i = 0; $i < 4096; ++$i) {
        $property->setValue($stack, [$main, $child]);
        if ($main !== $stack->getMainRequest() || $child !== $stack->getCurrentRequest() || $main !== $stack->getParentRequest()) {
            throw new LogicException('A stack lookup read the public property.');
        }
        if ($session !== $stack->getSession()) {
            throw new LogicException('The session came from the wrong request.');
        }
        if ($child !== $stack->pop() || $main !== $stack->pop() || null !== $stack->pop()) {
            throw new LogicException('A removal changed the wrong property.');
        }
        $property->setValue($stack, [7 => $main]);
        if (null !== $stack->getMainRequest() || $i + 1 !== $warnings || [$other] !== $stack->requests) {
            throw new LogicException('Missing key handling changed on a derived stack.');
        }
    }
} finally {
    restore_error_handler();
}

echo "RequestStack tracing JIT passed 4096 iterations.\n";
